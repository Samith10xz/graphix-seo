<?php

namespace App\Modules\Crawler\Jobs;

use App\Modules\Crawler\Analysis\SiteAnalyzer;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Services\CrawlIngestService;
use App\Modules\Crawler\Services\Fetcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Last step of a PHP-engine crawl: check link statuses, run site-wide checks, hand over to ingest. */
class FinishCrawl implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    public int $timeout = 240;

    public function __construct(public int $crawlId) {}

    public function uniqueId(): string
    {
        return (string) $this->crawlId;
    }

    public function handle(Fetcher $fetcher, SiteAnalyzer $site, CrawlIngestService $ingest): void
    {
        $crawl = Crawl::find($this->crawlId);
        if (! $crawl || $crawl->status !== 'running') {
            return;
        }
        $state = $crawl->state ?? [];

        // Not one real page: a report with a score of 0 would be misleading, so say what went wrong.
        if (! $crawl->pages()->whereNotBetween('status_code', [300, 399])->exists()) {
            $ingest->fail($crawl, $state['start_problem'] ?? (($state['throttled_urls'] ?? 0) > 0
                ? 'The website rate-limited the crawler or showed it a bot check. Allow GraphixSEOBot, or try again later'
                : 'No pages could be read from this website'));
            $crawl->frontier()->delete();

            return;
        }

        // Status of every crawled URL is known; check linked URLs that were not crawled (capped).
        $known = $crawl->pages()->pluck('status_code', 'url')->all();
        // URLs the site kept rate-limiting during the crawl: known to be unverifiable, do not re-check.
        foreach ($crawl->frontier()->where('status', 'throttled')->pluck('url') as $url) {
            $known[$url] ??= 429;
        }
        $unchecked = Link::where('crawl_id', $crawl->id)
            ->select('to_url')->distinct()->pluck('to_url')
            ->reject(fn ($u) => isset($known[$u]))
            // Sign-in pages (e.g. shopify.com/…/account/orders) answer bots with 404: record them as
            // "could not check" (401) instead of testing them and calling them broken.
            ->reject(function ($u) use (&$known) {
                if (Fetcher::isPrivateArea($u)) {
                    $known[$u] = 401;

                    return true;
                }

                return false;
            })
            ->take((int) config('crawler.max_link_checks', 300))
            ->values()->all();
        $statuses = array_merge($known, $fetcher->statuses($unchecked));

        $broken = [];
        Link::where('links.crawl_id', $crawl->id)
            ->join('pages', fn ($j) => $j->on('pages.url_hash', '=', 'links.from_hash')->on('pages.crawl_id', '=', 'links.crawl_id'))
            ->select('pages.url as from_url', 'links.to_url')
            ->orderBy('links.id')
            ->each(function ($row) use (&$broken, $statuses) {
                $s = $statuses[$row->to_url] ?? null;
                if ($s !== null && Fetcher::isBroken((int) $s)) {
                    $broken[] = ['from' => $row->from_url, 'to' => $row->to_url, 'status' => (int) $s];
                }
            });

        $pages = $crawl->pages()->with('issues')->orderBy('id')->get()->map(fn ($p) => [
            'url' => $p->url,
            'title' => $p->title,
            'description' => $p->meta_description,
            'indexable' => $p->indexable,
            'canonical' => $p->canonical,
            'status' => $p->status_code,
            'redirect' => $p->status_code >= 300 && $p->status_code < 400,
            'scores' => ['seo' => $p->seo_score, 'ai' => $p->ai_score],
            'issues' => $p->issues->map->only(['area', 'severity', 'code'])->all(),
        ])->all();

        $result = $site->analyze($pages, $state['robots_txt'] ?? null, (bool) ($state['sitemap_found'] ?? false), (bool) ($state['llms_found'] ?? false), $broken,
            (int) ($state['throttled_urls'] ?? 0));
        $result['link_status'] = array_filter($statuses, fn ($s) => $s === 0 || $s >= 300);

        $ingest->finish($crawl, $result);
        $crawl->frontier()->delete();
    }

    public function failed(Throwable $e): void
    {
        Crawl::whereKey($this->crawlId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);
    }
}
