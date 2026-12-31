<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Worklist\WorklistService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** The screen's requests for every plan step that is a worklist. */
class WorklistController extends Controller
{
    public function __construct(private WorklistService $worklists) {}

    public function update(Request $request, Project $project, string $key): JsonResponse
    {
        $step = $this->step($request, $project, $key);
        $in = $request->validate(['changes' => ['required', 'array', 'min:1', 'max:500'], 'changes.*.id' => ['required', 'string', 'max:700'],
            'changes.*.values' => ['sometimes', 'array'], 'changes.*.values.*' => ['nullable', 'string', 'max:12000'],
            'changes.*.status' => ['sometimes', 'nullable', 'string'], 'changes.*.reset' => ['sometimes', 'boolean']]);

        return $this->state($this->worklists->change($step, $in['changes']));
    }

    /** Check rows on the live site, or let the AI fill them in; a few at a time, so no request runs long. */
    public function run(Request $request, Project $project, string $key): JsonResponse
    {
        $step = $this->step($request, $project, $key);
        $in = $request->validate(['action' => ['required', 'in:live,ai'], 'ids' => ['required', 'array', 'min:1', 'max:10'], 'ids.*' => ['string', 'max:700']]);
        try {
            return $this->state($in['action'] === 'live' ? $this->worklists->look($step, $in['ids']) : $this->worklists->write($step, $in['ids']));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function state(ProjectStep $step): JsonResponse
    {
        $handler = $this->worklists->handler($step);

        return response()->json(['rows' => $handler->rows($step), 'problems' => $step->isApproved() ? [] : $handler->validate($step)]);
    }

    private function step(Request $request, Project $project, string $key): ProjectStep
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);
        $step = $project->steps()->where('key', $key)->firstOrFail();
        abort_unless($this->worklists->handler($step) !== null, 404);

        return $step;
    }
}
