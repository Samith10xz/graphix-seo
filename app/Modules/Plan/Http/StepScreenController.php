<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Competitors\Models\Competitor;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * The screen for one SEO plan step: its data, notes and approval.
 * Step 1 (Competitor Analysis) also manages the competitor list.
 */
class StepScreenController extends Controller
{
    public const MAX_COMPETITORS = 15;

    public function __construct(private PlanService $plan) {}

    public function show(Request $request, Project $project, ProjectStep $step): View
    {
        $this->authorize($request, $project, $step);
        $steps = $project->steps()->where('enabled', true)->get();

        return view('plan.step', [
            'project' => $project,
            'step' => $step,
            'number' => $steps->search(fn ($s) => $s->id === $step->id) + 1,
            'total' => $steps->count(),
            'next' => $steps->first(fn ($s) => $s->position > $step->position),
            'competitors' => $step->key === 'competitor_analysis'
                ? $project->competitors()->orderByDesc('included')->orderByDesc('shared_keywords')->orderBy('domain')->get()
                : collect(),
            'canEdit' => $this->canEdit($request, $project),
            'max' => self::MAX_COMPETITORS,
        ]);
    }

    public function approve(Request $request, Project $project, ProjectStep $step): RedirectResponse
    {
        $this->authorize($request, $project, $step, edit: true);
        if ($request->filled('notes')) {
            $step->update(['notes' => mb_substr((string) $request->input('notes'), 0, 5000)]);
        }

        $problems = $this->plan->approve($step, $request->user());
        if ($problems !== []) {
            return back()->withErrors(['approve' => implode(' ', $problems)]);
        }

        $next = $project->steps()->where('enabled', true)->where('status', '!=', ProjectStep::APPROVED)->orderBy('position')->first();

        return $next
            ? redirect()->route('plan.step', [$project, $next])->with('status', "Approved “{$step->name}”. Step unlocked: {$next->name}.")
            : redirect()->route('projects.show', $project)->with('status', "Approved “{$step->name}”. The plan is complete.");
    }

    public function reopen(Request $request, Project $project, ProjectStep $step): RedirectResponse
    {
        $this->authorize($request, $project, $step, edit: true);
        abort_unless($step->isApproved(), 422);
        $this->plan->reopen($step);

        return back()->with('status', "“{$step->name}” is open for changes again. Later steps keep their state.");
    }

    public function notes(Request $request, Project $project, ProjectStep $step): RedirectResponse
    {
        $this->authorize($request, $project, $step, edit: true);
        $input = $request->validate(['notes' => ['nullable', 'string', 'max:5000']]);
        $step->update(['notes' => $input['notes'] ?? null]);

        return back()->with('status', 'Notes saved.');
    }

    public function regenerate(Request $request, Project $project, ProjectStep $step): RedirectResponse
    {
        $this->authorize($request, $project, $step, edit: true);
        abort_if($step->status === ProjectStep::LOCKED || $step->isApproved(), 422);
        $this->plan->handlerFor($step)->generate($step);

        return back()->with('status', 'Refreshing this step. Data appears within a minute or two (the queue runs every minute).');
    }

    public function addCompetitor(Request $request, Project $project, ProjectStep $step): RedirectResponse
    {
        $this->authorize($request, $project, $step, edit: true);
        abort_unless($step->key === 'competitor_analysis', 404);
        $input = $request->validate(['domain' => ['required', 'string', 'max:255']]);

        try {
            $value = trim($input['domain']);
            $domain = ProjectService::domainOf(ProjectService::normalizeUrl($value));
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['domain' => $e->getMessage()]);
        }
        if ($domain === $project->domain) {
            return back()->withInput()->withErrors(['domain' => 'That is this project’s own site.']);
        }
        if ($project->competitors()->count() >= self::MAX_COMPETITORS && ! $project->competitors()->where('domain', $domain)->exists()) {
            return back()->withInput()->withErrors(['domain' => 'Up to '.self::MAX_COMPETITORS.' competitors. Remove one first.']);
        }

        $competitor = Competitor::firstOrNew(['project_id' => $project->id, 'domain' => $domain]);
        $competitor->forceFill(['included' => true, 'source' => $competitor->exists ? $competitor->source : 'manual'])->save();

        return back()->with('status', "Added {$domain}. Use “Refresh data” to pull its numbers and new insights.");
    }

    public function toggleCompetitor(Request $request, Project $project, ProjectStep $step, Competitor $competitor): RedirectResponse
    {
        $this->authorize($request, $project, $step, edit: true);
        abort_unless($competitor->project_id === $project->id, 404);
        $competitor->update(['included' => ! $competitor->included]);

        return back()->with('status', $competitor->included ? "Keeping {$competitor->domain}." : "Dropped {$competitor->domain} from the analysis.");
    }

    public function removeCompetitor(Request $request, Project $project, ProjectStep $step, Competitor $competitor): RedirectResponse
    {
        $this->authorize($request, $project, $step, edit: true);
        abort_unless($competitor->project_id === $project->id, 404);
        $competitor->delete();

        return back()->with('status', "Removed {$competitor->domain}.");
    }

    private function authorize(Request $request, Project $project, ProjectStep $step, bool $edit = false): void
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless($step->project_id === $project->id && $step->enabled, 404);
        abort_if($step->status === ProjectStep::LOCKED && $edit, 422, 'This step is locked until the one before it is approved.');
        abort_if($edit && ! $this->canEdit($request, $project), 403);
    }

    private function canEdit(Request $request, Project $project): bool
    {
        return in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true);
    }
}
