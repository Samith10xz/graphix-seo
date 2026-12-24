<?php

namespace App\Modules\Plan\Handlers;

use App\Contracts\PlanStepHandler;
use App\Modules\Plan\Models\FixTask;
use App\Modules\Plan\Models\ProjectStep;

/** The to-do list of approved fixes. Tasks come from the other steps (see FixTasks). */
class FixTrackerHandler implements PlanStepHandler
{
    public function generate(ProjectStep $step): void
    {
        $step->update(['status' => ProjectStep::REVIEW]);
    }

    public function validate(ProjectStep $step): array
    {
        $open = $step->project->fixTasks()->whereIn('status', [FixTask::OPEN, FixTask::REOPENED])->count();

        return $open > 0 ? ["{$open} fix(es) are still open."] : [];
    }
}
