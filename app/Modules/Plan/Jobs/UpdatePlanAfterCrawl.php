<?php

namespace App\Modules\Plan\Jobs;

use App\Modules\Crawler\Models\Crawl;
use App\Modules\Plan\Handlers\TableStepHandler;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\FixTasks;
use App\Modules\Plan\Services\PlanService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** When a crawl and its keyword check are done: refresh the open steps and check the fixes. */
class UpdatePlanAfterCrawl implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    public int $timeout = 300;

    public function __construct(public int $crawlId) {}

    public function handle(PlanService $plan, FixTasks $tasks): void
    {
        $crawl = Crawl::with('project')->find($this->crawlId);
        if (! $crawl?->project || $crawl->status !== 'done'
            || $crawl->project->crawls()->where('status', 'done')->where('id', '>', $crawl->id)->exists()) {
            return; // only the newest crawl says anything about today's site
        }

        foreach ($crawl->project->steps()->where('enabled', true)->get() as $step) {
            $handler = $plan->handlerFor($step);
            if (! $handler instanceof TableStepHandler || ! $handler::REFRESH_AFTER_CRAWL) {
                continue;
            }
            $open = in_array($step->status, [ProjectStep::READY, ProjectStep::REVIEW, ProjectStep::GENERATING], true);
            if ($open || ($handler::LIVE && $step->isApproved())) {
                GenerateStep::dispatch($step->id);
            }
        }

        $tasks->verify($crawl);
    }
}
