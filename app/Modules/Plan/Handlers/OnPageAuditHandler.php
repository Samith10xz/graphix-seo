<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Services\KeywordUsageAnalyzer;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Worklist\LivePages;
use App\Modules\Plan\Worklist\PlanPages;
use App\Modules\Plan\Worklist\Worklist;
use App\Modules\Projects\Models\Project;

/** On-Page Audit: how well each planned page uses its main keyword, scored like Keyword placement, with what to fix. */
class OnPageAuditHandler extends Worklist
{
    /** Check => [weight-sorted advice when it fails, words when it passes]. */
    private const TEXT = [
        'title' => ['Put “%s” in the Google title.', 'In the Google title'],
        'h1' => ['Use “%s” in the main heading (H1).', 'In the main heading'],
        'first_100_words' => ['Mention “%s” in the first 100 words.', 'In the opening text'],
        'subheading' => ['Use “%s” in a subheading (H2 or H3).', 'In a subheading'],
        'meta' => ['Mention “%s” in the Google description.', 'In the Google description'],
        'internal_anchor' => ['Link to this page from another page with the words “%s”.', 'Used as link text'],
        'density' => ['Use “%s” a little more often in the text, where it reads naturally.', 'Used often enough'],
        'image_alt' => ['Describe one image with “%s” where it is true.', 'In an image description'],
        'url' => ['“%s” is not in the address. Leave it: changing an address costs more than it gives.', 'In the address'],
    ];

    public function __construct(private PlanPages $pages, private KeywordUsageAnalyzer $usage, private LivePages $site) {}

    public function screen(Project $project): array
    {
        return ['intro' => 'Each page against its main keyword: where it is used, where it is missing, and what to fix first. Fix a page on your site, then check it live here.',
            'groups' => ['weak' => 'Weak (under 50)', 'fair' => 'Fair (50–74)', 'good' => 'Good (75 and up)', 'new' => 'Not written yet'], 'open' => false, 'live' => 'Check live site'];
    }

    protected function build(Project $project, ProjectStep $step, array $items, array $live): array
    {
        $pages = $this->pages->all($project);
        $anchors = ($crawl = self::crawl($project)) ? Link::where('crawl_id', $crawl->id)->where('internal', true)
            ->whereIn('to_hash', $pages->map(fn ($p) => Page::hashUrl($p['url']))->values())->toBase()->select('to_hash', 'anchor')->distinct()->get()->groupBy('to_hash') : collect();

        return $pages->map(function ($p, $path) use ($live, $anchors) {
            $row = ['id' => $path, 'title' => $p['primary'], 'sub' => $path, 'path' => $p['exists'] ? $path : null, 'volume' => $p['volume']];
            $seen = $live[$path] ?? null;
            if (! $p['page'] && ! ($seen['answered'] ?? false)) {
                return $row + ['group' => 'new', 'status' => 'ok', 'checks' => [self::check(null, $p['exists'] ? 'Not in the last crawl. Check it live to score it.' : 'Write the page first: its brief is in the Content Brief step.')]];
            }
            $words = $anchors->get(Page::hashUrl($p['url']), collect())->pluck('anchor')->filter()->values()->all();
            $use = $this->usage->analyze($p['primary'], ['url' => $p['url'], 'title' => $p['page']?->title, 'meta_description' => $p['page']?->meta_description, 'h1' => $p['page']?->h1 ?? [],
                'headings' => $p['page']?->headings ?? [], 'body_text' => $p['page']?->body_text, 'images' => $p['page']?->images ?? [], 'anchors' => $words], loose: true)['checks'];
            if (($seen['answered'] ?? false) && ($seen['keyword'] ?? null) === $p['primary']) {
                $use = array_merge($use, array_diff_key($seen['checks'], ['internal_anchor' => 1])); // links to it are only known from a crawl
            }
            $score = array_sum(array_intersect_key(KeywordUsageAnalyzer::WEIGHTS, array_filter($use)));
            $keep = $p['action'] === 'keep';
            $checks = [];
            foreach (self::TEXT as $key => [$fix, $fine]) {
                $ok = (bool) ($use[$key] ?? false);
                $checks[] = self::check($ok ? true : ($keep || in_array($key, ['url', 'image_alt', 'density'], true) ? null : false), $ok ? $fine : sprintf($fix, $p['primary']));
            }
            if (($use['density_percent'] ?? 0) > KeywordUsageAnalyzer::DENSITY_MAX) {
                array_splice($checks, 0, count($checks), array_filter($checks, fn ($c) => ! str_contains($c['text'], 'a little more often')));
                $checks[] = self::check(false, "“{$p['primary']}” is {$use['density_percent']}% of the text. That reads as stuffing: use it less.");
            }
            $noAlt = $seen['no_alt'] ?? collect($p['page']?->images ?? [])->filter(fn ($i) => trim((string) ($i['alt'] ?? '')) === '')->count();
            if ($noAlt) {
                $checks[] = self::check(null, "{$noAlt} image".($noAlt > 1 ? 's have' : ' has').' no description (alt text).');
            }
            if ($p['page'] && $p['page']->inlinks < 3) {
                $checks[] = self::check(null, "Only {$p['page']->inlinks} page".($p['page']->inlinks === 1 ? ' links' : 's link').' here. The Internal Links step helps.');
            }
            usort($checks, fn ($a, $b) => ($a['ok'] === false ? 0 : ($a['ok'] === null ? 1 : 2)) <=> ($b['ok'] === false ? 0 : ($b['ok'] === null ? 1 : 2)));

            return $row + ['group' => $score < 50 ? 'weak' : ($score < 75 ? 'fair' : 'good'), 'score' => $score, 'status' => $score >= 75 || $keep ? 'ok' : 'todo', 'checked' => $seen['at'] ?? null,
                'checks' => $keep ? [self::check(true, 'Already on Google’s page 1: change it with care.'), ...$checks] : $checks,
                'info' => [['label' => 'On the page', 'items' => array_values(array_filter(['Title: '.($seen['title'] ?? $p['page']?->title), 'Heading: '.(($seen['h1'][0] ?? null) ?: ($p['page']?->h1[0] ?? 'none')),
                    number_format($seen['words'] ?? (int) $p['page']?->word_count).' words', 'Structured data: '.(implode(', ', array_slice($seen['schema'] ?? $p['page']?->schema_types ?? [], 0, 5)) ?: 'none')]))]]];
        })->values()->all();
    }

    public function look(Project $project, array $rows): array
    {
        return $this->site->read($project, $this->pages->all($project)->only(array_column(array_filter($rows, fn ($r) => $r['path'] !== null), 'id'))
            ->map(fn ($p) => ['url' => $p['url'], 'keyword' => $p['primary']])->all());
    }

    protected function onApproved(ProjectStep $step, array $rows): void
    {
        $done = collect($rows)->whereIn('status', ['ok', 'done'])->where('group', '!=', 'new')->pluck('id');
        $ids = $this->pages->all($step->project)->only($done)->flatMap(fn ($p) => array_column($p['keywords'], 'id'));
        $step->project->keywords()->whereIn('id', $ids)->update(['stage' => 'optimised']);
    }
}
