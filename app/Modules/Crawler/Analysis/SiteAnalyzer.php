<?php

namespace App\Modules\Crawler\Analysis;

/**
 * Cross-page checks: duplicates, broken links, robots/sitemap/llms.txt and AI-bot access.
 * PHP port of engine/app/audit.py analyze_site() with the same output shape.
 */
final class SiteAnalyzer
{
    public const AI_BOTS = ['GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'PerplexityBot', 'Google-Extended', 'Bingbot'];

    /**
     * @param  list<array>  $pages  page arrays (url, title, description, indexable, scores, issues, redirect?)
     * @param  list<array{from:string,to:string,status:int}>  $broken
     * @param  int  $throttled  URLs the site refused to serve (rate limit / bot check) even after retries
     */
    public function analyze(array $pages, ?string $robotsTxt, bool $sitemapFound, bool $llmsFound, array $broken, int $throttled = 0): array
    {
        $issues = [];
        $add = function (string $area, string $severity, string $code, string $message) use (&$issues) {
            $issues[] = compact('area', 'severity', 'code', 'message');
        };

        if ($robotsTxt === null) {
            $add('seo', 'warning', 'robots_missing', 'No robots.txt file.');
        }
        if (! $sitemapFound) {
            $add('seo', 'warning', 'sitemap_missing', 'No XML sitemap found (checked robots.txt and /sitemap.xml).');
        }
        if (! $llmsFound) {
            $add('ai', 'notice', 'llms_txt_missing', 'No /llms.txt file to guide AI assistants to your key pages.');
        }

        $blocked = [];
        if ($robotsTxt && $pages) {
            $robots = new RobotsTxt($robotsTxt);
            $home = $pages[0]['url'];
            foreach (self::AI_BOTS as $bot) {
                if (! $robots->allows($bot, $home)) {
                    $blocked[] = $bot;
                }
            }
            if ($blocked) {
                $add('ai', 'warning', 'ai_bots_blocked',
                    'robots.txt blocks AI crawlers: '.implode(', ', $blocked).". You won't be cited by those engines.");
            }
        }

        $dupTitles = $this->duplicates($pages, 'title');
        $dupDesc = $this->duplicates($pages, 'description');
        if ($dupTitles) {
            $add('seo', 'warning', 'duplicate_titles', count($dupTitles).' title(s) are used on more than one page.');
        }
        if ($dupDesc) {
            $add('seo', 'notice', 'duplicate_descriptions', count($dupDesc).' meta description(s) are duplicated.');
        }
        if ($broken) {
            $add('seo', 'critical', 'broken_links', count($broken).' broken link(s) found.');
        }
        if ($throttled > 0) {
            $add('seo', 'warning', 'crawl_throttled',
                "{$throttled} URL(s) were not audited: the site rate-limited the crawler or showed a bot check. Allow GraphixSEOBot or re-crawl later.");
        }

        $crawled = array_values(array_filter($pages, fn ($p) => empty($p['redirect'])));
        // Error pages (4xx/5xx) have no content score: average only pages that were really audited.
        $scored = array_values(array_filter($crawled, fn ($p) => ($p['scores']['seo'] ?? null) !== null));
        $n = max(1, count($scored));

        $totals = ['critical' => 0, 'warning' => 0, 'notice' => 0];
        foreach ($pages as $p) {
            foreach ($p['issues'] ?? [] as $i) {
                $totals[$i['severity']]++;
            }
        }
        foreach ($issues as $i) {
            $totals[$i['severity']]++;
        }

        $penalty = fn (string $area) => array_sum(array_map(
            fn ($i) => $i['area'] === $area ? PageAnalyzer::WEIGHTS[$i['severity']] : 0, $issues));
        $seo = $scored ? (int) round(array_sum(array_map(fn ($p) => $p['scores']['seo'] ?? 0, $scored)) / $n) : 0;
        $ai = $scored ? (int) round(array_sum(array_map(fn ($p) => $p['scores']['ai'] ?? 0, $scored)) / $n) : 0;

        return [
            'pages_crawled' => count($crawled),
            'redirects' => count($pages) - count($crawled),
            'throttled' => $throttled,
            'scores' => ['seo' => max(0, $seo - $penalty('seo')), 'ai' => max(0, $ai - $penalty('ai'))],
            'issue_totals' => $totals,
            'blocked_ai_bots' => $blocked,
            'duplicate_titles' => $dupTitles,
            'duplicate_descriptions' => $dupDesc,
            'broken_links' => $broken,
            'issues' => $issues,
        ];
    }

    private function duplicates(array $pages, string $field): array
    {
        $seen = [];
        $label = [];
        foreach ($pages as $p) {
            $raw = trim((string) ($p[$field] ?? ''));
            $v = mb_strtolower($raw);
            // A page whose canonical points elsewhere (e.g. ?_pos=… tracking URLs) is not a duplicate.
            $canonical = (string) ($p['canonical'] ?? '');
            $canonicalised = $canonical !== '' && Url::normalize($canonical) !== Url::normalize($p['url']);
            if ($v !== '' && ! empty($p['indexable']) && ! $canonicalised) {
                $seen[$v][] = $p['url'];
                $label[$v] ??= $raw;
            }
        }
        $out = [];
        foreach ($seen as $value => $urls) {
            if (count($urls) > 1) {
                $out[] = ['value' => $label[$value], 'urls' => $urls];
            }
        }

        return $out;
    }
}
