<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Plan\Worklist\PlanPages;
use App\Modules\Projects\Models\Project;

class MetaTitlesHandler extends MetaTextHandler
{
    protected const FIELD = 'title';

    protected const COLUMN = 'title';

    protected const NOUN = 'title';

    protected const MIN = 30;

    protected const MAX = 60;

    protected const HARD_MAX = 70;

    public function screen(Project $project): array
    {
        return ['intro' => 'The title Google shows for each page. Titles that already work are left alone; for the rest we suggest one with the main keyword first. Edit it here, put it on the site, then press Check live site.'] + parent::screen($project);
    }

    protected function askFor(): string
    {
        return 'Write the Google title for each page: 45 to 60 characters in total, the main keyword (all its words) near the start, one honest detail that makes the page worth clicking, and " | brand" at the end when it fits. Every title must be different.';
    }

    protected function draft(array $page, Project $project, string $brand): string
    {
        $keyword = self::headline($page['primary']);
        $heading = trim((string) ($page['page']?->h1[0] ?? ''));
        $options = ["{$keyword} | {$brand}", $keyword];
        if ($heading !== '') {
            array_unshift($options, PlanPages::mentions($heading, $page['primary']) ? "{$heading} | {$brand}" : "{$keyword} | {$heading} | {$brand}",
                PlanPages::mentions($heading, $page['primary']) ? $heading : "{$keyword} | {$heading}");
        }

        return collect($options)->first(fn ($t) => mb_strlen($t) <= self::MAX) ?? mb_substr($keyword, 0, self::MAX);
    }
}
