<?php

namespace App\Modules\Mcp\Tools;

use App\Models\User;
use App\Modules\Analytics\Jobs\SyncAnalytics;
use App\Modules\Analytics\Services\AnalyticsClient;
use App\Modules\Analytics\Services\AnalyticsReport;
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

    public function __construct(private SiteStructure $structure, private AnalyticsReport $analytics) {}

    public function definitions(): array
    {
        $project = ['type' => 'string', 'description' => 'Project id, or the site domain (e.g. parcel.lk). See list_projects.'];
        $read = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];

        return [
            $this->tool('get_site_structure', 'Get site structure',
                'The site as a folder tree from the latest finished crawl. Without path: totals, pages per click depth, orphan pages (no internal links in), the deepest pages and the top-level sections with broken, redirect, noindex and issue counts. With path (e.g. /blog): that branch and its direct sub-folders, so you can walk down the tree.',
                ['project' => $project, 'path' => ['type' => 'string', 'description' => 'A branch path from an earlier answer, e.g. /collections or shop.example.com']],
                ['project'], $read),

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
