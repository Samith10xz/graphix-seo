<?php

namespace App\Modules\Mcp\Tools;

use App\Models\User;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Issue;
use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Models\Page;
use App\Modules\Crawler\Services\CrawlStats;
use App\Modules\Crawler\Services\Fetcher;
use App\Modules\Keywords\Models\KeywordPageUsage;
use App\Modules\Keywords\Services\KeywordInsights;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * The tools the MCP connector offers. Every tool works only on projects in the signed-in
 * user's workspaces. Results are plain arrays; McpController turns them into tool results.
 */
class SeoTools
{
    public const PAGE_FILTERS = ['all', 'redirects', 'broken', 'noindex', 'h1_missing', 'title_long', 'description_missing', 'thin_content', 'slow_response'];

    public const PAGE_SORTS = ['url', 'status_code', 'word_count', 'depth', 'inlinks', 'load_ms', 'seo_score'];

    public function __construct(
        private CrawlStats $stats,
        private KeywordInsights $insights,
        private KeywordService $keywords,
        private ProjectService $projects,
    ) {}

    /** Tool definitions for tools/list. */
    public function definitions(): array
    {
        $project = ['type' => 'string', 'description' => 'Project id, or the site domain (e.g. parcel.lk). See list_projects.'];
        $crawl = ['type' => 'integer', 'description' => 'Optional: an older finished crawl id. Default: the latest finished crawl.'];
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];

        return [
            $this->tool('list_projects', 'List projects', 'List the SEO projects (websites) you can access, with their latest crawl status and SEO / AI-readiness scores.', [], [], $read),

            $this->tool('get_project_report', 'Get site audit report',
                'Full audit summary for one project: scores, status codes, indexability, issue counts by severity, top issues, changes since the previous crawl, keyword summary and SEO plan progress. Start here, then use list_issues and get_issue to work through fixes.',
                ['project' => $project, 'crawl_id' => $crawl], ['project'], $read),

            $this->tool('list_issues', 'List issues',
                'All issue types found in a crawl, most severe first, with how many pages each affects and a plain-English title.',
                [
                    'project' => $project,
                    'severity' => ['type' => 'string', 'enum' => ['critical', 'warning', 'notice']],
                    'area' => ['type' => 'string', 'enum' => ['seo', 'ai', 'speed'], 'description' => 'seo = search, ai = AI-search readiness, speed = performance'],
                    'crawl_id' => $crawl,
                ], ['project'], $read),

            $this->tool('get_issue', 'Get issue and how to fix it',
                'One issue type: why it matters, step-by-step fix, the affected pages (with their current values) and site-wide findings. For broken links, also the broken targets and how many pages link to each.',
                [
                    'project' => $project,
                    'code' => ['type' => 'string', 'description' => 'Issue code from list_issues, e.g. title_missing'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Max affected pages (default 50)'],
                    'crawl_id' => $crawl,
                ], ['project', 'code'], $read),

            $this->tool('list_pages', 'List crawled pages',
                'Crawled pages with status code, title, H1, word count, depth, inlinks, load time and SEO score. Filter, search and sort like the Explorer screen.',
                [
                    'project' => $project,
                    'filter' => ['type' => 'string', 'enum' => self::PAGE_FILTERS, 'description' => 'Default all. Other values are quick filters (broken, redirects, noindex) or issue codes.'],
                    'search' => ['type' => 'string', 'description' => 'Text in the URL or title'],
                    'sort' => ['type' => 'string', 'enum' => self::PAGE_SORTS],
                    'direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Default 50; page through with offset'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'crawl_id' => $crawl,
                ], ['project'], $read),

            $this->tool('get_page', 'Get page details',
                'Everything the crawl found on one page: title, meta description, headings, canonical, images missing alt text, schema, AI signals, its issues with fix steps, keyword placement, pages linking to it and broken outgoing links.',
                [
                    'project' => $project,
                    'url' => ['type' => 'string', 'description' => 'The page URL (or its path, e.g. /rates/)'],
                    'page_id' => ['type' => 'integer'],
                    'crawl_id' => $crawl,
                ], ['project'], $read),

            $this->tool('crawl_status', 'Crawl status',
                'Progress of the latest crawl: status, pages crawled and pending, percent, scores, and the error if it failed.',
                ['project' => $project], ['project'], $read),

            $this->tool('start_crawl', 'Start a crawl',
                'Re-crawl the site, e.g. to confirm fixes. Runs in the background (about a minute per few hundred pages); check crawl_status.',
                ['project' => $project], ['project'], $write),

            $this->tool('create_project', 'Create a project',
                'Add a new website as a project and start its first crawl.',
                [
                    'url' => ['type' => 'string', 'description' => 'Site address, e.g. parcel.lk or https://parcel.lk'],
                    'country' => ['type' => 'string', 'enum' => array_keys(ProjectController::COUNTRIES), 'description' => 'Default LK'],
                    'language' => ['type' => 'string', 'enum' => array_keys(ProjectController::LANGUAGES), 'description' => 'Default en'],
                    'niche' => ['type' => 'string'],
                    'competitors' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5],
                    'max_pages' => ['type' => 'integer', 'minimum' => 10, 'maximum' => (int) config('crawler.max_pages', 1000)],
                ], ['url'], $write),

            $this->tool('list_keywords', 'List tracked keywords',
                'Tracked keywords with their target page, best placement score (0-100), whether well placed, the placement checks that fail with fixes, and cannibalisation (several pages competing).',
                ['project' => $project], ['project'], $read),

            $this->tool('add_keywords', 'Add keywords',
                'Track keywords, optionally with the page each should rank for. Existing keywords keep their data; a given target_url replaces the old one. Placement checks re-run within a minute or two.',
                [
                    'project' => $project,
                    'keywords' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'items' => [
                        'type' => 'object',
                        'properties' => ['keyword' => ['type' => 'string'], 'target_url' => ['type' => 'string', 'description' => 'Full URL or path']],
                        'required' => ['keyword'],
                    ]],
                ], ['project', 'keywords'], $write),

