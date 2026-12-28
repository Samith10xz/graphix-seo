<?php

namespace App\Modules\Analytics\Http;

use App\Http\Controllers\Controller;
use App\Modules\Analytics\Jobs\SyncAnalytics;
use App\Modules\Analytics\Models\Ga4Daily;
use App\Modules\Analytics\Models\Ga4Page;
use App\Modules\Analytics\Services\AnalyticsClient;
use App\Modules\Analytics\Services\AnalyticsReport;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GoogleConnection;
use App\Modules\SearchConsole\Services\SearchConsoleClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/** Google Analytics 4: pick the property, then see organic traffic and key events per landing page. */
class AnalyticsController extends Controller
{
    public function __construct(private AnalyticsClient $ga, private AnalyticsReport $report) {}

    public function index(Request $request, Project $project): View
    {
        ProjectController::authorizeProject($request, $project);
        $connection = GoogleConnection::where('workspace_id', $project->workspace_id)->first();
        $allowed = AnalyticsClient::allowed($connection);
        $property = $project->setting('ga4.property');
        $changing = $request->boolean('change');

        $properties = [];
        $error = null;
        if ($allowed && (! $property || $changing)) {
            try {
                $properties = $this->ga->properties($connection);
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }

        $data = [
            'project' => $project, 'connection' => $connection, 'allowed' => $allowed, 'property' => $property,
            'configured' => SearchConsoleClient::configured(), 'properties' => $properties, 'error' => $error,
            'suggested' => AnalyticsClient::suggest($properties, $project->domain), 'ga4' => (array) $project->setting('ga4', []),
            'canManage' => in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true),
            'changing' => $changing, 'hasGsc' => filled($project->setting('gsc.property')),
        ];

        return view('analytics.index', $data + (($property && ! $changing) ? $this->report->build($project) : ['hasData' => false]));
    }

    public function property(Request $request, Project $project): RedirectResponse
    {
        $connection = $this->manageable($request, $project);
        $id = $request->validate(['property' => ['required', 'string', 'regex:/^properties\/\d+$/']])['property'];
        $match = collect($this->ga->properties($connection))->firstWhere('id', $id);
        abort_unless($match, 422, 'That property is not available to the connected Google account.');

        $settings = $project->settings ?? [];
        if (($settings['ga4']['property'] ?? null) !== $id) {
            Ga4Daily::where('project_id', $project->id)->delete();
            Ga4Page::where('project_id', $project->id)->delete();
        }
        $settings['ga4'] = array_merge($settings['ga4'] ?? [], ['property' => $id, 'name' => $match['name']]);
        $project->forceFill(['settings' => $settings])->save();
        SyncAnalytics::dispatch($project->id);

        return redirect()->route('ga4.index', $project)->with('status', "Using {$match['name']}. Pulling the last 3 months of Analytics data now; this takes a minute.");
    }

    public function sync(Request $request, Project $project): RedirectResponse
    {
        $this->manageable($request, $project);
        abort_unless($project->setting('ga4.property'), 422);
        SyncAnalytics::dispatch($project->id);

        return back()->with('status', 'Updating Analytics data. Refresh the page in a minute.');
    }

    private function manageable(Request $request, Project $project): GoogleConnection
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);
        $connection = GoogleConnection::where('workspace_id', $project->workspace_id)->firstOrFail();
        abort_unless(AnalyticsClient::allowed($connection), 422, 'Reconnect with Google and allow Analytics access first.');

        return $connection;
    }
}
