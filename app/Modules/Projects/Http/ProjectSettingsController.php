<?php

namespace App\Modules\Projects\Http;

use App\Http\Controllers\Controller;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use App\Support\Markets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Project settings: name, niche and the markets (countries + languages) the site targets. */
class ProjectSettingsController extends Controller
{
    public const MAX_EXTRA_MARKETS = 5;

    public function edit(Request $request, Project $project): View
    {
        ProjectController::authorizeProject($request, $project);

        return view('projects.settings', [
            'project' => $project,
            'markets' => $project->extraMarkets(),
            'canManage' => self::canManage($request, $project),
        ]);
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(self::canManage($request, $project), 403);

        $known = fn ($a, $v, $fail) => $v === null || $v === '' || Markets::exists((string) $v) ? null : $fail('Choose a country from the list.');
        $in = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'niche' => ['nullable', 'string', 'max:120'],
            'country' => ['required', 'string', 'size:2', $known],
            'language' => ['required', Rule::in(array_keys(Markets::LANGUAGES))],
            'markets' => ['nullable', 'array', 'max:'.self::MAX_EXTRA_MARKETS],
            'markets.*.country' => ['nullable', 'string', $known],
            'markets.*.language' => ['nullable', Rule::in(array_keys(Markets::LANGUAGES))],
        ]);

        $before = $project->markets();
        $country = strtoupper($in['country']);
        $settings = $project->settings ?? [];
        $settings['markets'] = Markets::clean($in['markets'] ?? [], $country, self::MAX_EXTRA_MARKETS);
        $project->forceFill([
            'name' => $in['name'], 'niche' => $in['niche'] ?? null, 'country' => $country,
            'language' => $in['language'], 'settings' => $settings,
        ])->save();

        $changed = $project->markets() !== $before;
        $step = $project->steps()->where('key', 'competitor_analysis')->first();
        if ($changed && $request->boolean('refresh') && $step && $step->status !== ProjectStep::LOCKED) {
            $step->update(['status' => ProjectStep::GENERATING]);
            DiscoverCompetitors::dispatch($project->id, $step->id);

            return redirect()->route('plan.show', [$project, 'competitor_analysis'])
                ->with('status', 'Markets saved. Competitor Analysis is running again for '.self::list($project).'.');
        }

        return back()->with('status', $changed
            ? 'Saved. Markets: '.self::list($project).'. Press Refresh data on Competitor Analysis to find competitors there.'
            : 'Saved.');
    }

    private static function list(Project $project): string
    {
        return implode(', ', array_map(fn ($m) => Markets::name($m['country']), $project->markets()));
    }

    private static function canManage(Request $request, Project $project): bool
    {
        return in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true);
    }
}