            $this->tool('set_keyword_target', 'Set keyword target page',
                'Set or clear the page a keyword should rank for.',
                [
                    'project' => $project,
                    'keyword' => ['type' => 'string'],
                    'target_url' => ['type' => ['string', 'null'], 'description' => 'Full URL or path; null clears it'],
                ], ['project', 'keyword'], $write),

            $this->tool('remove_keyword', 'Remove keyword',
                'Stop tracking a keyword and delete its placement data.',
                ['project' => $project, 'keyword' => ['type' => 'string']], ['project', 'keyword'],
                ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false]),

            $this->tool('get_plan', 'Get SEO plan',
                'The project\'s SEO plan steps in order, with status (locked, ready, generating, review, approved), notes and working data.',
                ['project' => $project], ['project'], $read),
        ];
    }

    /** Run a tool. Throws ToolError for problems the caller can fix. */
    public function call(User $user, string $name, array $args): array
    {
        return match ($name) {
            'list_projects' => $this->listProjects($user),
            'get_project_report' => $this->projectReport($user, $args),
            'list_issues' => $this->listIssues($user, $args),
            'get_issue' => $this->getIssue($user, $args),
            'list_pages' => $this->listPages($user, $args),
            'get_page' => $this->getPage($user, $args),
            'crawl_status' => $this->crawlStatus($user, $args),
            'start_crawl' => $this->startCrawl($user, $args),
            'create_project' => $this->createProject($user, $args),
            'list_keywords' => $this->listKeywords($user, $args),
            'add_keywords' => $this->addKeywords($user, $args),
            'set_keyword_target' => $this->setKeywordTarget($user, $args),
            'remove_keyword' => $this->removeKeyword($user, $args),
            'get_plan' => $this->getPlan($user, $args),
            default => throw new ToolError("Unknown tool: {$name}"),
        };
    }

    public function has(string $name): bool
    {
        return in_array($name, array_column($this->definitions(), 'name'), true);
    }

    // ── Tools ────────────────────────────────────────────────────────────

    private function listProjects(User $user): array
    {
        $projects = Project::whereIn('workspace_id', $user->workspaces()->pluck('workspaces.id'))
            ->with(['latestCrawl', 'workspace:id,name'])->latest()->get();

        return ['projects' => $projects->map(fn (Project $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'domain' => $p->domain,
            'url' => $p->url,
            'workspace' => $p->workspace?->name,
            'country' => $p->country,
            'language' => $p->language,
            'niche' => $p->niche,
            'latest_crawl' => $p->latestCrawl ? $this->crawlSummary($p->latestCrawl) : null,
        ])->all()];
    }

    private function projectReport(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $project->load(['steps' => fn ($q) => $q->where('enabled', true)]);
        $crawl = $this->crawl($project, $args);
        $running = $project->latestCrawl;

        $report = [
            'project' => $this->projectInfo($project),
            'crawl' => $crawl ? $this->crawlSummary($crawl) : null,
            'running_crawl' => $running && $running->id !== $crawl?->id && in_array($running->status, ['queued', 'running'], true)
                ? $this->stats->progress($running) : null,
            'keywords' => $this->insights->summary($project),
            'plan' => [
                'approved' => $project->steps->where('status', 'approved')->count(),
                'total' => $project->steps->count(),
                'next' => $project->steps->first(fn ($s) => $s->status !== 'approved')?->name,
            ],
        ];
        if (! $crawl) {
            $report['note'] = 'No finished crawl yet. Use crawl_status to follow the first crawl.';

            return $report;
        }

        $groups = $this->stats->issueGroups($crawl);

        return $report + [
            'status_codes' => $this->stats->statusCodes($crawl),
            'indexability' => $this->stats->indexability($crawl),
            'depths' => $this->stats->depths($crawl),
            'response_times' => $this->stats->responseTimes($crawl),
            'issue_counts' => $this->stats->severityCounts($crawl),
            'issue_types' => count($groups),
            'top_issues' => array_map(fn ($g) => $this->issueRow($g), array_slice($groups, 0, 10)),
            'site_checks' => $this->siteChecks($crawl),
            'changes_since_previous_crawl' => $this->stats->changes($crawl),
        ];
    }

    private function listIssues(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $crawl = $this->requireCrawl($project, $args);
        $severity = $this->oneOf($args, 'severity', ['critical', 'warning', 'notice']);
        $area = $this->oneOf($args, 'area', ['seo', 'ai', 'speed']);

        return [
            'crawl_id' => $crawl->id,
            'counts' => $this->stats->severityCounts($crawl),
            'issues' => array_map(fn ($g) => $this->issueRow($g), $this->stats->issueGroups($crawl, $severity, $area)),
        ];
    }

    private function getIssue(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $crawl = $this->requireCrawl($project, $args);
        $code = trim((string) ($args['code'] ?? ''));
        $group = collect($this->stats->issueGroups($crawl))->firstWhere('code', $code);
        if (! $group) {
            throw new ToolError("No \"{$code}\" issues in crawl {$crawl->id}. Use list_issues to see the codes found.");
        }
        $limit = $this->intArg($args, 'limit', 50, 1, 200);

        $affected = Issue::where('crawl_id', $crawl->id)->where('code', $code)->whereNotNull('page_id')
            ->with('page:id,url,status_code,title,meta_description,h1,word_count,load_ms,canonical')
            ->limit($limit)->get();

        $out = [
            'crawl_id' => $crawl->id,
            'issue' => $this->issueRow($group),
            'guide' => config('issue_guides.'.$code),
            'pages_total' => $group['pages'],
            'affected_pages' => $affected->map(fn (Issue $i) => [
                'page_id' => $i->page_id,
                'url' => $i->page?->url,
                'message' => $i->message,
                'status_code' => $i->page?->status_code,
                'title' => $i->page?->title,
                'meta_description' => $i->page?->meta_description,
                'h1' => $i->page?->h1,
                'word_count' => $i->page?->word_count,
                'load_ms' => $i->page?->load_ms,
                'canonical' => $i->page?->canonical,
            ])->all(),
            'site_wide' => Issue::where('crawl_id', $crawl->id)->where('code', $code)->whereNull('page_id')->pluck('message')->all(),
        ];
        if ($code === 'broken_links') {
            $out['broken_targets'] = $this->stats->brokenTargets($crawl, $limit);
        }

        return $out;
    }

    private function listPages(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $crawl = $this->requireCrawl($project, $args);
        $filter = $this->oneOf($args, 'filter', self::PAGE_FILTERS) ?? 'all';
        $sort = $this->oneOf($args, 'sort', self::PAGE_SORTS) ?? 'depth';
        $dir = ($args['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $limit = $this->intArg($args, 'limit', 50, 1, 100);
        $offset = $this->intArg($args, 'offset', 0, 0, PHP_INT_MAX);

        $query = $this->applyFilter($crawl->pages(), $filter);
        $search = trim((string) ($args['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
            $query->where(fn ($q) => $q->where('url', 'like', $like)->orWhere('title', 'like', $like));
        }
        $total = (clone $query)->count();
        $pages = $query->select(['id', 'url', 'status_code', 'indexable', 'title', 'h1', 'word_count', 'depth', 'inlinks', 'outlinks', 'load_ms', 'seo_score', 'ai_score'])
            ->withCount('issues')->orderBy($sort, $dir)->orderBy('id')->offset($offset)->limit($limit)->get();

        return [
            'crawl_id' => $crawl->id,
            'total' => $total,
            'offset' => $offset,
            'pages' => $pages->map(fn (Page $p) => [
                'page_id' => $p->id, 'url' => $p->url, 'status_code' => $p->status_code, 'indexable' => $p->indexable,
                'title' => $p->title, 'h1' => $p->h1, 'word_count' => $p->word_count, 'depth' => $p->depth,
                'inlinks' => $p->inlinks, 'outlinks' => $p->outlinks, 'load_ms' => $p->load_ms,
                'seo_score' => $p->seo_score, 'ai_score' => $p->ai_score, 'issues' => $p->issues_count,
            ])->all(),
        ];
    }

    private function getPage(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $crawl = $this->requireCrawl($project, $args);
        $page = $this->findPage($project, $crawl, $args);

        $inlinks = Link::where('crawl_id', $crawl->id)->where('to_hash', $page->url_hash)->where('internal', true)
            ->limit(500)->get(['from_hash', 'anchor']);
        $sources = Page::where('crawl_id', $crawl->id)->whereIn('url_hash', $inlinks->pluck('from_hash')->unique()->take(25))->pluck('url');
        $images = collect($page->images ?? []);

        return [
            'crawl_id' => $crawl->id,
            'page' => [
                'page_id' => $page->id,
                'url' => $page->url,
                'status_code' => $page->status_code,
                'indexable' => $page->indexable,
                'canonical' => $page->canonical,
                'title' => $page->title,
                'title_length' => $page->title !== null ? mb_strlen($page->title) : null,
                'meta_description' => $page->meta_description,
                'meta_description_length' => $page->meta_description !== null ? mb_strlen($page->meta_description) : null,
                'h1' => $page->h1,
                'headings' => $page->headings,
                'word_count' => $page->word_count,
                'depth' => $page->depth,
                'inlinks' => $page->inlinks,
                'outlinks' => $page->outlinks,
                'load_ms' => $page->load_ms,
                'size_kb' => $page->size_kb,
                'schema_types' => $page->schema_types,
                'ai_signals' => $page->ai_signals,
                'seo_score' => $page->seo_score,
                'ai_score' => $page->ai_score,
                'images' => $images->count(),
                'images_missing_alt' => $images->filter(fn ($i) => trim((string) ($i['alt'] ?? '')) === '')->pluck('src')->take(50)->values()->all(),
            ],
            'issues' => $page->issues()->get()
                ->sortBy(fn ($i) => CrawlStats::SEVERITY_ORDER[$i->severity] ?? 9)->values()
                ->map(fn (Issue $i) => [
                    'code' => $i->code, 'severity' => $i->severity, 'area' => $i->area, 'message' => $i->message,
                    'title' => config('issue_guides.'.$i->code.'.title'),
                    'fix' => config('issue_guides.'.$i->code.'.steps'),
                ])->all(),
            'keywords' => KeywordPageUsage::where('page_id', $page->id)->with('keyword:id,keyword,target_url')
                ->orderByDesc('score')->limit(20)->get()
                ->map(fn (KeywordPageUsage $u) => [
                    'keyword' => $u->keyword?->keyword,
                    'score' => $u->score,
                    'is_target' => (bool) $u->is_target,
                    'failing_checks' => $this->insights->fixes($u),
                ])->all(),
            'linked_from' => $sources->all(),
            'inlink_anchors' => $inlinks->pluck('anchor')->filter()->countBy()->sortDesc()->take(10)->all(),
            'broken_outlinks' => Link::where('crawl_id', $crawl->id)->where('from_hash', $page->url_hash)
                ->where(fn ($q) => $q->where('status_code', 0)->orWhere(fn ($q) => $q->where('status_code', '>=', 400)
                    ->whereNotIn('status_code', Fetcher::UNVERIFIED_STATUSES)))
                ->limit(100)->get(['to_url', 'status_code', 'anchor'])->toArray(),
        ];
    }

    private function crawlStatus(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $crawl = $project->latestCrawl;

        return $crawl ? $this->stats->progress($crawl) : ['status' => 'none', 'running' => false];
    }

    private function startCrawl(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $running = $project->crawls()->whereIn('status', ['queued', 'running'])->latest('id')->first();
        if ($running) {
            return ['started' => false, 'message' => 'A crawl is already running.', 'crawl' => $this->stats->progress($running)];
        }
        $crawl = $this->projects->startCrawl($project);

        return ['started' => true, 'crawl_id' => $crawl->id, 'max_pages' => $crawl->max_pages,
            'message' => 'Crawl queued. It starts within a minute; check crawl_status.'];
    }

    private function createProject(User $user, array $args): array
    {
        $workspace = $user->currentWorkspace();
        if (! $workspace) {
            throw new ToolError('You are not a member of any workspace.');
        }
        $country = strtoupper((string) ($args['country'] ?? 'LK'));
        $language = (string) ($args['language'] ?? 'en');
        if (! array_key_exists($country, ProjectController::COUNTRIES)) {
            throw new ToolError('country must be one of: '.implode(', ', array_keys(ProjectController::COUNTRIES)));
        }
        if (! array_key_exists($language, ProjectController::LANGUAGES)) {
            throw new ToolError('language must be one of: '.implode(', ', array_keys(ProjectController::LANGUAGES)));
        }
        $competitors = array_values(array_filter(
            array_map(fn ($c) => trim((string) $c), (array) ($args['competitors'] ?? [])),
            fn ($c) => $c !== '',
        ));

        try {
            $project = $this->projects->create($workspace, $user, [
                'url' => (string) ($args['url'] ?? ''),
                'country' => $country,
                'language' => $language,
                'niche' => isset($args['niche']) ? mb_substr((string) $args['niche'], 0, 120) : null,
                'competitors' => array_slice($competitors, 0, 5),
                'settings' => [
                    'max_pages' => $this->intArg($args, 'max_pages', $workspace->limit('pages_per_crawl', 500), 10, (int) config('crawler.max_pages', 1000)),
                ],
            ]);
        } catch (InvalidArgumentException $e) {
            throw new ToolError($e->getMessage());
        }

        return ['project' => $this->projectInfo($project), 'message' => 'Project created. The first crawl has started; check crawl_status.'];
    }

    private function listKeywords(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $keywords = $project->keywords()->orderBy('keyword')->get();
        $crawl = $this->insights->latestCrawl($project);
        $usage = $this->insights->usageByKeyword($project, $crawl);
        $pageUrls = Page::whereIn('id', $usage->flatten(1)->pluck('page_id')->unique())->pluck('url', 'id');

        return [
            'summary' => $this->insights->summary($project),
            'crawl_id' => $crawl?->id,
            'keywords' => $keywords->map(function ($k) use ($usage, $pageUrls) {
                $rows = $usage->get($k->id, collect())->sortByDesc('score');
                $target = $rows->firstWhere('is_target', true);
                $best = $target ?? $rows->first();
                $competing = $rows->where('score', '>=', KeywordInsights::COMPETING);

                return [
                    'keyword' => $k->keyword,
                    'target_url' => $k->target_url,
                    'volume' => $k->volume ?? $k->volume_range,
                    'difficulty' => $k->difficulty,
                    'intent' => $k->intent,
                    'score' => $this->insights->bestScore($rows),
                    'well_placed' => ($this->insights->bestScore($rows) ?? 0) >= KeywordInsights::WELL_PLACED,
                    'best_page' => $best ? $pageUrls->get($best->page_id) : null,
                    'fixes' => $best ? $this->insights->fixes($best) : [],
                    'cannibalised_by' => $competing->count() >= 2
                        ? $competing->map(fn ($r) => ['url' => $pageUrls->get($r->page_id), 'score' => $r->score])->values()->all()
                        : [],
                ];
            })->all(),
        ];
    }

    private function addKeywords(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $items = $args['keywords'] ?? null;
        if (! is_array($items) || $items === []) {
            throw new ToolError('keywords must be a non-empty list of {keyword, target_url?}.');
        }
        $entries = [];
        foreach (array_slice($items, 0, 200) as $item) {
            if (is_string($item)) {
                $entries[] = [$item, null];
            } elseif (is_array($item) && isset($item['keyword'])) {
                $entries[] = [(string) $item['keyword'], isset($item['target_url']) ? (string) $item['target_url'] : null];
            }
        }
        $entries = array_values(array_filter($entries, fn ($e) => KeywordService::cleanPhrase($e[0]) !== ''));
        if ($entries === []) {
            throw new ToolError('Every keyword was empty. Give at least one phrase.');
        }
        $before = $project->keywords()->count();
        try {
            $added = $this->keywords->add($project, $entries);
        } catch (InvalidArgumentException $e) {
            throw new ToolError($e->getMessage().' Nothing was saved.');
        }

        return [
            'added' => $added,
            'updated_or_skipped' => count($entries) - $added,
            'tracked' => $before + $added,
            'limit' => KeywordService::MAX_KEYWORDS,
            'message' => $this->insights->latestCrawl($project)
                ? 'Placement checks re-run within a minute or two; then call list_keywords.'
                : 'Placement is checked after the first crawl finishes.',
        ];
    }

    private function setKeywordTarget(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $keyword = $this->keywords->find($project, (string) ($args['keyword'] ?? ''));
        if (! $keyword) {
            throw new ToolError('That keyword is not tracked in this project. Use add_keywords first.');
        }
        $target = isset($args['target_url']) ? (string) $args['target_url'] : null;
        try {
            $this->keywords->setTarget($project, $keyword, $target);
        } catch (InvalidArgumentException $e) {
            throw new ToolError($e->getMessage());
        }

        return ['keyword' => $keyword->keyword, 'target_url' => $keyword->fresh()->target_url];
    }

    private function removeKeyword(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $keyword = $this->keywords->find($project, (string) ($args['keyword'] ?? ''));
        if (! $keyword) {
            throw new ToolError('That keyword is not tracked in this project.');
        }
        $keyword->delete();

        return ['removed' => $keyword->keyword];
    }

    private function getPlan(User $user, array $args): array
    {
        $project = $this->project($user, $args);

        return ['steps' => $project->steps()->get()->map(fn ($s) => [
            'id' => $s->id,
            'key' => $s->key,
            'name' => $s->name,
            'position' => $s->position,
            'enabled' => $s->enabled,
            'status' => $s->status,
            'notes' => $s->notes,
            'data' => $s->data,
            'approved_at' => $s->approved_at?->toIso8601String(),
        ])->all()];
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function tool(string $name, string $title, string $description, array $properties, array $required, array $annotations): array
    {
        $schema = ['type' => 'object', 'properties' => (object) $properties];
        if ($required) {
            $schema['required'] = $required;
        }

        return [
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => ['title' => $title] + $annotations,
        ];
    }

    /** Find a project by id or domain, only within the user's workspaces. */
    private function project(User $user, array $args): Project
    {
        $ref = trim((string) ($args['project'] ?? ''));
        if ($ref === '') {
            throw new ToolError('project is required (an id or a domain). Use list_projects.');
        }
        $query = Project::whereIn('workspace_id', $user->workspaces()->pluck('workspaces.id'));
        $project = ctype_digit($ref)
            ? (clone $query)->whereKey((int) $ref)->first()
            : null;
        if (! $project) {
            $domain = ProjectService::domainOf(preg_match('#^https?://#i', $ref) ? $ref : 'https://'.$ref);
            $project = (clone $query)->where('domain', $domain)->latest('id')->first();
        }
        if (! $project) {
            throw new ToolError("No project \"{$ref}\" in your workspaces. Use list_projects.");
        }

        return $project;
    }

    private function crawl(Project $project, array $args): ?Crawl
    {
        if (isset($args['crawl_id'])) {
            $crawl = $project->crawls()->whereKey((int) $args['crawl_id'])->first();
            if (! $crawl) {
                throw new ToolError('That crawl does not belong to this project.');
            }

            return $crawl;
        }

        return ProjectController::latestFinished($project);
    }

    private function requireCrawl(Project $project, array $args): Crawl
    {
        $crawl = $this->crawl($project, $args) ?? $project->latestCrawl;
        if (! $crawl) {
            throw new ToolError('This project has not been crawled yet. Use start_crawl.');
        }

        return $crawl;
    }

    private function findPage(Project $project, Crawl $crawl, array $args): Page
    {
        if (isset($args['page_id'])) {
            $page = $crawl->pages()->whereKey((int) $args['page_id'])->first();
        } else {
            $url = trim((string) ($args['url'] ?? ''));
            if ($url === '') {
                throw new ToolError('Give url or page_id.');
            }
            if (! preg_match('#^https?://#i', $url)) {
                // "elkabrands.com/page" (no scheme) or "/page"
                $url = preg_match('#^(www\.)?'.preg_quote((string) $project->domain, '#').'(/|$)#i', $url)
                    ? 'https://'.$url
                    : rtrim($project->url, '/').'/'.ltrim($url, '/');
            }
            $page = $crawl->pages()->where('url_hash', Page::hashUrl($url))->first();
            if (! $page) { // http/https or www differences
                $path = parse_url($url, PHP_URL_PATH) ?: '/';
                $tail = '%'.$project->domain.rtrim($path, '/');
                $page = $crawl->pages()
                    ->where(fn ($q) => $q->where('url', 'like', $tail)->orWhere('url', 'like', $tail.'/'))
                    ->orderBy('id')->first();
            }
        }
        if (! $page) {
            throw new ToolError('That page is not in this crawl. Use list_pages to find it.');
        }

        return $page;
    }

    private function applyFilter(HasMany|Builder $query, string $filter): HasMany|Builder
    {
        return match ($filter) {
            'all' => $query,
            'redirects' => $query->whereBetween('status_code', [300, 399]),
            'broken' => $query->where('status_code', '>=', 400),
            'noindex' => $query->where('indexable', false)->whereBetween('status_code', [200, 299]),
            default => $query->whereHas('issues', fn ($q) => $q->where('code', $filter)),
        };
    }

    private function projectInfo(Project $project): array
    {
        return [
            'id' => $project->id, 'name' => $project->name, 'domain' => $project->domain, 'url' => $project->url,
            'country' => $project->country, 'language' => $project->language, 'niche' => $project->niche,
            'max_pages' => (int) $project->setting('max_pages', 500),
            'competitors' => $project->competitors()->where('included', true)->pluck('domain')->all(),
        ];
    }

    private function crawlSummary(Crawl $crawl): array
    {
        return [
            'id' => $crawl->id,
            'status' => $crawl->status,
            'pages_crawled' => $crawl->pages_crawled,
            'max_pages' => $crawl->max_pages,
            'seo_score' => $crawl->seo_score,
            'ai_score' => $crawl->ai_score,
            'started_at' => $crawl->started_at?->toIso8601String(),
            'finished_at' => $crawl->finished_at?->toIso8601String(),
            'error' => $crawl->status === 'failed' ? $crawl->error : null,
        ];
    }

    /**
     * The stored site summary, made small enough for a chat context: the full broken-link list
     * can run to thousands of rows, so the report gives totals and the top targets; get_issue
     * with code broken_links has the rest.
     */
    private function siteChecks(Crawl $crawl): array
    {
        $summary = (array) ($crawl->summary ?? []);
        $broken = $this->stats->brokenTargets($crawl, 10);
        $summary['broken_links'] = [
            'links' => count(array_filter((array) ($summary['broken_links'] ?? []), fn ($b) => Fetcher::isBroken((int) ($b['status'] ?? 0)))),
            'top_targets' => $broken,
            'more' => 'Use get_issue with code broken_links for every broken target.',
        ];
        foreach (['duplicate_titles', 'duplicate_descriptions'] as $key) {
            $groups = (array) ($summary[$key] ?? []);
            $summary[$key] = [
                'groups' => count($groups),
                'examples' => array_map(fn ($g) => ['value' => $g['value'] ?? null, 'pages' => count($g['urls'] ?? []),
                    'urls' => array_slice($g['urls'] ?? [], 0, 3)], array_slice($groups, 0, 5)),
            ];
        }

        return $summary;
    }

    private function issueRow(array $group): array
    {
        return $group + ['title' => config('issue_guides.'.$group['code'].'.title')];
    }

    private function oneOf(array $args, string $key, array $allowed): ?string
    {
        if (! isset($args[$key]) || $args[$key] === '') {
            return null;
        }
        if (! in_array($args[$key], $allowed, true)) {
            throw new ToolError("{$key} must be one of: ".implode(', ', $allowed));
        }

        return $args[$key];
    }

    private function intArg(array $args, string $key, int $default, int $min, int $max): int
    {
        if (! isset($args[$key])) {
            return $default;
        }

        return max($min, min($max, (int) $args[$key]));
    }
}
