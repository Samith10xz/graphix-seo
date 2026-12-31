<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Keywords\Services\KeywordUsageAnalyzer;
use App\Modules\Keywords\Services\PageTypes;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Worklist\LivePages;
use App\Modules\Plan\Worklist\PlanPages;
use App\Modules\Plan\Worklist\Worklist;
use App\Modules\Projects\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/** Internal Links: pages that already talk about a planned page's keyword but do not link to it. */
class InternalLinksHandler extends Worklist
{
    private const PER_PAGE = 3;

    public function __construct(private PlanPages $pages, private LivePages $site) {}

    public function screen(Project $project): array
    {
        return ['intro' => 'These pages already mention a keyword of one of your planned pages but do not link to it. Add the link on the words shown. Links from guides and other pages show Google which page matters for the search.',
            'groups' => ['add' => 'Ready to link', 'none' => 'No page mentions it'], 'open' => false, 'live' => 'Check live site'];
    }

    protected function build(Project $project, ProjectStep $step, array $items, array $live): array
    {
        $crawl = self::crawl($project);
        $pages = $this->pages->all($project)->filter(fn ($p) => $p['exists'] && $p['path'] !== '/');
        if (! $crawl || $pages->isEmpty()) {
            return [];
        }
        // Reading every page's text takes a second or two, and only changes with the crawl or the plan.
        $key = "plan-links:{$crawl->id}:".md5(json_encode($pages->map(fn ($p) => [$p['primary'], array_column($p['keywords'], 'keyword')])));
        $found = Cache::remember($key, now()->addDay(), fn () => $this->find($project, $crawl->id, $pages));

        $rows = [];
        foreach ($pages as $path => $p) {
            foreach ($found[$path]['from'] ?? [] as $f) {
                $id = "{$f['path']} > {$path}";
                $there = $live[$id]['linked'] ?? null;
                $rows[] = ['id' => $id, 'group' => 'add', 'title' => $p['primary'], 'sub' => "{$f['path']} → {$path}", 'path' => $f['path'], 'volume' => $p['volume'], 'status' => $there ? 'ok' : 'todo', 'checked' => $live[$id]['at'] ?? null,
                    'checks' => [match ($there) { true => self::check(true, 'The link is live.'), false => self::check(false, 'Checked: the link is not on the page yet.'), default => self::check(null, "{$f['path']} mentions “{$f['phrase']}” without a link.") }],
                    'fields' => [['key' => 'anchor', 'label' => 'Link text', 'type' => 'line', 'suggested' => $f['phrase'], 'value' => self::value($items, $id, 'anchor', $f['phrase'])]],
                    'info' => [['label' => 'Where it is mentioned', 'text' => $f['text']], ['label' => 'Link to', 'text' => $p['url']]]];
            }
            if (($found[$path]['from'] ?? []) === [] && ($found[$path]['in'] ?? 0) < 3) {
                $rows[] = ['id' => $path, 'group' => 'none', 'title' => $p['primary'], 'sub' => $path, 'path' => $path, 'volume' => $p['volume'], 'status' => 'todo',
                    'checks' => [self::check(false, match ($n = $found[$path]['in'] ?? 0) { 0 => 'No page links here', 1 => 'Only one page links here', default => "Only {$n} pages link here" }.', and no other page mentions it.')],
                    'fields' => [['key' => 'from', 'label' => 'Add a link on this page', 'type' => 'page', 'suggested' => '', 'value' => self::value($items, $path, 'from', '')],
                        ['key' => 'anchor', 'label' => 'Link text', 'type' => 'line', 'suggested' => $p['primary'], 'value' => self::value($items, $path, 'anchor', $p['primary'])]]];
            }
        }

        return $rows;
    }

    /** @return array<string, array{in:int, from:list<array{path:string, phrase:string, text:string}>}> by planned page */
    private function find(Project $project, int $crawlId, Collection $pages): array
    {
        $hashes = $pages->map(fn ($p) => Page::hashUrl($p['url']));
        $linked = Link::where('crawl_id', $crawlId)->where('internal', true)->whereIn('to_hash', $hashes->values())->toBase()->select('from_hash', 'to_hash')->distinct()->get()
            ->groupBy('to_hash')->map(fn ($g) => $g->pluck('from_hash')->flip());
        $phrases = $pages->map(fn ($p) => collect($p['keywords'])->pluck('keyword')->prepend($p['primary'])->unique()->map(fn ($k) => KeywordUsageAnalyzer::normalize($k))
            ->filter(fn ($k) => str_contains($k, ' '))->take(8)->values()->all());
        $found = $pages->map(fn ($p, $path) => ['in' => ($linked[$hashes[$path]] ?? collect())->count(), 'from' => []])->all();

        Page::where('crawl_id', $crawlId)->where('status_code', 200)->where('indexable', true)->where('url', 'not like', '%?%')
            ->select('id', 'url', 'url_hash', 'canonical', 'inlinks', 'body_text')->chunkById(50, function ($chunk) use (&$found, $phrases, $hashes, $linked) {
                foreach ($chunk as $page) {
                    $from = KeywordSitemap::path($page->url);
                    $type = PageTypes::classify($page->url);
                    if ($type === 'product' || $from === '/' || preg_match('~/(cart|account|search|policies|tagged|tag|author)(/|$)~', $from) || ($page->canonical && KeywordSitemap::path($page->canonical) !== $from)) {
                        continue;
                    }
                    $text = ' '.KeywordUsageAnalyzer::normalize((string) $page->body_text).' ';
                    foreach ($phrases as $to => $list) {
                        if ($to === $from || isset($linked[$hashes[$to]][$page->url_hash])) {
                            continue;
                        }
                        foreach ($list as $phrase) {
                            if (($at = mb_strpos($text, " {$phrase} ")) !== false) {
                                $found[$to]['from'][] = ['path' => $from, 'phrase' => $phrase, 'rank' => ($type === 'article' ? 1000 : 0) + min(500, $page->inlinks),
                                    'text' => '… '.trim(mb_substr($text, max(0, $at - 70), mb_strlen($phrase) + 140)).' …'];
                                break;
                            }
                        }
                    }
                }
            });

        return array_map(function ($f) {
            usort($f['from'], fn ($a, $b) => $b['rank'] <=> $a['rank']);

            return ['in' => $f['in'], 'from' => array_slice($f['from'], 0, self::PER_PAGE)];
        }, $found);
    }

    public function look(Project $project, array $rows): array
    {
        $rows = array_filter($rows, fn ($r) => $r['group'] === 'add');
        $url = fn (string $path) => KeywordService::absoluteUrl($project, $path);
        $answers = $this->site->open($project, array_map(fn ($r) => $url($r['path']), $rows));
        $out = [];
        foreach ($rows as $r) {
            $answer = $answers[$url($r['path'])];
            if ($answer['status'] !== 200) {
                continue;
            }
            $to = preg_quote(explode(' > ', $r['id'], 2)[1], '~');
            $out[$r['id']] = ['at' => now()->toIso8601String(), 'linked' => (bool) preg_match('~<a\b[^>]*\shref=["\'](?:https?://[^/"\']+)?'.$to.'/?(?:[?#][^"\']*)?["\']~iu', $answer['body'])];
        }

        return $out;
    }
}
