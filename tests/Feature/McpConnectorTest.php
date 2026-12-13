<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Jobs\StartCrawl;
use App\Modules\Crawler\Services\CrawlIngestService;
use App\Modules\Mcp\Models\McpToken;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class McpConnectorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->user = $this->member('owner@example.com', 'Graphix');
        [, $this->secret] = McpToken::issue($this->user, 'Claude');
    }

    private function member(string $email, string $workspace): User
    {
        $user = User::create(['name' => 'User', 'email' => $email, 'password' => 'secret-password-1']);
        $ws = Workspace::create(['name' => $workspace, 'slug' => strtolower($workspace)]);
        $ws->users()->attach($user->id, ['role' => 'owner']);

        return $user;
    }

    private function rpc(string $method, array $params = [], ?string $secret = null): TestResponse
    {
        return $this->postJson('/api/mcp/'.($secret ?? $this->secret), ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    }

    private function tool(string $name, array $args = []): array
    {
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => $args])->assertOk()->json('result');
    }

    private function crawledProject(): Project
    {
        $this->tool('create_project', ['url' => 'parcel.lk', 'country' => 'LK', 'max_pages' => 100]);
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

    public function test_handshake_and_tool_list(): void
    {
        $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 't', 'version' => '1']])
            ->assertOk()
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonPath('result.serverInfo.name', 'graphix-seo')
            ->assertJsonPath('result.capabilities.tools.listChanged', false);

        $this->postJson('/api/mcp/'.$this->secret, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);

        $names = array_column($this->rpc('tools/list')->assertOk()->json('result.tools'), 'name');
        $this->assertContains('list_projects', $names);
        $this->assertContains('add_keywords', $names);

        $this->rpc('nope/nothing')->assertJsonPath('error.code', -32601);
        $this->rpc('tools/call', ['name' => 'not_a_tool', 'arguments' => []])->assertJsonPath('error.code', -32602);
        $this->get('/api/mcp/'.$this->secret)->assertStatus(405);
    }

    public function test_bad_or_revoked_links_are_refused(): void
    {
        $this->rpc('ping', [], 'gxs_'.str_repeat('A', 48))->assertStatus(401);

        McpToken::query()->delete();
        $this->rpc('ping')->assertStatus(401);
    }

    public function test_create_project_and_read_reports(): void
    {
        $project = $this->crawledProject();
        Queue::assertPushed(StartCrawl::class);

        $list = $this->tool('list_projects');
        $this->assertSame('parcel.lk', $list['structuredContent']['projects'][0]['domain']);
        $this->assertSame(71, $list['structuredContent']['projects'][0]['latest_crawl']['seo_score']);

        $overview = $this->tool('get_project', ['project' => 'https://www.parcel.lk/'])['structuredContent'];
        $this->assertSame($project->id, $overview['project']['id']);
        $this->assertSame(1, $overview['status_codes']['4xx']);

        $issues = $this->tool('list_issues', ['project' => (string) $project->id, 'severity' => 'critical'])['structuredContent'];
        $this->assertContains('broken_links', array_column($issues['issues'], 'code'));

        $issue = $this->tool('get_issue', ['project' => 'parcel.lk', 'code' => 'broken_links'])['structuredContent'];
        $this->assertSame('https://parcel.lk/gone/', $issue['broken_targets'][0]['url']);

        $broken = $this->tool('list_pages', ['project' => 'parcel.lk', 'filter' => 'broken'])['structuredContent'];
        $this->assertSame(1, $broken['total']);

        $page = $this->tool('get_page', ['project' => 'parcel.lk', 'url' => '/rates/'])['structuredContent'];
        $this->assertSame('https://parcel.lk/rates/', $page['page']['url']);
        $this->assertArrayNotHasKey('body_text', $page['page']);

        $missing = $this->tool('get_page', ['project' => 'parcel.lk', 'url' => '/nowhere/']);
        $this->assertTrue($missing['isError']);
    }

    public function test_keywords_can_be_added_listed_and_removed(): void
    {
        $this->crawledProject();

        $added = $this->tool('add_keywords', ['project' => 'parcel.lk', 'keywords' => [
            ['keyword' => 'Courier  Service Sri Lanka', 'target_url' => '/'],
            ['keyword' => 'parcel rates'],
        ]])['structuredContent'];
        $this->assertSame(2, $added['added']);

        $list = $this->tool('list_keywords', ['project' => 'parcel.lk'])['structuredContent'];
        $this->assertSame(['courier service sri lanka', 'parcel rates'], array_column($list['keywords'], 'keyword'));
        $this->assertSame('https://parcel.lk/', $list['keywords'][0]['target_url']);

        $this->assertTrue($this->tool('remove_keyword', ['project' => 'parcel.lk', 'keyword' => 'Parcel Rates'])['structuredContent']['removed']);
        $this->assertSame(1, Project::firstOrFail()->keywords()->count());
    }

    public function test_crawl_controls(): void
    {
        $this->crawledProject();

        $this->assertTrue($this->tool('create_project', ['url' => 'parcel.lk', 'country' => 'LK'])['isError']);
        $this->assertTrue($this->tool('create_project', ['url' => 'example.com', 'country' => 'ZZ'])['isError']);

        $this->assertTrue($this->tool('start_crawl', ['project' => 'parcel.lk'])['structuredContent']['started']);
        $again = $this->tool('start_crawl', ['project' => 'parcel.lk']);
        $this->assertTrue($again['isError']);

        $this->assertSame('queued', $this->tool('get_crawl_status', ['project' => 'parcel.lk'])['structuredContent']['status']);
    }

    public function test_other_workspaces_stay_hidden(): void
    {
        $other = $this->member('other@example.com', 'Other');
        [, $otherSecret] = McpToken::issue($other, 'Claude');
        $this->crawledProject();

        $res = $this->rpc('tools/call', ['name' => 'get_project', 'arguments' => ['project' => 'parcel.lk']], $otherSecret)->json('result');
        $this->assertTrue($res['isError']);
        $this->assertSame([], $this->rpc('tools/call', ['name' => 'list_projects', 'arguments' => []], $otherSecret)->json('result.structuredContent.projects'));
    }

    public function test_connector_page_shows_a_new_link_once_and_revokes(): void
    {
        $this->actingAs($this->user)->get('/connector')->assertOk()->assertSee('Connect Claude to Graphix SEO');

        $this->actingAs($this->user)->post('/connector', ['name' => 'Claude web'])->assertRedirect('/connector');
        $page = $this->actingAs($this->user)->get('/connector')->assertOk();
        $this->assertMatchesRegularExpression('#/api/mcp/gxs_[A-Za-z0-9]{48}#', $page->getContent());
        $this->actingAs($this->user)->get('/connector')->assertDontSee('/api/mcp/gxs_', false);

        $token = McpToken::where('name', 'Claude web')->firstOrFail();
        $other = $this->member('other@example.com', 'Other');
        $this->actingAs($other)->delete("/connector/{$token->id}")->assertNotFound();
        $this->actingAs($this->user)->delete("/connector/{$token->id}")->assertRedirect('/connector');
        $this->assertNull(McpToken::find($token->id));
    }
}
