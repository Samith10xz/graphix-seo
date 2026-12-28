<?php

namespace App\Modules\Crawler\Http;

use App\Http\Controllers\Controller;
use App\Modules\Crawler\Analysis\Extractor;
use App\Modules\Crawler\Services\CrawlCompare;
use App\Modules\Crawler\Services\CrawlOptions;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Crawl settings (the drawer in the Crawl Explorer) and the crawl comparison page. */
class CrawlSettingsController extends Controller
{
    public function save(Request $request, Project $project, ProjectService $projects): RedirectResponse
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);

        $in = $request->validate([
            'max_pages' => ['required', 'integer', 'min:10', 'max:'.(int) config('crawler.max_pages', 1000)],
            'speed' => ['required', Rule::in(array_keys(CrawlOptions::SPEEDS))],
            'user_agent' => ['required', Rule::in(array_keys(CrawlOptions::AGENTS))],
            'schedule' => ['required', Rule::in(array_keys(CrawlOptions::SCHEDULES))],
            'max_depth' => ['nullable', 'integer', 'min:0', 'max:50'],
            'respect_robots' => ['nullable', 'boolean'],
            'include' => ['nullable', 'string', 'max:3000'],
            'exclude' => ['nullable', 'string', 'max:3000'],
            'rules' => ['nullable', 'array', 'max:'.CrawlOptions::MAX_RULES],
            'rules.*.name' => ['nullable', 'string', 'max:40'],
            'rules.*.type' => ['nullable', Rule::in(array_keys(CrawlOptions::RULE_TYPES))],
            'rules.*.value' => ['nullable', 'string', 'max:500'],
            'rules.*.output' => ['nullable', Rule::in(['text', 'count'])],
        ]);

        $lines = fn (?string $text) => array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/', (string) $text)), 'strlen')));
        $include = array_slice($lines($in['include'] ?? ''), 0, 30);
        $exclude = array_slice($lines($in['exclude'] ?? ''), 0, 30);
        $errors = [];
        foreach ([...$include, ...$exclude] as $pattern) {
            if ($problem = CrawlOptions::patternProblem($pattern)) {
                $errors['include'] = $problem;
            }
        }

        $rules = [];
        foreach ($in['rules'] ?? [] as $i => $r) {
            if (trim((string) ($r['value'] ?? '')) === '') {
                continue; // an empty row is not a rule
            }
            $rule = ['name' => trim((string) ($r['name'] ?? '')) ?: 'Rule '.($i + 1), 'type' => $r['type'] ?? 'contains',
                'value' => trim((string) $r['value']), 'output' => ($r['type'] ?? 'contains') === 'contains' ? 'count' : ($r['output'] ?? 'text')];
            if ($problem = Extractor::problem($rule)) {
                $errors["rules.{$i}.value"] = "{$rule['name']}: {$problem}";
            }
            if (in_array($rule['name'], array_column($rules, 'name'), true)) {
                $errors["rules.{$i}.name"] = "Two rules are called \"{$rule['name']}\". Give each a different name.";
            }
            $rules[] = $rule;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $settings = $project->settings ?? [];
        $settings['max_pages'] = (int) $in['max_pages'];
        $settings['respect_robots'] = $request->boolean('respect_robots');
        $settings['crawl'] = [
            'speed' => $in['speed'], 'user_agent' => $in['user_agent'], 'schedule' => $in['schedule'],
            'max_depth' => isset($in['max_depth']) ? (int) $in['max_depth'] : null,
            'include' => $include, 'exclude' => $exclude, 'rules' => $rules,
        ];
        $project->forceFill(['settings' => $settings])->save();

        if ($request->boolean('recrawl') && ! $project->crawls()->whereIn('status', ['queued', 'running'])->exists()) {
            $projects->startCrawl($project);

            return redirect()->route('projects.show', $project)->with('status', 'Crawl settings saved. A new crawl with them has started.');
        }

        return back()->with('status', 'Crawl settings saved. They apply from the next crawl.');
    }

    public function compare(Request $request, Project $project, CrawlCompare $compare): View
    {
        ProjectController::authorizeProject($request, $project);
        $done = $project->crawls()->where('status', 'done')->latest('id')->limit(20)->get(['id', 'finished_at', 'pages_crawled', 'seo_score']);
        $now = $request->filled('crawl') ? $done->firstWhere('id', (int) $request->query('crawl')) : $done->first();
        $before = $request->filled('with') ? $done->firstWhere('id', (int) $request->query('with')) : ($now ? $done->where('id', '<', $now->id)->first() : null);
        if ($now && $before && $before->id >= $now->id) {
            [$now, $before] = [$before, $now]; // always compare newer against older
        }
        $list = array_key_exists((string) $request->query('list'), CrawlCompare::LISTS) ? $request->query('list') : null;

        $result = $now && $before ? $compare->compare($project->crawls()->find($now->id), $project->crawls()->find($before->id)) : null;
        if ($result && ! $list) {
            $list = collect($result['counts'])->filter()->keys()->first() ?? 'added';
        }

        return view('crawler.compare', ['project' => $project, 'done' => $done, 'now' => $now, 'before' => $before, 'result' => $result, 'list' => $list]);
    }
}
