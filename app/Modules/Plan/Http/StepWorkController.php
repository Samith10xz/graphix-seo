<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Plan\Handlers\AiVisibilityHandler;
use App\Modules\Plan\Handlers\TableStepHandler;
use App\Modules\Plan\Jobs\SuggestBrief;
use App\Modules\Plan\Models\FixTask;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Services\FixTasks;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Plan\Services\StepRows;
use App\Modules\Plan\Support\ClientBrief;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The work inside a step: rows, their edits and export, the client brief, and the fix list. */
class StepWorkController extends Controller
{
    use ManagesSteps;

    public function __construct(private PlanService $plan, private StepRows $rows) {}

    /** Approve, dismiss or reset the ticked rows. */
    public function decide(Request $request, Project $project, string $key): RedirectResponse
    {
        [$step, $handler] = $this->openTable($request, $project, $key);
        abort_unless($handler::DECIDE, 422);
        $data = $request->validate([
            'rows' => ['required', 'array', 'max:500'],
            'rows.*' => ['integer'],
            'state' => ['required', Rule::in([StepRow::OPEN, StepRow::APPROVED, StepRow::DISMISSED])],
        ], ['rows.required' => 'Tick at least one row first.']);

        $count = $this->rows->decide($step, $handler, $data['state'], array_map(intval(...), $data['rows']));
        $word = [StepRow::OPEN => 'back to undecided', StepRow::APPROVED => 'approved', StepRow::DISMISSED => 'dismissed'][$data['state']];

        return back()->with('status', "{$count} row(s) {$word}.");
    }

    /** Save the team's own values for the editable columns of one row. */
    public function edit(Request $request, Project $project, string $key, int $row, FixTasks $tasks): RedirectResponse
    {
        [$step, $handler] = $this->openTable($request, $project, $key);
        $row = $step->rows()->findOrFail($row);
        $request->validate(['edits' => ['required', 'array'], 'edits.*' => ['nullable', 'string', 'max:20000']]);

        $edits = $row->edits ?? [];
        foreach ($handler->columns() as $column => $def) {
            $allowed = $def[2]['edit'] ?? false;
            if (! $allowed || ! $request->has("edits.{$column}")) {
                continue;
            }
            // Browsers send CRLF line breaks; the collected data has LF.
            $value = trim(str_replace("\r\n", "\n", (string) $request->input("edits.{$column}")));
            abort_if(is_array($allowed) && ! in_array($value, $allowed, true), 422);
            if ($value === (string) ($row->data[$column] ?? '')) {
                unset($edits[$column]); // same as the collected value: follow it again on refresh

                continue;
            }
            try {
                $edits[$column] = $handler->cleanEdit($project, $column, $value);
            } catch (InvalidArgumentException $e) {
                return back()->withErrors(['edits' => $e->getMessage()]);
            }
        }
        $row->update(['edits' => $edits ?: null]);
        $tasks->syncRow($step, $handler, $row);

        return back()->with('status', 'Row saved.');
    }

    public function export(Request $request, Project $project, string $key): StreamedResponse
    {
        ProjectController::authorizeProject($request, $project);
        $step = $project->steps()->where('key', $key)->firstOrFail();
        $handler = $this->plan->handlerFor($step);
        abort_unless($handler instanceof TableStepHandler, 404);
        $columns = $handler->columns();

        return response()->streamDownload(function () use ($step, $columns, $handler) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // lets Excel read UTF-8
            $line = fn (array $cells) => fputcsv($out, array_map(self::cell(...), $cells), escape: '');
            $line(array_merge(array_column($columns, 0), $handler::DECIDE ? ['Decision'] : []));
            foreach ($step->rows()->get() as $row) {
                $line(array_merge(array_map($row->value(...), array_keys($columns)), $handler::DECIDE ? [$row->state] : []));
            }
            fclose($out);
        }, "{$project->domain}-{$step->key}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Text from a crawled site could start with = or @, which Excel would run as a formula. */
    private static function cell(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) && ! is_numeric($value) ? "'".$value : $value;
    }

    public function brief(Request $request, Project $project): RedirectResponse
    {
        $step = $this->openStep($request, $project, 'client_brief');
        $rules = [];
        foreach (ClientBrief::FIELDS as $field => [, , $long]) {
            $rules[$field] = ['nullable', 'string', 'max:'.($long ? 5000 : 255)];
        }
        $brief = array_map(fn ($v) => trim((string) $v), $request->validate($rules));
        $step->update(['data' => array_merge($step->data ?? [], ['brief' => $brief, 'notice' => null])]);

        return back()->with('status', 'Client brief saved.');
    }

    /** Fill the empty fields of the brief from the website text. */
    public function suggestBrief(Request $request, Project $project): RedirectResponse
    {
        $step = $this->openStep($request, $project, 'client_brief');
        $step->update(['status' => ProjectStep::GENERATING]);
        SuggestBrief::dispatch($step->id);

        return back()->with('status', 'Reading the website. This takes about a minute.');
    }

    /** The questions AI search is asked. Empty = made from the brief and keywords. */
    public function questions(Request $request, Project $project): RedirectResponse
    {
        $step = $this->openStep($request, $project, 'ai_visibility');
        $text = (string) ($request->validate(['questions' => ['nullable', 'string', 'max:2000']])['questions'] ?? '');
        $step->update(['data' => array_merge($step->data ?? [], ['questions' => AiVisibilityHandler::clean(preg_split('/\R/', $text))])]);

        return back()->with('status', 'Questions saved. Press Refresh data to ask them.');
    }

    public function fix(Request $request, Project $project, int $task): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        $task = $project->fixTasks()->findOrFail($task);
        // The person who has the task can say it is done; the rest is for owners and managers.
        $manages = $this->canManage($request, $project);
        abort_unless($manages || $task->owner_id === $request->user()->id, 403);

        $data = $request->validate([
            'status' => ['sometimes', Rule::in([FixTask::OPEN, FixTask::DONE])],
            'owner_id' => ['sometimes', 'nullable', Rule::exists('workspace_user', 'user_id')->where('workspace_id', $project->workspace_id)],
            'due_on' => ['sometimes', 'nullable', 'date'],
        ]);
        if (! $manages) {
            $data = array_intersect_key($data, ['status' => true]);
        }
        if (isset($data['status'])) {
            $data['done_at'] = $data['status'] === FixTask::DONE ? now() : null;
        }
        $task->update($data);

        return back()->with('status', match (true) {
            ! isset($data['status']) => 'Task saved.',
            $data['status'] === FixTask::OPEN => 'Task is open again.',
            $task->check !== null => 'Marked as done. The next crawl checks it.',
            default => 'Marked as done.',
        });
    }

    private function openStep(Request $request, Project $project, string $key): ProjectStep
    {
        $step = $this->manageable($request, $project, $key);
        abort_unless(in_array($step->status, [ProjectStep::READY, ProjectStep::REVIEW], true), 422);

        return $step;
    }

    /** @return array{0:ProjectStep, 1:TableStepHandler} a table step that may be changed now */
    private function openTable(Request $request, Project $project, string $key): array
    {
        $step = $this->manageable($request, $project, $key);
        $handler = $this->plan->handlerFor($step);
        abort_unless($handler instanceof TableStepHandler, 404);
        abort_unless(in_array($step->status, [ProjectStep::READY, ProjectStep::REVIEW], true) || ($handler::LIVE && $step->isApproved()), 422);

        return [$step, $handler];
    }
}
