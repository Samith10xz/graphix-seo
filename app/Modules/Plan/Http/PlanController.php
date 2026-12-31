<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Plan\Handlers\KeywordsSitemapHandler;
use App\Modules\Plan\Http\IntentAnalysisController;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The SEO Plan tab: one screen per step, approve to unlock the next. */
class PlanController extends Controller
{
    public function __construct(private PlanService $plan) {}

    /** Open the step the team is working on now (or the last one when the plan is complete). */
    public function index(Request $request, Project $project): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        $steps = $this->steps($project);
        $current = $steps->first(fn ($s) => ! $s->isApproved()) ?? $steps->last();

        return redirect()->route('plan.show', [$project, $current->key]);
    }

    public function show(Request $request, Project $project, string $key): View
    {
        ProjectController::authorizeProject($request, $project);
        $steps = $this->steps($project);
        $step = $steps->firstWhere('key', $key) ?? abort(404);

        $data = [
            'project' => $project,
            'steps' => $steps,
            'step' => $step,
            'number' => $steps->search(fn ($s) => $s->id === $step->id) + 1,
            'canManage' => $this->canManage($request, $project),
            'sheet' => $step->definition()['sheet'] ?? null,
        ];

        if ($step->key === 'competitor_analysis') {
            return view('plan.competitors', $data + [
                'competitors' => $project->competitors()->orderByDesc('included')->orderByDesc('shared_keywords')->orderBy('domain')->get(),
            ]);
        }

        if ($step->key === 'keyword_research') {
            return view('plan.keyword_research', $data + $this->researchView($request, $project, $step));
        }

        if ($step->key === 'keyword_clustering') {
            return view('plan.keyword_clustering', $data + $this->clusterView($request, $project));
        }

        if ($step->key === 'keywords_sitemap') {
            return view('plan.keywords_sitemap', $data + $this->sitemapView($project, $step));
        }

        if ($step->key === 'intent_analysis') {
            return view('plan.intent_analysis', $data + $this->intentView($request, $project));
        }

        if ($worklist = app(\App\Modules\Plan\Worklist\WorklistService::class)->handler($step)) {
            $locked = $step->status === ProjectStep::LOCKED;

            return view('plan.worklist', $data + ['screen' => $worklist->screen($project), 'rows' => $locked ? [] : $worklist->rows($step),
                'problems' => $locked || $step->isApproved() ? [] : $worklist->validate($step)]);
        }

        return view('plan.step', $data);
    }

    /** Step 3: every targeted keyword with its intent, the kind of page Google ranks, and whether the site's page fits. */
    private function intentView(Request $request, Project $project): array
    {
        $PT = \App\Modules\Keywords\Services\PageTypes::class;
        $keywords = $project->keywords()->targeting()->get();
        $top = \App\Modules\Keywords\Models\RankCheck::whereIn('keyword_id', $keywords->pluck('id'))->whereNotNull('top_results')
            ->orderByDesc('checked_on')->get(['keyword_id', 'top_results'])->unique('keyword_id')->keyBy('keyword_id');

        $all = $keywords->map(function ($k) use ($top, $PT) {
            $google = $PT::dominant($top->get($k->id)?->top_results ?? [], $k->intent === 'navigational');
            $url = $k->ranking_url ?: $k->target_url;
            $mine = $PT::classify($url);
            $check = match (true) {
                $k->ranking_url && $k->position !== null && $k->position <= 10 => 'match', // Google already accepts the page
                $google['type'] === null => 'waiting',
                $url === null => 'no_page',
                $PT::fits($mine, $google['type']) => 'match',
                default => 'mismatch',
            };

            return compact('k', 'google', 'url', 'mine', 'check');
        });

        $intent = array_key_exists((string) $request->query('intent'), IntentAnalysisController::INTENTS + ['none' => 1]) ? $request->query('intent') : null;
        $check = array_key_exists((string) $request->query('check'), self::INTENT_CHECKS) ? $request->query('check') : null;
        $rows = $all->filter(fn ($r) => (! $intent || ($intent === 'none' ? $r['k']->intent === null : $r['k']->intent === $intent)) && (! $check || $r['check'] === $check))
            ->sortBy(fn ($r) => [['mismatch' => 0, 'no_page' => 1, 'waiting' => 2, 'match' => 3][$r['check']], -($r['k']->volume ?? 0)])->values();
        $page = max(1, min((int) $request->query('page', 1), max(1, (int) ceil($rows->count() / 20))));
        $paged = (new \Illuminate\Pagination\LengthAwarePaginator($rows->slice(($page - 1) * 20, 20)->values(), $rows->count(), 20, $page,
            ['path' => $request->url()]))->appends($request->except('page'))->fragment('keywords');

        return [
            'rows' => $paged, 'intent' => $intent, 'check' => $check, 'total' => $all->count(),
            'intentCounts' => collect(IntentAnalysisController::INTENTS)->map(fn ($l, $key) => [
                'n' => $keywords->where('intent', $key)->count(), 'volume' => (int) $keywords->where('intent', $key)->sum('volume')])->all()
                + ['none' => ['n' => $keywords->whereNull('intent')->count(), 'volume' => 0]],
            'checkCounts' => collect(self::INTENT_CHECKS)->map(fn ($l, $key) => $all->where('check', $key)->count())->all(),
            'googleTypes' => $all->pluck('google.type')->filter()->countBy()->sortDesc()->all(),
            'waitingTasks' => $keywords->whereNotNull('rank_task_id')->count(),
        ];
    }

    /** Step 4: clusters of the targeted Keyword Map with their totals; biggest search volume first. */
    private function clusterView(Request $request, Project $project): array
    {
        $PT = \App\Modules\Keywords\Services\PageTypes::class;
        $keywords = $project->keywords()->targeting()->get();
        $top = \App\Modules\Keywords\Models\RankCheck::whereIn('keyword_id', $keywords->pluck('id'))->whereNotNull('top_results')
            ->orderByDesc('checked_on')->get(['keyword_id', 'top_results'])->unique('keyword_id')->keyBy('keyword_id');

        $all = $keywords->groupBy(fn ($k) => $k->cluster ?? '')->map(function ($ks, $name) use ($top, $PT) {
            $ks = $ks->sortByDesc(fn ($k) => $k->volume ?? -1)->values();
            $head = $ks->first();
            $ranked = $ks->filter(fn ($k) => $k->position !== null)->sortBy('position')->first();

            return [
                'name' => (string) $name, 'keywords' => $ks, 'count' => $ks->count(),
                'volume' => (int) $ks->sum('volume'),
                'difficulty' => $ks->whereNotNull('difficulty')->count() ? (int) round($ks->whereNotNull('difficulty')->avg('difficulty')) : null,
                'intent' => $ks->pluck('intent')->filter()->countBy()->sortDesc()->keys()->first(),
                'google' => $PT::dominant($top->get($head->id)?->top_results ?? [], $head->intent === 'navigational')['type'],
                'best' => $ranked,
            ];
        })->sortByDesc(fn ($c) => [$c['name'] === '' ? 1 : 0, $c['volume']])->values();

        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $size = in_array($request->query('size'), ['multi', 'single'], true) ? $request->query('size') : null;
        $rows = $all->filter(fn ($c) => ($q === '' || str_contains(mb_strtolower($c['name']), $q) || $c['keywords']->contains(fn ($k) => str_contains($k->keyword, $q)))
            && (! $size || ($size === 'single' ? $c['count'] === 1 : $c['count'] > 1)))->values();
        $page = max(1, min((int) $request->query('page', 1), max(1, (int) ceil($rows->count() / 10))));

        return [
            'clusters' => (new \Illuminate\Pagination\LengthAwarePaginator($rows->slice(($page - 1) * 10, 10)->values(), $rows->count(), 10, $page,
                ['path' => $request->url()]))->appends($request->except('page'))->fragment('clusters'),
            'clusterNames' => $all->pluck('name')->filter()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'stats' => [
                'clusters' => $all->where('name', '!=', '')->count(),
                'multi' => $all->where('name', '!=', '')->where('count', '>', 1)->count(),
                'single' => $all->where('name', '!=', '')->where('count', 1)->count(),
                'keywords' => $keywords->count(), 'ungrouped' => $keywords->whereNull('cluster')->count(),
            ],
            'search' => $q, 'size' => $size,
        ];
    }

    /** Step 5: one page per Step 4 cluster, read from the clusters as they are now. */
    private function sitemapView(Project $project, ProjectStep $step): array
    {
        if ($step->status === ProjectStep::LOCKED) {
            return ['rows' => [], 'pages' => collect(), 'checks' => [], 'problems' => []];
        }
        $sitemap = app(\App\Modules\Keywords\Services\KeywordSitemap::class);
        $pages = $sitemap->sitePages($project, KeywordsSitemapHandler::checks($step));

        return [
            'rows' => $sitemap->rows($project, KeywordsSitemapHandler::choices($step), $pages),
            'pages' => $pages->map(fn ($p, $path) => ['path' => $path, 'title' => $p['title']])->sortKeys()->values(),
            'checks' => KeywordsSitemapHandler::checks($step),
            'problems' => app(KeywordsSitemapHandler::class)->validate($step),
        ];
    }

    public const INTENT_CHECKS = ['mismatch' => 'Wrong page type', 'no_page' => 'No page yet', 'match' => 'Page type fits', 'waiting' => 'Waiting for Google'];

    /** Step 2: the candidate pool, filtered, sorted and paged on the server. */
    private function researchView(Request $request, Project $project, ProjectStep $step): array
    {
        $R = \App\Modules\Keywords\Services\KeywordResearch::class;
        $parked = $project->keywords()->where('status', 'not_targeting')->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();
        $everything = collect($step->data['candidates'] ?? [])->reject(fn ($c) => $parked->has($c['keyword']));
        $topicWords = $R::topicWords($step->data['seeds'] ?? [], $everything->all());
        $everything = $everything->map(fn ($c) => $c + ['on_topic' => $R::onTopic($c, $topicWords)]);
        $topic = $request->query('topic') === 'off' ? 'off' : ($request->query('topic') === 'all' ? 'all' : 'on');
        $all = $topic === 'all' ? $everything : $everything->where('on_topic', $topic === 'on')->values();
        $tracked = $project->keywords()->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();
        $verdict = array_key_exists((string) $request->query('verdict'), \App\Modules\Keywords\Services\KeywordResearch::VERDICTS) ? $request->query('verdict') : null;
        $source = array_key_exists((string) $request->query('source'), \App\Modules\Keywords\Services\KeywordResearch::SOURCES) ? $request->query('source') : null;
        $intent = in_array($request->query('intent'), ['informational', 'commercial', 'transactional', 'navigational'], true) ? $request->query('intent') : null;
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        $sort = in_array($request->query('sort'), ['score', 'volume', 'difficulty', 'rank'], true) ? $request->query('sort') : 'score';

        $rows = $all->filter(fn ($c) => (! $verdict || $c['verdict'] === $verdict) && (! $source || in_array($source, $c['sources'], true))
            && (! $intent || $c['intent'] === $intent) && ($q === '' || str_contains($c['keyword'], $q)));
        $rows = $sort === 'difficulty' || $sort === 'rank'
            ? $rows->sortBy(fn ($c) => $c[$sort] ?? PHP_INT_MAX)
            : $rows->sortByDesc(fn ($c) => $c[$sort] ?? -1);
        $page = max(1, (int) $request->query('page', 1));
        $paged = new \Illuminate\Pagination\LengthAwarePaginator($rows->slice(($page - 1) * 50, 50)->values(), $rows->count(), 50, $page,
            ['path' => $request->url(), 'query' => $request->query()]);

        return [
            'rows' => $paged, 'tracked' => $tracked, 'topic' => $topic,
            'topicCounts' => ['on' => $everything->where('on_topic', true)->count(), 'off' => $everything->where('on_topic', false)->count()], 'verdict' => $verdict, 'source' => $source, 'intent' => $intent, 'search' => $q, 'sort' => $sort,
            'counts' => [
                'all' => $all->count(),
                'verdict' => $all->countBy('verdict')->all(),
                'source' => collect(array_keys(\App\Modules\Keywords\Services\KeywordResearch::SOURCES))->mapWithKeys(fn ($s) => [$s => $all->filter(fn ($c) => in_array($s, $c['sources'], true))->count()])->all(),
            ],
            'mapCount' => $project->keywords()->count(),
            'defaultSeeds' => $step->data['seeds'] ?? app(\App\Modules\Keywords\Services\KeywordResearch::class)->defaultSeeds($project),
        ];
    }

    public function approve(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        $problems = $this->plan->approve($step, $request->user());

        if ($problems !== []) {
            return back()->withErrors(['approve' => $problems[0]]);
        }

        $next = $project->steps()->where('enabled', true)->where('status', '!=', ProjectStep::APPROVED)->first();

        return $next
            ? redirect()->route('plan.show', [$project, $next->key])->with('status', "{$step->name} approved. {$next->name} is open now.")
            : redirect()->route('plan.show', [$project, $step->key])->with('status', 'Plan complete: every step is approved.');
    }

    public function reopen(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        abort_unless($step->isApproved(), 422);
        $this->plan->reopen($step);

        return back()->with('status', "{$step->name} is open for edits again.");
    }

    public function notes(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        abort_if($step->status === ProjectStep::LOCKED, 422);
        $step->update($request->validate(['notes' => ['nullable', 'string', 'max:20000']]));

        return back()->with('status', 'Notes saved.');
    }

    /** Run discovery, the home-page comparison and the AI summary again. */
    public function refresh(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        abort_unless($step->key === 'competitor_analysis' && in_array($step->status, [ProjectStep::READY, ProjectStep::REVIEW], true), 422);

        $step->update(['status' => ProjectStep::GENERATING]);
        DiscoverCompetitors::dispatch($project->id, $step->id, $request->boolean('discover', true));

        return back()->with('status', 'Refreshing competitor data. This takes a minute or two.');
    }

    /** Plan steps for the project, creating them for projects made before the plan existed. */
    private function steps(Project $project)
    {
        if (! $project->steps()->exists()) {
            $this->plan->initialize($project);
        }

        return $project->steps()->where('enabled', true)->get();
    }

    private function manageable(Request $request, Project $project, string $key): ProjectStep
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless($this->canManage($request, $project), 403);

        return $project->steps()->where('key', $key)->firstOrFail();
    }

    private function canManage(Request $request, Project $project): bool
    {
        return in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true);
    }
}
