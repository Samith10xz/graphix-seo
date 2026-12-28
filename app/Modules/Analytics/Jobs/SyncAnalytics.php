<?php

namespace App\Modules\Analytics\Jobs;

use App\Modules\Analytics\Models\Ga4Daily;
use App\Modules\Analytics\Models\Ga4Page;
use App\Modules\Analytics\Services\AnalyticsClient;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GoogleConnection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pull Google Analytics 4 data for one project:
 *  - daily sessions, users, key events and revenue (all traffic and organic search) for 90 days
 *  - organic-search landing pages for the latest 28 days (replaces the previous copy)
 */
class SyncAnalytics implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const DAYS = 90;
    public const PAGE_DAYS = 28;
    public const ORGANIC = 'Organic Search';

    public int $tries = 2;
    public int $timeout = 180;

    public function __construct(public int $projectId) {}

    public function handle(AnalyticsClient $ga): void
    {
        $project = Project::find($this->projectId);
        $property = $project?->setting('ga4.property');
        $connection = $project ? GoogleConnection::where('workspace_id', $project->workspace_id)->first() : null;
        if (! $project || ! $property || ! AnalyticsClient::allowed($connection)) {
            return;
        }

        $start = now()->subDays(self::DAYS)->toDateString();
        $pageStart = now()->subDays(self::PAGE_DAYS)->toDateString();
        $end = now()->subDay()->toDateString();

        try {
            $all = $ga->report($connection, $property, $start, $end, ['date'], ['sessions', 'totalUsers', 'keyEvents', 'totalRevenue']);
            $organic = $ga->report($connection, $property, $start, $end, ['date'], ['sessions', 'keyEvents'], self::ORGANIC);
            $pages = $ga->report($connection, $property, $pageStart, $end, ['landingPage'], ['sessions', 'engagedSessions', 'keyEvents', 'totalRevenue'], self::ORGANIC, 2000);
        } catch (Throwable $e) {
            Log::warning('Analytics sync failed', ['project' => $project->id, 'error' => $e->getMessage()]);
            $this->remember($project, ['error' => mb_substr($e->getMessage(), 0, 400), 'failed_at' => now()->toIso8601String()]);

            return;
        }

        $organicByDate = collect($organic)->keyBy('date');

        DB::transaction(function () use ($project, $all, $organicByDate, $pages) {
            foreach ($all as $row) {
                $o = $organicByDate[$row['date']] ?? null;
                Ga4Daily::updateOrCreate(['project_id' => $project->id, 'date' => self::date($row['date'])], [
                    'sessions' => (int) $row['sessions'],
                    'users' => (int) $row['totalUsers'],
                    'key_events' => (int) round($row['keyEvents']),
                    'revenue' => round($row['totalRevenue'], 2),
                    'organic_sessions' => (int) ($o['sessions'] ?? 0),
                    'organic_key_events' => (int) round($o['keyEvents'] ?? 0),
                ]);
            }

            Ga4Page::where('project_id', $project->id)->delete();
            $rows = array_values(array_filter($pages, fn ($p) => $p['landingPage'] !== '' && $p['landingPage'] !== '(not set)'));
            foreach (array_chunk($rows, 500) as $chunk) {
                Ga4Page::insert(array_map(fn ($p) => [
                    'project_id' => $project->id,
                    'page' => mb_substr($p['landingPage'], 0, 2048),
                    'sessions' => (int) $p['sessions'],
                    'engaged_sessions' => (int) $p['engagedSessions'],
                    'key_events' => (int) round($p['keyEvents']),
                    'revenue' => round($p['totalRevenue'], 2),
                ], $chunk));
            }
        });

        $this->remember($project, [
            'error' => null,
            'synced_at' => now()->toIso8601String(),
            'period' => [now()->subDays(self::PAGE_DAYS)->toDateString(), $end],
            'pages' => count($pages),
        ]);
    }

    /** GA4 reports dates as 20261227. */
    private static function date(string $value): string
    {
        return strlen($value) === 8 ? substr($value, 0, 4).'-'.substr($value, 4, 2).'-'.substr($value, 6, 2) : $value;
    }

    private function remember(Project $project, array $values): void
    {
        $settings = $project->fresh()->settings ?? [];
        $settings['ga4'] = array_merge($settings['ga4'] ?? [], $values);
        $project->forceFill(['settings' => $settings])->save();
    }
}
