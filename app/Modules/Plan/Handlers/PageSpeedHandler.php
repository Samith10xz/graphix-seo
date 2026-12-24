<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Services\PageSpeedClient;
use App\Modules\Plan\Support\SiteData;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;

/** Google's speed test for the home page and the pages that matter most. */
class PageSpeedHandler extends TableStepHandler
{
    public const REFRESH_AFTER_CRAWL = false; // each test takes Google up to a minute
    private const PAGES = 5;

    public function __construct(private SiteData $site, private PageSpeedClient $speed) {}

    public function intro(): string
    {
        return 'Google PageSpeed for the home page and up to four key pages. Scores run from 0 to 100; 90 or more is good. Press Refresh data to test again after changes.';
    }

    public function columns(): array
    {
        $rating = ['class_suffix' => '_rating'];

        return [
            'url' => ['Page', 'url'],
            'mobile' => ['Mobile score', 'pill', $rating],
            'desktop' => ['Desktop score', 'pill', $rating],
            'lcp' => ['Main content shows (LCP)', 'pill', $rating],
            'inp' => ['Reacts to taps (INP)', 'pill', $rating],
            'cls' => ['Layout moves (CLS)', 'pill', $rating],
            'source' => ['Measured with', 'text'],
            'fix' => ['Biggest savings first', 'long', ['edit' => true]],
        ];
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        if (! $this->speed->configured()) {
            return StepResult::needs('Google needs a free API key for speed tests. Create one in Google Cloud (PageSpeed Insights API) and add it on the server as PAGESPEED_API_KEY.');
        }

        $urls = $this->pages($project);
        [$results, $errors] = $this->speed->test($urls);

        $rows = [];
        foreach ($urls as $url) {
            $m = $results[$url]['mobile'] ?? null;
            $d = $results[$url]['desktop'] ?? null;
            if (! $m && ! $d) {
                continue;
            }
            $vitals = $m ?? $d;
            $rows[] = ['key' => $url, 'data' => [
                'url' => $url,
                'mobile' => $m['score'] ?? null, 'mobile_rating' => self::rate($m['score'] ?? null, 90, 50, true),
                'desktop' => $d['score'] ?? null, 'desktop_rating' => self::rate($d['score'] ?? null, 90, 50, true),
                'lcp' => isset($vitals['lcp']) ? number_format($vitals['lcp'] / 1000, 1).' s' : null, 'lcp_rating' => self::rate($vitals['lcp'] ?? null, 2500, 4000),
                'inp' => isset($vitals['inp']) ? $vitals['inp'].' ms' : null, 'inp_rating' => self::rate($vitals['inp'] ?? null, 200, 500),
                'cls' => isset($vitals['cls']) ? number_format($vitals['cls'], 2) : null, 'cls_rating' => self::rate($vitals['cls'] ?? null, 0.1, 0.25),
                'source' => $vitals['field'] ? 'Real visitors' : 'Lab test',
                'fix' => implode("\n", $vitals['fixes']),
            ]];
        }
        if ($rows === []) {
            return StepResult::needs('Google could not test the pages: '.($errors[0] ?? 'no answer').'. Try Refresh data later.');
        }

        return new StepResult($rows, notice: $errors ? count($errors).' of '.(count($urls) * 2).' tests failed: '.$errors[0].'. Press Refresh data to try again.' : null);
    }

    /** Home page, then keyword target pages, then pages with most clicks or links. @return list<string> */
    private function pages(Project $project): array
    {
        $urls = [rtrim($project->url, '/').'/'];
        $crawl = $this->site->crawl($project);
        if ($crawl) {
            $live = $this->site->livePages($crawl)->orderByDesc('inlinks')->get(['id', 'url', 'url_hash'])
                ->reject(fn ($p) => SiteData::isUtility($p->url) || SiteData::isHome($p->url))->keyBy('url_hash');
            $search = $this->site->searchByPage($project);
            uasort($search, fn ($a, $b) => $b['clicks'] <=> $a['clicks']);
            $hashes = $project->keywords()->whereNotNull('target_url')->pluck('target_url')
                ->map(fn ($u) => Page::hashUrl(KeywordService::crawledUrl($project, $u)))
                ->merge(array_keys(array_filter($search, fn ($s) => $s['clicks'] > 0)))->merge($live->keys())->unique();
            foreach ($hashes as $hash) {
                if ($live->has($hash)) {
                    $urls[] = $live[$hash]->url;
                }
                if (count($urls) >= self::PAGES) {
                    break;
                }
            }
        }

        return $urls;
    }

    /** Google's published limits for good / needs improvement / poor. */
    private static function rate(int|float|null $v, float $good, float $poor, bool $higherIsBetter = false): string
    {
        return match (true) {
            $v === null => 'neutral',
            $higherIsBetter ? $v >= $good : $v <= $good => 'ok',
            $higherIsBetter ? $v >= $poor : $v <= $poor => 'warn',
            default => 'crit',
        };
    }

    public function task(StepRow $row): ?array
    {
        $worst = array_intersect(['crit', 'warn'], array_map(fn ($k) => $row->data[$k.'_rating'] ?? 'neutral', ['mobile', 'desktop', 'lcp', 'inp', 'cls']));

        return $worst ? ['title' => 'Make this page faster', 'detail' => $row->value('fix'), 'url' => $row->data['url'], 'check' => null] : null;
    }
}
