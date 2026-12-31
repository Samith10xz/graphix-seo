<?php

namespace App\Modules\Plan\Worklist;

use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Services\CrawlOptions;
use App\Modules\Crawler\Services\Fetcher;
use App\Modules\Keywords\Services\KeywordUsageAnalyzer;
use App\Modules\Projects\Models\Project;

/** Opens pages of the client's site now, for steps that check their work without waiting for a crawl. */
class LivePages
{
    public function __construct(private Fetcher $fetcher, private PageAnalyzer $analyzer, private KeywordUsageAnalyzer $usage) {}

    /** @return array<string, array> url => the fetcher's answer */
    public function open(Project $project, array $urls): array
    {
        $options = CrawlOptions::forProject($project);
        [$concurrency, $delay] = CrawlOptions::pace($options['speed']);

        return $this->fetcher->configure(CrawlOptions::userAgent($options['user_agent']), $concurrency, $delay)->many(array_values(array_unique($urls)), 0);
    }

    /**
     * @param  array<string, array{url:string, keyword:string}>  $pages  id => page and its main keyword
     * @return array<string, array<string,mixed>> id => at, answered, title, description, h1, headings, score, checks
     */
    public function read(Project $project, array $pages): array
    {
        $answers = $this->open($project, array_column($pages, 'url'));

        return array_map(function ($p) use ($answers) {
            $r = $answers[$p['url']];
            $facts = ['at' => now()->toIso8601String(), 'answered' => $r['status'] === 200, 'status' => $r['status']];
            if (! $facts['answered']) {
                return $facts;
            }
            $page = $this->analyzer->analyze($p['url'], 200, $r['headers'], $r['body'], $r['ms']);
            $usage = $this->usage->analyze($p['keyword'], ['url' => $p['url'], 'title' => $page['title'], 'meta_description' => $page['description'],
                'h1' => $page['h1'], 'headings' => $page['headings'], 'body_text' => $page['body_text'], 'images' => $page['images']], loose: true);

            return $facts + ['keyword' => $p['keyword'], 'title' => mb_substr((string) $page['title'], 0, 300), 'description' => mb_substr((string) $page['description'], 0, 500),
                'h1' => array_slice($page['h1'], 0, 3), 'no_alt' => count($page['images_missing_alt']), 'schema' => array_slice($page['schema_types'], 0, 10),
                'words' => $page['word_count'], 'checks' => $usage['checks']];
        }, $pages);
    }
}
