<?php

namespace App\Modules\Plan\Handlers;

use App\Contracts\PlanStepHandler;
use App\Modules\Keywords\Services\KeywordClusterer;
use App\Modules\Plan\Models\ProjectStep;

/**
 * Step 4: group the Keyword Map into clusters (one page each) from shared Google results. Runs at once
 * from data already saved by the rank checks; the team renames clusters and moves keywords between them.
 * Approving moves the keywords on to the Clustered stage.
 */
class KeywordClusteringHandler implements PlanStepHandler
{
    public function generate(ProjectStep $step): void
    {
        self::run($step);
    }

    public static function run(ProjectStep $step): int
    {
        $clusters = app(KeywordClusterer::class)->cluster($step->project);
        foreach ($clusters as $id => $name) {
            $step->project->keywords()->whereKey($id)->update(['cluster' => $name]);
        }
        $step->update(['status' => ProjectStep::REVIEW, 'data' => array_merge($step->data ?? [], ['clustered_at' => now()->toIso8601String()])]);

        return count(array_unique($clusters));
    }

    public function validate(ProjectStep $step): array
    {
        if (empty($step->data['clustered_at'])) {
            return ['Press Group keywords first.'];
        }
        $open = $step->project->keywords()->targeting()->whereNull('cluster')->count();

        return $open ? ["{$open} keyword(s) are in no cluster yet. Press Group keywords again, or move them into a cluster."] : [];
    }

    public function approved(ProjectStep $step): void
    {
        $step->project->keywords()->targeting()->whereNotNull('cluster')->whereIn('stage', ['researched', 'intent'])->update(['stage' => 'clustered']);
    }
}
