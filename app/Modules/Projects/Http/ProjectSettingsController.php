<?php

namespace App\Modules\Projects\Http;

use App\Http\Controllers\Controller;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Edit a project's market and crawl settings after it was created. */
class ProjectSettingsController extends Controller
{
    public function __construct(private PlanService $plan) {}

    public function edit(Request $request, Project $project): View
    {
        ProjectController::authorizeProject($request, $project);

        return view('projects.settings', [
            'project' => $project,
            'countries' => ProjectController::COUNTRIES,
            'languages' => ProjectController::LANGUAGES,
            'pageLimits' => array_values(array_filter(ProjectController::PAGE_LIMITS, fn ($l) => $l <= (int) config('crawler.max_pages', 1000))),
            'competitorStep' => $project->steps()->where('key', 'competitor_analysis')->first(),
        ]);
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);

        $input = $request->validate([
            'country' => ['required', Rule::in(array_keys(ProjectController::COUNTRIES))],
            'language' => ['required', Rule::in(array_keys(ProjectController::LANGUAGES))],
            'niche' => ['nullable', 'string', 'max:120'],
            'max_pages' => ['required', 'integer', Rule::in(ProjectController::PAGE_LIMITS), 'max:'.(int) config('crawler.max_pages', 1000)],
        ]);

        $marketChanged = $input['country'] !== $project->country || $input['language'] !== $project->language;

        $project->update([
            'country' => $input['country'],
            'language' => $input['language'],
            'niche' => filled($input['niche'] ?? null) ? trim($input['niche']) : null,
            'settings' => array_merge($project->settings ?? [], [
                'max_pages' => (int) $input['max_pages'],
                'respect_robots' => $request->boolean('respect_robots'),
                'suggest_competitors' => $request->boolean('suggest_competitors'),
            ]),
        ]);

        // Competitor data depends on the market: refresh step 1 if it is still open.
        $step = $project->steps()->where('key', 'competitor_analysis')->first();
        $rerun = $marketChanged && $request->boolean('rerun_competitors') && $step && ! $step->isApproved() && $step->status !== ProjectStep::LOCKED;
        if ($rerun) {
            $this->plan->handlerFor($step)->generate($step);
        }

        return redirect()->route('projects.settings', $project)->with('status', $rerun
            ? 'Settings saved. Competitor analysis is re-running for the new market.'
            : 'Settings saved.');
    }
}
