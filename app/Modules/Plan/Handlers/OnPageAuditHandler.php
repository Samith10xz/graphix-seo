<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Page;
use App\Modules\Crawler\Services\CrawlStats;
use App\Modules\Keywords\Services\KeywordInsights;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Support\SiteData;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;

/** Each target page against its keyword, then titles, headings and text across the site. */
class OnPageAuditHandler extends TableStepHandler
{
    use IssueRows;

    public function __construct(private SiteData $site, private CrawlStats $stats, private KeywordInsights $insights) {}

    public function intro(): string
    {
        return 'How well each target page uses its keyword, followed by title, heading and text problems across the site.';
    }

    public function columns(): array
    {
        return [
            'finding' => ['Finding', 'text'],
            'severity' => ['Impact', 'pill', ['map' => self::SEVERITY]],
            'score' => ['Keyword score', 'num'],
            'pages' => ['Pages', 'num'],
            'url' => ['Page', 'url'],
            'fix' => ['What to change', 'long', ['edit' => true]],
        ];
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        $crawl = $this->site->crawl($project);
        if (! $crawl) {
            return StepResult::needs(SiteData::NO_CRAWL);
        }

        $rows = [];
        $noTarget = 0;
        $usage = $this->insights->usageByKeyword($project, $crawl);
        $crawled = $crawl->pages()->pluck('url', 'url_hash');
        foreach ($project->keywords()->orderBy('keyword')->get() as $keyword) {
            if (blank($keyword->target_url)) {
                $noTarget++;

                continue;
            }
            $target = KeywordService::crawledUrl($project, $keyword->target_url);
            $row = $usage->get($keyword->id, collect())->firstWhere('is_target', true);
            if ($row && $row->score >= KeywordInsights::WELL_PLACED) {
                continue;
            }
            $missing = ! $row && ! $crawled->has(Page::hashUrl($target));
            $rows[] = ['key' => 'keyword:'.$keyword->id, 'data' => [
                'keyword_id' => $keyword->id,
                'finding' => $missing ? "Target page for \"{$keyword->keyword}\" was not found in the crawl" : "Weak use of \"{$keyword->keyword}\"",
                'severity' => $missing || ($row->score ?? 0) < 40 ? 'Critical' : 'Warning',
                'score' => $row?->score,
                'pages' => null,
                'url' => $target,
                'fix' => match (true) {
                    $missing => 'Check the address in the Keyword Tracker, or create the page.',
                    ! $row => 'Google cannot show this page (an error, a redirect or noindex). Fix that first.',
                    default => implode("\n", $this->insights->fixes($row)),
                },
            ]];
        }
        usort($rows, fn ($a, $b) => ($a['data']['score'] ?? -1) <=> ($b['data']['score'] ?? -1));
        $rows = array_merge($rows, $this->issueRows($this->stats, $crawl, content: true));

        $notice = match (true) {
            $noTarget > 0 => "{$noTarget} tracked keyword(s) have no target page, so they are not checked here. Set the page in the Keyword Tracker.",
            $rows === [] => 'The latest crawl found no on-page problems.',
            default => null,
        };

        return new StepResult($rows, notice: $notice);
    }

    public function task(StepRow $row): ?array
    {
        return ['title' => $row->value('finding'), 'detail' => $row->value('fix'), 'url' => $row->value('url'),
            'check' => isset($row->data['keyword_id'])
                ? ['type' => 'keyword', 'keyword_id' => $row->data['keyword_id']]
                : ['type' => 'issue', 'code' => $row->data['code']]];
    }
}
