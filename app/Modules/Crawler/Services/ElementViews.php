<?php

namespace App\Modules\Crawler\Services;

use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Page;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Crawl Explorer "views": the crawl seen one element at a time (titles, headings,
 * images, canonicals …), each with its own columns and filters, like the tabs of a
 * desktop crawler. Rows are built once per finished crawl and cached.
 *
 * A row: ['id' => page id or null, 'url' => …, 'cells' => [column => text],
 *         'tones' => [column => ok|warn|crit], 'tags' => [filter keys it matches]].
 * Links are the exception: there can be far more of them, so they are queried in SQL.
 */
class ElementViews
{
    public const VIEWS = [
        'codes' => 'Response codes',
        'titles' => 'Titles',
        'descriptions' => 'Meta descriptions',
        'headings' => 'Headings',
        'images' => 'Images',
        'canonicals' => 'Canonicals',
        'links' => 'Links',
        'schema' => 'Structured data',
        'custom' => 'Custom search',
    ];

    public const TITLE_MAX = 60;
    public const TITLE_MIN = 30;
    public const DESC_MAX = 160;
    public const DESC_MIN = 70;
    public const SLOW_MS = 2000;

    /** @return array{columns: array<string,string>, filters: array<string,string>, rows: list<array>} */
    public function build(Crawl $crawl, string $view, array $rules = []): array
    {
        $make = fn () => match ($view) {
            'codes' => $this->codes($crawl),
            'titles' => $this->texts($crawl, 'title', self::TITLE_MIN, self::TITLE_MAX),
            'descriptions' => $this->texts($crawl, 'meta_description', self::DESC_MIN, self::DESC_MAX),
            'headings' => $this->headings($crawl),
            'images' => $this->images($crawl),
            'canonicals' => $this->canonicals($crawl),
            'schema' => $this->schema($crawl),
            'custom' => $this->custom($crawl, $rules),
            default => throw new \InvalidArgumentException("Unknown view {$view}"),
        };

        // A finished crawl never changes, so its views can be kept for a while.
        return $crawl->status === 'done' && $view !== 'custom'
            ? Cache::remember("explorer:{$crawl->id}:{$view}:v2", now()->addMinutes(30), $make)
            : $make();
    }

    /** Apply a filter and a search, count every filter, then sort. */
    public static function select(array $built, string $filter, string $search, ?string $sort, string $dir): array
    {
        $counts = ['all' => count($built['rows'])];
        foreach ($built['rows'] as $row) {
            foreach ($row['tags'] as $t) {
                $counts[$t] = ($counts[$t] ?? 0) + 1;
            }
        }
        $rows = array_values(array_filter($built['rows'], fn ($r) => ($filter === 'all' || in_array($filter, $r['tags'], true))
            && ($search === '' || stripos($r['url'].' '.implode(' ', array_map('strval', $r['cells'])), $search) !== false)));
        if ($sort && array_key_exists($sort, $built['columns'])) {
            usort($rows, function ($a, $b) use ($sort, $dir) {
                $x = $a['cells'][$sort] ?? null;
                $y = $b['cells'][$sort] ?? null;
                $c = is_numeric($x) && is_numeric($y) ? $x <=> $y : strnatcasecmp((string) $x, (string) $y);

                return $dir === 'desc' ? -$c : $c;
            });
        }

        return ['rows' => $rows, 'counts' => $counts];
    }

    // ── Views ────────────────────────────────────────────────────────────

    private function codes(Crawl $crawl): array
    {
        $rows = [];
        foreach ($crawl->pages()->get(['id', 'url', 'status_code', 'redirect_to', 'inlinks', 'depth', 'load_ms']) as $p) {
            $s = $p->status_code;
            $class = $s === null ? 'none' : ((int) floor($s / 100)).'xx';
            $tags = [$class];
            if ($p->load_ms > self::SLOW_MS) {
                $tags[] = 'slow';
            }
            $rows[] = ['id' => $p->id, 'url' => $p->url, 'tags' => $tags,
                'cells' => ['status' => $s, 'redirect_to' => $p->redirect_to, 'inlinks' => $p->inlinks, 'depth' => $p->depth, 'load_ms' => $p->load_ms],
                'tones' => ['status' => $s >= 400 ? 'crit' : ($s >= 300 ? 'warn' : 'ok'), 'load_ms' => $p->load_ms > self::SLOW_MS ? 'warn' : null]];
        }

        return ['columns' => ['status' => 'Status', 'redirect_to' => 'Redirects to', 'inlinks' => 'Inlinks', 'depth' => 'Depth', 'load_ms' => 'Response ms'],
            'filters' => ['2xx' => '2xx OK', '3xx' => '3xx Redirect', '4xx' => '4xx Client error', '5xx' => '5xx Server error', 'none' => 'No response', 'slow' => 'Slow (over 2s)'],
            'rows' => $rows];
    }

