<?php

namespace App\Modules\SearchConsole\Http;

use App\Http\Controllers\Controller;
use App\Modules\Projects\Http\ProjectController;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GoogleConnection;
use App\Modules\SearchConsole\Services\SearchConsoleClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/** "Connect with Google": one read-only sign-in per workspace, used for Search Console and Google Analytics. */
class GoogleAuthController extends Controller
{
    public function __construct(private SearchConsoleClient $gsc) {}

    public function connect(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeManager($request, $project);
        abort_unless(SearchConsoleClient::configured(), 503, 'Google sign-in is not set up on this server yet.');

        $state = Str::random(40);
        $return = $request->input('return') === 'ga4' ? 'ga4.index' : 'gsc.index';
        $request->session()->put('google_oauth', ['state' => $state, 'project' => $project->id, 'return' => $return]);

        return redirect()->away($this->gsc->authUrl(route('google.callback'), $state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $saved = $request->session()->pull('google_oauth');
        $project = Project::find($saved['project'] ?? 0);
        abort_unless($project && hash_equals((string) ($saved['state'] ?? ''), (string) $request->query('state')), 400, 'This sign-in link has expired. Start again from the Search Console tab.');
        $this->authorizeManager($request, $project);
        $back = redirect()->route(in_array($saved['return'] ?? null, ['gsc.index', 'ga4.index'], true) ? $saved['return'] : 'gsc.index', $project);

        if ($request->filled('error')) {
            return $back->withErrors(['google' => $request->query('error') === 'access_denied'
                ? 'Google access was not granted, so nothing was connected.'
                : 'Google sign-in stopped: '.$request->query('error')]);
        }

        try {
            $tokens = $this->gsc->exchangeCode((string) $request->query('code'), route('google.callback'));
        } catch (Throwable $e) {
            return $back->withErrors(['google' => $e->getMessage()]);
        }

        // Google lets people untick individual permissions on its consent screen.
        $scope = (string) $tokens['scope'];
        $gsc = str_contains($scope, 'webmasters');
        $analytics = str_contains($scope, 'analytics');
        if (! $gsc && ! $analytics) {
            return $back->withErrors(['google' => 'Google signed you in but did not allow Search Console or Analytics access. Click Connect with Google again and tick the boxes for Search Console and Google Analytics data on Google\'s screen.']);
        }

        $existing = GoogleConnection::where('workspace_id', $project->workspace_id)->first();
        $refresh = $tokens['refresh_token'] ?? $existing?->refresh_token;
        if (! $refresh) {
            return $back->withErrors(['google' => 'Google did not grant offline access. Remove "Graphix SEO" at myaccount.google.com/permissions, then connect again.']);
        }

        GoogleConnection::updateOrCreate(['workspace_id' => $project->workspace_id], [
            'user_id' => $request->user()->id,
            'google_email' => $tokens['email'],
            'access_token' => $tokens['access_token'],
            'refresh_token' => $refresh,
            'expires_at' => now()->addSeconds($tokens['expires_in']),
            'scopes' => $tokens['scope'],
        ]);

        $missing = ! $gsc ? ' Search Console access was not allowed, so that tab stays empty until you reconnect.' : (! $analytics ? ' Analytics access was not allowed, so that tab stays empty until you reconnect.' : '');

        return $back->with('status', 'Google connected'.($tokens['email'] ? " as {$tokens['email']}" : '').'. Now choose the property for this project.'.$missing);
    }

    public function disconnect(Request $request, Project $project): RedirectResponse
    {
        $this->authorizeManager($request, $project);
        GoogleConnection::where('workspace_id', $project->workspace_id)->delete();

        return redirect()->route($request->input('return') === 'ga4' ? 'ga4.index' : 'gsc.index', $project)->with('status', 'Google disconnected for this workspace (Search Console and Analytics). Stored data stays until it is replaced.');
    }

    private function authorizeManager(Request $request, Project $project): void
    {
        ProjectController::authorizeProject($request, $project);
        abort_unless(in_array($request->user()->roleIn($project->workspace), ['owner', 'manager'], true), 403);
    }
}
