<?php

namespace App\Modules\Plan\Http;

use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\Request;

/** Owners and managers change the plan; other members of the workspace only read it. */
trait ManagesSteps
{
    private function manageable(Request $request, Project $project, string $key): ProjectStep
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless($this->canManage($request, $project), 403);

        return $project->steps()->where('key', $key)->firstOrFail();
    }

    private function canManage(Request $request, Project $project): bool
    {
        return in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true);
    }
}
