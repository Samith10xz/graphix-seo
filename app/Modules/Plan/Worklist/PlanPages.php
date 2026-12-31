<?php

namespace App\Modules\Plan\Worklist;

use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Keywords\Services\KeywordUsageAnalyzer;
use App\Modules\Plan\Handlers\KeywordsSitemapHandler;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Collection;

/** The pages the plan works on: the Step 5 sitemap without what was left out, each with its keywords and crawled page. */
class PlanPages
{
    public function __construct(private KeywordSitemap $sitemap) {}

    /** @return Collection<string, array<string,mixed>> path => path, url, action, exists, type, volume, primary, keywords, page */
    public function all(Project $project): Collection
    {
        $step = $project->steps()->where('key', 'keywords_sitemap')->first();
        if (! $step) {
            return collect();
        }
        $rows = $this->sitemap->rows($project, KeywordsSitemapHandler::choices($step), $this->sitemap->sitePages($project, KeywordsSitemapHandler::checks($step)));
        $mapping = $project->steps()->where('key', 'keyword_mapping')->first();
        $primary = collect($mapping?->data['items'] ?? [])->reject(fn ($i) => ! empty($i['auto']) && ! $mapping->isApproved())->map(fn ($i) => $i['values']['primary'] ?? null);

        $pages = collect($rows)->where('action', '!=', 'skip')->groupBy('path')->map(function (Collection $clusters, $path) use ($project, $primary) {
            $keywords = $clusters->flatMap(fn ($c) => $c['keywords'])->sortByDesc(fn ($k) => $k['volume'] ?? -1)->values();
            $head = self::head((string) $path, $keywords->pluck('keyword'), $clusters->first()['keywords'][0]['keyword']);
            $chosen = $primary->get($path);

            return [
                'path' => (string) $path, 'url' => KeywordService::absoluteUrl($project, (string) $path),
                'action' => $clusters->contains('action', 'keep') ? 'keep' : $clusters->first()['action'],
                'exists' => $clusters->first()['exists'], 'type' => $clusters->first()['type'], 'volume' => (int) $clusters->sum('volume'),
                'suggested' => $head, 'primary' => $chosen && $keywords->contains('keyword', $chosen) ? $chosen : $head,
                'keywords' => $keywords->all(), 'page' => null,
            ];
        })->sortByDesc('volume');

        $crawled = Worklist::crawl($project)?->pages()->where('status_code', 200)
            ->whereIn('url_hash', $pages->map(fn ($p) => Page::hashUrl($p['url']))->values())->get()->keyBy('url_hash');

        return $pages->map(fn ($p) => ['page' => $crawled?->get(Page::hashUrl($p['url']))] + $p);
    }

    /** The keyword the page is named after; else the biggest one its address covers; else the biggest cluster's biggest. */
    private static function head(string $path, Collection $keywords, string $biggest): string
    {
        $name = KeywordSitemap::words(str_replace(['-', '_'], ' ', basename($path)));
        $words = $keywords->mapWithKeys(fn ($k) => [$k => KeywordSitemap::words($k)])->filter();
        $same = $words->filter(fn ($w) => count($w) === count($name) && array_diff($w, $name) === [])->keys()->first();

        return (string) ($same ?? (array_diff(KeywordSitemap::words($biggest), $name) === [] ? $biggest : $words->filter(fn ($w) => count($w) > 1 && array_diff($w, $name) === [])->keys()->first() ?? $biggest));
    }

    /** True when the text holds every word that matters of the keyword, in any order or form. */
    public static function mentions(?string $text, string $keyword): bool
    {
        return KeywordUsageAnalyzer::mentions($text, $keyword);
    }
}
