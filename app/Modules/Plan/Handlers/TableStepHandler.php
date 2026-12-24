<?php

namespace App\Modules\Plan\Handlers;

use App\Contracts\PlanStepHandler;
use App\Modules\Plan\Jobs\GenerateStep;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Support\StepResult;
use App\Modules\Projects\Models\Project;
use InvalidArgumentException;

/**
 * A step that collects rows for the team to edit, approve or dismiss.
 * Subclasses say what to collect (build) and how to show it (columns).
 */
abstract class TableStepHandler implements PlanStepHandler
{
    /** Rebuild the rows after each crawl while the step is open? */
    public const REFRESH_AFTER_CRAWL = true;

    /** Keep collecting after the step is approved (trackers). */
    public const LIVE = false;

    /** Can the team approve or dismiss single rows? */
    public const DECIDE = true;

    /** One or two sentences for the step's screen. */
    abstract public function intro(): string;

    /**
     * Columns in display order: key => [label, type, options].
     * Types: text, url, num, pill (options: value => css class), long, code.
     * 'edit' in the options makes the column editable: true, or a list of allowed values.
     *
     * @return array<string, array{0:string, 1:string, 2?:array}>
     */
    abstract public function columns(): array;

    abstract public function build(Project $project, ProjectStep $step): StepResult;

    /**
     * The fix this row stands for once approved, or null when there is nothing to do.
     *
     * @return ?array{title:string, detail?:?string, url?:?string, check?:?array}
     */
    public function task(StepRow $row): ?array
    {
        return null;
    }

    /** Check and clean one edited value. @throws InvalidArgumentException with a message for the user */
    public function cleanEdit(Project $project, string $column, string $value): string
    {
        return $value;
    }

    public function generate(ProjectStep $step): void
    {
        if (! $step->isApproved()) {
            $step->update(['status' => ProjectStep::GENERATING]);
        }
        // afterCommit: the project may still be inside its creation transaction
        GenerateStep::dispatch($step->id)->afterCommit();
    }

    public function validate(ProjectStep $step): array
    {
        $needs = $step->data['needs'] ?? null;

        return $needs && blank($step->notes)
            ? [$needs.' To approve without it, write the reason in the team notes first.']
            : [];
    }

    /** Rows that count when the step is approved. */
    protected function kept(ProjectStep $step)
    {
        return $step->rows()->where('state', '!=', StepRow::DISMISSED)->get();
    }
}