    /** Titles and meta descriptions share one shape. */
    private function texts(Crawl $crawl, string $column, int $min, int $max): array
    {
        $pages = $this->htmlPages($crawl, ['id', 'url', $column, 'h1', 'indexable', 'canonical']);
        $dupes = $pages->filter(fn ($p) => self::countsForDuplicates($p))->groupBy(fn ($p) => mb_strtolower(trim((string) $p->{$column})))->map->count();
        $rows = [];
        foreach ($pages as $p) {
            $text = trim((string) $p->{$column});
            $len = mb_strlen($text);
            $dup = $text === '' || ! self::countsForDuplicates($p) ? 0 : ($dupes[mb_strtolower($text)] ?? 0);
            $tags = [];
            if ($text === '') {
                $tags[] = 'missing';
            } else {
                if ($dup > 1) {
                    $tags[] = 'duplicate';
                }
                if ($len > $max) {
                    $tags[] = 'too_long';
                }
                if ($len < $min) {
                    $tags[] = 'too_short';
                }
                if ($column === 'title' && mb_strtolower($text) === mb_strtolower(trim((string) (($p->h1 ?? [])[0] ?? '')))) {
                    $tags[] = 'same_as_h1';
                }
            }
            $rows[] = ['id' => $p->id, 'url' => $p->url, 'tags' => $tags,
                'cells' => ['text' => $text ?: null, 'length' => $len, 'duplicates' => $dup > 1 ? $dup : null],
                'tones' => ['length' => $text === '' ? 'crit' : ($len > $max || $len < $min ? 'warn' : null), 'duplicates' => $dup > 1 ? 'warn' : null]];
        }
        $label = $column === 'title' ? 'Title' : 'Meta description';
        $filters = ['missing' => 'Missing', 'duplicate' => 'Duplicate', 'too_long' => "Over {$max} characters", 'too_short' => "Under {$min} characters"];
        if ($column === 'title') {
            $filters['same_as_h1'] = 'Same as H1';
        }

        return ['columns' => ['text' => $label, 'length' => 'Characters', 'duplicates' => 'Used on'], 'filters' => $filters, 'rows' => $rows];
    }

    private function headings(Crawl $crawl): array
    {
        $pages = $this->htmlPages($crawl, ['id', 'url', 'h1', 'headings', 'indexable', 'canonical']);
        $dupes = $pages->filter(fn ($p) => self::countsForDuplicates($p))->map(fn ($p) => mb_strtolower(trim((string) (($p->h1 ?? [])[0] ?? ''))))->filter()->countBy();
        $rows = [];
        foreach ($pages as $p) {
            $h1 = array_values(array_filter(array_map('trim', $p->h1 ?? []), 'strlen'));
            $h2 = array_values(array_filter($p->headings ?? [], fn ($h) => ($h['level'] ?? 0) === 2));
            $first = $h1[0] ?? '';
            $tags = [];
            if (! $h1) {
                $tags[] = 'h1_missing';
            }
            if (count($h1) > 1) {
                $tags[] = 'h1_multiple';
            }
            if ($first !== '' && self::countsForDuplicates($p) && ($dupes[mb_strtolower($first)] ?? 0) > 1) {
                $tags[] = 'h1_duplicate';
            }
            if (mb_strlen($first) > 70) {
                $tags[] = 'h1_long';
            }
            if (! $h2) {
                $tags[] = 'no_h2';
            }
            $rows[] = ['id' => $p->id, 'url' => $p->url, 'tags' => $tags,
                'cells' => ['h1' => $first ?: null, 'h1_count' => count($h1), 'h2' => $h2[0]['text'] ?? null, 'h2_count' => count($h2)],
                'tones' => ['h1_count' => count($h1) === 1 ? null : (count($h1) === 0 ? 'crit' : 'warn'), 'h2_count' => $h2 ? null : 'warn']];
        }

        return ['columns' => ['h1' => 'First H1', 'h1_count' => 'H1s', 'h2' => 'First H2', 'h2_count' => 'H2s'],
            'filters' => ['h1_missing' => 'H1 missing', 'h1_multiple' => 'Multiple H1', 'h1_duplicate' => 'Duplicate H1', 'h1_long' => 'H1 over 70 characters', 'no_h2' => 'No H2'],
            'rows' => $rows];
    }

