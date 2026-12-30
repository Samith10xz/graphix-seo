<?php

namespace App\Modules\Keywords\Services;

use App\Modules\Keywords\Models\RankCheck;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Plan step 5: one page for every Step 4 cluster. The list is worked out from the clusters each time it
 * is read, so it always matches Step 4; only the team's own choices are stored (step data "choices",
 * keyed by cluster name).
 *
 * The suggestion for a cluster:
 *   keep      a page already on Google's page 1 for it
 *   improve   the site's page for it ranks lower, or a page is about it but does not rank
 *   build     nothing on the site answers it, and the site does sell or write about the subject
 *   skip      left out: a search for another brand, or a subject the crawl found nowhere on the site
 */
class KeywordSitemap
{
    public const ACTIONS = ['build' => 'Build', 'improve' => 'Improve', 'keep' => 'Keep', 'skip' => 'Left out'];

    public const TYPES = ['home' => 'Home', 'category' => 'Collections', 'product' => 'Products', 'article' => 'Guides and blog', 'page' => 'Other pages'];

    /** Words that say nothing about a page's subject. */
    private const STOP = ['a', 'an', 'and', 'at', 'do', 'does', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'my', 'of', 'on', 'or', 'should',
        'the', 'to', 'vs', 'versus', 'under', 'what', 'when', 'where', 'which', 'with', 'you', 'your', 'uk', 'online', 'near', 'best', 'better', 'new', 'top', 'idea', 'guide'];

    /** @return list<array<string,mixed>> one row per cluster, biggest first */
    public function rows(Project $project, array $choices = [], ?Collection $pages = null): array
    {
        $keywords = $project->keywords()->targeting()->whereNotNull('cluster')->where('cluster', '!=', '')->get();
        $top = RankCheck::whereIn('keyword_id', $keywords->pluck('id'))->whereNotNull('top_results')
            ->orderByDesc('checked_on')->get(['keyword_id', 'top_results'])->unique('keyword_id')->keyBy('keyword_id');
        $pages ??= $this->sitePages($project);
        $style = $this->urlStyle($pages);

        return $keywords->groupBy('cluster')->map(function (Collection $ks, $name) use ($top, $pages, $style, $choices) {
            $ks = $ks->sortBy([fn ($a, $b) => ($b->volume ?? -1) <=> ($a->volume ?? -1), fn ($a, $b) => $a->id <=> $b->id])->values();
            $head = $ks->first();
            $google = PageTypes::dominant($top->get($head->id)?->top_results ?? [], $head->intent === 'navigational')['type'];
            $s = $this->suggest($ks, $google, $pages, $style);
            $choice = $choices[(string) $name] ?? [];
            $action = $choice['action'] ?? $s['action'];
            $path = $choice['path'] ?? $s['path'];
            $page = $pages->get($path);
            $action = $action === 'build' && $page ? 'improve' : $action; // written since: the page is there now

            return [
                'cluster' => (string) $name, 'action' => $action, 'path' => $path,
                'exists' => $page !== null, 'title' => $page['title'] ?? null, 'type' => $this->sectionOf($path),
                'reason' => $s['reason'], 'edited' => $choice !== [] && empty($choice['auto']),
                'suggested' => ['action' => $s['action'], 'path' => $s['path']],
                'new_path' => $this->newPath($head->keyword, $google, $style),
                'google' => $google, 'volume' => (int) $ks->sum('volume'),
                'difficulty' => $ks->whereNotNull('difficulty')->count() ? (int) round($ks->whereNotNull('difficulty')->avg('difficulty')) : null,
                'keywords' => $ks->map(fn ($k) => ['id' => $k->id, 'keyword' => $k->keyword, 'volume' => $k->volume, 'position' => $k->position,
                    'ranking' => $k->ranking_url ? self::path($k->ranking_url) : null, 'intent' => $k->intent])->all(),
            ];
        })->sortByDesc('volume')->values()->all();
    }

