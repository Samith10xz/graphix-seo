<?php

namespace App\Modules\Crawler\Jobs;

use App\Modules\Crawler\Analysis\Extractor;
use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Analysis\RobotsTxt;
use App\Modules\Crawler\Analysis\Url;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Page;
use App\Modules\Crawler\Services\CrawlIngestService;
use App\Modules\Crawler\Services\CrawlOptions;
use App\Modules\Crawler\Services\Fetcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One slice of a PHP-engine crawl: fetch the next N frontier URLs (lowest depth first),
 * analyse them, store them, add newly found internal links, then queue the next slice
 * or the finish step.
 */
class CrawlChunk implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public int $timeout = 240;
    public array $backoff = [10, 30];

    public function __construct(public int $crawlId) {}

    public function handle(Fetcher $fetcher, PageAnalyzer $analyzer, CrawlIngestService $ingest): void
    {
        $crawl = Crawl::with('project')->find($this->crawlId);
        if (! $crawl || $crawl->status !== 'running') {
            return; // cancelled or already finished
        }

        $maxPages = min($crawl->max_pages, (int) config('crawler.max_pages', 1000));
        $state = $crawl->state ?? [];
        $robots = new RobotsTxt($crawl->project->setting('respect_robots', true) ? ($state['robots_txt'] ?? null) : null);
        $ua = (string) config('crawler.user_agent'); // robots.txt rules are read for our bot's name
        $options = array_merge(CrawlOptions::defaults(), $state['options'] ?? []);
        [$concurrency, $delay] = CrawlOptions::pace($options['speed']);
        $fetcher->configure(CrawlOptions::userAgent($options['user_agent']), $concurrency, $delay);

        // Chunks of one crawl never overlap, so a row still marked "fetching" was claimed by a run
        // that was killed or failed. Take it again; otherwise its pages would silently go missing.
        $crawl->frontier()->where('status', 'fetching')->update(['status' => 'pending']);

        $remaining = $maxPages - $crawl->pages()->count();
        $batch = $crawl->frontier()->where('status', 'pending')
            ->orderBy('depth')->orderBy('id')
            ->limit(max(0, min((int) config('crawler.chunk_size', 20), $remaining)))
            ->get();

        if ($batch->isEmpty()) {
            FinishCrawl::dispatch($crawl->id);

            return;
        }

        $crawl->frontier()->whereIn('id', $batch->pluck('id'))->update(['status' => 'fetching']);

        $allowed = $batch->filter(fn ($row) => $robots->allows($ua, $row->url));
        $crawl->frontier()->whereIn('id', $batch->diff($allowed)->pluck('id'))->update(['status' => 'skipped']);
        if ($batch->diff($allowed)->contains('depth', 0)) {
            $state['start_problem'] = 'robots.txt does not allow GraphixSEOBot to open the start page. Allow it there, or turn off "Respect robots.txt" for a site you manage';
        }

        $fetched = $fetcher->many($allowed->pluck('url')->all());
        $pages = [];
        $newLinks = [];
        $requeue = [];
        $gaveUp = [];
        $attempts = $state['throttle_attempts'] ?? [];
        $maxAttempts = max(1, (int) config('crawler.throttle_attempts', 3));

        foreach ($allowed as $row) {
            $r = $fetched[$row->url];
            if ($r['error'] !== null) {
                if ($row->depth === 0) {
                    $state['start_problem'] = 'The website could not be reached ('.mb_substr($r['error'], 0, 300).')';
                }

                continue; // unreachable: reported later through link checks
            }

            // Rate limit or bot check: the body is not the real page, so never audit it.
            // Put the URL back for a later chunk; after a few tries, give up and count it.
            if (Fetcher::isThrottled($r['status'], $r['body'])) {
                $tries = ($attempts[$row->id] ?? 0) + 1;
                if ($tries < $maxAttempts) {
                    $attempts[$row->id] = $tries;
                    $requeue[] = $row->id;
                } else {
                    unset($attempts[$row->id]);
                    $gaveUp[] = $row->id;
                    $state['throttled_urls'] = ($state['throttled_urls'] ?? 0) + 1;
                    $state['throttled_examples'] = array_slice(array_merge($state['throttled_examples'] ?? [], [$row->url]), 0, 10);
                }

                continue;
            }

            $final = Url::clean($r['final_url'] ?: $row->url);
            // /about → /about/ is one page to us (same url_hash), so audit it now and note the redirect.
            $slashRedirect = $r['redirect_status'] !== null && $final !== $row->url
                && Page::hashUrl($final) === Page::hashUrl($row->url);
            if ($r['redirect_status'] !== null && $final !== $row->url && ! $slashRedirect) {
                if ($row->depth === 0) {
                    $state = $this->followStartRedirect($crawl, $state, $final);
                }
                $pages[] = $this->redirectPage($row->url, $r['redirect_status'], $final, $row->depth, $r['ms']);
                if ($this->crawlable($final, $state['host']) && $this->wanted($final, $row->depth, $options)) {
                    $newLinks[$final] = $row->depth;
                }

                continue;
            }

            $contentType = strtolower(implode(',', (array) (array_change_key_case($r['headers'])['content-type'] ?? [])));
            if (! str_contains($contentType, 'text/html')) {
                if ($row->depth === 0) {
                    $state['start_problem'] = 'The start address does not return a web page (it sent "'.mb_substr($contentType, 0, 80).'")';
                }

                continue;
            }

            $page = $analyzer->analyze($slashRedirect ? $final : $row->url, $r['status'], $r['headers'], $r['body'], $r['ms']);
            $page['depth'] = $row->depth;
            if ($options['rules']) {
                $page['custom'] = Extractor::run($options['rules'], $r['body']);
            }
            if ($slashRedirect) {
                $page['issues'][] = $this->redirectIssue($r['redirect_status'], $final);
            }
            $pages[] = $page;

            foreach ($page['internal_links'] as $link) {
                if ($this->crawlable($link, $state['host']) && $this->wanted($link, $row->depth + 1, $options)) {
                    $newLinks[$link] ??= $row->depth + 1;
                }
            }
        }

        if ($pages) {
            $ingest->storePages($crawl, $pages);
        }

        // Queue newly found URLs (capped so the frontier cannot explode on huge sites).
        $room = $maxPages * 3 - $crawl->frontier()->count();
        if ($room > 0 && $newLinks) {
            $rows = [];
            foreach (array_slice($newLinks, 0, $room, true) as $url => $depth) {
                $rows[] = ['crawl_id' => $crawl->id, 'url' => mb_substr($url, 0, 2048), 'url_hash' => Page::hashUrl($url), 'depth' => $depth, 'status' => 'pending'];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                $crawl->frontier()->insertOrIgnore($chunk);
            }
        }

        $crawl->frontier()->whereIn('id', $allowed->pluck('id')->diff($requeue)->diff($gaveUp))->update(['status' => 'done']);
        if ($gaveUp) {
            // Remembered so the final link check does not knock on these doors again.
            $crawl->frontier()->whereIn('id', $gaveUp)->update(['status' => 'throttled']);
        }
        if ($requeue) {
            $crawl->frontier()->whereIn('id', $requeue)->update(['status' => 'pending']);
        }
        $crawl->update(['state' => array_merge($state, [
            'chunks' => ($state['chunks'] ?? 0) + 1,
            'throttle_attempts' => $attempts,
        ])]);

        $morePending = $crawl->frontier()->where('status', 'pending')->exists();
        if ($morePending && $crawl->pages()->count() < $maxPages) {
            // The site asked us to slow down: give it a breather before the next chunk.
            $requeue
                ? self::dispatch($crawl->id)->delay(now()->addSeconds((int) config('crawler.throttle_cooldown', 30)))
                : self::dispatch($crawl->id);
        } else {
            FinishCrawl::dispatch($crawl->id);
        }
    }

    public function failed(Throwable $e): void
    {
        Crawl::whereKey($this->crawlId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000), 'finished_at' => now()]);
    }

    private function crawlable(string $url, string $host): bool
    {
        $parts = parse_url($url);
        if (! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || strtolower($parts['host'] ?? '') !== $host) {
            return false;
        }
        $ext = strtolower(pathinfo($parts['path'] ?? '', PATHINFO_EXTENSION));

        return ! in_array($ext, config('crawler.skip_extensions', []), true);
    }

    /** The project's crawl settings: include / exclude rules and the click-depth limit. */
    private function wanted(string $url, int $depth, array $options): bool
    {
        if ($options['max_depth'] !== null && $depth > (int) $options['max_depth']) {
            return false;
        }

        return CrawlOptions::allows($options, $url);
    }

    /** Same shape as engine/app/crawler.py _redirect_page(). */
    private function redirectPage(string $url, int $status, string $target, int $depth, int $ms): array
    {
        return [
            'url' => $url, 'status' => $status, 'redirect' => true, 'final_url' => $target, 'depth' => $depth, 'load_ms' => $ms,
            'indexable' => false, 'title' => null, 'description' => null, 'canonical' => null, 'h1' => [], 'headings' => [],
            'word_count' => 0, 'images' => [], 'links' => [], 'internal_links' => [], 'external_links' => [],
            'schema_types' => [], 'ai_signals' => [], 'scores' => ['seo' => null, 'ai' => null],
            'issues' => [$this->redirectIssue($status, $target)],
        ];
    }

    private function redirectIssue(int $status, string $target): array
    {
        return ['area' => 'seo', 'severity' => 'notice', 'code' => 'redirect',
            'message' => "Redirects ({$status}) to {$target}. Update internal links to point to the final URL."];
    }

    /**
     * The start page redirected. Between http/https or www/non-www it is the same website, so the
     * crawl (and the project's address) moves there. Another website is not crawled, only named.
     */
    private function followStartRedirect(Crawl $crawl, array $state, string $final): array
    {
        if (Url::bareHost($final) !== preg_replace('/^www\./', '', $state['host'])) {
            $state['start_problem'] = 'This address redirects to another website, '.Url::origin($final).'. Create a project with that address instead';

            return $state;
        }

        $state['host'] = Url::host($final);
        $project = $crawl->project;
        $path = substr(Url::clean($project->url), strlen(Url::origin($project->url)));
        $project->update(['url' => Url::origin($final).$path]);

        return $state;
    }
}
