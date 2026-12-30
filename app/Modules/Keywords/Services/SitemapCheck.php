<?php

namespace App\Modules\Keywords\Services;

use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Services\CrawlOptions;
use App\Modules\Crawler\Services\Fetcher;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Str;

/**
 * Plan step 5: opens the sitemap's pages on the live site and says whether each is there and ready for
 * its main keyword, without waiting for a crawl. A result, kept by path in step data "checks":
 *   at, keyword, live (Google can list it at this address), state, title, h1, problems, tips
 * state: ok | fix (see problems) | missing (404/410) | unknown (the site did not answer: says nothing about the page)
 */
class SitemapCheck
{
    /** Pages opened per request, so one request stays short on shared hosting. */
    public const BATCH = 5;

    public function __construct(private Fetcher $fetcher, private PageAnalyzer $analyzer) {}

    /**
     * @param  list<array<string,mixed>>  $rows  the sitemap's rows
     * @param  list<string>  $paths  pages to open; paths that are not on the sitemap are ignored
     * @return array<string, array<string,mixed>> path => result
     */
    public function run(Project $project, array $rows, array $paths): array
    {
        $byPath = collect($rows)->where('action', '!=', 'skip')->groupBy('path')->only(array_slice($paths, 0, self::BATCH));
        if ($byPath->isEmpty()) {
            return [];
        }
        $urls = $byPath->map(fn ($_, $path) => $this->url($project, $path));
        $options = CrawlOptions::forProject($project);
        [$concurrency, $delay] = CrawlOptions::pace($options['speed']);
        $fetched = $this->fetcher->configure(CrawlOptions::userAgent($options['user_agent']), $concurrency, $delay)
            ->many($urls->values()->all(), 0); // no retries here: the screen offers to check again

        return $byPath->map(fn ($clusters, $path) => $this->judge(
            (string) $path, $clusters->contains('action', 'keep'), $clusters->first()['keywords'][0]['keyword'], $urls[$path], $fetched[$urls[$path]]
        ))->all();
    }

    private function judge(string $path, bool $keep, string $keyword, string $url, array $r): array
    {
        $result = ['at' => now()->toIso8601String(), 'keyword' => $keyword, 'live' => false, 'state' => 'fix', 'title' => null, 'h1' => null, 'problems' => [], 'tips' => []];
        $status = $r['status'];

        if (in_array($status, [404, 410], true)) {
            return ['state' => 'missing'] + $result;
        }
        if ($status === 0 || in_array($status, Fetcher::UNVERIFIED_STATUSES, true)) {
            return ['state' => 'unknown', 'problems' => [$status === 0 ? 'The site did not answer. Check again in a minute.' : "The site refused our check (HTTP {$status}). Check again in a minute."]] + $result;
        }
        if ($status >= 400) {
            return ['problems' => ["The page shows an error (HTTP {$status})."]] + $result;
        }
        $final = $r['final_url'] ?: $url;
        if ($r['redirect_status'] !== null && ($this->host($final) !== $this->host($url) || KeywordSitemap::path($final) !== $path)) {
            $to = $this->host($final) === $this->host($url) ? KeywordSitemap::path($final) : $final;

            return ['problems' => ['This address sends visitors to '.Str::limit($to, 120).'. Use that page here, or remove the redirect.']] + $result;
        }

        $page = $this->analyzer->analyze($url, $status, $r['headers'], $r['body']);
        $result['title'] = Str::limit((string) $page['title'], 200) ?: null;
        $result['h1'] = Str::limit((string) ($page['h1'][0] ?? ''), 200) ?: null;
        $problems = [];
        if (! $page['indexable']) {
            $problems[] = 'The page tells Google not to list it (noindex).';
        }
        $canonical = $page['canonical'] ? KeywordSitemap::path($page['canonical']) : $path;
        if ($canonical !== $path) {
            $problems[] = 'The page tells Google that '.Str::limit($canonical, 120).' is the main version (canonical).';
        }
        $result['live'] = $problems === [];

        if (! $keep) { // a page already on page 1 is left as it is
            $words = KeywordSitemap::words($keyword);
            $lacks = fn (string $text) => array_diff($words, KeywordSitemap::words($text)) !== [];
            if (! $page['title']) {
                $problems[] = 'The page has no Google title.';
            } elseif ($lacks($page['title'])) {
                $problems[] = "The Google title does not mention “{$keyword}”.";
            }
            if (! $page['description']) {
                $problems[] = 'The page has no Google description.';
            }
            if ($lacks($page['body_text'].' '.implode(' ', $page['h1']))) {
                $problems[] = "The text on the page does not mention “{$keyword}”.";
            } elseif ($lacks(implode(' ', $page['h1']))) {
                $result['tips'][] = "Tip: the main heading does not mention “{$keyword}”.";
            }
        }

        return ['state' => $problems === [] ? 'ok' : 'fix', 'problems' => $problems] + $result;
    }

    private function url(Project $project, string $path): string
    {
        return KeywordService::absoluteUrl($project, implode('/', array_map('rawurlencode', explode('/', $path))));
    }

    private function host(string $url): string
    {
        return preg_replace('/^www\./', '', mb_strtolower((string) parse_url($url, PHP_URL_HOST)));
    }
}
