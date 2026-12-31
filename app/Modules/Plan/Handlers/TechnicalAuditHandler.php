<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Issue;
use App\Modules\Crawler\Services\CrawlStats;
use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Worklist\Worklist;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Carbon;

/** Technical Audit: the last crawl's issues as a fix list, worst first. What is marked done has to be gone in the next crawl. */
class TechnicalAuditHandler extends Worklist
{
    /** Advice about how texts are written: the On-Page Audit and Content Brief steps deal with the pages that matter. */
    private const ELSEWHERE = ['no_question_headings', 'answers_not_concise', 'long_sentences', 'no_author', 'no_date', 'no_structure', 'faq_schema_missing'];

    public function __construct(private CrawlStats $stats) {}

    public function screen(Project $project): array
    {
        $crawl = self::crawl($project);

        return ['intro' => ($crawl ? 'From the crawl of '.$crawl->finished_at?->format('j M Y').'. ' : 'Crawl the site first. ')
            .'Fix the critical ones first, mark them done, then press Re-crawl at the top: what is really fixed disappears, and what is still there comes back.',
            'groups' => ['critical' => 'Critical', 'warning' => 'Warning', 'notice' => 'Small'], 'open' => false];
    }

    protected function build(Project $project, ProjectStep $step, array $items, array $live): array
    {
        $crawl = self::crawl($project);
        if (! $crawl) {
            return [];
        }
        $before = ($last = $project->crawls()->where('status', 'done')->where('id', '<', $crawl->id)->latest('id')->first())
            ? collect($this->stats->issueGroups($last))->keyBy(fn ($g) => $g['code'].$g['severity']) : null;

        return collect($this->stats->issueGroups($crawl))->reject(fn ($g) => in_array($g['code'], self::ELSEWHERE, true))->map(function ($g) use ($project, $crawl, $before) {
            $guide = config("issue_guides.{$g['code']}", []);
            $was = $before ? ($before[$g['code'].$g['severity']]['pages'] ?? 0) : null;
            $examples = Issue::where('crawl_id', $crawl->id)->where('code', $g['code'])->where('severity', $g['severity'])->whereNotNull('page_id')->with('page:id,url')->limit(8)->get()
                ->map(fn ($i) => KeywordSitemap::path((string) $i->page?->url).((string) parse_url((string) $i->page?->url, PHP_URL_QUERY) !== '' ? '?…' : ''))->unique()->values()->all();

            return ['id' => "{$g['severity']}:{$g['code']}", 'group' => $g['severity'], 'title' => $guide['title'] ?? $g['message'],
                'sub' => ($g['pages'] ? number_format($g['pages']).' page'.($g['pages'] === 1 ? '' : 's') : 'Whole site').($was !== null && $was !== $g['pages'] ? " ({$was} in the crawl before)" : ''),
                'status' => 'todo', 'checks' => [self::check($g['severity'] === 'notice' ? null : false, $guide['why'] ?? $g['message'])],
                'info' => array_values(array_filter([isset($guide['steps']) ? ['label' => 'How to fix it', 'items' => $guide['steps'], 'ordered' => true] : null, $examples ? ['label' => 'For example', 'items' => $examples] : null])),
                'link' => ['label' => 'See every page', 'url' => route('crawler.issues', [$project, 'code' => $g['code']])]];
        })->values()->all();
    }

    /** "Done" only holds until the next crawl: an issue that crawl still finds is open again. */
    public function rows(ProjectStep $step): array
    {
        $crawled = self::crawl($step->project)?->finished_at;
        $items = $this->items($step);

        return array_map(function ($row) use ($crawled, $items) {
            if ($row['status'] === 'done' && $crawled && $crawled->gt(Carbon::parse($items[$row['id']]['at']))) {
                $row['status'] = 'todo';
                array_unshift($row['checks'], self::check(false, 'Marked done, but the latest crawl still finds it.'));
            }

            return $row;
        }, parent::rows($step));
    }

    protected function blockers(array $rows): array
    {
        return collect($rows)->where('group', 'critical')->where('status', 'todo')->map(fn ($r) => "“{$r['title']}” is critical ({$r['sub']}). Fix it and mark it done, or mark it Not needed.")->values()->all();
    }

    public function validate(ProjectStep $step): array
    {
        return self::crawl($step->project) ? parent::validate($step) : ['Crawl the site first.'];
    }
}
