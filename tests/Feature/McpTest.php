<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Jobs\StartCrawl;
use App\Modules\Crawler\Services\CrawlIngestService;
use App\Modules\Keywords\Jobs\AnalyzeKeywordUsage;
use App\Modules\Mcp\Http\OAuthController;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Competitors\Jobs\SnapshotCompetitor;
use App\Modules\Mcp\Models\OAuthToken;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\SearchConsole\Jobs\SyncSearchConsole;
use App\Modules\SearchConsole\Models\GoogleConnection;
use App\Modules\SearchConsole\Models\GscDaily;
use App\Modules\SearchConsole\Models\GscQuery;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class McpTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private const VERIFIER = 'a-test-code-verifier-that-is-long-enough-1234567890';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function owner(string $email = 'owner@example.com', string $workspace = 'Graphix'): User
    {
        $user = User::create(['name' => 'Owner', 'email' => $email, 'password' => 'secret-password-1']);
        $ws = Workspace::create(['name' => $workspace, 'slug' => strtolower($workspace)]);
        $ws->users()->attach($user->id, ['role' => 'owner']);

        return $user;
    }

    private function crawledProject(User $user): Project
    {
        $this->actingAs($user)->post('/projects', ['url' => 'parcel.lk', 'country' => 'LK', 'language' => 'en', 'max_pages' => 100]);
        $project = Project::firstOrFail();
        $crawl = $project->crawls()->firstOrFail();

        $analyzer = new PageAnalyzer;
        $home = $analyzer->analyze('https://parcel.lk', 200, [], '<html lang="en"><head><title>Courier service Sri Lanka | Parcel</title></head><body><h1>Courier service Sri Lanka</h1><p>Courier service Sri Lanka for every parcel.</p><a href="/rates/">Rates</a><a href="/gone/">Old</a></body></html>', 300);
        $rates = $analyzer->analyze('https://parcel.lk/rates/', 200, [], '<html><head><title>Rates</title></head><body><p>Prices.</p></body></html>', 1500);
        $gone = $analyzer->analyze('https://parcel.lk/gone/', 404, [], '<html><body>Not found</body></html>', 50);
        $home['depth'] = 0;
        $rates['depth'] = $gone['depth'] = 1;

        $ingest = app(CrawlIngestService::class);
        $ingest->storePages($crawl, [$home, $rates, $gone]);
        $ingest->finish($crawl, [
            'scores' => ['seo' => 71, 'ai' => 55],
            'issues' => [['area' => 'seo', 'severity' => 'critical', 'code' => 'broken_links', 'message' => '1 broken link(s) found.']],
            'link_status' => ['https://parcel.lk/gone/' => 404],
        ]);
        return $project->fresh();
    }

    /** Runs the whole sign-in as Claude would and returns the token response. */
    private function signIn(User $user): array
    {
        $client = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT]])
            ->assertCreated()->json();

        $query = http_build_query([
            'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => self::REDIRECT,
            'code_challenge' => OAuthController::challengeFor(self::VERIFIER), 'code_challenge_method' => 'S256',
            'state' => 'xyz', 'scope' => 'seo', 'resource' => $this->base().'/mcp',
        ]);
        $this->actingAs($user)->get('/oauth/authorize?'.$query)->assertOk()->assertSee('Allow Claude to use Graphix SEO?');

        parse_str($query, $form);
        $redirect = $this->post('/oauth/authorize', $form + ['decision' => 'approve'])->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::REDIRECT.'?', $redirect);
        parse_str(parse_url($redirect, PHP_URL_QUERY), $back);
        $this->assertSame('xyz', $back['state']);

        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'code' => $back['code'], 'redirect_uri' => self::REDIRECT,
            'client_id' => $client['client_id'], 'code_verifier' => self::VERIFIER,
        ])->assertOk()->json() + ['client_id' => $client['client_id'], 'code' => $back['code']];
    }

    /** Test requests are sent to APP_URL's host, so that is the public base. */
    private function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    private function rpc(string $token, string $method, array $params = [], int $id = 1): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
    }

    private function tool(string $token, string $name, array $args = []): array
    {
        $result = $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => $args])->assertOk()->json('result');
        $this->assertFalse($result['isError'], $result['content'][0]['text'] ?? '');

        return json_decode($result['content'][0]['text'], true);
    }

    public function test_discovery_documents(): void
    {
        $base = $this->base();
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()
            ->assertJson(['resource' => $base.'/mcp', 'authorization_servers' => [$base]]);
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJson([
            'issuer' => $base,
            'authorization_endpoint' => $base.'/oauth/authorize',
            'token_endpoint' => $base.'/oauth/token',
            'registration_endpoint' => $base.'/oauth/register',
            'code_challenge_methods_supported' => ['S256'],
        ]);
    }

    public function test_mcp_without_token_asks_for_sign_in(): void
    {
        $response = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])->assertUnauthorized();
        $this->assertStringContainsString('resource_metadata="'.$this->base().'/.well-known/oauth-protected-resource/mcp"', $response->headers->get('WWW-Authenticate'));

        $this->withHeaders(['Authorization' => 'Bearer nope'])->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertUnauthorized();
    }

    public function test_registration_rejects_unsafe_redirects(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => ['http://evil.example/cb']])->assertStatus(400);
        $this->postJson('/oauth/register', ['redirect_uris' => []])->assertStatus(400);
        $this->postJson('/oauth/register', ['redirect_uris' => ['http://localhost:6274/callback']])->assertCreated();
    }

    public function test_authorize_requires_sign_in_and_matching_redirect(): void
    {
        $client = $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT]])->json();
        $query = http_build_query([
            'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => self::REDIRECT,
            'code_challenge' => OAuthController::challengeFor(self::VERIFIER), 'code_challenge_method' => 'S256',
        ]);
        $this->get('/oauth/authorize?'.$query)->assertRedirect('/login');

        $user = $this->owner();
        $this->actingAs($user)->get('/oauth/authorize?'.str_replace(urlencode(self::REDIRECT), urlencode('https://evil.example/cb'), $query))
            ->assertOk()->assertSee('does not match');
    }

    public function test_full_sign_in_and_tools(): void
    {
        $user = $this->owner();
        $project = $this->crawledProject($user);
        $tokens = $this->signIn($user);
        $token = $tokens['access_token'];
        $this->assertSame('Bearer', $tokens['token_type']);

        // The code works only once, and only with the right verifier.
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'code' => $tokens['code'], 'redirect_uri' => self::REDIRECT,
            'client_id' => $tokens['client_id'], 'code_verifier' => self::VERIFIER,
        ])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        $init = $this->rpc($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()->json('result');
        $this->assertSame('2025-06-18', $init['protocolVersion']);
        $this->assertSame('graphix-seo', $init['serverInfo']['name']);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);

        $names = collect($this->rpc($token, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');
        $this->assertContains('get_project_report', $names);
        $this->assertContains('start_crawl', $names);

        $projects = $this->tool($token, 'list_projects');
        $this->assertSame('parcel.lk', $projects['projects'][0]['domain']);
        $this->assertSame(71, $projects['projects'][0]['latest_crawl']['seo_score']);

        $report = $this->tool($token, 'get_project_report', ['project' => 'parcel.lk']);
        $this->assertSame(3, $report['status_codes']['total']);
        $this->assertContains('broken_links', array_column($report['top_issues'], 'code'));

        $issues = $this->tool($token, 'list_issues', ['project' => (string) $project->id, 'severity' => 'critical']);
        $this->assertContains('broken_links', array_column($issues['issues'], 'code'));

        $issue = $this->tool($token, 'get_issue', ['project' => 'parcel.lk', 'code' => 'broken_links']);
        $this->assertSame('https://parcel.lk/gone/', $issue['broken_targets'][0]['url']);
        $this->assertNotEmpty($issue['guide']['steps']);

        $pages = $this->tool($token, 'list_pages', ['project' => 'parcel.lk', 'filter' => 'broken']);
        $this->assertSame(1, $pages['total']);
        $this->assertSame('https://parcel.lk/gone/', $pages['pages'][0]['url']);

        $page = $this->tool($token, 'get_page', ['project' => 'parcel.lk', 'url' => '/']);
        $this->assertSame('Courier service Sri Lanka | Parcel', $page['page']['title']);
        $this->assertContains('https://parcel.lk/gone/', array_column($page['broken_outlinks'], 'to_url'));

        $added = $this->tool($token, 'add_keywords', ['project' => 'parcel.lk', 'keywords' => [
            ['keyword' => 'Courier Service Sri Lanka', 'target_url' => '/'], ['keyword' => 'courier rates'],
        ]]);
        $this->assertSame(2, $added['added']);
        Queue::assertPushed(AnalyzeKeywordUsage::class);
        $this->assertSame('https://parcel.lk/', $project->keywords()->where('keyword', 'courier service sri lanka')->value('target_url'));

        $this->tool($token, 'set_keyword_target', ['project' => 'parcel.lk', 'keyword' => 'courier rates', 'target_url' => '/rates/']);
        $this->assertSame('https://parcel.lk/rates/', $project->keywords()->where('keyword', 'courier rates')->value('target_url'));
        $this->assertCount(2, $this->tool($token, 'list_keywords', ['project' => 'parcel.lk'])['keywords']);
        $this->tool($token, 'remove_keyword', ['project' => 'parcel.lk', 'keyword' => 'courier rates']);
        $this->assertSame(1, $project->keywords()->count());

        $this->assertNotEmpty($this->tool($token, 'get_plan', ['project' => 'parcel.lk'])['steps']);

        $started = $this->tool($token, 'start_crawl', ['project' => 'parcel.lk']);
        $this->assertTrue($started['started']);
        Queue::assertPushed(StartCrawl::class);
        $this->assertFalse($this->tool($token, 'start_crawl', ['project' => 'parcel.lk'])['started']);
        $this->assertSame('queued', $this->tool($token, 'crawl_status', ['project' => 'parcel.lk'])['status']);

        // Mistakes come back as tool errors the model can read, not protocol errors.
        $bad = $this->rpc($token, 'tools/call', ['name' => 'get_issue', 'arguments' => ['project' => 'parcel.lk', 'code' => 'nope']])->json('result');
        $this->assertTrue($bad['isError']);
        $this->rpc($token, 'tools/call', ['name' => 'no_such_tool'])->assertJsonPath('error.code', -32602);
        $this->rpc($token, 'no/such/method')->assertJsonPath('error.code', -32601);
    }

    public function test_create_project_tool(): void
    {
        $user = $this->owner();
        $token = $this->signIn($user)['access_token'];

        $created = $this->tool($token, 'create_project', ['url' => 'https://www.domex.lk/', 'country' => 'LK', 'max_pages' => 50]);
        $this->assertSame('domex.lk', $created['project']['domain']);
        $this->assertSame(50, $created['project']['max_pages']);
        Queue::assertPushed(StartCrawl::class);

        $bad = $this->rpc($token, 'tools/call', ['name' => 'create_project', 'arguments' => ['url' => 'x', 'country' => 'ZZ']])->json('result');
        $this->assertTrue($bad['isError']);
    }

    public function test_tools_only_see_own_workspace(): void
    {
        $owner = $this->owner();
        $project = $this->crawledProject($owner);
        $stranger = $this->owner('other@example.com', 'Other');
        $token = $this->signIn($stranger)['access_token'];

        $this->assertSame([], $this->tool($token, 'list_projects')['projects']);
        foreach (['parcel.lk', (string) $project->id] as $ref) {
            $result = $this->rpc($token, 'tools/call', ['name' => 'get_project_report', 'arguments' => ['project' => $ref]])->json('result');
            $this->assertTrue($result['isError']);
        }
        $result = $this->rpc($token, 'tools/call', ['name' => 'start_crawl', 'arguments' => ['project' => 'parcel.lk']])->json('result');
        $this->assertTrue($result['isError']);
    }

    public function test_refresh_rotates_and_revoked_tokens_stop_working(): void
    {
        $user = $this->owner();
        $tokens = $this->signIn($user);

        $new = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $tokens['client_id']])
            ->assertOk()->json();
        $this->assertNotSame($tokens['access_token'], $new['access_token']);

        // The old refresh token is spent.
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $tokens['client_id']])
            ->assertStatus(400);

        $this->rpc($new['access_token'], 'ping')->assertOk();
        $this->post('/oauth/revoke', ['token' => $new['access_token']])->assertOk();
        $this->rpc($new['access_token'], 'ping')->assertUnauthorized();

        OAuthToken::query()->update(['expires_at' => now()->subMinute(), 'revoked_at' => null]);
        $this->rpc($new['access_token'], 'ping')->assertUnauthorized();
    }

    public function test_declining_returns_access_denied(): void
    {
        $user = $this->owner();
        $client = $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT]])->json();
        $form = [
            'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => self::REDIRECT,
            'code_challenge' => OAuthController::challengeFor(self::VERIFIER), 'code_challenge_method' => 'S256', 'state' => 's1',
        ];
        $location = $this->actingAs($user)->post('/oauth/authorize', $form + ['decision' => 'deny'])->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('error=access_denied', $location);
        $this->assertStringContainsString('state=s1', $location);
    }

    public function test_plan_competitor_and_search_console_tools(): void
    {
        config(['services.google.client_id' => 'client-123', 'services.google.client_secret' => 'secret-456']);
        $user = $this->owner();
        $project = $this->crawledProject($user);
        $token = $this->signIn($user)['access_token'];

        $names = collect($this->rpc($token, 'tools/list')->json('result.tools'))->pluck('name');
        foreach (['approve_plan_step', 'list_competitors', 'get_search_console', 'track_search_terms'] as $name) {
            $this->assertContains($name, $names);
        }

        // Competitors: add (own site and junk skipped) and list.
        $added = $this->tool($token, 'add_competitors', ['project' => 'parcel.lk', 'domains' => ['https://www.domex.lk/', 'parcel.lk', 'not a domain']]);
        $this->assertSame(['domex.lk'], $added['added']);
        $this->assertCount(2, $added['skipped']);
        Queue::assertPushed(SnapshotCompetitor::class);
        $listed = $this->tool($token, 'list_competitors', ['project' => 'parcel.lk']);
        $this->assertTrue(collect($listed['competitors'])->firstWhere('domain', 'domex.lk')['included']);

        // Plan: notes, refresh, approve opens the next step, reopen.
        $first = $project->steps()->where('enabled', true)->orderBy('position')->firstOrFail();
        $first->update(['status' => ProjectStep::REVIEW]);
        $this->tool($token, 'set_plan_notes', ['project' => 'parcel.lk', 'step' => $first->key, 'notes' => 'Checked with the client.']);
        $this->assertSame('Checked with the client.', $first->fresh()->notes);
        if ($first->key === 'competitor_analysis') {
            $this->assertTrue($this->tool($token, 'refresh_competitor_analysis', ['project' => 'parcel.lk', 'discover' => false])['started']);
            Queue::assertPushed(DiscoverCompetitors::class, fn ($job) => $job->discover === false);
            $this->assertSame(ProjectStep::GENERATING, $first->refresh()->status);
            $first->update(['status' => ProjectStep::REVIEW]); // the queued job would do this
        }
        $approved = $this->tool($token, 'approve_plan_step', ['project' => 'parcel.lk', 'step' => $first->name]);
        $this->assertSame($first->name, $approved['approved']);
        $this->assertSame(ProjectStep::APPROVED, $first->fresh()->status);
        $this->assertNotNull($approved['next_step']);
        $this->tool($token, 'reopen_plan_step', ['project' => 'parcel.lk', 'step' => $first->key]);
        $this->assertSame(ProjectStep::REVIEW, $first->fresh()->status);
        $bad = $this->rpc($token, 'tools/call', ['name' => 'approve_plan_step', 'arguments' => ['project' => 'parcel.lk', 'step' => 'no_such_step']])->json('result');
        $this->assertTrue($bad['isError']);

        // Leave the competitor out, then remove it.
        $this->assertFalse($this->tool($token, 'set_competitor_included', ['project' => 'parcel.lk', 'domain' => 'www.domex.lk', 'included' => false])['included']);
        $this->tool($token, 'remove_competitor', ['project' => 'parcel.lk', 'domain' => 'domex.lk']);
        $this->assertFalse($project->competitors()->where('domain', 'domex.lk')->exists());

        // Search Console: not connected yet, then a report from synced rows, then tracking a term.
        $this->assertStringContainsString('No Google account', $this->tool($token, 'get_search_console', ['project' => 'parcel.lk'])['note']);
        $notConnected = $this->rpc($token, 'tools/call', ['name' => 'sync_search_console', 'arguments' => ['project' => 'parcel.lk']])->json('result');
        $this->assertTrue($notConnected['isError']);

        GoogleConnection::create(['workspace_id' => $project->workspace_id, 'user_id' => $user->id, 'google_email' => 'seo@graphix.test',
            'access_token' => 'a', 'refresh_token' => 'r', 'expires_at' => now()->addHour()]);
        $project->forceFill(['settings' => array_merge($project->settings ?? [], ['gsc' => ['property' => 'sc-domain:parcel.lk']])])->save();
        for ($i = 2; $i <= 30; $i++) {
            GscDaily::create(['project_id' => $project->id, 'date' => now()->subDays($i)->toDateString(), 'clicks' => 3, 'impressions' => 100, 'ctr' => 0.03, 'position' => 8]);
        }
        GscQuery::create(['project_id' => $project->id, 'query' => 'send parcel to uk', 'page' => 'https://parcel.lk/uk/', 'clicks' => 5, 'impressions' => 150, 'ctr' => 0.03, 'position' => 9.4]);
        GscQuery::create(['project_id' => $project->id, 'query' => 'send parcel to uk', 'page' => 'https://parcel.lk/', 'clicks' => 1, 'impressions' => 40, 'ctr' => 0.02, 'position' => 15]);

        $report = $this->tool($token, 'get_search_console', ['project' => 'parcel.lk']);
        $this->assertSame('seo@graphix.test', $report['connected_as']);
        $this->assertSame('send parcel to uk', $report['top_search_terms'][0]['term']);
        $this->assertFalse($report['top_search_terms'][0]['tracked']);
        $this->assertGreaterThan(0, $report['last_28_days']['clicks']);

        $this->assertTrue($this->tool($token, 'sync_search_console', ['project' => 'parcel.lk'])['started']);
        Queue::assertPushed(SyncSearchConsole::class);

        $tracked = $this->tool($token, 'track_search_terms', ['project' => 'parcel.lk', 'terms' => ['Send parcel to UK', 'never searched']]);
        $this->assertSame(1, $tracked['added']);
        $this->assertSame(['never searched'], $tracked['not_in_search_console']);
        $this->assertSame('https://parcel.lk/uk/', $project->keywords()->where('keyword', 'send parcel to uk')->value('target_url'));
        $this->assertTrue($this->tool($token, 'get_search_console', ['project' => 'parcel.lk'])['top_search_terms'][0]['tracked']);
    }

    public function test_clients_can_read_but_not_change_plan_competitors_or_google(): void
    {
        $owner = $this->owner();
        $project = $this->crawledProject($owner);
        $client = User::create(['name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret-password-1']);
        $project->workspace->users()->attach($client->id, ['role' => 'client']);
        $token = $this->signIn($client)['access_token'];

        $this->assertSame(0, $this->tool($token, 'list_competitors', ['project' => 'parcel.lk'])['total']);
        $calls = [
            ['add_competitors', ['domains' => ['domex.lk']]],
            ['approve_plan_step', ['step' => 'competitor_analysis']],
            ['set_plan_notes', ['step' => 'competitor_analysis', 'notes' => 'x']],
            ['refresh_competitor_analysis', []],
            ['sync_search_console', []],
            ['track_search_terms', ['terms' => ['x']]],
        ];
        foreach ($calls as [$name, $args]) {
            $result = $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => ['project' => 'parcel.lk'] + $args])->json('result');
            $this->assertTrue($result['isError'], $name);
            $this->assertStringContainsString('owner or manager', $result['content'][0]['text'], $name);
        }
        $this->assertSame(0, $project->competitors()->count());
    }
}
