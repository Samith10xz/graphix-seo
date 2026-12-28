<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Plan\Handlers\KeywordClusteringHandler;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Plan step 4 actions: group keywords, rename a cluster, move keywords to another or a new cluster. */
class KeywordClusteringController extends Controller
{
    public function run(Request $request, Project $project): RedirectResponse
    {
        $n = KeywordClusteringHandler::run($this->step($request, $project));

        return redirect()->route('plan.show', [$project, 'keyword_clustering'])->with('status', "Grouped the Keyword Map into {$n} clusters.");
    }

    public function rename(Request $request, Project $project): RedirectResponse
    {
        $this->step($request, $project);
        $in = $request->validate(['from' => ['required', 'string', 'max:255'], 'to' => ['required', 'string', 'max:120']]);
        $to = trim($in['to']);
        $n = $project->keywords()->where('cluster', $in['from'])->update(['cluster' => $to]);

        return back()->with('status', $n ? "Renamed “{$in['from']}” to “{$to}”." : 'That cluster no longer exists.');
    }

    public function move(Request $request, Project $project): RedirectResponse
    {
        $this->step($request, $project);
        $in = $request->validate([
            'keywords' => ['required', 'array', 'max:500'], 'keywords.*' => ['integer'],
            'to' => ['required', 'string', 'max:255'], 'new_name' => ['nullable', 'required_if:to,__new', 'string', 'max:120'],
        ]);
        $to = $in['to'] === '__new' ? trim($in['new_name']) : $in['to'];
        $n = $project->keywords()->whereIn('id', $in['keywords'])->update(['cluster' => $to]);

        return back()->with('status', "Moved {$n} keyword(s) to “{$to}”.");
    }

    private function step(Request $request, Project $project): ProjectStep
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);
        $step = $project->steps()->where('key', 'keyword_clustering')->firstOrFail();
        abort_if(in_array($step->status, [ProjectStep::LOCKED, ProjectStep::APPROVED], true), 422, 'This step is not open for changes.');

        return $step;
    }
}
