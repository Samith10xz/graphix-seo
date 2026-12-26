<?php

namespace App\Modules\SearchConsole\Services;

use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GscDaily;
use App\Modules\SearchConsole\Models\GscQuery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The Search Console report, shared by the screen and the Claude connector so both show the same numbers. */
class SearchConsoleReport
{
    /** Numbers for the Search Console screen and the connector: last 28 days vs the 28 before. */
    public function build(Project $project): array
    {
        $daily = GscDaily::where('project_id', $project->id)->orderBy('date')->get();
        // Last 28 days vs the 28 days before them, by date (gaps in Google's data do not shift the windows).
        // Google is usually 1–3 days behind, so count back from its newest day; otherwise the current
        // period has fewer days than the one before and steady traffic looks like a drop.
        $newest = max((string) ($daily->last()?->date ?? ''), now()->subDays(4)->toDateString());
        $cut = Carbon::parse($newest)->subDays(28)->toDateString();
        $from = Carbon::parse($newest)->subDays(56)->toDateString();
        $last = $daily->filter(fn ($d) => (string) $d->date > $cut);
        $prev = $daily->filter(fn ($d) => (string) $d->date > $from && (string) $d->date <= $cut);
        $sum = fn (Collection $rows) => [
            'clicks' => (int) $rows->sum('clicks'),
            'impressions' => (int) $rows->sum('impressions'),
            'ctr' => $rows->sum('impressions') > 0 ? $rows->sum('clicks') / $rows->sum('impressions') : 0,
            // impression-weighted average position
            'position' => $rows->sum('impressions') > 0 ? $rows->sum(fn ($r) => (float) $r->position * $r->impressions) / $rows->sum('impressions') : null,
        ];

        $tracked = $project->keywords()->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();
        $queries = GscQuery::where('project_id', $project->id);

        // Search terms totalled across pages
        $topQueries = (clone $queries)->select('query', DB::raw('SUM(clicks) as clicks'), DB::raw('SUM(impressions) as impressions'),
            DB::raw('SUM(position * impressions) / NULLIF(SUM(impressions), 0) as position'), DB::raw('MIN(id) as id'), DB::raw('COUNT(*) as pages'))
            ->groupBy('query')->orderByDesc('clicks')->orderByDesc('impressions')->limit(50)->get();

        $pages = (clone $queries)->select('page', DB::raw('SUM(clicks) as clicks'), DB::raw('SUM(impressions) as impressions'),
            DB::raw('COUNT(DISTINCT query) as terms'))
            ->groupBy('page')->orderByDesc('clicks')->orderByDesc('impressions')->limit(15)->get();

        // "Almost page 1": seen a lot, ranking 4–20, by impressions
        $opportunities = (clone $queries)->whereBetween('position', [4, 20])->where('impressions', '>=', 20)
            ->orderByDesc('impressions')->limit(25)->get();

        return [
            'hasData' => $daily->isNotEmpty(),
            'daily' => $last->values(),
            'now' => $sum($last),
            'before' => $prev->count() >= 7 ? $sum($prev) : null,
            'topQueries' => $topQueries,
            'pages' => $pages,
            'opportunities' => $opportunities,
            'tracked' => $tracked,
            'queryCount' => (clone $queries)->distinct()->count('query'),
        ];
    }
}
