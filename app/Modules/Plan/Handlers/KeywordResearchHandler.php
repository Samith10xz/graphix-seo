<?php

namespace App\Modules\Plan\Handlers;

use App\Contracts\PlanStepHandler;
use App\Modules\Keywords\Jobs\ResearchKeywords;
use App\Modules\Plan\Models\ProjectStep;

/**
 * Step 2: gather candidate keywords (ideas, current rankings, competitor gaps, Search Console),
 * score them, and let the team pick the Keyword Map. Heavy work runs in ResearchKeywords.
 */
class KeywordResearchHandler implements PlanStepHandler
{
    public const MIN_KEYWORDS = 10;

    public function generate(ProjectStep $step): void
    {
        $step->update(['status' => ProjectStep::GENERATING]);
        ResearchKeywords::dispatch($step->id)->afterCommit();
    }

    public function validate(ProjectStep $step): array
    {
        $chosen = $step->project->keywords()->count();

        return $chosen < self::MIN_KEYWORDS
            ? ['Choose at least '.self::MIN_KEYWORDS.' keywords for the Keyword Map before approving ('.$chosen.' so far).']
            : [];
    }
}
