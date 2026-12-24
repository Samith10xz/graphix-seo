<?php

namespace App\Modules\Plan\Support;

use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Page;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GscQuery;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Shared reads over the latest crawl and Search Console for the step handlers. */
class SiteData
{
    public const NO_CRAWL = 'This step needs a finished crawl. It fills in by itself when the crawl is done.';

    public function crawl(Project $project): ?Crawl
    {
        return $project->crawls()->where('status', 'done')->latest('id')->first();
    }

    /** Pages Google can show: status 200, indexable, not pointing to another page as the original. */
    public function livePages(Crawl $crawl): HasMany
    {
        return $crawl->pages()->where('status_code', 200)->where('indexable', true)
            ->whereDoesntHave('issues', fn ($q) => $q->where('code', 'canonical_other'));
    }

    /**
     * Search Console totals per page for the last 28 days, keyed by Page::hashUrl().
     *
     * @return array<string, array{url:string, clicks:int, impressions:int, position:?float}>
     */
    public function searchByPage(Project $project): array
    {
        $out = [];
        $rows = GscQuery::where('project_id', $project->id)->toBase()
            ->selectRaw('page, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(position * impressions) AS weighted')
            ->groupBy('page')->get();
        foreach ($rows as $r) {
            $hash = Page::hashUrl(explode('#', $r->page, 2)[0]);
            $o = $out[$hash] ?? ['url' => explode('#', $r->page, 2)[0], 'clicks' => 0, 'impressions' => 0, 'weighted' => 0.0];
            $o['clicks'] += (int) $r->clicks;
            $o['impressions'] += (int) $r->impressions;
            $o['weighted'] += (float) $r->weighted;
            $out[$hash] = $o;
        }

        return array_map(fn ($o) => [
            'url' => $o['url'], 'clicks' => $o['clicks'], 'impressions' => $o['impressions'],
            'position' => $o['impressions'] > 0 ? round($o['weighted'] / $o['impressions'], 1) : null,
        ], $out);
    }

    /** Archives, cart, login and similar pages, which no one writes content for. */
    public static function isUtility(string $url): bool
    {
        return (bool) preg_match(PageAnalyzer::UTILITY_PATH_RE, (string) parse_url($url, PHP_URL_PATH));
    }

    public static function isHome(string $url): bool
    {
        return trim((string) parse_url($url, PHP_URL_PATH), '/') === '' && ! parse_url($url, PHP_URL_QUERY);
    }

    /** A page's short name: its H1, else its title without the "| Brand" part. */
    public static function pageName(Page $page): string
    {
        $h1 = trim((string) (($page->h1 ?? [])[0] ?? ''));

        return $h1 !== '' ? $h1 : trim(preg_split('/\s+[|–—-]\s+/u', (string) $page->title)[0] ?? '');
    }
}
