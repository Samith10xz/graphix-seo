<?php

namespace App\Modules\Crawler\Services;

use App\Modules\Crawler\Models\Crawl;
use Illuminate\Support\Facades\DB;

/**
 * The site as a folder tree, built from one crawl: every URL path becomes a branch,
 * and each branch carries the totals of everything under it (pages, broken, redirects,
 * not indexable, issues), so problems can be traced from the top of the site down.
 *
 * Also: pages per click depth, orphan pages (no internal links point to them) and
 * pages buried deep in the site.
 */
class SiteStructure
{
    /** Children shown per branch; the rest are folded into one "N more" entry. */
    public const MAX_CHILDREN = 60;

    /** A page this many clicks or more from the home page counts as deep. */
    public const DEEP = 4;

    public function build(Crawl $crawl, string $domain): array
    {
        // Critical and warning issues only: notices would mark almost every branch.
        $issues = DB::table('issues')->where('crawl_id', $crawl->id)->whereNotNull('page_id')
            ->whereIn('severity', ['critical', 'warning'])->groupBy('page_id')->pluck(DB::raw('count(*)'), 'page_id');

        $root = $this->node('/', '/', 0);
        $depths = [];
        $orphans = [];
        $deep = [];
        $main = $this->host($domain);

        $crawl->pages()->select(['id', 'url', 'status_code', 'indexable', 'depth', 'inlinks', 'seo_score'])
            ->orderBy('id')->chunk(1000, function ($pages) use (&$root, &$depths, &$orphans, &$deep, $issues, $main) {
                foreach ($pages as $p) {
                    $page = [
                        'url' => $p->url,
                        'status' => $p->status_code,
                        'indexable' => (bool) $p->indexable,
                        'depth' => $p->depth,
                        'inlinks' => (int) $p->inlinks,
                        'score' => $p->seo_score,
                        'issues' => (int) ($issues[$p->id] ?? 0),
                    ];
                    $this->insert($root, $this->segments($p->url, $main), $page);

                    $ok = $p->status_code >= 200 && $p->status_code < 300;
                    if ($ok && $p->depth !== null) {
                        $depths[$p->depth] = ($depths[$p->depth] ?? 0) + 1;
                    }
                    if ($ok && $p->indexable && (int) $p->depth > 0 && (int) $p->inlinks === 0) {
                        $orphans[] = ['url' => $p->url, 'depth' => $p->depth];
                    }
                    if ($ok && (int) $p->depth >= self::DEEP) {
                        $deep[] = ['url' => $p->url, 'depth' => $p->depth, 'inlinks' => (int) $p->inlinks];
                    }
                }
            });

        $this->finish($root);
        ksort($depths);
        usort($deep, fn ($a, $b) => [$b['depth'], $a['inlinks']] <=> [$a['depth'], $b['inlinks']]);

        $sections = collect($root['children'])->where('more', false)->map(fn ($n) => [
            'path' => $n['path'], 'pages' => $n['pages'], 'broken' => $n['broken'], 'redirects' => $n['redirects'],
            'noindex' => $n['noindex'], 'issues' => $n['issues'], 'health' => $n['health'],
        ])->sortByDesc('pages')->values()->all();

        return [
            'crawl_id' => $crawl->id,
            'pages' => $root['pages'],
            'folders' => $this->countFolders($root),
            'max_depth' => $depths ? max(array_keys($depths)) : 0,
            'depths' => $depths,
            'orphans' => ['count' => count($orphans), 'examples' => array_slice($orphans, 0, 25)],
            'deep' => ['count' => count($deep), 'examples' => array_slice($deep, 0, 25)],
            'sections' => $sections,
            'tree' => $root,
        ];
    }

