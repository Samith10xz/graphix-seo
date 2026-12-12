<?php

namespace App\Modules\Mcp;

use App\Models\User;
use App\Modules\Crawler\Http\ExplorerController;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Issue;
use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Models\Page;
use App\Modules\Crawler\Services\CrawlStats;
use App\Modules\Keywords\Models\KeywordPageUsage;
use App\Modules\Keywords\Services\KeywordInsights;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectService;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * The tools the Claude connector offers. Every tool acts as the user who owns the
 * connector link and sees only projects in that user's workspaces.
 */
class McpTools
{
    public function __construct(
        private ProjectService $projects,
        private CrawlStats $stats,
        private KeywordInsights $insights,
        private KeywordService $keywords,
    ) {}

    /** Tool definitions for tools/list. */
    public function definitions(): array
    {
        $project = ['type' => 'string', 'description' => 'Project id, or the site domain (e.g. "elkabrands.com").'];
        $crawl = ['type' => 'integer', 'description' => 'Crawl id. Default: the latest finished crawl (or the running one if none has finished).'];
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => false];

        return [
            [
                'name' => 'list_projects',
                'title' => 'List projects',
                'description' => 'List the websites (projects) in Graphix SEO with their latest crawl status, SEO and AI scores, and keyword count.',
                'inputSchema' => ['type' => 'object', 'properties' => new \stdClass],
                'annotations' => $read,
            ],
            [
                'name' => 'get_project',
                'title' => 'Project overview',
                'description' => 'Overview of one project: settings, latest crawl progress, SEO/AI scores, status codes, click depth, indexability, issue counts by severity, top issues, changes since the previous crawl, keyword summary and SEO plan steps.',
                'inputSchema' => ['type' => 'object', 'properties' => ['project' => $project], 'required' => ['project']],
                'annotations' => $read,
            ],
            [
                'name' => 'create_project',
                'title' => 'Add a website',
                'description' => 'Add a website as a new project and start its first crawl. Crawls run in the background (about 20 pages a minute on Hostinger); check progress with get_crawl_status.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'url' => ['type' => 'string', 'description' => 'Website address, e.g. "https://elkabrands.com".'],
                        'country' => ['type' => 'string', 'description' => 'Target market as a 2-letter code.', 'enum' => array_keys(ProjectController::COUNTRIES)],
                        'language' => ['type' => 'string', 'enum' => array_keys(ProjectController::LANGUAGES), 'default' => 'en'],
                        'niche' => ['type' => 'string', 'description' => 'Short description of the business, e.g. "clothing manufacturer".'],
                        'competitors' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5, 'description' => 'Up to 5 competitor domains.'],
                        'max_pages' => ['type' => 'integer', 'enum' => ProjectController::PAGE_LIMITS, 'default' => 250],
                        'respect_robots' => ['type' => 'boolean', 'default' => true],
                    ],
                    'required' => ['url', 'country'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true],
            ],
            [
                'name' => 'start_crawl',
                'title' => 'Re-crawl a project',
                'description' => 'Start a new crawl of a project. Refused while a crawl is already queued or running.',
                'inputSchema' => ['type' => 'object', 'properties' => ['project' => $project], 'required' => ['project']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true],
            ],
            [
                'name' => 'get_crawl_status',
                'title' => 'Crawl progress',
                'description' => 'Progress of the latest crawl: status, pages crawled, pages pending, percent, links found, critical issues, scores and any error.',
                'inputSchema' => ['type' => 'object', 'properties' => ['project' => $project], 'required' => ['project']],
                'annotations' => $read,
            ],
            [
                'name' => 'list_issues',
                'title' => 'Audit issues',
                'description' => 'Issues found by a crawl, one row per issue type: code, severity, area, pages affected, whether it is site-wide, and an example message. Sorted critical first, then by pages affected.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => $project,
                        'crawl' => $crawl,
                        'severity' => ['type' => 'string', 'enum' => ['critical', 'warning', 'notice']],
                        'area' => ['type' => 'string', 'enum' => ['seo', 'ai', 'speed']],
                    ],
                    'required' => ['project'],
                ],
                'annotations' => $read,
            ],
            [
                'name' => 'get_issue',
                'title' => 'Issue details',
                'description' => 'One issue type in detail: what it means and how to fix it, the pages it affects (up to 100), site-wide messages, and for broken_links the broken targets with how many pages link to them.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => $project,
                        'code' => ['type' => 'string', 'description' => 'Issue code from list_issues, e.g. "title_long".'],
                        'crawl' => $crawl,
                    ],
                    'required' => ['project', 'code'],
                ],
                'annotations' => $read,
            ],
            [
                'name' => 'list_pages',
                'title' => 'Crawled pages',
                'description' => 'Pages from a crawl (like Crawl Explorer): URL, status, indexable, title, H1, words, depth, links in/out, load time, SEO/AI score and issue count. Filter, search and sort; up to 200 per call.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => $project,
                        'crawl' => $crawl,
                        'filter' => ['type' => 'string', 'enum' => array_keys(ExplorerController::FILTERS), 'default' => 'all'],
                        'search' => ['type' => 'string', 'description' => 'Text to look for in the URL or title.'],
                        'sort' => ['type' => 'string', 'enum' => ExplorerController::SORTS, 'default' => 'depth'],
                        'direction' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'asc'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50],
                        'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                    ],
                    'required' => ['project'],
                ],
                'annotations' => $read,
            ],
            [
                'name' => 'get_page',
                'title' => 'Page details',
                'description' => 'Everything the crawl recorded about one page: meta tags, headings, canonical, schema types, images, AI signals, issues, keyword placement scores, pages linking to it with their anchors, and broken outgoing links.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => $project,
                        'url' => ['type' => 'string', 'description' => 'Full URL or path such as "/services/".'],
                        'crawl' => $crawl,
                    ],
                    'required' => ['project', 'url'],
                ],
                'annotations' => $read,
            ],
            [
                'name' => 'list_keywords',
                'title' => 'Keyword Tracker',
                'description' => 'Tracked keywords with target page, volume, difficulty, intent and cluster, plus placement from the latest crawl: best page and score (75+ well placed), pages competing for it (cannibalisation), and the on-page checks that failed with fixes.',
                'inputSchema' => ['type' => 'object', 'properties' => ['project' => $project], 'required' => ['project']],
                'annotations' => $read,
            ],
            [
                'name' => 'add_keywords',
                'title' => 'Track keywords',
                'description' => 'Add keywords to a project, each with an optional target page; a target given for an existing keyword replaces its old one. Placement is re-checked on the latest crawl within a minute or two. Up to 500 keywords per project.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project' => $project,
                        'keywords' => [
                            'type' => 'array',
                            'minItems' => 1,
                            'maxItems' => 200,
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'keyword' => ['type' => 'string'],
                                    'target_url' => ['type' => 'string', 'description' => 'Full URL or path of the page meant to rank.'],
                                ],
                                'required' => ['keyword'],
                            ],
                        ],
                    ],
                    'required' => ['project', 'keywords'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'remove_keyword',
                'title' => 'Stop tracking a keyword',
                'description' => 'Remove one keyword from a project, with its placement data.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['project' => $project, 'keyword' => ['type' => 'string']],
                    'required' => ['project', 'keyword'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
        ];
    }

    /** Run a tool. Throws ToolError for problems the caller should see and correct. */
    public function call(User $user, string $name, array $args): array
    {
        return match ($name) {
            'list_projects' => $this->listProjects($user),
            'get_project' => $this->getProject($this->project($user, $args)),
            'create_project' => $this->createProject($user, $args),
            'start_crawl' => $this->startCrawl($this->project($user, $args)),
            'get_crawl_status' => $this->crawlStatus($this->project($user, $args)),
            'list_issues' => $this->listIssues($this->project($user, $args), $args),
            'get_issue' => $this->getIssue($this->project($user, $args), $args),
            'list_pages' => $this->listPages($this->project($user, $args), $args),
            'get_page' => $this->getPage($this->project($user, $args), $args),
            'list_keywords' => $this->listKeywords($this->project($user, $args)),
            'add_keywords' => $this->addKeywords($this->project($user, $args), $args),
            'remove_keyword' => $this->removeKeyword($this->project($user, $args), $args),
            default => throw new ToolError("Unknown tool: {$name}"),
        };
    }

    // ---- tools -------------------------------------------------------------------------

    private function listProjects(User $user): array
    {
        $projects = $this->visible($user)->with('latestCrawl')->withCount('keywords')->latest()->get();

        return ['projects' => $projects->map(fn (Project $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'domain' => $p->domain,
            'url' => $p->url,
            'country' => $p->country,
            'language' => $p->language,
            'niche' => $p->niche,
            'keywords' => $p->keywords_count,
            'latest_crawl' => $p->latestCrawl ? $this->crawlRow($p->latestCrawl) : null,
            'created_at' => $p->created_at?->toIso8601String(),
        ])->all()];
    }

    private function getProject(Project $project): array
    {
        $crawl = $project->latestCrawl;
        $finished = ProjectController::latestFinished($project);
        $view = $finished ?? $crawl;

        return [
            'project' => [
                'id' => $project->id, 'name' => $project->name, 'url' => $project->url, 'domain' => $project->domain,
                'country' => $project->country, 'language' => $project->language, 'niche' => $project->niche,
                'settings' => $project->settings,
                'competitors' => $project->competitors()->pluck('domain')->all(),
            ],
            'latest_crawl' => $crawl ? $this->stats->progress($crawl) : null,
            'report_crawl' => $view ? $this->crawlRow($view) : null,
            'status_codes' => $view ? $this->stats->statusCodes($view) : null,
            'click_depth' => $view ? $this->stats->depths($view) : null,
            'indexability' => $view ? $this->stats->indexability($view) : null,
            'issues_by_severity' => $view ? $this->stats->severityCounts($view) : null,
            'top_issues' => $view ? array_slice($this->stats->issueGroups($view), 0, 10) : [],
            'changes_since_previous_crawl' => $finished ? $this->stats->changes($finished) : null,
            'keywords' => $this->insights->summary($project),
            'plan_steps' => $project->steps()->where('enabled', true)->get(['key', 'name', 'status', 'approved_at'])
                ->map(fn ($s) => ['key' => $s->key, 'name' => $s->name, 'status' => $s->status, 'approved_at' => $s->approved_at?->toIso8601String()])
                ->all(),
            'links' => [
                'overview' => route('projects.show', $project),
                'issues' => route('crawler.issues', $project),
                'explorer' => route('crawler.explorer', $project),
                'keywords' => route('keywords.index', $project),
            ],
        ];
    }

    private function createProject(User $user, array $args): array
    {
        $workspace = $user->currentWorkspace();
        if (! $workspace) {
            throw new ToolError('This account is not a member of any workspace.');
        }

        $url = trim((string) ($args['url'] ?? ''));
        $country = strtoupper((string) ($args['country'] ?? ''));
        $language = (string) ($args['language'] ?? 'en');
        $maxPages = (int) ($args['max_pages'] ?? 250);
        $limit = (int) config('crawler.max_pages', 1000);

        if ($url === '' || mb_strlen($url) > 2048) {
            throw new ToolError('Give the website address in "url".');
        }
        if (! array_key_exists($country, ProjectController::COUNTRIES)) {
            throw new ToolError('"country" must be one of: '.implode(', ', array_keys(ProjectController::COUNTRIES)).'.');
        }
        if (! array_key_exists($language, ProjectController::LANGUAGES)) {
            throw new ToolError('"language" must be one of: '.implode(', ', array_keys(ProjectController::LANGUAGES)).'.');
        }
        if ($maxPages < 10 || $maxPages > $limit) {
            throw new ToolError("\"max_pages\" must be between 10 and {$limit}.");
        }

        try {
            $domain = ProjectService::domainOf(ProjectService::normalizeUrl($url));
        } catch (InvalidArgumentException $e) {
            throw new ToolError($e->getMessage());
        }
        $existing = Project::where('workspace_id', $workspace->id)->where('domain', $domain)->first();
        if ($existing) {
            throw new ToolError("{$domain} is already project {$existing->id}. Use start_crawl to crawl it again.");
        }

        $competitors = array_values(array_filter(
            array_map(fn ($c) => trim((string) $c), (array) ($args['competitors'] ?? [])),
            fn ($c) => $c !== '' && mb_strlen($c) <= 255,
        ));

        try {
            $project = $this->projects->create($workspace, $user, [
                'url' => $url,
                'country' => $country,
                'language' => $language,
                'niche' => isset($args['niche']) ? mb_substr(trim((string) $args['niche']), 0, 120) : null,
                'competitors' => array_slice($competitors, 0, 5),
                'settings' => [
                    'max_pages' => $maxPages,
                    'suggest_competitors' => true,
                    'respect_robots' => (bool) ($args['respect_robots'] ?? true),
                ],
            ]);
        } catch (InvalidArgumentException $e) {
            throw new ToolError($e->getMessage());
        }

        return [
            'created' => true,
            'project' => ['id' => $project->id, 'name' => $project->name, 'url' => $project->url],
            'crawl' => $this->crawlRow($project->latestCrawl()->first()),
            'message' => 'Project created and the first crawl is queued. Check progress with get_crawl_status.',
            'link' => route('projects.show', $project),
        ];
    }

    private function startCrawl(Project $project): array
    {
        if ($project->crawls()->whereIn('status', ['queued', 'running'])->exists()) {
            throw new ToolError('A crawl is already running for this project. Check it with get_crawl_status.');
        }
        $crawl = $this->projects->startCrawl($project);

        return ['started' => true, 'crawl' => $this->crawlRow($crawl), 'message' => 'Crawl queued. It starts within a minute.'];
    }

    private function crawlStatus(Project $project): array
    {
        $crawl = $project->latestCrawl;

        return $crawl ? $this->stats->progress($crawl) : ['status' => 'none', 'running' => false];
    }

    private function listIssues(Project $project, array $args): array
    {
        $crawl = $this->crawlFor($project, $args);
        $severity = in_array($args['severity'] ?? null, ['critical', 'warning', 'notice'], true) ? $args['severity'] : null;
        $area = in_array($args['area'] ?? null, ['seo', 'ai', 'speed'], true) ? $args['area'] : null;

        return [
            'crawl' => $this->crawlRow($crawl),
            'by_severity' => $this->stats->severityCounts($crawl),
            'issues' => $this->stats->issueGroups($crawl, $severity, $area),
        ];
    }

    private function getIssue(Project $project, array $args): array
    {
        $crawl = $this->crawlFor($project, $args);
        $code = (string) ($args['code'] ?? '');
        $group = collect($this->stats->issueGroups($crawl))->firstWhere('code', $code);
        if (! $group) {
            throw new ToolError("No \"{$code}\" issues in crawl {$crawl->id}. Use list_issues for the codes found.");
        }

        $affected = Issue::where('crawl_id', $crawl->id)->where('code', $code)->whereNotNull('page_id')
            ->with('page:id,url,status_code')->limit(100)->get()
            ->map(fn (Issue $i) => ['url' => $i->page?->url, 'status' => $i->page?->status_code, 'message' => $i->message])
            ->all();

        return [
            'crawl' => $this->crawlRow($crawl),
            'issue' => $group,
            'guide' => config('issue_guides.'.$code),
            'pages' => $affected,
            'site_messages' => Issue::where('crawl_id', $crawl->id)->where('code', $code)->whereNull('page_id')->pluck('message')->all(),
            'broken_targets' => $code === 'broken_links' ? $this->stats->brokenTargets($crawl) : null,
            'link' => route('crawler.issues', ['project' => $project, 'code' => $code, 'crawl' => $crawl->id]),
        ];
    }

    private function listPages(Project $project, array $args): array
    {
        $crawl = $this->crawlFor($project, $args);
        $filter = array_key_exists($args['filter'] ?? 'all', ExplorerController::FILTERS) ? ($args['filter'] ?? 'all') : 'all';
        $sort = in_array($args['sort'] ?? null, ExplorerController::SORTS, true) ? $args['sort'] : 'depth';
        $dir = ($args['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $limit = max(1, min(200, (int) ($args['limit'] ?? 50)));
        $offset = max(0, (int) ($args['offset'] ?? 0));

        $query = $crawl->pages();
        $query = match ($filter) {
            'all' => $query,
            'redirects' => $query->whereBetween('status_code', [300, 399]),
            'broken' => $query->where('status_code', '>=', 400),
            'noindex' => $query->where('indexable', false)->whereBetween('status_code', [200, 299]),
            default => $query->whereHas('issues', fn ($q) => $q->where('code', $filter)),
        };
        $search = trim((string) ($args['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
            $query->where(fn ($q) => $q->where('url', 'like', $like)->orWhere('title', 'like', $like));
        }

        $total = (clone $query)->count();
        $pages = $query->select(['id', 'crawl_id', 'url', 'status_code', 'indexable', 'title', 'h1', 'word_count', 'depth', 'inlinks', 'outlinks', 'load_ms', 'seo_score', 'ai_score'])
            ->withCount('issues')->orderBy($sort, $dir)->orderBy('id')->skip($offset)->take($limit)->get();

        return [
            'crawl' => $this->crawlRow($crawl),
            'filter' => $filter,
            'total' => $total,
            'offset' => $offset,
            'returned' => $pages->count(),
            'pages' => $pages->map(fn (Page $p) => [
                'url' => $p->url, 'status' => $p->status_code, 'indexable' => $p->indexable, 'title' => $p->title,
                'h1' => $p->h1, 'words' => $p->word_count, 'depth' => $p->depth, 'inlinks' => $p->inlinks,
                'outlinks' => $p->outlinks, 'load_ms' => $p->load_ms, 'seo_score' => $p->seo_score,
                'ai_score' => $p->ai_score, 'issues' => $p->issues_count,
            ])->all(),
        ];
    }

    private function getPage(Project $project, array $args): array
    {
        $crawl = $this->crawlFor($project, $args);
        $url = trim((string) ($args['url'] ?? ''));
        if ($url === '') {
            throw new ToolError('Give the page address in "url".');
        }
        if (! preg_match('#^https?://#i', $url)) {
            $url = rtrim($project->url, '/').'/'.ltrim($url, '/');
        }

        $page = $crawl->pages()->where('url_hash', Page::hashUrl($url))->first()
            ?? $crawl->pages()->where('url_hash', Page::hashUrl(preg_replace('#^http://#i', 'https://', $url)))->first();
        if (! $page) {
            throw new ToolError("{$url} is not in crawl {$crawl->id}. Use list_pages with \"search\" to find it.");
        }

        $inlinks = Link::where('crawl_id', $crawl->id)->where('to_hash', $page->url_hash)->where('internal', true)
            ->limit(200)->get(['from_hash', 'anchor']);

        return [
            'crawl' => $this->crawlRow($crawl),
            'page' => collect($page->toArray())->except(['id', 'crawl_id', 'url_hash', 'created_at', 'updated_at'])->all(),
            'issues' => $page->issues()->get(['code', 'area', 'severity', 'message'])
                ->sortBy(fn ($i) => CrawlStats::SEVERITY_ORDER[$i->severity] ?? 9)->values()->all(),
            'keywords' => KeywordPageUsage::where('page_id', $page->id)->with('keyword:id,keyword')->orderByDesc('score')->limit(20)->get()
                ->map(fn ($u) => ['keyword' => $u->keyword?->keyword, 'score' => $u->score, 'is_target' => $u->is_target, 'checks' => $u->checks])->all(),
            'linked_from' => Page::where('crawl_id', $crawl->id)->whereIn('url_hash', $inlinks->pluck('from_hash')->unique()->take(25))->pluck('url')->all(),
            'inlink_anchors' => $inlinks->pluck('anchor')->filter()->countBy()->sortDesc()->take(10)->all(),
            'broken_outlinks' => Link::where('crawl_id', $crawl->id)->where('from_hash', $page->url_hash)->where('status_code', '>=', 400)
                ->get(['to_url', 'status_code'])->toArray(),
            'link' => route('crawler.explorer', ['project' => $project, 'crawl' => $crawl->id, 'p' => $page->id]),
        ];
    }

    private function listKeywords(Project $project): array
    {
        $keywords = $project->keywords()->orderBy('keyword')->get();
        $crawl = $this->insights->latestCrawl($project);
        $usage = $this->insights->usageByKeyword($project, $crawl);
        $urls = $crawl ? Page::whereIn('id', $usage->flatten()->pluck('page_id')->unique())->pluck('url', 'id') : collect();

        return [
            'summary' => $this->insights->summary($project),
            'analysed_crawl' => $crawl ? $this->crawlRow($crawl) : null,
            'keywords' => $keywords->map(function ($k) use ($usage, $urls) {
                $rows = $usage->get($k->id, collect())->sortByDesc('score')->values();
                $target = $rows->firstWhere('is_target', true) ?? $rows->first();
                $checks = $target?->checks ?? [];
                $failed = $target ? array_values(array_filter(array_keys(KeywordInsights::CHECK_LABELS), fn ($c) => ! ($checks[$c] ?? false))) : [];

                return [
                    'keyword' => $k->keyword,
                    'target_url' => $k->target_url,
                    'volume' => $k->volume, 'difficulty' => $k->difficulty, 'cpc' => $k->cpc,
                    'intent' => $k->intent, 'cluster' => $k->cluster, 'source' => $k->source,
                    'placement' => $target ? [
                        'page' => $urls[$target->page_id] ?? null,
                        'score' => $target->score,
                        'density_percent' => $checks['density_percent'] ?? null,
                        'well_placed' => $target->score >= KeywordInsights::WELL_PLACED,
                        'failed_checks' => array_map(fn ($c) => ['check' => KeywordInsights::CHECK_LABELS[$c] ?? $c, 'fix' => KeywordInsights::FIXES[$c] ?? null], $failed),
                    ] : null,
                    'competing_pages' => $rows->where('score', '>=', KeywordInsights::COMPETING)->count() >= 2
                        ? $rows->where('score', '>=', KeywordInsights::COMPETING)->map(fn ($r) => ['page' => $urls[$r->page_id] ?? null, 'score' => $r->score])->values()->all()
                        : [],
                ];
            })->all(),
            'link' => route('keywords.index', $project),
        ];
    }

    private function addKeywords(Project $project, array $args): array
    {
        $items = $args['keywords'] ?? null;
        if (! is_array($items) || $items === []) {
            throw new ToolError('Give at least one keyword in "keywords".');
        }
        if (count($items) > 200) {
            throw new ToolError('Add at most 200 keywords per call.');
        }

        $entries = [];
        foreach ($items as $item) {
            $item = is_string($item) ? ['keyword' => $item] : (array) $item;
            $target = isset($item['target_url']) ? mb_substr(trim((string) $item['target_url']), 0, 2048) : null;
            $entries[] = [(string) ($item['keyword'] ?? ''), $target !== '' ? $target : null];
        }

        $result = $this->keywords->add($project, $entries);

        return $result + [
            'tracked' => $project->keywords()->count(),
            'message' => $result['skipped'] ? 'Some keywords were skipped: a project tracks at most '.KeywordService::MAX_KEYWORDS.'.' : 'Placement is re-checked on the latest crawl within a minute or two.',
        ];
    }

    private function removeKeyword(Project $project, array $args): array
    {
        $phrase = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) ($args['keyword'] ?? ''))));
        $keyword = $project->keywords()->where('keyword', $phrase)->first();
        if (! $keyword) {
            return ['removed' => false, 'message' => "\"{$phrase}\" was not being tracked."];
        }
        $keyword->delete();

        return ['removed' => true, 'keyword' => $phrase];
    }

    // ---- helpers -----------------------------------------------------------------------

    private function visible(User $user): Builder
    {
        return Project::whereIn('workspace_id', $user->workspaces()->pluck('workspaces.id'));
    }

    private function project(User $user, array $args): Project
    {
        $ref = trim((string) ($args['project'] ?? ''));
        if ($ref === '') {
            throw new ToolError('Give the project id or domain in "project". list_projects shows them.');
        }

        $query = $this->visible($user);
        if (ctype_digit($ref)) {
            $project = (clone $query)->whereKey((int) $ref)->first();
        } else {
            $domain = ProjectService::domainOf(preg_match('#^https?://#i', $ref) ? $ref : 'https://'.$ref);
            $project = (clone $query)->where('domain', $domain)->latest('id')->first();
        }

        return $project ?? throw new ToolError("No project \"{$ref}\" in your workspaces. list_projects shows them.");
    }

    private function crawlFor(Project $project, array $args): Crawl
    {
        $crawl = isset($args['crawl'])
            ? $project->crawls()->whereKey((int) $args['crawl'])->first()
            : (ProjectController::latestFinished($project) ?? $project->latestCrawl);

        return $crawl ?? throw new ToolError(isset($args['crawl'])
            ? "Crawl {$args['crawl']} does not belong to this project."
            : 'This project has not been crawled yet. Use start_crawl.');
    }

    private function crawlRow(?Crawl $crawl): ?array
    {
        if (! $crawl) {
            return null;
        }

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
}
