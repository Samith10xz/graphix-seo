<?php

namespace App\Modules\Keywords\Http;

use App\Http\Controllers\Controller;
use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Models\Keyword;
use App\Modules\Keywords\Ranks\RankService;
use App\Modules\Keywords\Services\KeywordInsights;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class KeywordController extends Controller
{
    public const MAX_KEYWORDS = KeywordService::MAX_KEYWORDS;

    public function __construct(private KeywordInsights $insights, private KeywordService $keywords) {}

    public function index(Request $request, Project $project): View
    {
        ProjectController::authorizeProject($request, $project);

        $all = $project->keywords()->orderBy('keyword')->get();
        $keywords = $all->where('status', 'targeting')->values();
        $parked = $all->where('status', 'not_targeting')->values();
        $history = \App\Modules\Keywords\Models\RankCheck::whereIn('keyword_id', $keywords->pluck('id'))
            ->where('checked_on', '>=', now()->subWeeks(12)->toDateString())->orderBy('checked_on')->get()->groupBy('keyword_id');
        $view = in_array($request->query('show'), ['parked'], true) ? 'parked' : 'targeting';
        $sort = in_array($request->query('sort'), ['position', 'change', 'volume', 'keyword'], true) ? $request->query('sort') : 'position';
        $crawl = $this->insights->latestCrawl($project);
        $usage = $this->insights->usageByKeyword($project, $crawl);
        $columns = $this->insights->columns($usage, $keywords, $crawl);

        // Selected cell: ?k=keyword&p=page, else the first keyword's target (or best) page.
        $selKeyword = $keywords->firstWhere('id', (int) $request->query('k')) ?? $keywords->first();
        $selUsage = null;
        if ($selKeyword) {
            $rows = $usage->get($selKeyword->id, collect());
            $selUsage = $request->filled('p')
                ? $rows->firstWhere('page_id', (int) $request->query('p'))
                : ($rows->firstWhere('is_target', true) ?? $rows->sortByDesc('score')->first());
        }
        $selPage = $selUsage ? Page::find($selUsage->page_id) : null;
        $cannibalised = $this->insights->cannibalised($keywords, $usage);
        $pageUrls = Page::whereIn('id', $cannibalised->flatMap(fn ($c) => $c['rows']->pluck('page_id'))->unique())->pluck('url', 'id');

        return view('keywords.index', [
            'project' => $project,
            'crawl' => $crawl,
            'keywords' => $keywords,
            'usage' => $usage,
            'columns' => $columns,
            'summary' => $this->insights->summary($project),
            'cannibalised' => $cannibalised,
            'pageUrls' => $pageUrls,
            'orphans' => $keywords->whereNull('target_url')->values(),
            'selKeyword' => $selKeyword,
            'selUsage' => $selUsage,
            'selPage' => $selPage,
            'checkRows' => $selUsage && $selPage ? $this->insights->checkRows($selUsage, $selPage) : [],
            'fixes' => $selUsage ? $this->insights->fixes($selUsage) : [],
            'insights' => $this->insights,
            'parked' => $parked,
            'history' => $history,
            'view' => $view,
            'sort' => $sort,
            'listed' => $this->sorted($view === 'parked' ? $parked : $keywords, $sort),
            'ranks' => [
                'top3' => $keywords->filter(fn ($k) => $k->position !== null && $k->position <= 3)->count(),
                'top10' => $keywords->filter(fn ($k) => $k->position !== null && $k->position <= 10)->count(),
                'top100' => $keywords->whereNotNull('position')->count(),
                'checked' => $keywords->whereNotNull('ranked_on')->count(),
                'waiting' => $keywords->whereNotNull('rank_task_id')->count(),
                'up' => $keywords->filter(fn ($k) => is_int($c = RankService::change($k->position, $k->position_prev, $this->checkedTwice($k, $history))) && $c > 0 || $c === 'new')->count(),
                'down' => $keywords->filter(fn ($k) => is_int($c = RankService::change($k->position, $k->position_prev, $this->checkedTwice($k, $history))) && $c < 0 || $c === 'lost')->count(),
                'last' => $keywords->max('ranked_on'),
            ],
        ]);
    }

    public function checkedTwice($keyword, $history): bool
    {
        return ($history->get($keyword->id)?->count() ?? 0) >= 2;
    }

    private function sorted($keywords, string $sort)
    {
        return match ($sort) {
            'keyword' => $keywords->sortBy('keyword')->values(),
            'volume' => $keywords->sortByDesc(fn ($k) => $k->volume ?? -1)->values(),
            'change' => $keywords->sortByDesc(fn ($k) => ($k->position !== null && $k->position_prev !== null) ? $k->position_prev - $k->position : -999)->values(),
            default => $keywords->sortBy(fn ($k) => [$k->position ?? 1000, -($k->volume ?? 0)])->values(),
        };
    }

    /** Not targeting: kept in the map but left out of tracking, the plan's next steps and future research. */
    public function status(Request $request, Project $project, Keyword $keyword): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless($keyword->project_id === $project->id, 404);
        $status = $request->validate(['status' => ['required', 'in:targeting,not_targeting']])['status'];
        $keyword->update(['status' => $status] + ($status === 'not_targeting' ? ['rank_task_id' => null, 'rank_task_at' => null] : []));

        return back()->with('status', $status === 'targeting'
            ? "“{$keyword->keyword}” is back in the Keyword Map."
            : "“{$keyword->keyword}” is marked Not targeting: no more position checks, and research leaves it out.");
    }

    /** Queue a position check now for every keyword that is due (new ones, or a week since the last check). */
    public function checkRanks(Request $request, Project $project, RankService $ranks): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        try {
            $n = $ranks->queueDue($project);
        } catch (\Throwable $e) {
            return back()->withErrors(['ranks' => \App\Modules\Competitors\Jobs\DiscoverCompetitors::noticeFor($e)]);
        }

        return back()->with('status', $n
            ? "Checking Google positions for {$n} keyword(s). Results come in over the next 10–30 minutes."
            : 'Every keyword was checked in the last week. The next check runs by itself.');
    }

    /**
     * Add keywords, one per line. Optional target page after a comma, tab or "|":
     *   courier service sri lanka, https://parcel.lk/
     */
    public function store(Request $request, Project $project): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        $request->validate(['keywords' => ['required', 'string', 'max:50000']]);

        $entries = [];
        foreach (preg_split('/\R/', $request->input('keywords')) as $line) {
            $entries[] = array_pad(preg_split('/\s*[,\t|]\s*/', trim($line), 2), 2, null);
        }
        try {
            $added = $this->keywords->add($project, $entries);
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['keywords' => $e->getMessage()]);
        }

        return redirect()->route('keywords.index', $project)
            ->with('status', $added ? "Added {$added} keyword(s). Placement checks update within a minute or two." : 'No new keywords added.');
    }

    public function update(Request $request, Project $project, Keyword $keyword): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless($keyword->project_id === $project->id, 404);
        $input = $request->validate(['target_url' => ['nullable', 'string', 'max:2048']]);

        try {
            $this->keywords->setTarget($project, $keyword, $input['target_url'] ?? null);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['target_url' => $e->getMessage()]);
        }

        return back()->with('status', "Target page updated for “{$keyword->keyword}”.");
    }

    public function destroy(Request $request, Project $project, Keyword $keyword): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless($keyword->project_id === $project->id, 404);
        $keyword->delete();

        return redirect()->route('keywords.index', $project)->with('status', "Removed “{$keyword->keyword}”.");
    }

    public function analyse(Request $request, Project $project): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);

        return back()->with('status', $this->keywords->reanalyse($project)
            ? 'Re-checking keyword usage on the latest crawl.'
            : 'Run a crawl first, then keyword usage is checked automatically.');
    }
}