    /**
     * Live, indexable pages of the latest finished crawl: path => title, words, type, plus the ones
     * SitemapCheck found live since then.
     *
     * @param  array<string, array<string,mixed>>  $checks  SitemapCheck results by path
     */
    public function sitePages(Project $project, array $checks = []): Collection
    {
        $crawl = $project->crawls()->where('status', 'done')->latest('id')->first();
        if (! $crawl) {
            return collect();
        }

        $pages = $crawl->pages()->where('status_code', 200)->where('indexable', true)
            ->orderByDesc('inlinks')->get(['url', 'canonical', 'title', 'h1', 'inlinks'])
            ->reject(fn ($p) => parse_url($p->url, PHP_URL_QUERY) // filters, page 2, variants
                || ($p->canonical && self::path($p->canonical) !== self::path($p->url))
                || preg_match('~/(cart|account|search|login|checkout|policies|tagged|tag|author)(/|$)~', self::path($p->url)))
            ->mapWithKeys(fn ($p) => [self::path($p->url) => [
                ...$this->describePage(self::path($p->url), (string) $p->title, implode(' ', (array) $p->h1)), 'inlinks' => (int) $p->inlinks,
            ]]);

        foreach ($checks as $path => $check) {
            if ($check['live'] && ! $pages->has($path)) {
                $pages->put($path, $this->describePage($path, (string) $check['title'], (string) $check['h1']) + ['inlinks' => 0]);
            }
        }

        return $pages;
    }

    private function describePage(string $path, string $title, string $h1): array
    {
        $name = str_replace(['/', '-', '_'], ' ', basename($path));

        return ['title' => $title ?: $path, 'type' => $this->typeOf($path), 'main' => self::words("{$h1} {$name}"), 'words' => self::words("{$h1} {$title} {$name}")];
    }

    /** @return array{action:string, path:string, reason:string} */
    private function suggest(Collection $ks, ?string $google, Collection $pages, array $style): array
    {
        $head = $ks->first();
        $new = $this->newPath($head->keyword, $google, $style);
        $ranked = $ks->filter(fn ($k) => $k->position !== null && $k->ranking_url)->sortBy('position')->values();
        $own = $ranked->first(fn ($k) => $pages->has(self::path($k->ranking_url)));
        $match = $this->matchingPage(self::words($head->keyword), $google, $pages, $style);

        if ($own && $own->position <= 10) {
            $also = $match && $match !== self::path($own->ranking_url) ? " {$this->short($match)} is about it too: link the two, or pick one." : '';

            return ['action' => 'keep', 'path' => self::path($own->ranking_url), 'reason' => "Already #{$own->position} in Google for “{$own->keyword}”.".$also];
        }
        if ($own && ! $match && self::path($own->ranking_url) === '/') {
            return ['action' => 'skip', 'path' => $new, 'reason' => "Only the home page ranks (#{$own->position}): often a sign of another brand's name."];
        }
        $fits = $own && ($google === null || PageTypes::fits($this->typeOf(self::path($own->ranking_url)), $google));
        // A page that is about the search beats one that ranks far down for a side keyword.
        if ($own && (! $match || ($fits && ($own->position <= 20 || $own->is($head))))) {
            return ['action' => 'improve', 'path' => self::path($own->ranking_url),
                'reason' => "Best position is #{$own->position}.".($fits ? '' : ' Google mostly ranks '.self::plural($google).' for this search.')];
        }
        if ($match) {
            return ['action' => 'improve', 'path' => $match, 'reason' => $own
                ? "This page is about it, but {$this->short($own->ranking_url)} ranks instead (#{$own->position})."
                : 'This page is about it, but is not in the top 100 yet.'];
        }
        if ($head->intent === 'navigational') {
            return ['action' => 'skip', 'path' => $new, 'reason' => 'People searching this want another brand or shop.'];
        }
        if ($missing = $this->unknownWords($head->keyword, $google, $pages)) {
            return ['action' => 'skip', 'path' => $new, 'reason' => ($google === 'article' ? 'No page' : 'No shop page').' on the site mentions “'.implode('”, “', $missing).'”.'];
        }

        return ['action' => 'build', 'path' => $new, 'reason' => 'No page answers this yet.'.($google ? ' Google ranks '.self::plural($google).'.' : '')];
    }

