<?php

namespace App\Modules\Keywords\Jobs;

use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Models\KeywordPageUsage;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Keywords\Services\KeywordUsageAnalyzer;
use App\Modules\Plan\Jobs\UpdatePlanAfterCrawl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * After a crawl: score every tracked keyword on every indexable HTML page.
 * Only scores > 0 are stored, so the keyword × page heatmap stays small.
 */
class AnalyzeKeywordUsage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Large sites are analysed in slices of about this many seconds, each its own job. */
    public const SLICE_SECONDS = 120;

    public int $timeout = 300;

    /** @param int $afterPageId continue after this page (0 = start) */
    public function __construct(public int $crawlId, public int $afterPageId = 0) {}

    public function handle(KeywordUsageAnalyzer $analyzer): void
    {
        $crawl = Crawl::with('project.keywords')->findOrFail($this->crawlId);
        $keywords = $crawl->project->keywords;
        if ($keywords->isEmpty()) {
            UpdatePlanAfterCrawl::dispatch($crawl->id);

            return;
        }

        // Hash of each target page on the address that was crawled (it may have moved to www or https).
        $targets = $keywords->filter(fn ($k) => filled($k->target_url))
            ->mapWithKeys(fn ($k) => [$k->id => Page::hashUrl(KeywordService::crawledUrl($crawl->project, $k->target_url))]);
        $started = microtime(true);

        $finished = $crawl->pages()
            ->where('id', '>', $this->afterPageId)
            ->where('indexable', true)
            ->where('status_code', 200)
            ->select(['id', 'url', 'url_hash', 'title', 'meta_description', 'h1', 'headings', 'body_text', 'images'])
            ->chunkById(25, function ($pages) use ($crawl, $keywords, $targets, $analyzer, $started) {
                $anchors = Link::where('crawl_id', $crawl->id)
                    ->where('internal', true)
                    ->whereIn('to_hash', $pages->pluck('url_hash'))
                    ->get(['to_hash', 'anchor'])
                    ->groupBy('to_hash');

                foreach ($pages as $page) {
                    $data = [
                        'url' => $page->url,
                        'title' => $page->title,
                        'meta_description' => $page->meta_description,
                        'h1' => $page->h1 ?? [],
                        'headings' => $page->headings ?? [],
                        'body_text' => $page->body_text,
                        'images' => $page->images ?? [],
                        'anchors' => ($anchors[$page->url_hash] ?? collect())->pluck('anchor')->filter()->all(),
                    ];

                    foreach ($keywords as $keyword) {
                        $result = $analyzer->analyze($keyword->keyword, $data);
                        $isTarget = $targets->get($keyword->id) === $page->url_hash;

                        if ($result['score'] > 0 || $isTarget) {
                            KeywordPageUsage::updateOrCreate(
                                ['keyword_id' => $keyword->id, 'page_id' => $page->id],
                                ['score' => $result['score'], 'checks' => $result['checks'], 'is_target' => $isTarget],
                            );
                        }
                    }
                }

                if (microtime(true) - $started > self::SLICE_SECONDS) {
                    self::dispatch($crawl->id, $pages->last()->id);

                    return false;
                }
            });

        if ($finished) {
            UpdatePlanAfterCrawl::dispatch($crawl->id);
        }
    }

    public function failed(Throwable $e): void
    {
        UpdatePlanAfterCrawl::dispatch($this->crawlId); // the other steps do not depend on keywords
    }
}