    /** One row per image address, with how many pages use it. */
    private function images(Crawl $crawl): array
    {
        $images = [];
        foreach ($this->htmlPages($crawl, ['id', 'url', 'images']) as $p) {
            foreach ($p->images ?? [] as $img) {
                $src = trim((string) ($img['src'] ?? ''));
                if ($src === '' || str_starts_with($src, 'data:')) {
                    continue;
                }
                $alt = $img['alt'] ?? null;
                $i = $images[$src] ?? ['pages' => 0, 'page_id' => $p->id, 'page' => $p->url, 'alt' => null, 'missing' => 0];
                $i['pages']++;
                if ($alt === null || trim((string) $alt) === '') {
                    $i['missing']++;
                } elseif ($i['alt'] === null) {
                    $i['alt'] = trim((string) $alt);
                }
                $images[$src] = $i;
            }
        }
        $rows = [];
        foreach ($images as $src => $i) {
            $tags = [];
            if ($i['missing'] > 0) {
                $tags[] = 'missing_alt';
            }
            if ($i['alt'] !== null && mb_strlen($i['alt']) > 100) {
                $tags[] = 'alt_long';
            }
            $rows[] = ['id' => $i['page_id'], 'url' => $src, 'tags' => $tags,
                'cells' => ['alt' => $i['alt'], 'pages' => $i['pages'], 'missing' => $i['missing'] ?: null, 'example' => $i['page']],
                'tones' => ['missing' => $i['missing'] ? 'crit' : null]];
        }

        return ['columns' => ['alt' => 'Alt text', 'pages' => 'On pages', 'missing' => 'Pages without alt', 'example' => 'Example page'],
            'filters' => ['missing_alt' => 'Missing alt text', 'alt_long' => 'Alt over 100 characters'],
            'rows' => $rows];
    }

    private function canonicals(Crawl $crawl): array
    {
        $status = $crawl->pages()->pluck('status_code', 'url_hash');
        $rows = [];
        foreach ($this->htmlPages($crawl, ['id', 'url', 'canonical', 'indexable']) as $p) {
            $c = trim((string) $p->canonical);
            $tags = [];
            if ($c === '') {
                $type = 'Missing';
                $tags[] = 'missing';
            } elseif (rtrim($c, '/') === rtrim($p->url, '/')) {
                $type = 'Self';
                $tags[] = 'self';
            } else {
                $type = 'Points elsewhere';
                $tags[] = 'canonicalised';
                $target = $status[Page::hashUrl($c)] ?? null;
                if ($target !== null && ($target < 200 || $target >= 300)) {
                    $tags[] = 'target_not_ok';
                }
            }
            if (! $p->indexable) {
                $tags[] = 'noindex';
            }
            $rows[] = ['id' => $p->id, 'url' => $p->url, 'tags' => $tags,
                'cells' => ['type' => $type, 'canonical' => $c ?: null, 'indexable' => $p->indexable ? 'Yes' : 'No'],
                'tones' => ['type' => $c === '' ? 'warn' : null, 'indexable' => $p->indexable ? null : 'crit']];
        }

        return ['columns' => ['type' => 'Canonical', 'canonical' => 'Canonical address', 'indexable' => 'Indexable'],
            'filters' => ['self' => 'Self-referencing', 'canonicalised' => 'Points to another page', 'missing' => 'Missing', 'target_not_ok' => 'Points to a redirect or error', 'noindex' => 'Not indexable'],
            'rows' => $rows];
    }

    private function schema(Crawl $crawl): array
    {
        $rows = [];
        $types = [];
        foreach ($this->htmlPages($crawl, ['id', 'url', 'schema_types']) as $p) {
            $list = array_values(array_unique(array_filter(array_map('strval', $p->schema_types ?? []))));
            $tags = $list ? array_map(fn ($t) => 'type:'.$t, $list) : ['none'];
            foreach ($list as $t) {
                $types[$t] = ($types[$t] ?? 0) + 1;
            }
            $rows[] = ['id' => $p->id, 'url' => $p->url, 'tags' => $tags,
                'cells' => ['types' => $list ? implode(', ', $list) : null, 'count' => count($list)],
                'tones' => ['count' => $list ? null : 'warn']];
        }
        arsort($types);
        $filters = ['none' => 'No structured data'];
        foreach (array_slice($types, 0, 12, true) as $t => $n) {
            $filters['type:'.$t] = $t;
        }

        return ['columns' => ['types' => 'Schema types', 'count' => 'Types'], 'filters' => $filters, 'rows' => $rows];
    }

