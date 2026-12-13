<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Jobs\StartCrawl;
use App\Modules\Crawler\Services\CrawlIngestService;
use App\Modules\Keywords\Jobs\AnalyzeKeywordUsage;
use App\Modules\Mcp\Http\OAuthController;
use App\Modules\Mcp\Models\OAuthToken;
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
}
