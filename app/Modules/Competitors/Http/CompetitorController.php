<?php

namespace App\Modules\Competitors\Http;

use App\Http\Controllers\Controller;
use App\Modules\Competitors\Models\Competitor;
use App\Modules\Competitors\Services\CompetitorService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CompetitorController extends Controller
{
    public const MAX = CompetitorService::MAX;

    public function store(Request $request, Project $project, CompetitorService $competitors): RedirectResponse
    {
        $this->authorize($request, $project);
        $request->validate(['domains' => ['required', 'string', 'max:2000']]);

        $result = $competitors->add($project, preg_split('/[\s,]+/', $request->input('domains'), -1, PREG_SPLIT_NO_EMPTY));
        $added = count($result['added']);
        $skipped = $result['skipped'];

        $message = $added ? "Added {$added} competitor(s). Their home pages are checked within a minute." : 'No new competitors added.';
        if ($skipped) {
            $message .= ' Skipped: '.implode(', ', array_slice($skipped, 0, 5)).' (not a valid domain, your own site, or over the limit of '.self::MAX.').';
        }

        return back()->with('status', $message);
    }

    public function update(Request $request, Project $project, Competitor $competitor): RedirectResponse
    {
        $this->authorize($request, $project, $competitor);
        $competitor->update($request->validate(['included' => ['required', 'boolean']]));

        return back()->with('status', $competitor->included ? "{$competitor->domain} is included again." : "{$competitor->domain} is left out of the analysis.");
    }

    public function destroy(Request $request, Project $project, Competitor $competitor): RedirectResponse
    {
        $this->authorize($request, $project, $competitor);
        $competitor->delete();

        return back()->with('status', "Removed {$competitor->domain}.");
    }

    private function authorize(Request $request, Project $project, ?Competitor $competitor = null): void
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);
        abort_if($competitor && $competitor->project_id !== $project->id, 404);
    }
}
