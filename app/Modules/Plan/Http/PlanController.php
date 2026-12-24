<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Plan\Handlers\TableStepHandler;
use App\Modules\Plan\Models\FixTask;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The SEO Plan tab: one screen per step, approve to unlock the next. */
class PlanController extends Controller
{
    use ManagesSteps;

    private const PER_PAGE = 100;

    public function __construct(private PlanService $plan) {}

    /** Open the step the team is working on now (or the last one when the plan is complete). */
    public function index(Request $request, Project $project): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        $steps = $this->steps($project);
        $current = ProjectStep::current($steps) ?? $steps->last();

        return redirect()->route('plan.show', [$project, $current->key]);
    }

    public function show(Request $request, Project $project, string $key): View
    {
        ProjectController::authorizeProject($request, $project);
        $steps = $this->steps($project);
        $step = $steps->firstWhere('key', $key) ?? abort(404);

        $data = [
            'project' => $project,
            'steps' => $steps,
            'step' => $step,
            'number' => $steps->search(fn ($s) => $s->id === $step->id) + 1,
            'canManage' => $this->canManage($request, $project),
            'sheet' => $step->definition()['sheet'] ?? null,
            'hiddenSteps' => $project->steps()->where('enabled', false)->get(),
        ];

        if ($step->key === 'client_brief') {
            return view('plan.brief', $data + ['brief' => $step->data['brief'] ?? [], 'crawled' => $project->crawls()->where('status', 'done')->exists()]);
        }
        if ($step->key === 'fix_tracker') {
            return view('plan.fixes', $data + $this->fixes($request, $project));
        }
        $handler = $this->plan->handlerFor($step);
        if ($handler instanceof TableStepHandler) {
            return view('plan.table', $data + $this->table($request, $step, $handler));
        }

        if ($step->key === 'competitor_analysis') {
            return view('plan.competitors', $data + [
                'competitors' => $project->competitors()->orderByDesc('included')->orderByDesc('shared_keywords')->orderBy('domain')->get(),
            ]);
        }

        return view('plan.step', $data);
    }

    public function approve(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        $problems = $this->plan->approve($step, $request->user());

        if ($problems !== []) {
            return back()->withErrors(['approve' => $problems[0]]);
        }

        $steps = $this->steps($project);
        $next = ProjectStep::current($steps->where('position', '>', $step->position)) ?? ProjectStep::current($steps);
        $tasks = $project->fixTasks()->where('step_key', $step->key)->count();
        $added = match (true) {
            $tasks === 0 => '',
            $project->steps()->where('key', 'fix_tracker')->where('enabled', true)->exists() => " Its {$tasks} fix(es) are in the Fix Tracker.",
            default => " It has {$tasks} fix(es) to do: add the Fix Tracker with \"Choose steps\" to follow them.",
        };

        return $next
            ? redirect()->route('plan.show', [$project, $next->key])->with('status', "{$step->name} approved.{$added} {$next->name} is open now.")
            : redirect()->route('plan.show', [$project, $step->key])->with('status', 'Plan complete: every step is approved.');
    }

    public function reopen(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        abort_unless($step->isApproved(), 422);
        $this->plan->reopen($step);

        return back()->with('status', "{$step->name} is open for edits again.");
    }

    public function notes(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        abort_if($step->status === ProjectStep::LOCKED, 422);
        $step->update($request->validate(['notes' => ['nullable', 'string', 'max:20000']]));

        return back()->with('status', 'Notes saved.');
    }

    /** Start a locked step before its turn. */
    public function open(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        abort_unless($step->enabled, 422);
        $this->plan->open($step);

        return back()->with('status', "{$step->name} is open now.");
    }

    /** Choose which steps this project uses. */
    public function choose(Request $request, Project $project): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless($this->canManage($request, $project), 403);
        $keys = $request->validate(['steps' => ['required', 'array', 'min:1'], 'steps.*' => ['string']],
            ['steps.required' => 'Keep at least one step.'])['steps'];
        abort_unless($project->steps()->whereIn('key', $keys)->exists(), 422);
        $this->plan->choose($project, $keys);

        $steps = $this->steps($project);

        return redirect()->route('plan.show', [$project, (ProjectStep::current($steps) ?? $steps->last())->key])->with('status', 'Plan steps saved.');
    }

    /** Collect the step's data again. */
    public function refresh(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        $handler = $this->plan->handlerFor($step);
        $open = in_array($step->status, [ProjectStep::READY, ProjectStep::REVIEW], true);
        if ($handler instanceof TableStepHandler) {
            abort_unless($open || ($handler::LIVE && $step->isApproved()), 422);
            $handler->generate($step);

            return back()->with('status', "Collecting data for {$step->name}. This can take a few minutes.");
        }
        abort_unless($open && $step->key === 'competitor_analysis', 422);

        $step->update(['status' => ProjectStep::GENERATING]);
        DiscoverCompetitors::dispatch($project->id, $step->id, $request->boolean('discover', true));

        return back()->with('status', 'Refreshing competitor data. This takes a minute or two.');
    }

    private function table(Request $request, ProjectStep $step, TableStepHandler $handler): array
    {
        $counts = $step->rows()->reorder()->selectRaw('state, COUNT(*) AS n')->groupBy('state')->pluck('n', 'state');
        $state = in_array($request->query('state'), [StepRow::OPEN, StepRow::APPROVED, StepRow::DISMISSED], true) ? $request->query('state') : null;

        return [
            'handler' => $handler,
            'columns' => $handler->columns(),
            'rows' => $step->rows()->with('task')->when($state, fn ($q) => $q->where('state', $state))->paginate(self::PER_PAGE)->withQueryString(),
            'counts' => $counts,
            'state' => $state,
        ];
    }

    private function fixes(Request $request, Project $project): array
    {
        $counts = $project->fixTasks()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $show = in_array($request->query('show'), ['todo', 'done', 'verified', 'all'], true) ? $request->query('show') : 'todo';
        $statuses = ['todo' => [FixTask::OPEN, FixTask::REOPENED], 'done' => [FixTask::DONE], 'verified' => [FixTask::VERIFIED], 'all' => null][$show];

        return [
            'tasks' => $project->fixTasks()->with('owner')
                ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))
                // reopened first, then by due date, tasks without a date last
                ->orderByRaw("CASE WHEN status = 'reopened' THEN 0 ELSE 1 END")->orderByRaw('due_on IS NULL')->orderBy('due_on')->orderBy('id')
                ->paginate(self::PER_PAGE)->withQueryString(),
            'counts' => ['todo' => ($counts[FixTask::OPEN] ?? 0) + ($counts[FixTask::REOPENED] ?? 0), 'done' => $counts[FixTask::DONE] ?? 0,
                'verified' => $counts[FixTask::VERIFIED] ?? 0, 'all' => $counts->sum()],
            'overdue' => $project->fixTasks()->whereIn('status', [FixTask::OPEN, FixTask::REOPENED])->whereDate('due_on', '<', today())->count(),
            'show' => $show,
            'people' => $project->workspace->users()->orderBy('name')->pluck('name', 'users.id'),
            'stepNames' => $project->steps()->pluck('name', 'key'),
        ];
    }

    /** Plan steps for the project, creating them for projects made before the plan existed. */
    private function steps(Project $project)
    {
        if (! $project->steps()->exists()) {
            $this->plan->initialize($project);
        }

        return $project->steps()->where('enabled', true)->get();
    }
}
