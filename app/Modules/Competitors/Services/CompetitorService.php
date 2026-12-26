<?php

namespace App\Modules\Competitors\Services;

use App\Modules\Competitors\Jobs\SnapshotCompetitor;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectService;
use InvalidArgumentException;

/** Adding competitors by hand: the same rules for the screen and the Claude connector. */
class CompetitorService
{
    public const MAX = 15;

    /**
     * @param  iterable<string>  $raw  domains or URLs as typed
     * @return array{added: list<string>, skipped: list<string>}
     */
    public function add(Project $project, iterable $raw): array
    {
        $added = [];
        $skipped = [];
        foreach ($raw as $value) {
            $value = trim((string) $value);
            if ($value === '') {
                continue;
            }
            try {
                $domain = ProjectService::domainOf(ProjectService::normalizeUrl($value));
            } catch (InvalidArgumentException) {
                $skipped[] = $value;
                continue;
            }
            if (! preg_match('/^(?=.{4,253}$)([a-z0-9-]+\.)+[a-z]{2,}$/i', $domain) || $domain === $project->domain
                || $project->competitors()->count() >= self::MAX) {
                $skipped[] = $value;
                continue;
            }
            $competitor = $project->competitors()->firstOrCreate(['domain' => $domain], ['source' => 'manual']);
            if ($competitor->wasRecentlyCreated) {
                $added[] = $domain;
                SnapshotCompetitor::dispatch($competitor->id);
            }
        }

        return ['added' => $added, 'skipped' => $skipped];
    }
}
