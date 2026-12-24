<?php

namespace App\Modules\Plan\Services;

use App\Contracts\PlanStepHandler;
use App\Models\User;
use App\Modules\Plan\Handlers\ManualStepHandler;
use App\Modules\Plan\Handlers\TableStepHandler;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Runs the step-by-step SEO plan: only the first unapproved enabled step is open;
 * approving it unlocks the next one and starts its auto-generation. The brief and the trackers
 * ("ungated") are open from the start, and the team can open any step early.
 */
class PlanService
{
    public function __construct(private StepRows $rows) {}

    /** Copy the default steps from config into a new project. */
    public function initialize(Project $project): void
    {
        foreach (config('seo_plan.steps') as $i => $def) {
            ProjectStep::firstOrCreate(
                ['project_id' => $project->id, 'key' => $def['key']],
                ['name' => $def['name'], 'position' => ($i + 1) * 10, 'enabled' => $def['default'] ?? true, 'status' => ProjectStep::LOCKED],
            );
        }

        $this->openUngated($project);
        $this->openNext($project);
    }

    /**
     * Add steps that were added to config after the project was created. They go to their place in
     * the plan, switched off, so the team opts in per client.
     */
    public function sync(Project $project): int
    {
        $existing = $project->steps()->pluck('key')->all();
        if ($existing === []) {
            return 0; // the plan is created on first use, with every step
        }
        $added = 0;
        $after = 0;

        foreach (config('seo_plan.steps') as $def) {
            if (! in_array($def['key'], $existing, true)) {
                DB::transaction(function () use ($project, $def, $after) {
                    $project->steps()->reorder()->where('position', '>', $after)->increment('position', 10);
                    $project->steps()->create(['key' => $def['key'], 'name' => $def['name'], 'position' => $after + 10, 'enabled' => false, 'status' => ProjectStep::LOCKED]);
                });
                $added++;
            }
            $after = (int) $project->steps()->where('key', $def['key'])->value('position');
        }
        $this->openUngated($project); // a tracker that was still waiting for its turn

        return $added;
    }

    /** Add a step only this client has (e.g. "Local SEO"), placed after $afterKey. */
    public function addCustomStep(Project $project, string $key, string $name, ?string $afterKey = null): ProjectStep
    {
        $after = $afterKey ? $project->steps()->where('key', $afterKey)->value('position') : $project->steps()->max('position');

        return DB::transaction(function () use ($project, $key, $name, $after) {
            $project->steps()->where('position', '>', (int) $after)->increment('position', 10);

            return $project->steps()->create([
                'key' => $key, 'name' => $name, 'position' => (int) $after + 10,
                'enabled' => true, 'custom' => true, 'status' => ProjectStep::LOCKED,
            ]);
        });
    }

    /** @return list<string> problems; empty when approved */
    public function approve(ProjectStep $step, User $user): array
    {
        if (! in_array($step->status, [ProjectStep::READY, ProjectStep::REVIEW], true)) {
            return ["This step is {$step->status} and cannot be approved now."];
        }

        $problems = $this->handlerFor($step)->validate($step);
        if ($problems !== []) {
            return $problems;
        }

        $handler = $this->handlerFor($step);
        DB::transaction(function () use ($step, $user, $handler) {
            if ($handler instanceof TableStepHandler && $handler::DECIDE) {
                // Rows no one dismissed count as approved, and become tasks in the Fix Tracker.
                $this->rows->decide($step, $handler, StepRow::APPROVED);
            }
            $step->update(['status' => ProjectStep::APPROVED, 'approved_by' => $user->id, 'approved_at' => now()]);
        });
        $this->openNext($step->project);

        return [];
    }

    /** Re-open an approved step for edits; later steps keep their state. */
    public function reopen(ProjectStep $step): void
    {
        $step->update(['status' => ProjectStep::REVIEW, 'approved_by' => null, 'approved_at' => null]);
    }

    /** Start a locked step before its turn. */
    public function open(ProjectStep $step): void
    {
        if ($step->status === ProjectStep::LOCKED) {
            $step->update(['status' => ProjectStep::READY]);
            $this->handlerFor($step)->generate($step);
        }
    }

    /**
     * Show exactly these steps in the plan and hide the others. Hidden steps keep their work.
     *
     * @param  list<string>  $keys
     */
    public function choose(Project $project, array $keys): void
    {
        DB::transaction(function () use ($project, $keys) {
            foreach ($project->steps()->get() as $step) {
                $step->update(['enabled' => in_array($step->key, $keys, true)]);
            }
        });
        $this->openUngated($project);
        $this->openNext($project);
    }

    private function openUngated(Project $project): void
    {
        $project->steps()->where('enabled', true)->get()
            ->filter(fn (ProjectStep $s) => $s->isUngated())
            ->each(fn (ProjectStep $s) => $this->open($s));
    }

    /** Unlock the first enabled step that is still locked, if all before it are approved. */
    public function openNext(Project $project): ?ProjectStep
    {
        foreach ($project->steps()->where('enabled', true)->get() as $step) {
            if ($step->isApproved() || $step->isUngated()) {
                continue;
            }
            if ($step->status !== ProjectStep::LOCKED) {
                return null; // a step is already open
            }

            $this->open($step);

            return $step;
        }

        return null; // plan complete
    }

    public function handlerFor(ProjectStep $step): PlanStepHandler
    {
        $class = $step->definition()['handler'] ?? ManualStepHandler::class;
        $handler = app($class);

        if (! $handler instanceof PlanStepHandler) {
            throw new RuntimeException("{$class} must implement PlanStepHandler");
        }

        return $handler;
    }
}