    private function custom(Crawl $crawl, array $rules): array
    {
        $columns = [];
        $filters = [];
        foreach ($rules as $r) {
            $columns[$r['name']] = $r['name'];
            $filters['found:'.$r['name']] = $r['name'].': found';
            $filters['missing:'.$r['name']] = $r['name'].': not found';
        }
        $rows = [];
        foreach ($this->htmlPages($crawl, ['id', 'url', 'custom']) as $p) {
            $cells = [];
            $tones = [];
            $tags = [];
            foreach ($rules as $r) {
                $v = ($p->custom ?? [])[$r['name']] ?? null;
                $found = $v !== null && $v !== 0 && $v !== '' && $v !== [];
                $cells[$r['name']] = is_array($v) ? implode(' | ', array_slice($v, 0, 5)) : $v;
                $tags[] = ($found ? 'found:' : 'missing:').$r['name'];
            }
            $rows[] = ['id' => $p->id, 'url' => $p->url, 'tags' => $tags, 'cells' => $cells, 'tones' => $tones];
        }

        return ['columns' => $columns, 'filters' => $filters, 'rows' => $rows];
    }

    // ── Links (SQL, paginated by the caller) ───────────────────────────

    public const LINK_FILTERS = [
        'internal' => 'Internal',
        'external' => 'External',
        'broken' => 'Broken (4xx/5xx)',
        'redirect' => 'Redirecting (3xx)',
        'nofollow' => 'Nofollow',
        'no_anchor' => 'No anchor text',
    ];

    public function linkQuery(Crawl $crawl, string $filter, string $search): Builder
    {
        $q = DB::table('links')
            ->leftJoin('pages as src', fn ($j) => $j->on('src.crawl_id', '=', 'links.crawl_id')->on('src.url_hash', '=', 'links.from_hash'))
            ->leftJoin('pages as dst', fn ($j) => $j->on('dst.crawl_id', '=', 'links.crawl_id')->on('dst.url_hash', '=', 'links.to_hash'))
            ->where('links.crawl_id', $crawl->id)
            ->select(['links.id', 'links.to_url', 'links.anchor', 'links.internal', 'links.nofollow', 'src.id as page_id', 'src.url as from_url',
                DB::raw('COALESCE(links.status_code, dst.status_code) as status')]);
        $status = DB::raw('COALESCE(links.status_code, dst.status_code)');
        match ($filter) {
            'internal' => $q->where('links.internal', true),
            'external' => $q->where('links.internal', false),
            'broken' => $q->where($status, '>=', 400),
            'redirect' => $q->whereBetween($status, [300, 399]),
            'nofollow' => $q->where('links.nofollow', true),
            'no_anchor' => $q->where(fn ($w) => $w->whereNull('links.anchor')->orWhere('links.anchor', '')),
            default => null,
        };
        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
            $q->where(fn ($w) => $w->where('links.to_url', 'like', $like)->orWhere('src.url', 'like', $like)->orWhere('links.anchor', 'like', $like));
        }

        return $q;
    }

    /** @return array<string,int> */
    public function linkCounts(Crawl $crawl): array
    {
        $out = ['all' => DB::table('links')->where('crawl_id', $crawl->id)->count()];
        foreach (array_keys(self::LINK_FILTERS) as $f) {
            $out[$f] = $this->linkQuery($crawl, $f, '')->count();
        }

        return $out;
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /**
     * Duplicates only matter between pages Google indexes as themselves: a page that is noindex,
     * or that names another page as its canonical (Shopify variants, sorted lists), is not a duplicate.
     */
    private static function countsForDuplicates($page): bool
    {
        $c = trim((string) $page->canonical);

        return (bool) $page->indexable && ($c === '' || rtrim($c, '/') === rtrim($page->url, '/'));
    }

    private function htmlPages(Crawl $crawl, array $columns)
    {
        return $crawl->pages()->whereBetween('status_code', [200, 299])->orderBy('id')->get($columns);
    }
}
