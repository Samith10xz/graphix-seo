<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Issue;
use App\Modules\Crawler\Services\CrawlStats;

/** Crawl issues as step rows. The On-Page Audit takes the content issues, the Technical Audit the rest. */
trait IssueRows
{
    private static array $contentCodes = [
        'title_missing', 'title_long', 'title_short', 'duplicate_titles',
        'description_missing', 'description_long', 'description_short', 'duplicate_descriptions',
        'h1_missing', 'h1_multiple', 'heading_skip', 'thin_content', 'img_alt_missing', 'no_internal_links', 'og_incomplete',
    ];

    public const SEVERITY = ['Critical' => 'crit', 'Warning' => 'warn', 'Notice' => 'neutral'];

    /** @return list<array{key:string, data:array}> */
    private function issueRows(CrawlStats $stats, Crawl $crawl, bool $content): array
    {
        $groups = array_filter($stats->issueGroups($crawl), fn ($g) => in_array($g['code'], self::$contentCodes, true) === $content
            && ($g['area'] !== 'ai' || $g['code'] === 'ai_bots_blocked'));

        $rows = [];
        foreach ($groups as $g) {
            $guide = config('issue_guides.'.$g['code'], []);
            $rows[] = ['key' => 'issue:'.$g['code'], 'data' => [
                'code' => $g['code'],
                'finding' => $guide['title'] ?? $g['message'],
                'severity' => ucfirst($g['severity']),
                'pages' => $g['pages'] ?: null,
                'url' => Issue::where('issues.crawl_id', $crawl->id)->where('code', $g['code'])
                    ->join('pages', 'pages.id', '=', 'issues.page_id')->orderByDesc('pages.inlinks')->value('pages.url'),
                'fix' => implode("\n", $guide['steps'] ?? [$g['message']]),
            ]];
        }

        return $rows;
    }
}
