<?php

namespace App\Modules\Crawler\Services;

use App\Modules\Crawler\Models\Crawl;
use Illuminate\Support\Facades\DB;

/**
 * What changed between two crawls of the same project: pages added and removed,
 * status codes, titles, descriptions, indexability and canonicals that changed,
 * and issues that are new or fixed (matched by page and issue type).
 */
class CrawlCompare
{
    public const LISTS = [
        'added' => 'New pages',
        'removed' => 'Removed pages',
        'status' => 'Status changed',
        'indexable' => 'Indexability changed',
        'title' => 'Title changed',
        'description' => 'Description changed',
        'canonical' => 'Canonical changed',
        'new_issues' => 'New issues',
        'fixed_issues' => 'Fixed issues',
    ];

    /** The finished crawl before this one, if any. */
    public static function previous(Crawl $crawl): ?Crawl
    {
        return Crawl::where('project_id', $crawl->project_id)->where('status', 'done')
            ->where('id', '<', $crawl->id)->latest('id')->first();
    }

    /** @return array{counts: array<string,int>, lists: array<string,list<array>>} each list capped at $limit rows */
    public function compare(Crawl $now, Crawl $before, int $limit = 500): array
    {
        $cols = ['url_hash', 'url', 'status_code', 'indexable', 'title', 'meta_description', 'canonical'];
        $a = $now->pages()->get($cols)->keyBy('url_hash');
        $b = $before->pages()->get($cols)->keyBy('url_hash');

        $lists = array_fill_keys(array_keys(self::LISTS), []);
        foreach ($a as $hash => $p) {
            $old = $b[$hash] ?? null;
            if (! $old) {
                $lists['added'][] = ['url' => $p->url, 'status' => $p->status_code];

                continue;
            }
            $diff = function (string $key, $from, $to) use (&$lists, $p) {
                $lists[$key][] = ['url' => $p->url, 'before' => $from, 'after' => $to];
            };
            if ($p->status_code !== $old->status_code) {
                $diff('status', $old->status_code, $p->status_code);
            }
            if ((bool) $p->indexable !== (bool) $old->indexable && $p->status_code >= 200 && $p->status_code < 300) {
                $diff('indexable', $old->indexable ? 'indexable' : 'not indexable', $p->indexable ? 'indexable' : 'not indexable');
            }
            if (self::norm($p->title) !== self::norm($old->title)) {
                $diff('title', $old->title, $p->title);
            }
            if (self::norm($p->meta_description) !== self::norm($old->meta_description)) {
                $diff('description', $old->meta_description, $p->meta_description);
            }
            if (rtrim((string) $p->canonical, '/') !== rtrim((string) $old->canonical, '/')) {
                $diff('canonical', $old->canonical, $p->canonical);
            }
        }
        foreach ($b as $hash => $p) {
            if (! isset($a[$hash])) {
                $lists['removed'][] = ['url' => $p->url, 'status' => $p->status_code];
            }
        }

        // Issues keyed by page address + issue type (+ message for site-wide ones), so the same problem
        // on the same page in both crawls counts as unchanged.
        $issues = function (Crawl $c) {
            return DB::table('issues')->leftJoin('pages', 'pages.id', '=', 'issues.page_id')
                ->where('issues.crawl_id', $c->id)
                ->get(['issues.code', 'issues.severity', 'issues.message', 'pages.url_hash', 'pages.url'])
                ->keyBy(fn ($i) => ($i->url_hash ?? 'site:'.sha1($i->message)).'|'.$i->code);
        };
        $ia = $issues($now);
        $ib = $issues($before);
        foreach ($ia->diffKeys($ib) as $i) {
            $lists['new_issues'][] = ['url' => $i->url, 'code' => $i->code, 'severity' => $i->severity, 'message' => $i->message];
        }
        foreach ($ib->diffKeys($ia) as $i) {
            // A page that disappeared takes its issues with it: that is not a fix.
            if ($i->url_hash === null || isset($a[$i->url_hash])) {
                $lists['fixed_issues'][] = ['url' => $i->url, 'code' => $i->code, 'severity' => $i->severity, 'message' => $i->message];
            }
        }

        $order = ['critical' => 0, 'warning' => 1, 'notice' => 2];
        foreach (['new_issues', 'fixed_issues'] as $k) {
            usort($lists[$k], fn ($x, $y) => [$order[$x['severity']] ?? 9, $x['code'], (string) $x['url']] <=> [$order[$y['severity']] ?? 9, $y['code'], (string) $y['url']]);
        }

        return [
            'now' => ['id' => $now->id, 'finished_at' => $now->finished_at?->toIso8601String(), 'pages' => $a->count(), 'seo_score' => $now->seo_score],
            'before' => ['id' => $before->id, 'finished_at' => $before->finished_at?->toIso8601String(), 'pages' => $b->count(), 'seo_score' => $before->seo_score],
            'counts' => array_map('count', $lists),
            'lists' => array_map(fn ($l) => array_slice($l, 0, $limit), $lists),
        ];
    }

    private static function norm(?string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $s));
    }
}
