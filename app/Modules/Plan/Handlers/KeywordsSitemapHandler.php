<?php

namespace App\Modules\Plan\Handlers;

use App\Contracts\PlanStepHandler;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Plan\Models\ProjectStep;

/**
 * Step 5: the keywords sitemap, one page per Step 4 cluster. Nothing has to be generated or refreshed:
 * the pages are read from the clusters, and only the team's changes are stored in data.choices.
 * Approving keeps the sitemap as it stands and gives keywords without a target page the one chosen here.
 */
class KeywordsSitemapHandler implements PlanStepHandler
{
    public function generate(ProjectStep $step): void
    {
        $step->update(['status' => ProjectStep::REVIEW]);
    }

    /**
     * The choices that apply now: while the step is open, only the team's own (the rest follows Step 4 and
     * the latest crawl); once approved, the whole sitemap as it was approved.
     *
     * @return array<string, array{action:string, path:string, auto?:bool}>
     */
    public static function choices(ProjectStep $step): array
    {
        $all = (array) ($step->data['choices'] ?? []);

        return $step->isApproved() ? $all : array_filter($all, fn ($c) => empty($c['auto']));
    }

    public function validate(ProjectStep $step): array
    {
        $sitemap = app(KeywordSitemap::class);
        $pages = $sitemap->sitePages($step->project);
        $used = collect($sitemap->rows($step->project, self::choices($step), $pages))->where('action', '!=', 'skip');

        if ($used->isEmpty()) {
            return ['The sitemap has no pages yet. Group keywords in Step 4, or bring some clusters back from Left out.'];
        }
        $gone = $pages->isEmpty() ? null : $used->first(fn ($r) => $r['action'] !== 'build' && ! $r['exists']);

        return $gone ? ["“{$gone['cluster']}” points to {$gone['path']}, which the latest crawl did not find. Pick another page or set it to Build."] : [];
    }

    public function approved(ProjectStep $step): void
    {
        $project = $step->project;
        $own = array_filter((array) ($step->data['choices'] ?? []), fn ($c) => empty($c['auto']));
        $rows = app(KeywordSitemap::class)->rows($project, $own);

        $choices = [];
        foreach ($rows as $r) {
            $choices[$r['cluster']] = ['action' => $r['action'], 'path' => $r['path']] + ($r['edited'] ? [] : ['auto' => true]);
            if ($r['exists'] && $r['action'] !== 'skip') {
                $project->keywords()->whereIn('id', array_column($r['keywords'], 'id'))->whereNull('target_url')
                    ->update(['target_url' => KeywordService::absoluteUrl($project, $r['path'])]);
            }
        }
        $step->update(['data' => array_merge($step->data ?? [], ['choices' => $choices])]);
    }
}
