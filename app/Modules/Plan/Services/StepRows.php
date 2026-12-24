<?php

namespace App\Modules\Plan\Services;

use App\Modules\Plan\Handlers\TableStepHandler;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Support\StepResult;
use Illuminate\Support\Facades\DB;

/** Stores what a step collected without losing the team's decisions and edits. */
class StepRows
{
    public function __construct(private FixTasks $tasks) {}

    public function store(ProjectStep $step, StepResult $result): void
    {
        DB::transaction(function () use ($step, $result) {
            // Lock the step: a refresh and the after-crawl update may finish together.
            $step = ProjectStep::whereKey($step->id)->lockForUpdate()->firstOrFail();
            if ($result->needs === null) {
                $this->sync($step, $result->rows);
            }

            $step->update([
                'status' => match (true) {
                    in_array($step->status, [ProjectStep::APPROVED, ProjectStep::LOCKED], true) => $step->status,
                    $result->needs !== null => ProjectStep::READY,
                    default => ProjectStep::REVIEW,
                },
                'data' => array_merge($step->data ?? [], $result->extra, [
                    'needs' => $result->needs,
                    'notice' => $result->notice,
                    'generated_at' => now()->toIso8601String(),
                ]),
            ]);
        });
    }

    /**
     * Approve, dismiss or reset rows, and keep their tasks in step.
     *
     * @param  ?list<int>  $ids  null = every row that has no decision yet
     */
    public function decide(ProjectStep $step, TableStepHandler $handler, string $state, ?array $ids = null): int
    {
        return DB::transaction(function () use ($step, $handler, $state, $ids) {
            $rows = $step->rows()->with('task')
                ->when($ids === null, fn ($q) => $q->where('state', StepRow::OPEN), fn ($q) => $q->whereIn('id', $ids))->get();
            foreach ($rows->pluck('id')->chunk(500) as $chunk) {
                StepRow::whereIn('id', $chunk)->update(['state' => $state]);
            }
            foreach ($rows as $row) {
                $row->state = $state;
                $this->tasks->syncRow($step, $handler, $row);
            }

            return $rows->count();
        });
    }

    /** @param list<array{key:string, data:array}> $rows */
    private function sync(ProjectStep $step, array $rows): void
    {
        $existing = $step->rows()->get()->keyBy('row_key');
        $seen = [];

        foreach (array_values($rows) as $i => $row) {
            $key = sha1($row['key']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $current = $existing->get($key) ?? new StepRow(['project_step_id' => $step->id, 'row_key' => $key]);
            $current->fill(['position' => $i, 'data' => $row['data']])->save();
        }

        // Undecided rows that no longer apply go; approved and dismissed ones record a decision.
        $gone = $existing->reject(fn ($r) => isset($seen[$r->row_key]) || $r->state !== StepRow::OPEN)->pluck('id');
        foreach ($gone->chunk(500) as $ids) {
            StepRow::whereIn('id', $ids)->delete();
        }
    }
}
