<?php

namespace App\Modules\Keywords\Jobs;

use App\Contracts\KeywordDataProvider;
use App\Modules\Keywords\Ranks\RankService;
use App\Modules\Plan\Models\ProjectStep;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Plan step 3: search intent for every targeted keyword that has none yet (DataForSEO keyword overview,
 * which also fills missing searches and difficulty), and a Google check for keywords whose top 10 results
 * are not saved yet, so the step can show what kind of page Google ranks. The team's own intents are kept.
 */
class AnalyseIntent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public const BATCH = 700;

    public function __construct(public int $stepId) {}

    public function handle(KeywordDataProvider $data, RankService $ranks): void
    {
        $step = ProjectStep::with('project')->find($this->stepId);
        if (! $step) {
            return;
        }
        $project = $step->project;
        $market = $project->markets()[0];
        $problems = [];

        $missing = $project->keywords()->targeting()->where(fn ($q) => $q->whereNull('intent')->orWhereNull('volume')->orWhereNull('difficulty'))->get();
        foreach ($missing->chunk(self::BATCH) as $chunk) {
            try {
                $metrics = $data->keywordMetrics($chunk->pluck('keyword')->all(), $market['country'], $market['language']);
            } catch (Throwable $e) {
                Log::warning('Intent analysis: keyword data failed', ['step' => $step->id, 'error' => $e->getMessage()]);
                $problems['intent'] = \App\Modules\Competitors\Jobs\DiscoverCompetitors::noticeFor($e);
                break;
            }
            $metrics = array_change_key_case($metrics, CASE_LOWER);
            foreach ($chunk as $k) {
                $m = $metrics[mb_strtolower($k->keyword)] ?? null;
                if ($m) {
                    $k->update(array_filter([
                        'intent' => $k->intent ?? $m['intent'],
                        'volume' => $k->volume ?? $m['volume'],
                        'difficulty' => $k->difficulty ?? $m['difficulty'],
                    ], fn ($v) => $v !== null));
                }
            }
        }

        $queued = 0;
        try {
            $queued = $ranks->queueForTopResults($project);
        } catch (Throwable $e) {
            Log::warning('Intent analysis: Google check failed', ['step' => $step->id, 'error' => $e->getMessage()]);
            $problems['serp'] = \App\Modules\Competitors\Jobs\DiscoverCompetitors::noticeFor($e);
        }

        $step->refresh();
        $step->update([
            'status' => $step->isApproved() ? ProjectStep::APPROVED : ProjectStep::REVIEW,
            'data' => array_merge($step->data ?? [], ['analysed_at' => now()->toIso8601String(), 'problems' => $problems, 'serp_queued' => $queued]),
        ]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('AnalyseIntent failed', ['step' => $this->stepId, 'error' => $e->getMessage()]);
        $step = ProjectStep::find($this->stepId);
        if ($step && $step->status === ProjectStep::GENERATING) {
            $step->update(['status' => ProjectStep::REVIEW, 'data' => array_merge($step->data ?? [], [
                'problems' => ['intent' => 'Intent analysis stopped with an error. Press Analyse again to retry.'],
            ])]);
        }
    }
}
