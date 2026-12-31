<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Worklist\PlanPages;
use App\Modules\Plan\Worklist\Worklist;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GscQuery;

/**
 * Keyword Mapping: one main keyword per page, and no two pages after the same search. A page that Google
 * shows instead of the chosen one is a conflict to settle. Approving points the keyword tracker at the pages.
 */
class KeywordMappingHandler extends Worklist
{
    public const FIXES = [
        'link' => 'Link the other page to this one',
        'apart' => 'Keep both, about different searches',
        'merge' => 'Merge: redirect the other page here',
    ];

    public function __construct(private PlanPages $pages, private KeywordSitemap $sitemap) {}

    public function screen(Project $project): array
    {
        return ['intro' => 'Every page gets one main keyword; its other keywords support it. Where Google shows another page of yours instead, choose what to do. Approving sets these pages as the targets in the Keyword Tracker.',
            'groups' => ['conflict' => 'Two pages compete', 'clear' => 'One clear page', 'free' => 'Shop pages without a keyword'], 'open' => false];
    }

    protected function build(Project $project, ProjectStep $step, array $items, array $live): array
    {
        $pages = $this->pages->all($project);
        $gsc = GscQuery::where('project_id', $project->id)->where('impressions', '>=', 10)
            ->whereIn('query', $pages->flatMap(fn ($p) => array_column($p['keywords'], 'keyword'))->unique()->take(500)->values())->orderByDesc('impressions')->get()->groupBy('query');

        $rows = $pages->map(function ($p) use ($items, $gsc) {
            $others = [];
            foreach ($p['keywords'] as $k) {
                if ($k['ranking'] && $k['ranking'] !== $p['path'] && $k['position']) {
                    $others[$k['ranking']][] = "“{$k['keyword']}” (#{$k['position']})";
                }
                foreach ($gsc->get($k['keyword'], collect())->take(3) as $q) {
                    $other = KeywordSitemap::path($q->page);
                    if ($other !== $p['path'] && ! isset($others[$other])) {
                        $others[$other][] = "“{$k['keyword']}” ({$q->impressions} views in Search Console)";
                    }
                }
            }
            $names = array_column($p['keywords'], 'keyword');
            $fields = [['key' => 'primary', 'label' => 'Main keyword', 'type' => 'select', 'options' => array_combine($names, $names), 'suggested' => $p['suggested'], 'value' => $p['primary']]];
            if ($others) {
                $fields[] = ['key' => 'fix', 'label' => 'What to do with the other page', 'type' => 'select', 'options' => self::FIXES, 'suggested' => 'link', 'value' => self::value($items, $p['path'], 'fix', 'link')];
            }
            $checks = [self::check($p['exists'] ? true : null, $p['exists'] ? 'The page is live.' : 'New page: it can rank once it is written.')];
            foreach (array_slice($others, 0, 5, true) as $path => $for) {
                $checks[] = self::check(false, "Google shows {$path} for ".implode(', ', array_slice($for, 0, 3)).'.');
            }
            if ($p['page'] && ! PlanPages::mentions($p['page']->title, $p['primary'])) {
                $checks[] = self::check(null, 'The Google title does not mention the main keyword yet. The Meta Titles step covers this.');
            }

            return ['id' => $p['path'], 'group' => $others ? 'conflict' : 'clear', 'title' => $p['primary'], 'sub' => $p['path'], 'path' => $p['exists'] ? $p['path'] : null,
                'volume' => $p['volume'], 'status' => $others ? 'todo' : 'ok', 'checks' => $checks, 'fields' => $fields, 'others' => array_map('strval', array_keys($others)),
                'info' => [['label' => 'Supporting keywords', 'items' => array_values(array_map(fn ($k) => $k['keyword'].($k['position'] ? " (#{$k['position']})" : ''), array_filter($p['keywords'], fn ($k) => $k['keyword'] !== $p['primary'])))]]];
        })->values();

        $free = $this->sitemap->sitePages($project, KeywordsSitemapHandler::checks($project->steps()->where('key', 'keywords_sitemap')->firstOrFail()))
            ->filter(fn ($s, $path) => $s['type'] === 'category' && ! str_starts_with($path, '/pages/') && ! $pages->has($path))->take(60)
            ->map(fn ($s, $path) => ['id' => $path, 'group' => 'free', 'title' => $s['title'], 'sub' => $path, 'path' => $path, 'status' => 'ok',
                'checks' => [self::check(null, 'No keyword points here. That is fine for filters and seasonal pages; for a page that should rank, add a keyword in Step 2.')]])->values();

        return $rows->concat($free)->all();
    }

    protected function onApproved(ProjectStep $step, array $rows): void
    {
        $project = $step->project;
        foreach ($this->pages->all($project) as $p) {
            $keywords = $project->keywords()->whereIn('id', array_column($p['keywords'], 'id'));
            if ($p['exists']) {
                (clone $keywords)->update(['target_url' => KeywordService::absoluteUrl($project, $p['path'])]);
            }
            $keywords->update(['stage' => 'mapped']);
        }
        app(KeywordService::class)->reanalyse($project);
    }
}
