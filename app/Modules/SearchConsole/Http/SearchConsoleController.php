<?php

namespace App\Modules\SearchConsole\Http;

use App\Http\Controllers\Controller;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Jobs\SyncSearchConsole;
use App\Modules\SearchConsole\Models\GoogleConnection;
use App\Modules\SearchConsole\Models\GscDaily;
use App\Modules\SearchConsole\Models\GscQuery;
use App\Modules\SearchConsole\Services\SearchConsoleClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

class SearchConsoleController extends Controller
{
    public function __construct(private SearchConsoleClient $gsc) {}

    public function index(Request $request, Project $project): View
    {
        ProjectController::authorizeProject($request, $project);
        $connection = GoogleConnection::where('workspace_id', $project->workspace_id)->first();
        $property = $project->setting('gsc.property');

        // Property picker: only when connected and none chosen yet (or ?change=1).
        $sites = [];
        $sitesError = null;
        if ($connection && (! $property || $request->boolean('change'))) {
            try {
                $sites = $this->gsc->sites($connection);
            } catch (Throwable $e) {
                $sitesError = $e->getMessage();
            }
        }

        $data = ['project' => $project, 'connection' => $connection, 'property' => $property,
            'configured' => SearchConsoleClient::configured(), 'sites' => $sites, 'sitesError' => $sitesError,
            'suggested' => SearchConsoleClient::suggest($sites, $project->domain), 'gsc' => $project->setting('gsc', []),
            'canManage' => in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true),
            'changing' => $request->boolean('change')];

        if (! $property || $request->boolean('change')) {
            return view('search-console.index', $data + ['hasData' => false]);
        }

        return view('search-console.index', $data + $this->report($project));
    }

    public function property(Request $request, Project $project): RedirectResponse
    {
        $connection = $this->manageable($request, $project);
        $site = $request->validate(['property' => ['required', 'string', 'max:300']])['property'];
        abort_unless(in_array($site, $this->gsc->sites($connection), true), 422, 'That property is not available to the connected Google account.');

        $settings = $project->settings ?? [];
        $changed = ($settings['gsc']['property'] ?? null) !== $site;
        $settings['gsc'] = array_merge($settings['gsc'] ?? [], ['property' => $site]);
        $project->forceFill(['settings' => $settings])->save();
        if ($changed) {
            GscDaily::where('project_id', $project->id)->delete();
            GscQuery::where('project_id', $project->id)->delete();
        }
        SyncSearchConsole::dispatch($project->id);

        return redirect()->route('gsc.index', $project)->with('status', "Using {$site}. Pulling the last 3 months of data now; this takes a minute.");
    }

    public function sync(Request $request, Project $project): RedirectResponse
    {
        $this->manageable($request, $project);
        abort_unless($project->setting('gsc.property'), 422);
        SyncSearchConsole::dispatch($project->id);

        return back()->with('status', 'Updating Search Console data. Refresh the page in a minute.');
    }

    /** Send chosen search terms to the keyword tracker, mapped to the page they rank with. */
    public function addKeywords(Request $request, Project $project, KeywordService $keywords): RedirectResponse
    {
        $this->manageable($request, $project);
        $ids = $request->validate(['rows' => ['required', 'array', 'max:100'], 'rows.*' => ['integer']])['rows'];

        $entries = GscQuery::where('project_id', $project->id)->whereIn('id', $ids)->get()
            ->map(fn ($q) => [$q->query, str_starts_with($q->page, 'http') && str_contains($q->page, $project->domain) ? $q->page : null])
            ->all();

        try {
            $added = $keywords->add($project, $entries);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['rows' => $e->getMessage()]);
        }

        return back()->with('status', $added
            ? "Added {$added} search term(s) to the keyword tracker, each mapped to the page it ranks with."
            : 'Those search terms are already in the keyword tracker.');
    }

    /** Numbers for the report screen. */
    private function report(Project $project): array
    {
        $daily = GscDaily::where('project_id', $project->id)->orderBy('date')->get();
        // Last 28 days vs the 28 days before them, by date (gaps in Google's data do not shift the windows).
        // Google is usually 1–3 days behind, so count back from its newest day; otherwise the current
        // period has fewer days than the one before and steady traffic looks like a drop.
        $newest = max((string) ($daily->last()?->date ?? ''), now()->subDays(4)->toDateString());
        $cut = Carbon::parse($newest)->subDays(28)->toDateString();
        $from = Carbon::parse($newest)->subDays(56)->toDateString();
        $last = $daily->filter(fn ($d) => (string) $d->date > $cut);
        $prev = $daily->filter(fn ($d) => (string) $d->date > $from && (string) $d->date <= $cut);
        $sum = fn (Collection $rows) => [
            'clicks' => (int) $rows->sum('clicks'),
            'impressions' => (int) $rows->sum('impressions'),
            'ctr' => $rows->sum('impressions') > 0 ? $rows->sum('clicks') / $rows->sum('impressions') : 0,
            // impression-weighted average position
            'position' => $rows->sum('impressions') > 0 ? $rows->sum(fn ($r) => (float) $r->position * $r->impressions) / $rows->sum('impressions') : null,
        ];

        $tracked = $project->keywords()->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();
        $queries = GscQuery::where('project_id', $project->id);

        // Search terms totalled across pages
        $topQueries = (clone $queries)->select('query', DB::raw('SUM(clicks) as clicks'), DB::raw('SUM(impressions) as impressions'),
            DB::raw('SUM(position * impressions) / NULLIF(SUM(impressions), 0) as position'), DB::raw('MIN(id) as id'), DB::raw('COUNT(*) as pages'))
            ->groupBy('query')->orderByDesc('clicks')->orderByDesc('impressions')->limit(50)->get();

        $pages = (clone $queries)->select('page', DB::raw('SUM(clicks) as clicks'), DB::raw('SUM(impressions) as impressions'),
            DB::raw('COUNT(DISTINCT query) as terms'))
            ->groupBy('page')->orderByDesc('clicks')->orderByDesc('impressions')->limit(15)->get();

        // "Almost page 1": seen a lot, ranking 4–20, by impressions
        $opportunities = (clone $queries)->whereBetween('position', [4, 20])->where('impressions', '>=', 20)
            ->orderByDesc('impressions')->limit(25)->get();

        return [
            'hasData' => $daily->isNotEmpty(),
            'daily' => $last->values(),
            'now' => $sum($last),
            'before' => $prev->count() >= 7 ? $sum($prev) : null,
            'topQueries' => $topQueries,
            'pages' => $pages,
            'opportunities' => $opportunities,
            'tracked' => $tracked,
            'queryCount' => (clone $queries)->distinct()->count('query'),
        ];
    }

    private function manageable(Request $request, Project $project): GoogleConnection
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);

        return GoogleConnection::where('workspace_id', $project->workspace_id)->firstOrFail();
    }
}
