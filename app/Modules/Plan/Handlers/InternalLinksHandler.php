<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Keywords\Services\KeywordUsageAnalyzer;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Support\SiteData;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;

/** Pages that already mention a target page's topic but do not link to it. */
class InternalLinksHandler extends TableStepHandler
{
    /** Pages with this many internal links or fewer need more. */
    private const FEW_LINKS = 2;
    private const MAX_TARGETS = 150;
    private const PER_TARGET = 3;

    public function __construct(private SiteData $site) {}

    public function intro(): string
    {
        return 'Pages that already mention the topic of another page but do not link to it. Target pages for your keywords come first, then pages with almost no links.';
    }

    public function columns(): array
    {
        return [
            'from' => ['Add the link on', 'url'],
            'anchor' => ['Link text', 'text', ['edit' => true]],
            'to' => ['Link to', 'url'],
            'where' => ['Where it is mentioned', 'long'],
            'why' => ['Why', 'text'],
        ];
    }

    public function build(Project $project, ProjectStep $step): StepResult
    {
        $crawl = $this->site->crawl($project);
        if (! $crawl) {
            return StepResult::needs(SiteData::NO_CRAWL);
        }

        $targets = $this->targets($project, $crawl);
        $found = $this->mentions($crawl, $targets);

        $rows = [];
        $without = 0;
        foreach ($targets as $i => $t) {
            $matches = $found[$i] ?? [];
            if ($matches === []) {
                $without++;

                continue;
            }
            usort($matches, fn ($a, $b) => $b['strength'] <=> $a['strength']);
            foreach (array_slice($matches, 0, self::PER_TARGET) as $m) {
                $rows[] = ['key' => $m['from'].' > '.$t['url'], 'data' => [
                    'from' => $m['from'], 'anchor' => $t['phrase'], 'to' => $t['url'], 'where' => $m['where'], 'why' => $t['why'],
                ]];
            }
        }

        return new StepResult($rows, notice: match (true) {
            $targets === [] => 'Every page already has enough internal links. Add keywords with a target page to get more ideas.',
            $without > 0 => "{$without} page(s) that need links are not mentioned by their main phrase on any other page, so no place was found for them.",
            default => null,
        });
    }

    /** @return list<array{url:string, hash:string, phrase:string, why:string}> */
    private function targets(Project $project, Crawl $crawl): array
    {
        $pages = $this->site->livePages($crawl)->orderBy('inlinks')->get(['id', 'url', 'url_hash', 'title', 'h1', 'inlinks'])->keyBy('url_hash');

        $out = [];
        foreach ($project->keywords()->whereNotNull('target_url')->orderByRaw('volume is null')->orderByDesc('volume')->orderBy('id')->get() as $k) {
            $page = $pages->get(Page::hashUrl(KeywordService::crawledUrl($project, $k->target_url)));
            if ($page) {
                $out[] = ['url' => $page->url, 'hash' => $page->url_hash, 'phrase' => $k->keyword, 'why' => 'Target page for this keyword'];
            }
        }
        foreach ($pages as $page) {
            $phrase = SiteData::pageName($page);
            $words = count(preg_split('/\s+/u', $phrase, flags: PREG_SPLIT_NO_EMPTY));
            if ($page->inlinks > self::FEW_LINKS || SiteData::isHome($page->url) || SiteData::isUtility($page->url) || $words < 2 || $words > 7) {
                continue; // one word matches everywhere, a long headline nowhere
            }
            $out[] = ['url' => $page->url, 'hash' => $page->url_hash, 'phrase' => $phrase,
                'why' => $page->inlinks === 1 ? 'Only 1 link goes to this page' : "Only {$page->inlinks} links go to this page"];
        }

        return array_slice($out, 0, self::MAX_TARGETS);
    }

    /** @return array<int, list<array{from:string, where:string, strength:int}>> matches by target index */
    private function mentions(Crawl $crawl, array $targets): array
    {
        if ($targets === []) {
            return [];
        }
        $linked = Link::where('crawl_id', $crawl->id)->where('internal', true)
            ->whereIn('to_hash', array_values(array_unique(array_column($targets, 'hash'))))
            ->toBase()->get(['from_hash', 'to_hash'])
            ->mapWithKeys(fn ($l) => [$l->from_hash.$l->to_hash => true])->all();
        $phrases = array_map(fn ($t) => KeywordUsageAnalyzer::normalize($t['phrase']), $targets);

        $found = [];
        $query = $this->site->livePages($crawl)->select(['id', 'url', 'url_hash', 'body_text', 'inlinks']);
        foreach ($query->lazyById(50) as $page) {
            if (SiteData::isUtility($page->url)) {
                continue;
            }
            $text = KeywordUsageAnalyzer::normalize((string) $page->body_text);
            foreach ($targets as $i => $t) {
                if ($phrases[$i] === '' || $page->url_hash === $t['hash'] || isset($linked[$page->url_hash.$t['hash']]) || ! str_contains($text, $phrases[$i])) {
                    continue;
                }
                // Whole words only: "car" must not match "cargo".
                if (preg_match('/(?<![\p{L}\p{N}])'.preg_quote($phrases[$i], '/').'(?![\p{L}\p{N}])/u', $text, $m, PREG_OFFSET_CAPTURE)) {
                    $at = mb_strlen(substr($text, 0, $m[0][1]));
                    $start = max(0, $at - 60);
                    $found[$i][] = ['from' => $page->url, 'strength' => (int) $page->inlinks,
                        'where' => ($start > 0 ? '…' : '').trim(mb_substr($text, $start, mb_strlen($phrases[$i]) + 120)).'…'];
                }
            }
        }

        return $found;
    }

    public function task(StepRow $row): ?array
    {
        return ['title' => 'Add an internal link', 'detail' => 'Link the text "'.$row->value('anchor').'" to: '.$row->data['to'],
            'url' => $row->data['from'], 'check' => ['type' => 'link', 'from' => $row->data['from'], 'to' => $row->data['to']]];
    }
}
