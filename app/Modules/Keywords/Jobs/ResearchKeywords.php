<?php

namespace App\Modules\Keywords\Jobs;

use App\Modules\Keywords\Services\KeywordResearch;
use App\Modules\Plan\Models\ProjectStep;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Plan step 2: build the candidate keyword pool and put the step into review. */
class ResearchKeywords implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 240;

    public function __construct(public int $stepId) {}

    public function handle(KeywordResearch $research): void
    {
        $step = ProjectStep::with('project')->find($this->stepId);
        if (! $step) {
            return;
        }
        $data = $step->data ?? [];
        $seeds = $data['seeds'] ?? [];
        if ($seeds === []) {
            $seeds = $research->defaultSeeds($step->project);
        }
        $candidates = $research->build($step->project, $seeds, $data['exclude'] ?? []);

        $step->refresh();
        $step->update([
            'status' => $step->isApproved() ? ProjectStep::APPROVED : ProjectStep::REVIEW,
            'data' => array_merge($step->data ?? [], [
                'seeds' => $seeds,
                'candidates' => $candidates,
                'problems' => $research->problems,
                'market' => $step->project->markets()[0],
                'generated_at' => now()->toIso8601String(),
            ]),
        ]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('ResearchKeywords failed', ['step' => $this->stepId, 'error' => $e->getMessage()]);
        $step = ProjectStep::find($this->stepId);
        if ($step && $step->status === ProjectStep::GENERATING) {
            $step->update(['status' => ProjectStep::REVIEW, 'data' => array_merge($step->data ?? [], [
                'problems' => ['research' => 'Keyword research stopped with an error. Press Find keywords to try again.'],
            ])]);
        }
    }
}
