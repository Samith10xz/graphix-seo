<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The SEO Plan tab: one screen per step, approve to unlock the next. */
class PlanController extends Controller
{
    public function __construct(private PlanService $plan) {}

    /** Open the step the team is working on now (or the last one when the plan is complete). */
    public function index(Request $request, Project $project): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        $steps = $this->steps($project);
        $current = $steps->first(fn ($s) => ! $s->isApproved()) ?? $steps->last();

        return redirect()->route('plan.show', [$project, $current->key]);
    }

    public function show(Request $request, Project $project, string $key): View
    {
        ProjectController::authorizeProject($request, $project);
        $steps = $this->steps($project);
        $step = $steps->firstWhere('key', $key) ?? abort(404);

        $data = [
            'project' => $project,
            'steps' => $steps,
            'step' => $step,
            'number' => $steps->search(fn ($s) => $s->id === $step->id) + 1,
            'canManage' => $this->canManage($request, $project),
            'sheet' => $step->definition()['sheet'] ?? null,
        ];

        if ($step->key === 'competitor_analysis') {
            return view('plan.competitors', $data + [
                'competitors' => $project->competitors()->orderByDesc('included')->orderByDesc('shared_keywords')->orderBy('domain')->get(),
            ]);
        }

        return view('plan.step', $data);
    }

    public function approve(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        $problems = $this->plan->approve($step, $request->user());

        if ($problems !== []) {
            return back()->withErrors(['approve' => $problems[0]]);
        }

        $next = $project->steps()->where('enabled', true)->where('status', '!=', ProjectStep::APPROVED)->first();

        return $next
            ? redirect()->route('plan.show', [$project, $next->key])->with('status', "{$step->name} approved. {$next->name} is open now.")
            : redirect()->route('plan.show', [$project, $step->key])->with('status', 'Plan complete: every step is approved.');
    }

    public function reopen(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        abort_unless($step->isApproved(), 422);
        $this->plan->reopen($step);

        return back()->with('status', "{$step->name} is open for edits again.");
    }

    public function notes(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        abort_if($step->status === ProjectStep::LOCKED, 422);
        $step->update($request->validate(['notes' => ['nullable', 'string', 'max:20000']]));

        return back()->with('status', 'Notes saved.');
    }

    /** Run discovery, the home-page comparison and the AI summary again. */
    public function refresh(Request $request, Project $project, string $key): RedirectResponse
    {
        $step = $this->manageable($request, $project, $key);
        abort_unless($step->key === 'competitor_analysis' && in_array($step->status, [ProjectStep::READY, ProjectStep::REVIEW], true), 422);

        $step->update(['status' => ProjectStep::GENERATING]);
        DiscoverCompetitors::dispatch($project->id, $step->id, $request->boolean('discover', true));

        return back()->with('status', 'Refreshing competitor data. This takes a minute or two.');
    }

    /** Plan steps for the project, creating them for projects made before the plan existed. */
    private function steps(Project $project)
    {
        if (! $project->steps()->exists()) {
            $this->plan->initialize($project);
        }

        return $project->steps()->where('enabled', true)->get();
    }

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
