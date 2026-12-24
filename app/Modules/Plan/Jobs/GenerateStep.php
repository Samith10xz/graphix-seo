<?php

namespace App\Modules\Plan\Jobs;

use App\Modules\Plan\Handlers\TableStepHandler;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Plan\Services\StepRows;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Collects the rows of one plan step in the background. */
class GenerateStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    public int $timeout = 300;

    public function __construct(public int $stepId) {}

    public function handle(PlanService $plan, StepRows $rows): void
    {
        $step = ProjectStep::with('project')->find($this->stepId);
        if (! $step?->project) {
            return; // the project was removed meanwhile
        }
        $handler = $plan->handlerFor($step);
        if ($handler instanceof TableStepHandler) {
            $rows->store($step, $handler->build($step->project, $step));
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('Plan step failed', ['step' => $this->stepId, 'error' => $e->getMessage()]);
        $step = ProjectStep::find($this->stepId);
        if ($step?->status === ProjectStep::GENERATING) {
            $step->update([
                'status' => ProjectStep::REVIEW,
                'data' => array_merge($step->data ?? [], ['notice' => 'Collecting the data failed this time. Press Refresh data to try again.']),
            ]);
        }
    }
}
