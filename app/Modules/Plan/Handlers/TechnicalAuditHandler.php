<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Services\CrawlStats;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Support\SiteData;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;

/** Server, crawling and indexing problems from the latest crawl, worst first. */
class TechnicalAuditHandler extends TableStepHandler
{
    use IssueRows;

    public function __construct(private SiteData $site, private CrawlStats $stats) {}

    public function intro(): string
    {
        return 'Problems that stop Google from reaching, reading or showing pages, worst first. Titles, headings and text are in the On-Page Audit.';
    }

    public function columns(): array
    {
        return [
            'finding' => ['Problem', 'text'],
            'severity' => ['Impact', 'pill', ['map' => self::SEVERITY]],
            'pages' => ['Pages', 'num'],
            'url' => ['Example page', 'url'],
            'fix' => ['How to fix it', 'long', ['edit' => true]],
        ];
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        $crawl = $this->site->crawl($project);
        if (! $crawl) {
            return StepResult::needs(SiteData::NO_CRAWL);
        }
        $rows = $this->issueRows($this->stats, $crawl, content: false);

        return new StepResult($rows, notice: $rows ? null : 'The latest crawl found no technical problems.');
    }

    public function task(StepRow $row): ?array
    {
        return ['title' => $row->value('finding'), 'detail' => $row->value('fix'), 'url' => $row->value('url'),
            'check' => ['type' => 'issue', 'code' => $row->data['code']]];
    }
}
