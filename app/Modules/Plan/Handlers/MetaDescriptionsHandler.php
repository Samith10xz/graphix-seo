<?php

namespace App\Modules\Plan\Handlers;

use App\Modules\Plan\Worklist\PlanPages;
use App\Modules\Projects\Models\Project;

class MetaDescriptionsHandler extends MetaTextHandler
{
    protected const FIELD = 'description';

    protected const COLUMN = 'meta_description';

    protected const NOUN = 'description';

    protected const MIN = 70;

    protected const MAX = 160;

    protected const HARD_MAX = 200;

    public function screen(Project $project): array
    {
        return ['intro' => 'The text under the title in Google. It does not change your position, but it decides who clicks. Suggestions come from the page’s own words; let the AI polish them or edit them yourself.'] + parent::screen($project);
    }

    protected function askFor(): string
    {
        return 'Write the Google description for each page: 120 to 155 characters, one or two full sentences, the main keyword (all its words) used naturally, what the visitor finds there, and a gentle reason to click. Every description must be different.';
    }

    protected function draft(array $page, Project $project, string $brand): string
    {
        $sentences = collect(preg_split('/(?<=[.!?])\s+/u', preg_replace('/\s+/u', ' ', (string) $page['page']?->body_text)))
            ->map(fn ($s) => trim($s))->filter(fn ($s) => mb_strlen($s) >= 40 && mb_strlen($s) <= self::MAX && preg_match('/^\p{Lu}.*[.!?]$/u', $s) && ! str_contains($s, '£'));
        $about = $sentences->first(fn ($s) => mb_strlen($s) >= self::MIN && PlanPages::mentions($s, $page['primary']));
        if ($about) {
            return $about;
        }
        $start = self::headline($page['primary'])." from {$brand}.";
        $now = trim((string) $page['page']?->meta_description);
        $more = $now !== '' && mb_strlen($start.' '.$now) <= self::MAX ? $now : $sentences->first(fn ($s) => mb_strlen($start.' '.$s) <= self::MAX);

        $text = trim($start.' '.$more);

        return mb_strlen($text) >= self::MIN ? $text : '';
    }
}
