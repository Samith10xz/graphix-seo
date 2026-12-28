<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Analytics\Jobs\SyncAnalytics;
use App\Modules\Analytics\Models\Ga4Daily;
use App\Modules\Analytics\Models\Ga4Page;
use App\Modules\Analytics\Services\AnalyticsClient;
use App\Modules\Mcp\Tools\SeoTools;
use App\Modules\Mcp\Tools\ToolError;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GoogleConnection;
use App\Modules\SearchConsole\Models\GscQuery;
use App\Modules\SearchConsole\Services\SearchConsoleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['services.google.client_id' => 'client-123', 'services.google.client_secret' => 'secret-456']);
    }

    private function project(string $role = 'owner'): Project
    {
        $this->user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($this->user->id, ['role' => 'owner']);
        $this->actingAs($this->user)->post('/projects', ['url' => 'lucyandsam.com', 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        if ($role !== 'owner') {
            $workspace->users()->updateExistingPivot($this->user->id, ['role' => $role]);
        }

        return Project::firstOrFail();
    }

    private function connect(Project $project, string $scopes = SearchConsoleClient::SCOPES): GoogleConnection
    {
        return GoogleConnection::create([
            'workspace_id' => $project->workspace_id, 'user_id' => $this->user->id, 'google_email' => 'seo@graphix.test',
            'access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_at' => now()->addHour(), 'scopes' => $scopes,
        ]);
    }

    private function fakeApi(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/accountSummaries')) {
                return Http::response(['accountSummaries' => [
                    ['displayName' => 'Lucy & Sam Ltd', 'propertySummaries' => [['property' => 'properties/111', 'displayName' => 'lucyandsam.com']]],
                    ['displayName' => 'Other', 'propertySummaries' => [['property' => 'properties/222', 'displayName' => 'parcel.lk']]],
                ]]);
            }
            if (str_contains($request->url(), 'properties/111:runReport')) {
                $dims = array_column($request['dimensions'], 'name');
                if ($dims === ['landingPage']) {
                    return Http::response(['rows' => [
                        ['dimensionValues' => [['value' => '/collections/baby']], 'metricValues' => [['value' => '120'], ['value' => '80'], ['value' => '6'], ['value' => '240.5']]],
                        ['dimensionValues' => [['value' => '/blogs/news/gots-guide']], 'metricValues' => [['value' => '60'], ['value' => '30'], ['value' => '0'], ['value' => '0']]],
                        ['dimensionValues' => [['value' => '(not set)']], 'metricValues' => [['value' => '5'], ['value' => '0'], ['value' => '0'], ['value' => '0']]],
                    ]]);
                }
                $organic = isset($request['dimensionFilter']);
                $rows = [];
                for ($i = 60; $i >= 1; $i--) {
                    $base = $i > 28 ? 10 : 15; // 28 days at 15 a day against 28 at 10: +50%
                    $rows[] = ['dimensionValues' => [['value' => now()->subDays($i)->format('Ymd')]], 'metricValues' => $organic
                        ? [['value' => (string) $base], ['value' => '1']]
                        : [['value' => (string) ($base * 3)], ['value' => '20'], ['value' => '2'], ['value' => '50']]];
                }

                return Http::response(['rows' => $rows]);
            }

            return Http::response(['error' => ['message' => 'unexpected']], 500);
        });
    }

    public function test_sign_in_asks_for_analytics_and_returns_to_the_analytics_tab(): void
    {
        $project = $this->project();
        $location = $this->post("/projects/{$project->id}/google/connect", ['return' => 'ga4'])->headers->get('Location');
        $this->assertStringContainsString('analytics.readonly', urldecode($location));

        Http::fake([SearchConsoleClient::TOKEN_URL => Http::response([
            'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3599, 'scope' => 'openid email '.AnalyticsClient::SCOPE, 'id_token' => '',
        ])]);
        $this->get('/google/callback?code=c&state='.session('google_oauth.state'))
            ->assertRedirect("/projects/{$project->id}/analytics")->assertSessionHas('status');
        $this->assertTrue(AnalyticsClient::allowed(GoogleConnection::firstOrFail()));
    }

    public function test_tab_shows_connect_then_reconnect_for_search_console_only_sign_in(): void
    {
        $project = $this->project();
        $this->get("/projects/{$project->id}/analytics")->assertOk()->assertSee('Connect Google Analytics');

        $this->connect($project, 'openid email https://www.googleapis.com/auth/webmasters.readonly');
        $this->get("/projects/{$project->id}/analytics")->assertOk()->assertSee('Allow Google Analytics access');
    }

    public function test_picker_suggests_property_and_saving_starts_a_sync(): void
    {
        $project = $this->project();
        $this->connect($project);
        $this->fakeApi();

        $this->get("/projects/{$project->id}/analytics")->assertOk()->assertSee('lucyandsam.com · Lucy &amp; Sam Ltd (matches this project)', false);
        $this->post("/projects/{$project->id}/analytics/property", ['property' => 'properties/999'])->assertStatus(422);
        $this->post("/projects/{$project->id}/analytics/property", ['property' => 'properties/111'])->assertRedirect("/projects/{$project->id}/analytics");

        $this->assertSame('properties/111', $project->fresh()->setting('ga4.property'));
        Queue::assertPushed(SyncAnalytics::class);
    }

    public function test_sync_stores_data_and_report_joins_search_console(): void
    {
        $project = $this->project();
        $this->connect($project);
        $this->fakeApi();
        $project->forceFill(['settings' => ['ga4' => ['property' => 'properties/111', 'name' => 'lucyandsam.com'], 'gsc' => ['property' => 'sc-domain:lucyandsam.com']]])->save();
        GscQuery::insert([
            ['project_id' => $project->id, 'query' => 'organic baby clothes', 'page' => 'https://lucyandsam.com/collections/baby/', 'clicks' => 30, 'impressions' => 900, 'ctr' => 0.03, 'position' => 6.0],
            ['project_id' => $project->id, 'query' => 'gots baby', 'page' => 'https://www.lucyandsam.com/collections/baby', 'clicks' => 10, 'impressions' => 100, 'ctr' => 0.1, 'position' => 2.0],
        ]);

        (new SyncAnalytics($project->id))->handle(app(AnalyticsClient::class));

        $this->assertSame(60, Ga4Daily::count());
        $this->assertSame(2, Ga4Page::count()); // "(not set)" dropped
        $this->assertNull($project->fresh()->setting('ga4.error'));

        $this->get("/projects/{$project->id}/analytics")->assertOk()
            ->assertSee('Organic landing pages')->assertSee('+50%')->assertSee('Visitors but no results')->assertSee('/blogs/news/gots-guide');

        $report = app(SeoTools::class)->call($this->user, 'get_analytics', ['project' => 'lucyandsam.com']);
        $this->assertSame(420, $report['last_28_days']['organic_sessions']);
        $this->assertSame(280, $report['previous_28_days']['organic_sessions']);
        $baby = $report['landing_pages'][0];
        $this->assertSame(['/collections/baby', 40, 1000, 5.6], [$baby['page'], $baby['gsc_clicks'], $baby['gsc_impressions'], $baby['gsc_position']]);
    }

    public function test_api_not_enabled_is_explained(): void
    {
        $project = $this->project();
        $this->connect($project);
        Http::fake(['*' => Http::response(['error' => ['message' => 'Google Analytics Admin API has not been used in project 123 before or it is disabled.']], 403)]);

        $this->get("/projects/{$project->id}/analytics")->assertOk()->assertSee('enable &quot;Google Analytics Data API&quot;', false);
    }

    public function test_clients_can_read_but_not_change_or_sync(): void
    {
        $project = $this->project('client');
        $this->connect($project);
        $project->forceFill(['settings' => ['ga4' => ['property' => 'properties/111']]])->save();

        $this->post("/projects/{$project->id}/analytics/sync")->assertForbidden();
        $this->expectException(ToolError::class);
        app(SeoTools::class)->call($this->user, 'sync_analytics', ['project' => 'lucyandsam.com']);
    }
}
