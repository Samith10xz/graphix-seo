<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Jobs\SyncSearchConsole;
use App\Modules\SearchConsole\Models\GoogleConnection;
use App\Modules\SearchConsole\Models\GscDaily;
use App\Modules\SearchConsole\Models\GscQuery;
use App\Modules\SearchConsole\Services\SearchConsoleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SearchConsoleTest extends TestCase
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
        $this->actingAs($this->user)->post('/projects', ['url' => 'parcel.lk', 'country' => 'LK', 'language' => 'en', 'max_pages' => 50]);
        if ($role !== 'owner') {
            $workspace->users()->updateExistingPivot($this->user->id, ['role' => $role]);
        }

        return Project::firstOrFail();
    }

    private function connect(Project $project, array $overrides = []): GoogleConnection
    {
        return GoogleConnection::create(array_merge([
            'workspace_id' => $project->workspace_id, 'user_id' => $this->user->id, 'google_email' => 'seo@graphix.test',
            'access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'expires_at' => now()->addHour(),
        ], $overrides));
    }

    private function fakeApi(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/sites/') && str_contains($request->url(), 'searchAnalytics')) {
                return in_array('date', $request['dimensions'], true)
                    ? Http::response(['rows' => [
                        ['keys' => [now()->subDays(3)->toDateString()], 'clicks' => 10, 'impressions' => 200, 'ctr' => 0.05, 'position' => 8.2],
                        ['keys' => [now()->subDays(2)->toDateString()], 'clicks' => 14, 'impressions' => 260, 'ctr' => 0.0538, 'position' => 7.9],
                    ]])
                    : Http::response(['rows' => [
                        ['keys' => ['courier service sri lanka', 'https://parcel.lk/'], 'clicks' => 20, 'impressions' => 300, 'ctr' => 0.0667, 'position' => 2.1],
                        ['keys' => ['send parcel to uk', 'https://parcel.lk/uk/'], 'clicks' => 3, 'impressions' => 150, 'ctr' => 0.02, 'position' => 9.4],
                    ]]);
            }
            if (str_ends_with($request->url(), '/webmasters/v3/sites')) {
                return Http::response(['siteEntry' => [
                    ['siteUrl' => 'sc-domain:parcel.lk', 'permissionLevel' => 'siteOwner'],
                    ['siteUrl' => 'https://other.com/', 'permissionLevel' => 'siteFullUser'],
                    ['siteUrl' => 'https://hidden.com/', 'permissionLevel' => 'siteUnverifiedUser'],
                ]]);
            }

            return Http::response('', 500);
        });
    }

    public function test_tab_explains_setup_and_connect_button(): void
    {
        $project = $this->project();
        config(['services.google.client_id' => null]);
        $this->get("/projects/{$project->id}/search-console")->assertOk()->assertSee('Google sign-in is not set up yet')->assertSee('/google/callback');

        config(['services.google.client_id' => 'client-123']);
        $this->get("/projects/{$project->id}/search-console")->assertOk()->assertSee('Connect with Google');
    }

    public function test_connect_redirects_to_google_and_callback_stores_encrypted_tokens(): void
    {
        $project = $this->project();
        $response = $this->post("/projects/{$project->id}/google/connect");
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith(SearchConsoleClient::AUTH_URL, $location);
        $this->assertStringContainsString('webmasters.readonly', urldecode($location));
        $this->assertStringContainsString('access_type=offline', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        $idToken = 'x.'.rtrim(strtr(base64_encode(json_encode(['email' => 'seo@graphix.test'])), '+/', '-_'), '=').'.y';
        Http::fake([SearchConsoleClient::TOKEN_URL => Http::response([
            'access_token' => 'access-abc', 'refresh_token' => 'refresh-xyz', 'expires_in' => 3599, 'scope' => SearchConsoleClient::SCOPES, 'id_token' => $idToken,
        ])]);

        // Wrong state is refused
        $this->get('/google/callback?code=c&state=wrong')->assertStatus(400);

        $this->post("/projects/{$project->id}/google/connect");
        $state = session('google_oauth.state');
        $this->get('/google/callback?code=c&state='.$state)->assertRedirect("/projects/{$project->id}/search-console");

        $c = GoogleConnection::firstOrFail();
        $this->assertSame('seo@graphix.test', $c->google_email);
        $this->assertSame('refresh-xyz', $c->refresh_token);
        $this->assertNotSame('refresh-xyz', DB::table('google_connections')->value('refresh_token')); // encrypted at rest
        $this->assertNotEmpty($query['state']);
    }

    public function test_callback_without_search_console_permission_is_refused(): void
    {
        $project = $this->project();
        Http::fake([SearchConsoleClient::TOKEN_URL => Http::response([
            'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3599, 'scope' => 'openid email', 'id_token' => '',
        ])]);
        $this->post("/projects/{$project->id}/google/connect");
        $this->get('/google/callback?code=c&state='.session('google_oauth.state'))
            ->assertRedirect("/projects/{$project->id}/search-console")->assertSessionHasErrors('google');
        $this->assertSame(0, GoogleConnection::count());
    }

    public function test_property_picker_suggests_match_and_saving_starts_a_sync(): void
    {
        $project = $this->project();
        $this->connect($project);
        $this->fakeApi();

        $this->get("/projects/{$project->id}/search-console")->assertOk()
            ->assertSee('sc-domain:parcel.lk (matches this project)')->assertDontSee('hidden.com');

        $this->post("/projects/{$project->id}/search-console/property", ['property' => 'https://not-mine.com/'])->assertStatus(422);
        $this->post("/projects/{$project->id}/search-console/property", ['property' => 'sc-domain:parcel.lk'])
            ->assertRedirect("/projects/{$project->id}/search-console");

        $this->assertSame('sc-domain:parcel.lk', $project->fresh()->setting('gsc.property'));
        Queue::assertPushed(SyncSearchConsole::class);
    }

    public function test_sync_stores_data_and_report_shows_it(): void
    {
        $project = $this->project();
        $this->connect($project);
        $project->forceFill(['settings' => array_merge($project->settings, ['gsc' => ['property' => 'sc-domain:parcel.lk']])])->save();
        $this->fakeApi();

        app()->call([new SyncSearchConsole($project->id), 'handle']);
        app()->call([new SyncSearchConsole($project->id), 'handle']); // second run updates, no duplicates

        $this->assertSame(2, GscDaily::where('project_id', $project->id)->count());
        $this->assertSame(2, GscQuery::where('project_id', $project->id)->count());
        $this->assertNotNull($project->fresh()->setting('gsc.synced_at'));

        $this->get("/projects/{$project->id}/search-console")->assertOk()
            ->assertSee('24')                      // clicks in the period
            ->assertSee('Almost page 1')->assertSee('send parcel to uk') // position 9.4 with 150 impressions
            ->assertSee('courier service sri lanka')->assertSee('/uk/');
    }

    public function test_no_comparison_when_less_than_two_periods_of_data(): void
    {
        $project = $this->project();
        $this->connect($project);
        $project->forceFill(['settings' => array_merge($project->settings, ['gsc' => ['property' => 'sc-domain:parcel.lk', 'synced_at' => now()->toIso8601String(), 'period' => ['2026-11-01', '2026-11-28']]])])->save();
        foreach (range(1, 15) as $i) {
            GscDaily::create(['project_id' => $project->id, 'date' => now()->subDays($i)->toDateString(), 'clicks' => 2, 'impressions' => 100, 'ctr' => 0.02, 'position' => 9]);
        }

        $this->get("/projects/{$project->id}/search-console")->assertOk()->assertSee('30')->assertDontSee('0%</span>', false);

        foreach (range(30, 50) as $i) {
            GscDaily::create(['project_id' => $project->id, 'date' => now()->subDays($i)->toDateString(), 'clicks' => 1, 'impressions' => 100, 'ctr' => 0.01, 'position' => 12]);
        }
        $this->get("/projects/{$project->id}/search-console")->assertOk()->assertSee('+42.9%'); // 30 clicks vs 21
    }

    public function test_steady_traffic_is_not_reported_as_a_drop_while_google_catches_up(): void
    {
        $project = $this->project();
        $this->connect($project);
        $project->forceFill(['settings' => array_merge($project->settings, ['gsc' => ['property' => 'sc-domain:parcel.lk']])])->save();
        // Same clicks every day; Google has data up to three days ago, as usual.
        for ($i = 3; $i <= 80; $i++) {
            GscDaily::create(['project_id' => $project->id, 'date' => now()->subDays($i)->toDateString(), 'clicks' => 10, 'impressions' => 100, 'ctr' => 0.1, 'position' => 5]);
        }

        $this->get("/projects/{$project->id}/search-console")->assertOk()
            ->assertViewHas('now', fn ($now) => $now['clicks'] === 280)
            ->assertViewHas('before', fn ($before) => $before['clicks'] === 280);
    }

    public function test_expired_token_is_refreshed_and_revoked_access_is_reported(): void
    {
        $project = $this->project();
        $c = $this->connect($project, ['expires_at' => now()->subMinute()]);
        Http::fake([SearchConsoleClient::TOKEN_URL => Http::sequence()
            ->push(['access_token' => 'access-2', 'expires_in' => 3600])
            ->push(['error' => 'invalid_grant'], 400)]);

        $this->assertSame('access-2', app(SearchConsoleClient::class)->token($c));
        $this->assertTrue($c->fresh()->expires_at->isFuture());

        $c->update(['expires_at' => now()->subMinute()]);
        $this->expectExceptionMessage('Connect Search Console again');
        app(SearchConsoleClient::class)->token($c->fresh());
    }

    public function test_search_terms_go_to_the_keyword_tracker_with_their_page(): void
    {
        $project = $this->project();
        $this->connect($project);
        $row = GscQuery::create(['project_id' => $project->id, 'query' => 'send parcel to uk', 'page' => 'https://parcel.lk/uk/', 'clicks' => 3, 'impressions' => 150, 'ctr' => 0.02, 'position' => 9.4]);

        $this->from("/projects/{$project->id}/search-console")
            ->post("/projects/{$project->id}/search-console/keywords", ['rows' => [$row->id]])
            ->assertRedirect("/projects/{$project->id}/search-console");

        $kw = $project->keywords()->firstOrFail();
        $this->assertSame('send parcel to uk', $kw->keyword);
        $this->assertSame('https://parcel.lk/uk/', $kw->target_url);
    }

    public function test_members_view_only_and_other_workspaces_are_blocked(): void
    {
        $project = $this->project('member');
        $this->connect($project);
        $this->post("/projects/{$project->id}/google/connect")->assertForbidden();
        $this->post("/projects/{$project->id}/search-console/sync")->assertForbidden();

        $this->actingAs(User::create(['name' => 'X', 'email' => 'x@example.com', 'password' => 'secret-password-2']));
        $this->get("/projects/{$project->id}/search-console")->assertForbidden();
    }

    public function test_suggest_matches_domain_and_url_prefix_properties(): void
    {
        $this->assertSame('sc-domain:parcel.lk', SearchConsoleClient::suggest(['https://parcel.lk/', 'sc-domain:parcel.lk'], 'parcel.lk'));
        $this->assertSame('https://www.parcel.lk/', SearchConsoleClient::suggest(['https://www.parcel.lk/'], 'parcel.lk'));
        $this->assertNull(SearchConsoleClient::suggest(['https://other.com/'], 'parcel.lk'));
    }
}
