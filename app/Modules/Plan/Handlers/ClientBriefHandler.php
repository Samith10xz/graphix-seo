<?php

namespace App\Modules\Plan\Handlers;

use App\Contracts\PlanStepHandler;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Support\ClientBrief;

/** A form with the client's own facts. SuggestBrief can fill the empty fields from the website. */
class ClientBriefHandler implements PlanStepHandler
{
    public function generate(ProjectStep $step): void
    {
        $step->update(['status' => ProjectStep::REVIEW]);
    }

    public function validate(ProjectStep $step): array
    {
        $brief = $step->data['brief'] ?? [];
        $missing = array_filter(ClientBrief::REQUIRED, fn ($f) => blank($brief[$f] ?? null));

        return $missing
            ? ['Fill in and save first: '.implode(', ', array_map(fn ($f) => ClientBrief::FIELDS[$f][0], $missing)).'.']
            : [];
    }
}
