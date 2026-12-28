<?php

namespace App\Modules\Plan\Handlers;

use App\Contracts\PlanStepHandler;
use App\Modules\Keywords\Jobs\AnalyseIntent;
use App\Modules\Plan\Models\ProjectStep;

/**
 * Step 3: the search intent of every Keyword Map keyword and the kind of page Google ranks for it.
 * Approving moves the keywords on to the Intent stage.
 */
class IntentAnalysisHandler implements PlanStepHandler
{
    public function generate(ProjectStep $step): void
    {
        $step->update(['status' => ProjectStep::GENERATING]);
        AnalyseIntent::dispatch($step->id)->afterCommit();
    }

    public function validate(ProjectStep $step): array
    {
        if (empty($step->data['analysed_at'])) {
            return ['Press Analyse intent first.'];
        }
        $open = $step->project->keywords()->targeting()->whereNull('intent')->count();

        return $open ? ["Set the intent of the {$open} keyword(s) still marked “Not set” (or mark them Not targeting) before approving."] : [];
    }

    public function approved(ProjectStep $step): void
    {
        $step->project->keywords()->targeting()->where('stage', 'researched')->whereNotNull('intent')->update(['stage' => 'intent']);
    }
}
