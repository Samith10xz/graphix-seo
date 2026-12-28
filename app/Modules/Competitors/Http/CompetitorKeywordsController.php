<?php

namespace App\Modules\Competitors\Http;

use App\Contracts\KeywordDataProvider;
use App\Http\Controllers\Controller;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Competitors\Models\Competitor;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

/**
 * One competitor's keywords in one market: the Google searches both sites rank for,
 * and the ones only the competitor ranks for (the keyword gap). From DataForSEO,
 * fetched when the page is opened and cached for a week.
 */
class CompetitorKeywordsController extends Controller
{
    public const TABS = ['shared' => 'Keywords you share', 'gap' => 'They rank, you don\'t'];

    public const LIMIT = 100;

    public function show(Request $request, Project $project, Competitor $competitor, KeywordDataProvider $data): View
    {
        ProjectController::authorizeProject($request, $project);
        abort_if($competitor->project_id !== $project->id, 404);

        $markets = $project->markets();
        $market = collect($markets)->firstWhere('country', strtoupper((string) $request->query('market'))) ?? $markets[0];
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? $request->query('tab') : 'shared';

        $rows = [];
        $error = null;
        try {
            $rows = self::fetch($data, $project, $competitor, $tab, $market);
        } catch (Throwable $e) {
            $error = DiscoverCompetitors::noticeFor($e);
        }
        $tracked = $project->keywords()->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();

        return view('competitors.keywords', [
            'project' => $project, 'competitor' => $competitor, 'markets' => $markets, 'market' => $market,
            'tab' => $tab, 'rows' => $rows, 'error' => $error, 'tracked' => $tracked,
            'canManage' => in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true),
            'perMarket' => $competitor->metrics['markets'][$market['country']] ?? null,
        ]);
    }

    /** Add chosen keywords to the keyword tracker (no target page yet: the tracker finds the best one). */
    public function track(Request $request, Project $project, Competitor $competitor, KeywordService $keywords): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        abort_if($competitor->project_id !== $project->id, 404);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);
        $chosen = $request->validate(['keywords' => ['required', 'array', 'max:'.self::LIMIT], 'keywords.*' => ['string', 'max:300']])['keywords'];

        try {
            $added = $keywords->add($project, array_map(fn ($k) => [$k, null], $chosen));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['keywords' => $e->getMessage()]);
        }

        return back()->with('status', $added
            ? "Added {$added} keyword(s) to the keyword tracker. Placement checks run in a minute or two."
            : 'Those keywords are already in the keyword tracker.');
    }

    /** Shared: rank = ours, other_rank = theirs. Gap: the competitor is the first domain. */
    public static function fetch(KeywordDataProvider $data, Project $project, Competitor $competitor, string $tab, array $market): array
    {
        if ($tab === 'gap') {
            return array_map(fn ($r) => ['keyword' => $r['keyword'], 'volume' => $r['volume'], 'difficulty' => $r['difficulty'], 'cpc' => $r['cpc'],
                'intent' => $r['intent'], 'your_rank' => null, 'your_url' => null, 'their_rank' => $r['rank'], 'their_url' => $r['url']],
                $data->domainKeywords($competitor->domain, $project->domain, false, $market['country'], $market['language'], self::LIMIT));
        }

        return array_map(fn ($r) => ['keyword' => $r['keyword'], 'volume' => $r['volume'], 'difficulty' => $r['difficulty'], 'cpc' => $r['cpc'],
            'intent' => $r['intent'], 'your_rank' => $r['rank'], 'your_url' => $r['url'], 'their_rank' => $r['other_rank'], 'their_url' => $r['other_url']],
            $data->domainKeywords($project->domain, $competitor->domain, true, $market['country'], $market['language'], self::LIMIT));
    }
}
