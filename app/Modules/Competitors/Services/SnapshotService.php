<?php

namespace App\Modules\Competitors\Services;

use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Services\Fetcher;

/**
 * Free side-by-side comparison: fetch each site's home page once and keep the
 * on-page facts that matter (no paid data source needed).
 */
class SnapshotService
{
    public function __construct(private Fetcher $fetcher, private PageAnalyzer $analyzer) {}

    /**
     * @param  list<string>  $domains
     * @return array<string, array> snapshot per domain
     */
    public const CONCURRENCY = 2;

    public function forDomains(array $domains): array
    {
        $urls = [];
        foreach ($domains as $domain) {
            $urls['https://'.$domain.'/'] = $domain;
        }

        $out = [];
        // Two at a time: on the Hostinger PHP build (curl 8.23, OpenSSL 1.1.1w), downloading five
        // different sites' large home pages at once crashes PHP outright (segfault), which kills the
        // queued job without any error. Two or three at a time is safe; 16 sites take about 15 s.
        foreach ($this->fetcher->configure(null, self::CONCURRENCY, 0)->many(array_keys($urls)) as $url => $res) {
            $out[$urls[$url]] = $this->summarise($url, $res);
        }

        return $out;
    }

    public function summarise(string $url, array $res): array
    {
        if (($res['status'] ?? 0) === 0 || ($res['body'] ?? '') === '') {
            return ['ok' => false, 'status' => $res['status'] ?? 0, 'error' => $res['error'] ?? 'No response', 'fetched_at' => now()->toIso8601String()];
        }

        $page = $this->analyzer->analyze($res['final_url'] ?: $url, $res['status'], $res['headers'] ?? [], $res['body'], $res['ms'] ?? 0);
        $h1 = collect($page['headings'])->firstWhere('level', 1)['text'] ?? null;

        return [
            'ok' => $res['status'] < 400,
            'status' => $res['status'],
            'final_url' => $res['final_url'] ?: $url,
            'load_ms' => $res['ms'] ?? 0,
            'title' => $page['title'],
            'title_length' => $page['title'] ? mb_strlen($page['title']) : 0,
            'description_length' => $page['description'] ? mb_strlen($page['description']) : 0,
            'h1' => $h1,
            'word_count' => $page['word_count'],
            'internal_links' => count($page['internal_links']),
            'images_missing_alt' => count($page['images_missing_alt']),
            'schema_types' => array_slice($page['schema_types'], 0, 8),
            'faq_schema' => (bool) ($page['ai_signals']['faq_schema'] ?? false),
            'question_headings' => count($page['ai_signals']['question_headings'] ?? []),
            'seo_score' => $page['scores']['seo'],
            'ai_score' => $page['scores']['ai'],
            'fetched_at' => now()->toIso8601String(),
        ];
    }
}
