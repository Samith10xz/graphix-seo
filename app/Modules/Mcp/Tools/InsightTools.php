<?php

namespace App\Modules\Mcp\Tools;

use App\Models\User;
use App\Modules\Analytics\Jobs\SyncAnalytics;
use App\Modules\Analytics\Services\AnalyticsClient;
use App\Modules\Analytics\Services\AnalyticsReport;
use App\Modules\Crawler\Services\CrawlCompare;
use App\Modules\Crawler\Services\ElementViews;
use App\Modules\Crawler\Services\SiteStructure;
use App\Modules\Mcp\Tools\Concerns\ToolHelpers;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\SearchConsole\Models\GoogleConnection;

/**
 * Connector tools for Site Structure and Google Analytics 4.
 * Listed and dispatched through SeoTools, like WorkflowTools.
 */
class InsightTools
{
    use ToolHelpers;

    public function __construct(private SiteStructure $structure, private AnalyticsReport $analytics, private CrawlCompare $compare, private ElementViews $views) {}

    public function definitions(): array
    {
        $project = ['type' => 'string', 'description' => 'Project id, or the site domain (e.g. parcel.lk). See list_projects.'];
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];

        return [
            $this->tool('get_site_structure', 'Get site structure',
                'The site as a folder tree from the latest finished crawl. Without path: totals, pages per click depth, orphan pages (no internal links in), the deepest pages and the top-level sections with broken, redirect, noindex and issue counts. With path (e.g. /blog): that branch and its direct sub-folders, so you can walk down the tree.',
                ['project' => $project, 'path' => ['type' => 'string', 'description' => 'A branch path from an earlier answer, e.g. /collections or shop.example.com']],
                ['project'], $read),

            $this->tool('compare_crawls', 'Compare crawls',
                'What changed between the latest finished crawl and the one before (or two given crawl ids): new and removed pages, status, title, description, canonical and indexability changes, and new and fixed issues. Lists are capped by limit.',
                ['project' => $project, 'crawl' => ['type' => 'integer', 'description' => 'Newer crawl id (default: latest finished)'],
                    'with' => ['type' => 'integer', 'description' => 'Older crawl id (default: the finished crawl before it)'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Rows per list (default 25)']],
                ['project'], $read),

            $this->tool('explore_crawl', 'Explore crawl by element',
                'The latest finished crawl seen one element at a time, like a desktop crawler\'s tabs. view: '.implode(', ', array_keys(ElementViews::VIEWS)).'. Without filter, returns the filters with their counts; with filter, the matching rows (e.g. view=titles filter=duplicate, view=images filter=missing_alt, view=links filter=broken, view=canonicals filter=target_not_ok).',
                ['project' => $project, 'view' => ['type' => 'string', 'enum' => array_keys(ElementViews::VIEWS)],
                    'filter' => ['type' => 'string', 'description' => 'A filter key from the first answer, or "all"'],
                    'search' => ['type' => 'string'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Rows (default 50)']],
                ['project', 'view'], $read),

            $this->tool('get_competitor_keywords', 'Get competitor keywords',
                'The Google searches the project and one competitor both rank for (type=shared, with both positions), or the ones only the competitor ranks for (type=gap), most searched first, from DataForSEO for one of the project\'s markets. Each lookup costs about a cent the first time in a week. Use track_search_terms or add_keywords to track the ones that fit.',
                ['project' => $project, 'competitor' => ['type' => 'string', 'description' => 'Competitor domain, e.g. babymori.com. See list_competitors.'],
                    'type' => ['type' => 'string', 'enum' => ['shared', 'gap'], 'description' => 'Default shared'],
                    'market' => ['type' => 'string', 'description' => 'Country code of one of the project\'s markets (default: the main one)'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Default 50']],
                ['project', 'competitor'], ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true]),

            $this->tool('get_keyword_research', 'Get keyword research',
                'SEO plan step 2: the candidate keywords found for the project (DataForSEO ideas, current rankings, competitor gaps, Search Console), with searches/month, difficulty, opportunity score (√volume × (100 − KD) ÷ 10), verdict (quick_win, strong, long_game), intent, current position and whether each is already in the Keyword Map. Filter by verdict, source or a search word.',
                ['project' => $project, 'verdict' => ['type' => 'string', 'enum' => array_keys(\App\Modules\Keywords\Services\KeywordResearch::VERDICTS)],
                    'source' => ['type' => 'string', 'enum' => array_keys(\App\Modules\Keywords\Services\KeywordResearch::SOURCES)],
                    'search' => ['type' => 'string'], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Default 50']],
                ['project'], $read),

            $this->tool('run_keyword_research', 'Run keyword research',
                'Start SEO plan step 2\'s keyword research again (about a minute; then get_keyword_research). Optional seed phrases (up to 20) and words to leave out. Costs a few cents of DataForSEO credit. Owners and managers only.',
                ['project' => $project, 'seeds' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20], 'exclude' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 50]],
                ['project'], ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true]),

            $this->tool('add_research_keywords', 'Add researched keywords to the Keyword Map',
                'Add keywords from get_keyword_research to the Keyword Map (keyword tracker) with their volume, difficulty, CPC and intent. Use the exact keywords from get_keyword_research. Owners and managers only.',
                ['project' => $project, 'keywords' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 200]],
                ['project', 'keywords'], ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false]),

            $this->tool('set_project_markets', 'Set project markets',
                'Change where the project wants to rank: the main country and language (used for keyword volumes) and up to 5 extra markets. Competitor Analysis looks for competitors in every market. Countries are two-letter codes (GB, US, DE, AE …); a missing language uses the country\'s usual one. extra_markets replaces the whole list ([] removes them). Owners and managers only.',
                ['project' => $project, 'country' => ['type' => 'string', 'description' => 'Main market, e.g. GB'], 'language' => ['type' => 'string', 'enum' => array_keys(\App\Support\Markets::LANGUAGES)],
                    'extra_markets' => ['type' => 'array', 'maxItems' => 5, 'items' => ['type' => 'object', 'properties' => (object) ['country' => ['type' => 'string'], 'language' => ['type' => 'string']], 'required' => ['country']]],
                    'refresh_competitors' => ['type' => 'boolean', 'description' => 'Run Competitor Analysis again afterwards (default false)']],
                ['project'], ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false]),

            $this->tool('get_analytics', 'Get Google Analytics',
                'Google Analytics 4 for the project: organic sessions, key events, conversion rate and revenue for the last 28 days against the 28 before, and the top organic landing pages with their Search Console clicks, impressions and position. Also says whether Analytics is connected.',
                ['project' => $project, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Landing pages to return (default 25)']],
                ['project'], $read),

            $this->tool('sync_analytics', 'Update Google Analytics data',
                'Start pulling the latest Google Analytics 4 data for the project (takes about a minute; then call get_analytics). Owners and managers only.',
                ['project' => $project], ['project'],
                ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true]),
        ];
    }

    public function has(string $name): bool
    {
        return in_array($name, array_column($this->definitions(), 'name'), true);
    }

    public function call(User $user, string $name, array $args): array
    {
        return match ($name) {
            'get_site_structure' => $this->siteStructure($user, $args),
            'get_analytics' => $this->getAnalytics($user, $args),
            'compare_crawls' => $this->compareCrawls($user, $args),
            'set_project_markets' => $this->setMarkets($user, $args),
            'get_competitor_keywords' => $this->competitorKeywords($user, $args),
            'get_keyword_research' => $this->keywordResearch($user, $args),
            'run_keyword_research' => $this->runResearch($user, $args),
            'add_research_keywords' => $this->addResearch($user, $args),
            'explore_crawl' => $this->exploreCrawl($user, $args),
            'sync_analytics' => $this->syncAnalytics($user, $args),
            default => throw new ToolError("Unknown tool: {$name}"),
        };
    }

    private function siteStructure(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $crawl = ProjectController::latestFinished($project);
        if (! $crawl) {
            throw new ToolError('No finished crawl yet. Use start_crawl, then crawl_status.');
        }
        $s = $this->structure->build($crawl, $project->domain);
        $branch = fn (array $n) => ['path' => $n['path'], 'pages' => $n['pages'], 'broken' => $n['broken'], 'redirects' => $n['redirects'],
            'noindex' => $n['noindex'], 'issues' => $n['issues'], 'health' => $n['health'], 'has_subfolders' => $n['children'] !== [],
            'url' => $n['page']['url'] ?? null] + ($n['more'] ? ['folded' => $n['name']] : []);

        $path = trim((string) ($args['path'] ?? ''));
        if ($path !== '' && $path !== '/') {
            $node = $this->find($s['tree'], trim($path, '/'));
            if (! $node) {
                throw new ToolError("No branch \"{$path}\" in the latest crawl. Start from get_site_structure without path.");
            }

            return ['crawl_id' => $s['crawl_id'], 'branch' => $branch($node), 'subfolders' => array_map($branch, $node['children'])];
        }

        return [
            'crawl_id' => $s['crawl_id'],
            'pages' => $s['pages'],
            'folders' => $s['folders'],
            'max_depth' => $s['max_depth'],
            'pages_by_depth' => $s['depths'],
            'orphans' => $s['orphans'],
            'deep_pages' => $s['deep'],
            'sections' => array_slice($s['sections'], 0, 40),
            'health_key' => 'crit = broken pages below; warn = redirects, noindex or critical/warning issues below; ok = none',
        ];
    }

    private function find(array $node, string $path): ?array
    {
        if (! $node['more'] && trim($node['path'], '/') === $path) {
            return $node;
        }
        foreach ($node['children'] as $child) {
            if (! $child['more'] && str_starts_with($path, trim($child['path'], '/')) && ($hit = $this->find($child, $path))) {
                return $hit;
            }
        }

        return null;
    }

    private function researchStep(\App\Modules\Projects\Models\Project $project): \App\Modules\Plan\Models\ProjectStep
    {
        $step = $project->steps()->where('key', 'keyword_research')->first();
        if (! $step || $step->status === \App\Modules\Plan\Models\ProjectStep::LOCKED) {
            throw new ToolError('Keyword Research is locked: approve Competitor Analysis first (see get_plan).');
        }

        return $step;
    }

    private function keywordResearch(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $step = $this->researchStep($project);
        $data = $step->data ?? [];
        if ($step->status === \App\Modules\Plan\Models\ProjectStep::GENERATING) {
            return ['status' => 'generating', 'message' => 'Research is running. Ask again in a minute.'];
        }
        $verdict = $this->oneOf($args, 'verdict', array_keys(\App\Modules\Keywords\Services\KeywordResearch::VERDICTS));
        $source = $this->oneOf($args, 'source', array_keys(\App\Modules\Keywords\Services\KeywordResearch::SOURCES));
        $q = mb_strtolower(trim((string) ($args['search'] ?? '')));
        $tracked = $project->keywords()->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();
        $rows = collect($data['candidates'] ?? [])->filter(fn ($c) => (! $verdict || $c['verdict'] === $verdict)
            && (! $source || in_array($source, $c['sources'], true)) && ($q === '' || str_contains($c['keyword'], $q)));

        return [
            'status' => $step->status, 'market' => $data['market'] ?? null, 'generated_at' => $data['generated_at'] ?? null,
            'seeds' => $data['seeds'] ?? [], 'problems' => $data['problems'] ?? [], 'total' => count($data['candidates'] ?? []),
            'matching' => $rows->count(), 'keyword_map_size' => $project->keywords()->count(),
            'keywords' => $rows->take($this->intArg($args, 'limit', 50, 1, 200))->map(fn ($c) => [
                'keyword' => $c['keyword'], 'volume' => $c['volume'], 'difficulty' => $c['difficulty'], 'score' => $c['score'], 'verdict' => $c['verdict'],
                'intent' => $c['intent'], 'your_position' => $c['rank'], 'your_page' => $c['url'], 'sources' => $c['sources'],
                'competitors' => $c['competitors'], 'in_keyword_map' => isset($tracked[$c['keyword']]),
            ])->values()->all(),
        ];
    }

    private function runResearch(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);
        $step = $this->researchStep($project);
        $clean = fn ($list) => array_values(array_unique(array_filter(array_map(fn ($s) => mb_strtolower(trim((string) $s)), (array) $list))));
        $data = $step->data ?? [];
        if (array_key_exists('seeds', $args)) {
            $data['seeds'] = array_slice($clean($args['seeds']), 0, \App\Modules\Keywords\Services\KeywordResearch::MAX_SEEDS);
        }
        if (array_key_exists('exclude', $args)) {
            $data['exclude'] = array_slice($clean($args['exclude']), 0, 50);
        }
        $step->update(['status' => \App\Modules\Plan\Models\ProjectStep::GENERATING, 'data' => $data]);
        \App\Modules\Keywords\Jobs\ResearchKeywords::dispatch($step->id);

        return ['started' => true, 'message' => 'Keyword research started. Call get_keyword_research in about a minute.'];
    }

    private function addResearch(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);
        $step = $this->researchStep($project);
        try {
            $r = \App\Modules\Keywords\Services\KeywordResearch::addToMap($project, $step->data['candidates'] ?? [], (array) ($args['keywords'] ?? []), app(\App\Modules\Keywords\Services\KeywordService::class));
        } catch (\InvalidArgumentException $e) {
            throw new ToolError($e->getMessage());
        }

        return $r + ['keyword_map_size' => $project->keywords()->count()];
    }

    private function competitorKeywords(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $domain = \App\Modules\Projects\Services\ProjectService::domainOf('https://'.preg_replace('#^https?://#i', '', trim((string) ($args['competitor'] ?? ''))));
        $competitor = $project->competitors()->where('domain', $domain)->first()
            ?? throw new ToolError("{$domain} is not a competitor of this project. Use list_competitors, or add_competitors first.");
        $type = $this->oneOf($args, 'type', ['shared', 'gap']) ?? 'shared';
        $markets = $project->markets();
        $country = strtoupper((string) ($args['market'] ?? $markets[0]['country']));
        $market = collect($markets)->firstWhere('country', $country)
            ?? throw new ToolError("{$country} is not one of this project's markets (".implode(', ', array_column($markets, 'country')).'). Use set_project_markets to add it.');

        try {
            $rows = \App\Modules\Competitors\Http\CompetitorKeywordsController::fetch(app(\App\Contracts\KeywordDataProvider::class), $project, $competitor, $type, $market);
        } catch (\Throwable $e) {
            throw new ToolError(\App\Modules\Competitors\Jobs\DiscoverCompetitors::noticeFor($e));
        }
        $tracked = $project->keywords()->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();

        return ['project' => $project->domain, 'competitor' => $competitor->domain, 'type' => $type, 'market' => $market,
            'keywords' => array_map(fn ($r) => $r + ['tracked' => isset($tracked[mb_strtolower($r['keyword'])])], array_slice($rows, 0, $this->intArg($args, 'limit', 50, 1, 100)))];
    }

    private function setMarkets(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);
        $country = strtoupper((string) ($args['country'] ?? $project->country));
        if (! \App\Support\Markets::exists($country)) {
            throw new ToolError("country {$country} is not a known two-letter country code.");
        }
        $language = (string) ($args['language'] ?? (isset($args['country']) && $country !== $project->country ? \App\Support\Markets::defaultLanguage($country) : $project->language));
        if (! isset(\App\Support\Markets::LANGUAGES[$language])) {
            throw new ToolError('language must be one of: '.implode(', ', array_keys(\App\Support\Markets::LANGUAGES)));
        }
        $settings = $project->settings ?? [];
        if (array_key_exists('extra_markets', $args)) {
            foreach ((array) $args['extra_markets'] as $m) {
                $c = strtoupper((string) ($m['country'] ?? ''));
                if (! \App\Support\Markets::exists($c)) {
                    throw new ToolError("extra market {$c} is not a known two-letter country code.");
                }
            }
            $settings['markets'] = \App\Support\Markets::clean((array) $args['extra_markets'], $country, \App\Modules\Projects\Http\ProjectSettingsController::MAX_EXTRA_MARKETS);
        }
        $project->forceFill(['country' => $country, 'language' => $language, 'settings' => $settings])->save();

        $refreshed = false;
        if (! empty($args['refresh_competitors'])) {
            $step = $project->steps()->where('key', 'competitor_analysis')->first();
            if ($step && $step->status !== \App\Modules\Plan\Models\ProjectStep::LOCKED) {
                $step->update(['status' => \App\Modules\Plan\Models\ProjectStep::GENERATING]);
                \App\Modules\Competitors\Jobs\DiscoverCompetitors::dispatch($project->id, $step->id);
                $refreshed = true;
            }
        }

        return ['markets' => array_map(fn ($m) => $m + ['name' => \App\Support\Markets::name($m['country'])], $project->markets()),
            'competitor_analysis_restarted' => $refreshed];
    }

    private function compareCrawls(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $done = $project->crawls()->where('status', 'done');
        $now = isset($args['crawl']) ? (clone $done)->find((int) $args['crawl']) : (clone $done)->latest('id')->first();
        if (! $now) {
            throw new ToolError(isset($args['crawl']) ? "Crawl {$args['crawl']} is not a finished crawl of this project." : 'No finished crawl yet.');
        }
        $before = isset($args['with']) ? (clone $done)->find((int) $args['with']) : CrawlCompare::previous($now);
        if (! $before || $before->id === $now->id) {
            throw new ToolError('There is no earlier finished crawl to compare with. Start another crawl first.');
        }
        if ($before->id > $now->id) {
            [$now, $before] = [$before, $now];
        }

        return $this->compare->compare($now, $before, $this->intArg($args, 'limit', 25, 1, 200));
    }

    private function exploreCrawl(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $crawl = ProjectController::latestFinished($project);
        if (! $crawl) {
            throw new ToolError('No finished crawl yet. Use start_crawl, then crawl_status.');
        }
        $view = $this->oneOf($args, 'view', array_keys(ElementViews::VIEWS)) ?? throw new ToolError('view is required.');
        $search = trim((string) ($args['search'] ?? ''));
        $limit = $this->intArg($args, 'limit', 50, 1, 200);
        $filter = (string) ($args['filter'] ?? '');

        if ($view === 'links') {
            $counts = $this->views->linkCounts($crawl);
            if ($filter === '') {
                return ['crawl_id' => $crawl->id, 'view' => $view, 'filters' => ElementViews::LINK_FILTERS, 'counts' => $counts];
            }
            if ($filter !== 'all' && ! isset(ElementViews::LINK_FILTERS[$filter])) {
                throw new ToolError('filter must be one of: all, '.implode(', ', array_keys(ElementViews::LINK_FILTERS)));
            }
            $rows = $this->views->linkQuery($crawl, $filter, $search)->orderBy('links.id')->limit($limit)->get()
                ->map(fn ($l) => ['found_on' => $l->from_url, 'link_to' => $l->to_url, 'anchor' => $l->anchor, 'status' => $l->status, 'internal' => (bool) $l->internal, 'nofollow' => (bool) $l->nofollow]);

            return ['crawl_id' => $crawl->id, 'view' => $view, 'filter' => $filter, 'total' => $counts[$filter] ?? null, 'rows' => $rows->all()];
        }

        $built = $this->views->build($crawl, $view, (array) ($crawl->state['options']['rules'] ?? []));
        if ($filter === '') {
            return ['crawl_id' => $crawl->id, 'view' => $view, 'columns' => $built['columns'], 'filters' => $built['filters'],
                'counts' => ElementViews::select($built, 'all', '', null, 'asc')['counts']];
        }
        if ($filter !== 'all' && ! isset($built['filters'][$filter])) {
            throw new ToolError('filter must be one of: all, '.implode(', ', array_keys($built['filters'])));
        }
        $picked = ElementViews::select($built, $filter, $search, null, 'asc');

        return ['crawl_id' => $crawl->id, 'view' => $view, 'filter' => $filter, 'total' => count($picked['rows']),
            'rows' => array_map(fn ($r) => ['url' => $r['url']] + $r['cells'], array_slice($picked['rows'], 0, $limit))];
    }

    private function getAnalytics(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $connection = GoogleConnection::where('workspace_id', $project->workspace_id)->first();
        $ga4 = (array) $project->setting('ga4', []);
        $status = [
            'connected_as' => $connection?->google_email,
            'analytics_allowed' => AnalyticsClient::allowed($connection),
            'property' => $ga4['name'] ?? $ga4['property'] ?? null,
            'synced_at' => $ga4['synced_at'] ?? null,
            'sync_error' => $ga4['error'] ?? null,
        ];
        if (! $status['analytics_allowed'] || empty($ga4['property'])) {
            return $status + ['message' => 'Google Analytics is not set up for this project. An owner or manager connects it on the project\'s Analytics tab ('.route('ga4.index', $project).').'];
        }
        $report = $this->analytics->build($project, $this->intArg($args, 'limit', 25, 1, 100));

        return $status + [
            'last_28_days' => $report['current'],
            'previous_28_days' => $report['previous'],
            'landing_pages' => $report['pages'],
            'visits_without_key_events' => $report['opportunities'],
        ];
    }

    private function syncAnalytics(User $user, array $args): array
    {
        $project = $this->project($user, $args);
        $this->requireManager($user, $project);
        $connection = GoogleConnection::where('workspace_id', $project->workspace_id)->first();
        if (! AnalyticsClient::allowed($connection) || ! $project->setting('ga4.property')) {
            throw new ToolError('Google Analytics is not connected for this project. Connect it on the Analytics tab: '.route('ga4.index', $project));
        }
        SyncAnalytics::dispatch($project->id);

        return ['started' => true, 'message' => 'Updating Google Analytics data. Call get_analytics in about a minute.'];
    }
}
