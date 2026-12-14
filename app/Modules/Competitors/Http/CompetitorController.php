<?php

namespace App\Modules\Competitors\Http;

use App\Http\Controllers\Controller;
use App\Modules\Competitors\Jobs\SnapshotCompetitor;
use App\Modules\Competitors\Models\Competitor;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CompetitorController extends Controller
{
    public const MAX = 15;

    public function store(Request $request, Project $project): RedirectResponse
    {
        $this->authorize($request, $project);
        $request->validate(['domains' => ['required', 'string', 'max:2000']]);

        $added = 0;
        $skipped = [];
        foreach (preg_split('/[\s,]+/', $request->input('domains'), -1, PREG_SPLIT_NO_EMPTY) as $raw) {
            try {
                $domain = ProjectService::domainOf(ProjectService::normalizeUrl($raw));
            } catch (InvalidArgumentException) {
                $skipped[] = $raw;
                continue;
            }
            if (! preg_match('/^(?=.{4,253}$)([a-z0-9-]+\.)+[a-z]{2,}$/i', $domain) || $domain === $project->domain) {
                $skipped[] = $raw;
                continue;
            }
            if ($project->competitors()->count() >= self::MAX) {
                $skipped[] = $raw;
                continue;
            }
            $competitor = $project->competitors()->firstOrCreate(['domain' => $domain], ['source' => 'manual']);
            if ($competitor->wasRecentlyCreated) {
                $added++;
                SnapshotCompetitor::dispatch($competitor->id);
            }
        }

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
