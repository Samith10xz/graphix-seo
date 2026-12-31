<?php

namespace App\Modules\Plan\Worklist;

use App\Contracts\PlanStepHandler;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;

/**
 * A plan step that is a list to work through: titles to write, links to add, errors to fix. One screen
 * (plan/worklist.blade.php), one controller and the connector's tools serve them all; a step only says
 * what its rows are.
 *
 * Rows are worked out from the crawl, the keywords and the steps before each time they are read. Stored
 * in the step's data are only:
 *   items  id => {values?, status?, at, by?, auto?}  what the team (or the AI, by: ai) filled in or decided
 *   live   id => {at, ...}                           what was seen on the live site since the last crawl
 * Approving also stores the suggestions the team left as they were (auto), so later steps build on them.
 *
 * A row: id, group, title, sub, path?, volume?, status, checks [{ok, text}], fields [{key, label, type, value,
 * suggested, current?, min?, max?, options?}], info [{label, text|items}], link? {label, url}
 */
abstract class Worklist implements PlanStepHandler
{
    /** ok = nothing to do, worked out by the app; the others are the team's. */
    public const STATUSES = ['todo' => 'To do', 'done' => 'Done', 'ok' => 'Fine', 'skip' => 'Not needed'];

    /** Rows one request may open on the live site or send to the AI. */
    public const LIVE_BATCH = 5;

    public const AI_BATCH = 2;

    /**
     * What the screen says and offers: intro, groups [key => label], open (editors always visible),
     * ai / live (button labels), redirects (offer the redirect file).
     */
    abstract public function screen(Project $project): array;

    /** @return list<array<string,mixed>> */
    abstract protected function build(Project $project, ProjectStep $step, array $items, array $live): array;

    /** @return list<array<string,mixed>> */
    public function rows(ProjectStep $step): array
    {
        $items = $this->items($step);

        return array_map(function ($row) use ($items) {
            $item = $items[$row['id']] ?? [];
            $row += ['sub' => null, 'path' => null, 'volume' => null, 'checks' => [], 'fields' => [], 'info' => [], 'link' => null];
            $row['auto'] = $row['status'];
            $row['status'] = $item['status'] ?? $row['status'];
            $row['by'] = empty($item['auto']) ? ($item['by'] ?? null) : null;
            $row['edited'] = isset($item['values']) && empty($item['auto']);

            return $row;
        }, $this->build($step->project, $step, $items, $this->live($step)));
    }

    /** While the step is open only what the team decided; the rest follows the site. */
    public function items(ProjectStep $step): array
    {
        $items = (array) ($step->data['items'] ?? []);

        return $step->isApproved() ? $items : array_filter($items, fn ($i) => empty($i['auto']));
    }

    /** Things seen on the live site after the last crawl; a newer crawl has seen it all since. */
    public function live(ProjectStep $step): array
    {
        $crawled = self::crawl($step->project)?->finished_at;

        return array_filter((array) ($step->data['live'] ?? []), fn ($l) => ! $crawled || $crawled->lt($l['at']));
    }

    /**
     * Look at these rows on the live site.
     *
     * @return array<string, array<string,mixed>> id => facts, each with "at"
     */
    public function look(Project $project, array $rows): array
    {
        return [];
    }

    /**
     * Let the AI fill in these rows.
     *
     * @return array<string, array<string,string>> id => field values
     */
    public function write(Project $project, array $rows): array
    {
        return [];
    }

    /** @return list<string> what stops approval */
    protected function blockers(array $rows): array
    {
        return [];
    }

    protected function onApproved(ProjectStep $step, array $rows): void {}

    public function generate(ProjectStep $step): void
    {
        $step->update(['status' => ProjectStep::REVIEW]);
    }

    public function validate(ProjectStep $step): array
    {
        return $this->blockers($this->rows($step));
    }

    public function approved(ProjectStep $step): void
    {
        $items = array_filter((array) ($step->data['items'] ?? []), fn ($i) => empty($i['auto']));
        $step->update(['data' => array_merge($step->data ?? [], ['items' => $items])]); // what an earlier approval stored is worked out again
        $rows = $this->rows($step);
        foreach ($rows as $row) {
            if ($row['fields'] !== [] && ! isset($items[$row['id']]['values'])) {
                $items[$row['id']] = ($items[$row['id']] ?? ['auto' => true]) + ['values' => array_column($row['fields'], 'value', 'key'), 'at' => now()->toIso8601String()];
            }
        }
        $step->update(['data' => array_merge($step->data ?? [], ['items' => $items])]);
        $this->onApproved($step, $rows);
    }

    public static function crawl(Project $project): ?Crawl
    {
        return $project->crawls()->where('status', 'done')->latest('id')->first();
    }

    /** What a field holds: the team's text, or the suggestion. */
    protected static function value(array $items, string $id, string $key, ?string $suggested): string
    {
        return (string) ($items[$id]['values'][$key] ?? $suggested);
    }

    protected static function check(?bool $ok, string $text): array
    {
        return ['ok' => $ok, 'text' => $text];
    }

    protected static function failing(array $row): bool
    {
        return in_array(false, array_column($row['checks'], 'ok'), true);
    }
}