    /** Path segments; pages on another host (e.g. shop.example.com) hang under that host's name. */
    public function segments(string $url, string $mainHost): array
    {
        $parts = parse_url($url) ?: [];
        $host = $this->host($parts['host'] ?? '');
        $segments = array_values(array_filter(explode('/', (string) ($parts['path'] ?? '/')), fn ($s) => $s !== ''));
        $segments = array_map(fn ($s) => rawurldecode($s), $segments);
        if (isset($parts['query']) && $parts['query'] !== '') {
            $segments[] = '?'.$parts['query'];
        }
        if ($host !== '' && $host !== $mainHost) {
            array_unshift($segments, '//'.$host); // marks a host branch
        }

        return $segments;
    }

    private function host(string $host): string
    {
        return preg_replace('/^www\./i', '', strtolower($host));
    }

    private function node(string $name, string $path, int $level): array
    {
        return ['name' => $name, 'path' => $path, 'level' => $level, 'page' => null, 'children' => [],
            'pages' => 0, 'broken' => 0, 'redirects' => 0, 'noindex' => 0, 'issues' => 0, 'more' => false];
    }

    private function insert(array &$node, array $segments, array $page): void
    {
        if ($segments === []) {
            $node['page'] = $page;

            return;
        }
        $name = array_shift($segments);
        if (! isset($node['children'][$name])) {
            // $name stays the array key; the node shows the host without its marker.
            $path = match (true) {
                str_starts_with($name, '//') => substr($name, 2),            // another host: "shop.example.com"
                str_starts_with($name, '?') => $node['path'].$name,
                default => rtrim($node['path'], '/').'/'.$name,
            };
            $node['children'][$name] = $this->node(ltrim($name, '/') ?: $name, $path, $node['level'] + 1);
        }
        $this->insert($node['children'][$name], $segments, $page);
    }

    /** Roll totals up the tree, sort branches by size and fold long lists. */
    private function finish(array &$node): void
    {
        foreach ($node['children'] as &$child) {
            $this->finish($child);
        }
        unset($child);

        $p = $node['page'];
        $node['pages'] = ($p ? 1 : 0) + array_sum(array_column($node['children'], 'pages'));
        $node['broken'] = ($p && $p['status'] >= 400 ? 1 : 0) + array_sum(array_column($node['children'], 'broken'));
        $node['redirects'] = ($p && $p['status'] >= 300 && $p['status'] < 400 ? 1 : 0) + array_sum(array_column($node['children'], 'redirects'));
        $node['noindex'] = ($p && ! $p['indexable'] && $p['status'] >= 200 && $p['status'] < 300 ? 1 : 0) + array_sum(array_column($node['children'], 'noindex'));
        $node['issues'] = ($p['issues'] ?? 0) + array_sum(array_column($node['children'], 'issues'));
        $node['health'] = match (true) {
            $node['broken'] > 0 => 'crit',
            $node['redirects'] + $node['noindex'] + $node['issues'] > 0 => 'warn',
            default => 'ok',
        };

        $children = array_values($node['children']);
        usort($children, fn ($a, $b) => [$b['pages'], $a['name']] <=> [$a['pages'], $b['name']]);
        if (count($children) > self::MAX_CHILDREN) {
            $rest = array_slice($children, self::MAX_CHILDREN);
            $children = array_slice($children, 0, self::MAX_CHILDREN);
            $more = $this->node('+'.count($rest).' more', $node['path'], $node['level'] + 1);
            foreach (['pages', 'broken', 'redirects', 'noindex', 'issues'] as $k) {
                $more[$k] = array_sum(array_column($rest, $k));
            }
            $more['more'] = true;
            $more['health'] = $more['broken'] > 0 ? 'crit' : ($more['redirects'] + $more['noindex'] + $more['issues'] > 0 ? 'warn' : 'ok');
            $children[] = $more;
        }
        $node['children'] = $children;
    }

    private function countFolders(array $node): int
    {
        $n = $node['children'] ? 1 : 0;
        foreach ($node['children'] as $child) {
            $n += $this->countFolders($child);
        }

        return $n;
    }
}
