<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Keywords\Jobs\ResearchKeywords;
use App\Modules\Keywords\Services\KeywordResearch;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Plan step 2 actions: run the research with the team's seeds, and add chosen keywords to the Keyword Map. */
class KeywordResearchController extends Controller
{
    public function research(Request $request, Project $project): RedirectResponse
    {
        $step = $this->step($request, $project);
        $in = $request->validate(['seeds' => ['nullable', 'string', 'max:3000'], 'exclude' => ['nullable', 'string', 'max:2000']]);
        $lines = fn (?string $t) => array_values(array_unique(array_filter(array_map(fn ($l) => mb_strtolower(trim($l)), preg_split('/[\r\n,]+/', (string) $t)), 'strlen')));

        $step->update(['status' => ProjectStep::GENERATING, 'data' => array_merge($step->data ?? [], [
            'seeds' => array_slice($lines($in['seeds'] ?? ''), 0, KeywordResearch::MAX_SEEDS),
            'exclude' => array_slice($lines($in['exclude'] ?? ''), 0, 50),
        ])]);
        ResearchKeywords::dispatch($step->id);

        return redirect()->route('plan.show', [$project, 'keyword_research'])
            ->with('status', 'Finding keywords. This page refreshes by itself; it takes about a minute.');
    }

    /** Chosen candidates become tracked keywords with their volume, difficulty, intent and ranking page. */
    public function choose(Request $request, Project $project, KeywordService $keywords): RedirectResponse
    {
        $step = $this->step($request, $project);
        $chosen = $request->validate(['keywords' => ['required', 'array', 'max:200'], 'keywords.*' => ['string', 'max:300']])['keywords'];
        try {
            $result = KeywordResearch::addToMap($project, $step->data['candidates'] ?? [], $chosen, $keywords);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['keywords' => $e->getMessage()]);
        }
        if (count($result['unknown']) === count($chosen)) {
            return back()->withErrors(['keywords' => 'Those keywords are not in this research. Refresh the page and pick again.']);
        }
        $added = $result['added'];
        if ($added) {
            try {
                app(\App\Modules\Keywords\Ranks\RankService::class)->queueDue($project); // first Google position for the new ones
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Rank queue failed', ['project' => $project->id, 'error' => $e->getMessage()]);
            }
        }

        return back()->with('status', $added
            ? "Added {$added} keyword(s) to the Keyword Map. ".$project->keywords()->count().' in total. Their Google positions come in over the next 10–30 minutes.'
            : 'Those keywords are already in the Keyword Map.');
    }

    private function step(Request $request, Project $project): ProjectStep
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);
        $step = $project->steps()->where('key', 'keyword_research')->firstOrFail();
        abort_if($step->status === ProjectStep::LOCKED, 422, 'Approve the steps before Keyword Research first.');

        return $step;
    }
}