    /** The page whose heading or address holds every word of the search and the fewest others. */
    private function matchingPage(array $words, ?string $google, Collection $pages, array $style): ?string
    {
        if ($words === []) {
            return null;
        }

        $find = fn (Collection $in, string $field) => $in
            ->filter(fn ($p) => array_diff($words, $p[$field]) === [])
            ->map(fn ($p, $path) => ['path' => $path, 'rank' => [
                $p['type'] === 'category' && ! str_starts_with($path, $style['category']) ? 1 : 0, // a size guide is no shop page
                count(array_diff($words, $p['main'])), count(array_diff($p['main'], $words)), -$p['inlinks'],
            ]])
            ->sortBy('rank')->first()['path'] ?? null;

        return $find($pages->filter(fn ($p) => $google === null || PageTypes::fits($p['type'], $google)), 'words')
            ?? $find($pages->where('type', '!=', 'article'), 'main'); // a product named after the search, whatever Google ranks
    }

    /**
     * Words of the search the site never uses. A shop search is held against the shop pages alone: a blog
     * post that mentions prams does not mean the shop sells them.
     *
     * @return list<string> as typed in the search
     */
    private function unknownWords(string $keyword, ?string $google, Collection $pages): array
    {
        $known = ($google === 'article' ? $pages : $pages->where('type', '!=', 'article'))->pluck('words')->flatten()->unique()->all();
        if ($known === []) {
            return [];
        }

        return array_values(array_filter(preg_split('/\s+/', mb_strtolower($keyword)), fn ($w) => array_diff(self::words($w), $known) !== []));
    }

    /** Where this site keeps its collections and guides, e.g. /collections/ and /blogs/news/. */
    private function urlStyle(Collection $pages): array
    {
        $prefix = fn (string $type, string $default) => $pages->filter(fn ($p, $path) => $p['type'] === $type && substr_count($path, '/') > 1)
            ->keys()->countBy(fn ($path) => Str::beforeLast($path, '/').'/')->sortDesc()->keys()->first() ?? $default;

        return ['category' => $prefix('category', '/'), 'article' => $prefix('article', '/blog/')];
    }

    private function newPath(string $keyword, ?string $google, array $style): string
    {
        return ($google === 'article' || $google === 'forum' || $google === 'video' ? $style['article'] : $style['category']).(Str::slug(preg_replace('/\s+uk$/i', '', $keyword)) ?: 'new-page');
    }

    private function typeOf(string $path): string
    {
        $type = PageTypes::classify('https://site.example'.$path);

        return isset(self::TYPES[$type]) ? $type : 'article';
    }

    /** The column a page sits in on the sitemap: its type, with information pages apart from the shop's. */
    private function sectionOf(string $path): string
    {
        return preg_match('~^/pages?/~', $path) ? 'page' : $this->typeOf($path);
    }

    /** "https://www.site.com/a/b/?x=1" and "a/b/" both become "/a/b". */
    public static function path(string $url): string
    {
        $path = parse_url(trim($url), PHP_URL_PATH);

        return '/'.trim(rawurldecode((string) $path), '/');
    }

    /** @return list<string> the words that carry meaning, in one form ("clothing" and "clothes" are the same) */
    public static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', str_replace(["'", '’'], '', mb_strtolower($text)), -1, PREG_SPLIT_NO_EMPTY);
        $same = ['clothing' => 'clothe', 'clothes' => 'clothe', 'babies' => 'baby', 'children' => 'kid', 'childrens' => 'kid', 'child' => 'kid', 'infant' => 'baby', 'infants' => 'baby', 'sleeping' => 'sleep'];

        return array_values(array_unique(array_diff(array_map(fn ($w) => $same[$w] ?? Str::singular($w), $words), self::STOP)));
    }

    private static function plural(?string $type): string
    {
        return ['category' => 'shop category pages', 'product' => 'product pages', 'article' => 'blogs and guides', 'home' => 'home pages', 'forum' => 'forums', 'video' => 'videos'][$type] ?? 'other pages';
    }

    private function short(string $url): string
    {
        return Str::limit(self::path($url), 60);
    }
}
