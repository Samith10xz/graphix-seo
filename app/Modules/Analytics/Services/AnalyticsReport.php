<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Analytics\Models\Ga4Daily;
use App\Modules\Analytics\Models\Ga4Page;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GscQuery;
use Illuminate\Support\Facades\DB;

/**
 * What the Analytics screen and the connector show: organic traffic and key events
 * against the previous 28 days, the trend, and each landing page joined with its
 * Search Console clicks, so traffic, rankings and results sit side by side.
 */
class AnalyticsReport
{
    public const PERIOD = 28;

    public function build(Project $project, int $pageLimit = 50): array
    {
        $days = Ga4Daily::where('project_id', $project->id)->orderBy('date')->get();
        $end = now()->subDay()->startOfDay();
        $currentFrom = $end->copy()->subDays(self::PERIOD - 1);
        $previousFrom = $currentFrom->copy()->subDays(self::PERIOD);

        $sum = function ($from, $to) use ($days) {
            $rows = $days->filter(fn ($d) => $d->date >= $from->toDateString() && $d->date <= $to->toDateString());

            return $rows->isEmpty() ? null : [
                'sessions' => (int) $rows->sum('sessions'),
                'organic_sessions' => (int) $rows->sum('organic_sessions'),
                'key_events' => (int) $rows->sum('key_events'),
                'organic_key_events' => (int) $rows->sum('organic_key_events'),
                'revenue' => round((float) $rows->sum('revenue'), 2),
                'days' => $rows->count(),
            ];
        };
        $current = $sum($currentFrom, $end);
        $previous = $sum($previousFrom, $currentFrom->copy()->subDay());
        // Compare only when the earlier period is (nearly) complete, so a short history is not read as growth.
        if ($previous && $previous['days'] < self::PERIOD - 3) {
            $previous = null;
        }

        $gsc = $this->searchConsoleByPath($project);
        $pages = Ga4Page::where('project_id', $project->id)->orderByDesc('sessions')->limit($pageLimit)->get()
            ->map(function ($p) use ($gsc) {
                $g = $gsc[self::path($p->page)] ?? null;

                return [
                    'page' => $p->page,
                    'sessions' => $p->sessions,
                    'engagement_rate' => $p->sessions ? round($p->engaged_sessions / $p->sessions, 3) : null,
                    'key_events' => $p->key_events,
                    'conversion_rate' => $p->sessions ? round($p->key_events / $p->sessions, 4) : null,
                    'revenue' => $p->revenue,
                    'gsc_clicks' => $g['clicks'] ?? null,
                    'gsc_impressions' => $g['impressions'] ?? null,
                    'gsc_position' => $g['position'] ?? null,
                ];
            })->values()->all();

        return [
            'hasData' => $days->isNotEmpty(),
            'current' => $current,
            'previous' => $previous,
            'series' => $days->map(fn ($d) => ['date' => $d->date, 'organic' => $d->organic_sessions, 'all' => $d->sessions])->values()->all(),
            'pages' => $pages,
            'opportunities' => $this->opportunities($pages),
        ];
    }

    /** Pages with plenty of organic visits but no key events: the place to work on the offer or the call to action. */
    private function opportunities(array $pages): array
    {
        return collect($pages)->filter(fn ($p) => $p['sessions'] >= 30 && $p['key_events'] === 0)
            ->take(10)->map(fn ($p) => ['page' => $p['page'], 'sessions' => $p['sessions'],
                'why' => "{$p['sessions']} organic sessions and no key events in 28 days"])->values()->all();
    }

    /** Search Console clicks and impressions per page path (latest 28 days). */
    private function searchConsoleByPath(Project $project): array
    {
        $out = [];
        $rows = GscQuery::where('project_id', $project->id)->groupBy('page')
            ->select('page', DB::raw('sum(clicks) as clicks'), DB::raw('sum(impressions) as impressions'), DB::raw('sum(position * impressions) as wpos'))
            ->get();
        foreach ($rows as $r) {
            $key = self::path($r->page);
            $o = $out[$key] ?? ['clicks' => 0, 'impressions' => 0, 'wpos' => 0.0];
            $out[$key] = ['clicks' => $o['clicks'] + (int) $r->clicks, 'impressions' => $o['impressions'] + (int) $r->impressions, 'wpos' => $o['wpos'] + (float) $r->wpos];
        }

        return array_map(fn ($o) => ['clicks' => $o['clicks'], 'impressions' => $o['impressions'],
            'position' => $o['impressions'] ? round($o['wpos'] / $o['impressions'], 1) : null], $out);
    }

    /** "/blog/post/" and "https://www.site.com/blog/post" both become "/blog/post". */
    public static function path(string $page): string
    {
        $path = str_starts_with($page, 'http') ? (string) (parse_url($page, PHP_URL_PATH) ?? '/') : (string) strtok($page, '?');
        $path = rtrim(rawurldecode($path), '/');

        return $path === '' ? '/' : $path;
    }
}
