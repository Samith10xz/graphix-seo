<?php

namespace App\Modules\SearchConsole\Jobs;

use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GoogleConnection;
use App\Modules\SearchConsole\Models\GscDaily;
use App\Modules\SearchConsole\Models\GscQuery;
use App\Modules\SearchConsole\Services\SearchConsoleClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pull Search Console data for one project:
 *  - daily clicks / impressions / CTR / position for the last 90 days
 *  - search term × page for the last 28 days (replaces the previous copy)
 */
class SyncSearchConsole implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const DAYS = 90;
    public const QUERY_DAYS = 28;

    public int $tries = 2;
    public int $timeout = 180;

    public function __construct(public int $projectId) {}

    public function handle(SearchConsoleClient $gsc): void
    {
        $project = Project::find($this->projectId);
        $site = $project?->setting('gsc.property');
        $connection = $project ? GoogleConnection::where('workspace_id', $project->workspace_id)->first() : null;
        if (! $project || ! $site || ! $connection) {
            return;
        }

        $end = now()->subDay()->toDateString();

        try {
            $daily = $gsc->query($connection, $site, now()->subDays(self::DAYS)->toDateString(), $end, ['date'], 1000);
            $queries = $gsc->query($connection, $site, now()->subDays(self::QUERY_DAYS)->toDateString(), $end, ['query', 'page'], 5000);
        } catch (Throwable $e) {
            Log::warning('Search Console sync failed', ['project' => $project->id, 'error' => $e->getMessage()]);
            $this->remember($project, ['error' => mb_substr($e->getMessage(), 0, 300), 'failed_at' => now()->toIso8601String()]);

            return;
        }

        DB::transaction(function () use ($project, $daily, $queries) {
            foreach ($daily as $row) {
                GscDaily::updateOrCreate(
                    ['project_id' => $project->id, 'date' => $row['keys'][0]],
                    self::metrics($row),
                );
            }

            GscQuery::where('project_id', $project->id)->delete();
            foreach (array_chunk($queries, 500) as $chunk) {
                GscQuery::insert(array_map(fn ($row) => [
                    'project_id' => $project->id,
                    'query' => mb_substr((string) $row['keys'][0], 0, 500),
                    'page' => mb_substr((string) $row['keys'][1], 0, 2048),
                ] + self::metrics($row), $chunk));
            }
        });

        $this->remember($project, [
            'error' => null,
            'synced_at' => now()->toIso8601String(),
            'period' => [now()->subDays(self::QUERY_DAYS)->toDateString(), $end],
            'rows' => count($queries),
        ]);
    }

    private static function metrics(array $row): array
    {
        return [
            'clicks' => (int) ($row['clicks'] ?? 0),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'ctr' => round((float) ($row['ctr'] ?? 0), 4),
            'position' => isset($row['position']) ? round((float) $row['position'], 2) : null,
        ];
    }

    private function remember(Project $project, array $values): void
    {
        $settings = $project->fresh()->settings ?? [];
        $settings['gsc'] = array_merge($settings['gsc'] ?? [], $values);
        $project->forceFill(['settings' => $settings])->save();
    }
}
