<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Link;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Worklist\LivePages;
use App\Modules\Plan\Worklist\PlanPages;
use App\Modules\Plan\Worklist\Worklist;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Collection;

/**
 * Redirection, after the Technical Audit: every old address and where it should go. From the crawl (dead
 * addresses your pages still link to, redirects that pass through another redirect) and from Keyword
 * Mapping (pages to merge). Exports the file a shop imports.
 */
class RedirectionHandler extends Worklist
{
    public function __construct(private PlanPages $pages, private KeywordSitemap $sitemap, private LivePages $site) {}

    public function screen(Project $project): array
    {
        return ['intro' => 'Old addresses and where they should send people. Check each target, download the redirect file and import it (Shopify: Content → Menus → URL redirects → Import). Then check here that they work.',
            'groups' => ['dead' => 'Dead address', 'merge' => 'Pages to merge', 'chain' => 'Redirect after redirect', 'fine' => 'Works, but update the links'], 'open' => true, 'live' => 'Check live site', 'redirects' => true];
    }

    protected function build(Project $project, ProjectStep $step, array $items, array $live): array
    {
        $crawl = self::crawl($project);
        if (! $crawl) {
            return [];
        }
        $s5 = $project->steps()->where('key', 'keywords_sitemap')->first();
        $targets = $this->sitemap->sitePages($project, $s5 ? KeywordsSitemapHandler::checks($s5) : []);
        $host = self::host($project->url);
        $rows = collect();

        // Dead addresses: 404 or 410 on this site, crawled or linked to.
        $dead = Link::where('crawl_id', $crawl->id)->where('internal', true)->whereIn('status_code', [404, 410])->toBase()
            ->selectRaw('to_url AS url, COUNT(DISTINCT from_hash) AS sources')->groupBy('to_url')->orderByDesc('sources')->limit(300)->get()
            ->concat($crawl->pages()->whereIn('status_code', [404, 410])->toBase()->get(['url', 'inlinks AS sources']))
            ->filter(fn ($l) => self::host($l->url) === $host)->groupBy(fn ($l) => trim(KeywordSitemap::path($l->url)))->map(fn ($g) => (int) $g->max('sources'));
        foreach ($dead as $path => $sources) {
            $rows->put($path, $this->row($path, 'dead', self::nearest((string) $path, $targets), $items, $live, "The address is dead, and {$sources} page".($sources === 1 ? ' links' : 's link').' to it.'));
        }

        // Pages the team merges into another one (Keyword Mapping).
        $mapping = $project->steps()->where('key', 'keyword_mapping')->first();
        foreach ($mapping ? app(KeywordMappingHandler::class)->rows($mapping) : [] as $m) {
            if ($m['status'] === 'skip' || (collect($m['fields'])->firstWhere('key', 'fix')['value'] ?? null) !== 'merge') {
                continue;
            }
            foreach ($m['others'] as $other) {
                $rows->put($other, $this->row($other, 'merge', $m['id'], $items, $live, "Keyword Mapping merges it into {$m['id']}. Move anything worth keeping there first."));
            }
        }

        // Redirects the crawl met.
        $moved = $crawl->pages()->whereBetween('status_code', [300, 399])->whereNotNull('redirect_to')->limit(500)->get(['url', 'redirect_to', 'inlinks', 'status_code'])
            ->filter(fn ($p) => self::host($p->url) === $host && KeywordSitemap::path($p->url) !== KeywordSitemap::path($p->redirect_to))->keyBy(fn ($p) => KeywordSitemap::path($p->url));
        foreach ($moved as $path => $p) {
            if ($rows->has($path)) {
                continue;
            }
            $to = KeywordSitemap::path($p->redirect_to);
            $end = $to;
            for ($i = 0; $i < 5 && $moved->has($end); $i++) {
                $end = KeywordSitemap::path($moved[$end]->redirect_to);
            }
            $end = $dead->has($end) ? self::nearest($end, $targets) : $end;
            $rows->put($path, $end !== $to
                ? $this->row($path, 'chain', $end, $items, $live, "It goes to {$to}, which is not the end. Send it straight there.")
                : $this->row($path, 'fine', $to, $items, $live, "The redirect works. {$p->inlinks} page".($p->inlinks === 1 ? ' still links' : 's still link').' to the old address: point the links at the new one.', 'ok'));
        }

        return $rows->sortBy(fn ($r) => array_search($r['group'], ['dead', 'merge', 'chain', 'fine'], true))->values()->all();
    }

