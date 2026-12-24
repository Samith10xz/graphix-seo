<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Services\CrawlStats;
use App\Modules\Keywords\Services\KeywordInsights;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GscDaily;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/** Where the project started, where it is now, and month by month in between. */
class KpiTrackerHandler extends TableStepHandler
{
    public const LIVE = true;
    public const DECIDE = false;

    private const WINDOW = 28;

    public function __construct(private CrawlStats $stats, private KeywordInsights $insights) {}

    public function intro(): string
    {
        return 'The first numbers on record against today. It updates every day and after each crawl, also when the step is approved.';
    }

    public function columns(): array
    {
        return [
            'kpi' => ['Number', 'text'],
            'start' => ['Start', 'text'],
            'now' => ['Now', 'text'],
            'change' => ['Change', 'pill', ['class' => 'trend']],
            'target' => ['Target', 'text', ['edit' => true]],
        ];
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        $rows = [];
        $finished = $project->crawls()->where('status', 'done');
        $first = (clone $finished)->oldest('id')->first();
        $last = (clone $finished)->latest('id')->first();
        $daily = GscDaily::where('project_id', $project->id)->orderBy('date')->get();

        if ($daily->isNotEmpty()) {
            $start = $this->window($daily, Carbon::parse($daily->first()->date));
            $now = $this->window($daily, Carbon::parse($daily->last()->date)->subDays(self::WINDOW - 1));
            $rows[] = $this->row('clicks', 'Google clicks (28 days)', $start['clicks'], $now['clicks']);
            $rows[] = $this->row('impressions', 'Google impressions (28 days)', $start['impressions'], $now['impressions']);
            $rows[] = $this->row('ctr', 'Click rate', $start['ctr'], $now['ctr'], suffix: '%');
            $rows[] = $this->row('position', 'Average Google position', $start['position'], $now['position'], lowerIsBetter: true);
        }
        if ($last) {
            $rows[] = $this->row('seo_score', 'SEO score', $first->seo_score, $last->seo_score);
            $rows[] = $this->row('ai_score', 'AI-readiness score', $first->ai_score, $last->ai_score);
            $rows[] = $this->row('critical', 'Critical issues', $this->stats->severityCounts($first)['critical'], $this->stats->severityCounts($last)['critical'], lowerIsBetter: true);
            $rows[] = $this->row('indexable', 'Pages Google can show', $this->stats->indexability($first)['indexable'], $this->stats->indexability($last)['indexable'], neutral: true);
            $rows[] = $this->row('keywords', 'Keywords well placed', $this->wellPlaced($project, $first), $this->wellPlaced($project, $last));
        }
        if ($rows === []) {
            return StepResult::needs('No numbers yet. They appear after the first crawl, or when Search Console is connected.');
        }

        return new StepResult($rows,
            notice: $daily->isEmpty() ? 'Connect Search Console to add clicks, impressions and positions.' : null,
            extra: [
                'started' => array_filter([
                    'search' => $daily->first()?->date,
                    'crawl' => $first?->finished_at?->toDateString(),
                ]),
                'months' => $this->months($project, $daily),
            ]);
    }

    /** @return array{clicks:int, impressions:int, ctr:?float, position:?float} */
    private function window(Collection $daily, Carbon $from): array
    {
        return self::totals($daily->whereBetween('date', [$from->toDateString(), $from->copy()->addDays(self::WINDOW - 1)->toDateString()]));
    }

    private static function totals(Collection $days): array
    {
        $impressions = (int) $days->sum('impressions');
        $clicks = (int) $days->sum('clicks');

        return [
            'clicks' => $clicks,
            'impressions' => $impressions,
            'ctr' => $impressions ? round($clicks / $impressions * 100, 1) : null,
            'position' => $impressions ? round($days->sum(fn ($d) => $d->position * $d->impressions) / $impressions, 1) : null,
        ];
    }

    private function wellPlaced(Project $project, Crawl $crawl): int
    {
        return $this->insights->usageByKeyword($project, $crawl)
            ->filter(fn ($rows) => $this->insights->bestScore($rows) >= KeywordInsights::WELL_PLACED)->count();
    }

    private function row(string $key, string $label, int|float|null $start, int|float|null $now, bool $lowerIsBetter = false, bool $neutral = false, string $suffix = ''): array
    {
        $show = fn ($n) => $n === null ? '—' : (is_float($n) ? number_format($n, 1) : number_format($n)).$suffix;
        $diff = $start === null || $now === null ? null : round($now - $start, 1);

        return ['key' => $key, 'data' => [
            'kpi' => $label, 'start' => $show($start), 'now' => $show($now),
            'change' => match (true) {
                $diff === null => '—',
                $diff == 0 => 'No change',
                default => ($diff > 0 ? '+' : '−').$show(is_float($now) ? abs($diff) : (int) abs($diff)),
            },
            'trend' => $diff === null || $diff == 0 || $neutral ? 'neutral' : (($diff > 0) !== $lowerIsBetter ? 'ok' : 'crit'),
        ]];
    }

    /** The last six calendar months. @return list<array> */
    private function months(Project $project, Collection $daily): array
    {
        $byMonth = $daily->groupBy(fn ($d) => substr($d->date, 0, 7));
        $crawls = $project->crawls()->where('status', 'done')->whereNotNull('finished_at')->orderBy('id')->get(['id', 'seo_score', 'ai_score', 'finished_at'])
            ->keyBy(fn ($c) => $c->finished_at->format('Y-m')); // the last crawl of a month wins

        return $byMonth->keys()->merge($crawls->keys())->unique()->sort()->take(-6)
            ->map(fn ($m) => ['month' => $m, 'seo_score' => $crawls->get($m)?->seo_score, 'ai_score' => $crawls->get($m)?->ai_score]
                + ($byMonth->has($m) ? self::totals($byMonth[$m]) : ['clicks' => null, 'impressions' => null, 'ctr' => null, 'position' => null]))
            ->values()->all();
    }

    public function cleanEdit(Project $project, string $column, string $value): string
    {
        if (mb_strlen($value) > 60) {
            throw new InvalidArgumentException('Keep the target short, for example 1,000 or 3%.');
        }

        return $value;
    }
}
