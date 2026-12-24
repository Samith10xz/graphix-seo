<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Services\KeywordInsights;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Support\SiteData;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;

/** Keep, improve, merge or remove: a first verdict per page, for the team to correct. */
class ContentAuditHandler extends TableStepHandler
{
    public const VERDICTS = ['Keep' => 'ok', 'Improve' => 'warn', 'Merge' => 'info', 'Remove' => 'crit'];

    /** Pages a site needs whatever their traffic. */
    private const ESSENTIAL_RE = '#/(about|contact|privacy|terms|cookie|refund|return|shipping|legal|imprint|faq|team|career|sitemap)#i';

    public function __construct(private SiteData $site, private KeywordInsights $insights) {}

    public function intro(): string
    {
        return 'A first verdict for every page, from its length, links and Google visits in the last 28 days. It is a suggestion: change the verdict where you know better.';
    }

    public function columns(): array
    {
        return [
            'url' => ['Page', 'url'],
            'verdict' => ['Verdict', 'pill', ['map' => self::VERDICTS, 'edit' => array_keys(self::VERDICTS)]],
            'clicks' => ['Clicks', 'num'],
            'impressions' => ['Impressions', 'num'],
            'position' => ['Position', 'text'],
            'words' => ['Words', 'num'],
            'inlinks' => ['Links to it', 'num'],
            'why' => ['Why', 'long'],
            'into' => ['Merge into', 'url', ['edit' => true]],
        ];
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        $crawl = $this->site->crawl($project);
        if (! $crawl) {
            return StepResult::needs(SiteData::NO_CRAWL);
        }

        $search = $this->site->searchByPage($project);
        $hasSearch = $search !== [];
        $pages = $this->site->livePages($crawl)->orderBy('depth')->orderBy('url')
            ->get(['id', 'url', 'url_hash', 'word_count', 'inlinks'])->reject(fn ($p) => SiteData::isUtility($p->url));
        $merge = $this->mergeInto($crawl->summary['duplicate_titles'] ?? [], $search);
        $targets = $project->keywords()->whereNotNull('target_url')->pluck('target_url')
            ->mapWithKeys(fn ($u) => [Page::hashUrl(KeywordService::crawledUrl($project, $u)) => true]);

        $rows = [];
        foreach ($pages as $p) {
            $s = $search[$p->url_hash] ?? null;
            [$verdict, $why, $into] = $this->verdict($p, $s, $hasSearch, $merge[$p->url_hash] ?? null, $targets->has($p->url_hash));
            $rows[] = ['key' => $p->url, 'data' => [
                'url' => $p->url, 'verdict' => $verdict, 'why' => $why, 'into' => $into,
                'clicks' => $hasSearch ? ($s['clicks'] ?? 0) : null, 'impressions' => $hasSearch ? ($s['impressions'] ?? 0) : null,
                'position' => isset($s['position']) ? number_format($s['position'], 1) : null,
                'words' => $p->word_count, 'inlinks' => $p->inlinks,
            ]];
        }
        $order = array_flip(['Remove', 'Merge', 'Improve', 'Keep']);
        usort($rows, fn ($a, $b) => [$order[$a['data']['verdict']], -(int) $a['data']['impressions']] <=> [$order[$b['data']['verdict']], -(int) $b['data']['impressions']]);

        return new StepResult($rows, notice: $hasSearch ? null
            : 'Search Console is not connected, so the verdicts use only text and links. No page is marked Remove without Google data.');
    }

    /** @return array{0:string, 1:string, 2:?string} verdict, reason, merge target */
    private function verdict(Page $p, ?array $s, bool $hasSearch, ?string $into, bool $isTarget): array
    {
        $thin = $p->word_count < 300;
        $essential = SiteData::isHome($p->url) || preg_match(self::ESSENTIAL_RE, (string) parse_url($p->url, PHP_URL_PATH));

        return match (true) {
            $into !== null && ! $essential && ! $isTarget => ['Merge', 'It has the same title as another page, so the two compete in Google.', $into],
            (bool) $essential => ['Keep', 'A page every site needs.', null],
            $isTarget => $thin
                ? ['Improve', "Target page for a keyword, but only {$p->word_count} words.", null]
                : ['Keep', 'Target page for a keyword.', null],
            $hasSearch && ! $s && $thin && $p->inlinks <= 1 => ['Remove',
                "Google showed no search terms for it in 28 days, it has {$p->word_count} words and almost no links. Check that no one needs it first.", null],
            $s && $s['position'] !== null && $s['position'] > 3 && $s['position'] <= 20 && $s['impressions'] >= 50 => ['Improve',
                'Google already shows it at position '.number_format($s['position'], 1).'. Better content could bring clicks soon.', null],
            $thin => ['Improve', "Only {$p->word_count} words. Add what customers ask about this topic.", null],
            $hasSearch && ! $s => ['Improve', 'Google showed no search terms for it in 28 days. Check that it answers a real search.', null],
            default => ['Keep', $s && $s['clicks'] > 0 ? "It brought {$s['clicks']} Google click(s) in 28 days." : 'Enough text and no clear problem.', null],
        };
    }

    /**
     * For pages that share a title: which page the others should merge into (most clicks, then the shortest address).
     *
     * @return array<string, string> page hash => address of the page to keep
     */
    private function mergeInto(array $duplicates, array $search): array
    {
        $out = [];
        foreach ($duplicates as $d) {
            $urls = array_values($d['urls'] ?? []);
            usort($urls, fn ($a, $b) => [$search[Page::hashUrl($b)]['clicks'] ?? 0, strlen($a)] <=> [$search[Page::hashUrl($a)]['clicks'] ?? 0, strlen($b)]);
            foreach (array_slice($urls, 1) as $url) {
                $out[Page::hashUrl($url)] = $urls[0];
            }
        }

        return $out;
    }

    public function cleanEdit(Project $project, string $column, string $value): string
    {
        return $column === 'into' && $value !== '' ? KeywordService::absoluteUrl($project, $value) : $value;
    }

    public function validate(ProjectStep $step): array
    {
        $empty = $this->kept($step)->filter(fn ($r) => $r->value('verdict') === 'Merge' && blank($r->value('into')))->count();

        return $empty > 0 ? ["{$empty} page(s) marked Merge do not say which page to merge into."] : parent::validate($step);
    }

    public function task(StepRow $row): ?array
    {
        $url = $row->data['url'];
        $into = $row->value('into');

        return match ($row->value('verdict')) {
            'Improve' => ['title' => 'Improve this page', 'detail' => $row->data['why'], 'url' => $url, 'check' => null],
            'Merge' => blank($into) ? null : ['title' => 'Merge this page into another', 'detail' => "Move the useful parts to {$into}, then add a 301 redirect to it.",
                'url' => $url, 'check' => ['type' => 'redirect', 'from' => $url, 'to' => $into]],
            'Remove' => ['title' => 'Remove this page', 'detail' => 'Delete it or redirect it to the closest page, and take out the links to it.',
                'url' => $url, 'check' => ['type' => 'gone', 'url' => $url]],
            default => null,
        };
    }
}
