<?php

namespace App\Modules\Plan\Http;

use App\Http\Controllers\Controller;
use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Plan\Handlers\KeywordsSitemapHandler;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Plan step 5 actions: change what happens to a cluster's page, or go back to the suggestions. */
class KeywordsSitemapController extends Controller
{
    /** Several clusters at once, so a merge, a split and their undo are each one request. Returns the rows as they are now. */
    public function update(Request $request, Project $project, KeywordSitemap $sitemap): JsonResponse
    {
        $this->authorizeManager($request, $project);
        $in = $request->validate([
            'changes' => ['required', 'array', 'min:1', 'max:500'],
            'changes.*.cluster' => ['required', 'string', 'max:255'],
            'changes.*.reset' => ['sometimes', 'boolean'],
            'changes.*.action' => ['required_without:changes.*.reset', Rule::in(array_keys(KeywordSitemap::ACTIONS))],
            'changes.*.path' => ['required_without:changes.*.reset', 'string', 'max:500'],
        ]);
        $pages = $sitemap->sitePages($project);
        $clusters = $project->keywords()->targeting()->whereNotNull('cluster')->distinct()->pluck('cluster')->flip();

        $choices = DB::transaction(function () use ($in, $project, $pages, $clusters) {
            $step = $this->openStep($project);
            $choices = (array) ($step->data['choices'] ?? []);
            foreach ($in['changes'] as $c) {
                if (! $clusters->has($c['cluster'])) {
                    throw ValidationException::withMessages(['changes' => "“{$c['cluster']}” is no longer a cluster in Step 4. Reload the page."]);
                }
                if ($c['reset'] ?? false) {
                    unset($choices[$c['cluster']]);

                    continue;
                }
                $path = $this->cleanPath($project, $c['path']);
                $action = $c['action'];
                if ($action !== 'skip' && $pages->isNotEmpty()) { // a page that exists is not built, one that does not cannot be kept
                    $action = $pages->has($path) ? ($action === 'build' ? 'improve' : $action) : 'build';
                }
                $choices[$c['cluster']] = ['action' => $action, 'path' => $path];
            }
            $step->update(['data' => array_merge($step->data ?? [], ['choices' => $choices])]);

            return KeywordsSitemapHandler::choices($step);
        });

        return response()->json(['rows' => $sitemap->rows($project, $choices, $pages)]);
    }

    public function reset(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeManager($request, $project);
        DB::transaction(function () use ($project) {
            $step = $this->openStep($project);
            $step->update(['data' => array_merge($step->data ?? [], ['choices' => []])]);
        });

        return redirect()->route('plan.show', [$project, 'keywords_sitemap'])->with('status', 'Every page is back to its suggestion.');
    }

    private function cleanPath(Project $project, string $input): string
    {
        $input = trim($input);
        $host = parse_url($input, PHP_URL_HOST);
        $bare = fn ($h) => preg_replace('/^www\./', '', mb_strtolower((string) $h));
        if ($host && $bare($host) !== $bare($project->domain)) {
            throw ValidationException::withMessages(['path' => "Use an address on {$project->domain}."]);
        }
        $path = KeywordSitemap::path($input);
        if (preg_match('/[\s<>"\'\\\\]/', $path)) {
            throw ValidationException::withMessages(['path' => 'Use letters, numbers and hyphens in the address, for example /collections/baby-blankets.']);
        }

        return $path;
    }

    private function authorizeManager(Request $request, Project $project): void
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);
    }

    private function openStep(Project $project): ProjectStep
    {
        $step = $project->steps()->where('key', 'keywords_sitemap')->lockForUpdate()->firstOrFail();
        abort_if(in_array($step->status, [ProjectStep::LOCKED, ProjectStep::APPROVED], true), 422, 'This step is not open for changes.');

        return $step;
    }
}
