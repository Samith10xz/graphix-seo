<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Keywords\Jobs\AnalyseIntent;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Plan step 3 actions: run the analysis, and set intent or Not targeting for chosen keywords. */
class IntentAnalysisController extends Controller
{
    public const INTENTS = ['informational' => 'Informational', 'commercial' => 'Commercial', 'transactional' => 'Transactional', 'navigational' => 'Navigational'];

    public function analyse(Request $request, Project $project): RedirectResponse
    {
        $step = $this->step($request, $project);
        $step->update(['status' => ProjectStep::GENERATING]);
        AnalyseIntent::dispatch($step->id);

        return redirect()->route('plan.show', [$project, 'intent_analysis'])
            ->with('status', 'Analysing intent. This page refreshes by itself; Google results for page types come in over the next 10–30 minutes.');
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $this->step($request, $project);
        $in = $request->validate([
            'keywords' => ['required', 'array', 'max:500'], 'keywords.*' => ['integer'],
            'action' => ['required', 'in:'.implode(',', array_keys(self::INTENTS)).',not_targeting'],
        ]);
        $rows = $project->keywords()->whereIn('id', $in['keywords']);
        $n = $in['action'] === 'not_targeting'
            ? $rows->update(['status' => 'not_targeting', 'rank_task_id' => null, 'rank_task_at' => null])
            : $rows->update(['intent' => $in['action']]);

        return back()->with('status', $in['action'] === 'not_targeting'
            ? "{$n} keyword(s) marked Not targeting."
            : "{$n} keyword(s) set to ".self::INTENTS[$in['action']].'.');
    }

    private function step(Request $request, Project $project): ProjectStep
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);
        $step = $project->steps()->where('key', 'intent_analysis')->firstOrFail();
        abort_if(in_array($step->status, [ProjectStep::LOCKED, ProjectStep::APPROVED], true), 422, 'This step is not open for changes.');

        return $step;
    }
}
