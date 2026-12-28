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