    private function row(string $from, string $group, ?string $to, array $items, array $live, string $why, string $status = 'todo'): array
    {
        $value = self::value($items, $from, 'to', $to);
        $seen = $live[$from] ?? null;
        $works = $seen && $value !== '' && $seen['goes'] === $value;
        $checks = [self::check($status === 'ok' ? null : false, $why)];
        if ($value === '' && ! $works) {
            $checks[] = self::check(null, 'No page on the site is clearly about the same thing. Pick one, or mark it Not needed.');
        }
        if ($works) {
            array_unshift($checks, self::check(true, 'Checked: it now goes to the right page.'));
        } elseif ($seen && $status !== 'ok') {
            $checks[] = self::check(false, $seen['goes'] ? "Checked: it goes to {$seen['goes']} now." : "Checked: it still answers with an error ({$seen['status']}).");
        }

        return ['id' => $from, 'group' => $group, 'title' => $from, 'sub' => null, 'path' => $from, 'status' => $works ? 'ok' : $status, 'checks' => $checks, 'checked' => $seen['at'] ?? null,
            'fields' => [['key' => 'to', 'label' => 'Send it to', 'type' => 'page', 'suggested' => (string) $to, 'value' => $value]]];
    }

    private static function host(string $url): string
    {
        return preg_replace('/^www\./', '', mb_strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /**
     * The live page of the same kind that shares the most words with an old address (at least half of them).
     * A product without one goes to the collection in its address.
     */
    private static function nearest(string $path, Collection $targets): ?string
    {
        // The same product or article under another folder, such as /collections/x/products/y.
        $same = $targets->keys()->first(fn ($p) => (string) $p !== $path && $p !== '/' && str_ends_with($path, (string) $p));
        if ($same) {
            return (string) $same;
        }
        $words = KeywordSitemap::words(str_replace(['-', '_', '/'], ' ', basename($path)));
        if ($words === []) {
            return null;
        }
        $folder = dirname($path);
        $kind = fn (string $p) => preg_match('~/(products|collections|blogs|pages)/(?!.*/(products|collections)/)~', $p, $m) ? $m[1] : 'other';
        $collection = preg_match('~^(/collections/[^/]+)/products/~', $path, $m) && $targets->has($m[1]) ? $m[1] : null;
        $targets = $targets->filter(fn ($t, $p) => $kind((string) $p) === $kind($path) || ($kind($path) === 'products' && $kind((string) $p) === 'collections'));
        $best = $targets->map(fn ($t, $p) => ['path' => (string) $p, 'same' => count(array_intersect($words, $t['main'])), 'extra' => count(array_diff($t['main'], $words)), 'folder' => dirname((string) $p) === $folder ? 0 : 1])
            ->filter(fn ($t) => $t['path'] !== $path && $t['same'] * 2 >= count($words) && ($t['same'] > 1 || (count($words) === 1 && $t['extra'] <= 1)))
            ->sortBy([fn ($a, $b) => $b['same'] <=> $a['same'], fn ($a, $b) => $a['folder'] <=> $b['folder'], fn ($a, $b) => $a['extra'] <=> $b['extra']])->first();

        return $best['path'] ?? $collection;
    }

    public function look(Project $project, array $rows): array
    {
        $url = fn (string $path) => KeywordService::absoluteUrl($project, implode('/', array_map('rawurlencode', explode('/', $path))));
        $answers = $this->site->open($project, array_map(fn ($r) => $url($r['id']), $rows));
        $out = [];
        foreach ($rows as $r) {
            $a = $answers[$url($r['id'])];
            if ($a['status'] === 0 || in_array($a['status'], [429, 503], true)) {
                continue; // no answer says nothing
            }
            $goes = $a['status'] === 200 && $a['redirect_status'] !== null ? KeywordSitemap::path($a['final_url']) : null;
            $out[$r['id']] = ['at' => now()->toIso8601String(), 'status' => $a['status'], 'goes' => $goes];
        }

        return $out;
    }

    protected function blockers(array $rows): array
    {
        $to = collect($rows)->whereIn('status', ['todo', 'done'])->mapWithKeys(fn ($r) => [$r['id'] => $r['fields'][0]['value']]);
        $empty = $to->filter(fn ($t) => $t === '')->count();
        $loops = $to->filter(fn ($t, $from) => $t === (string) $from || ($to[$t] ?? null) === (string) $from)->keys();

        return array_values(array_filter([
            $empty ? $empty.' old address'.($empty === 1 ? ' has' : 'es have').' no target yet. Pick a page, or mark '.($empty === 1 ? 'it' : 'them').' Not needed.' : null,
            $loops->isNotEmpty() ? $loops->take(3)->implode(', ').' would send people in a circle. Pick another page.' : null,
        ]));
    }
}
