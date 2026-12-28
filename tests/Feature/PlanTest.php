<?php

namespace Tests\Feature;

use App\Contracts\KeywordDataProvider;
use App\Models\User;
use App\Models\Workspace;
use App\Modules\AI\AiManager;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Competitors\Jobs\SnapshotCompetitor;
use App\Modules\Competitors\Services\GeminiCompetitorFinder;
use App\Modules\Competitors\Services\SnapshotService;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class PlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function project(string $role = 'owner'): Project
    {
        $user = User::create(['name' => 'Owner', 'email' => "{$role}@example.com", 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($user->id, ['role' => 'owner']);
        $this->actingAs($user)->post('/projects', ['url' => 'parcel.lk', 'country' => 'LK', 'language' => 'en', 'max_pages' => 50, 'suggest_competitors' => 1]);

        if ($role !== 'owner') {
            $workspace->users()->updateExistingPivot($user->id, ['role' => $role]);
        }

        return Project::firstOrFail();
    }

    private function fakeHomePages(): void
    {
        Http::fake([
            'https://parcel.lk/' => Http::response('<html lang="en"><head><title>Parcel</title></head><body><h1>Courier</h1><p>Short.</p></body></html>'),
            'https://rival.lk/' => Http::response('<html lang="en"><head><title>Rival courier service Sri Lanka</title><meta name="description" content="Fast courier"></head><body><h1>Courier service</h1><p>'.str_repeat('Reliable courier delivery across Sri Lanka. ', 60).'</p></body></html>'),
            '*' => Http::response('', 500),
        ]);
    }

    public function test_new_project_opens_competitor_step_first(): void
    {
        $project = $this->project();
        $steps = $project->steps()->get();

        $this->assertCount(count(config('seo_plan.steps')), $steps);
        $this->assertSame('generating', $steps->first()->status);
        $this->assertSame('locked', $steps->get(1)->status);
        Queue::assertPushed(DiscoverCompetitors::class);

        $this->get("/projects/{$project->id}/plan")->assertRedirect("/projects/{$project->id}/plan/competitor_analysis");
        $this->get("/projects/{$project->id}/plan/competitor_analysis")->assertOk()
            ->assertSee('Competitor Analysis')->assertSee('Collecting data')->assertSee('SEO Plan');
        $this->get("/projects/{$project->id}/plan/keyword_research")->assertOk()->assertSee('This step is locked');
        $this->get("/projects/{$project->id}/plan/nope")->assertNotFound();
    }

    public function test_discovery_without_dataforseo_still_compares_home_pages(): void
    {
        $project = $this->project();
        $project->competitors()->create(['domain' => 'rival.lk', 'source' => 'manual']);
        $this->fakeHomePages();

        $data = $this->createMock(KeywordDataProvider::class);
        $data->method('competitors')->willThrowException(new RuntimeException('DataForSEO login is not set'));
        $ai = $this->createMock(AiManager::class);
        $ai->method('run')->willThrowException(new RuntimeException('no AI key in tests'));

        $step = $project->steps()->firstOrFail();
        (new DiscoverCompetitors($project->id, $step->id))->handle($data, $ai, app(SnapshotService::class));

        $step->refresh();
        $this->assertSame('review', $step->status);
        $this->assertStringContainsString('no DataForSEO login', $step->data['notice']);
        $this->assertTrue($step->data['own_snapshot']['ok']);

        $snap = $project->competitors()->firstOrFail()->metrics['snapshot'];
        $this->assertTrue($snap['ok']);
        $this->assertGreaterThan(300, $snap['word_count']);
        $this->assertSame('Courier service', $snap['h1']);

        $this->get("/projects/{$project->id}/plan/competitor_analysis")->assertOk()
            ->assertSee('rival.lk')->assertSee('Automatic discovery is off')->assertSee('Approve step');
    }

    public function test_discovery_notices_are_plain_english(): void
    {
        Http::fake(['*' => Http::response('{"status_code":40200}', 402)]);
        try {
            Http::get('https://api.dataforseo.com/v3/x')->throw();
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $this->assertStringContainsString('no credit left', DiscoverCompetitors::noticeFor($e));
        }
        $this->assertStringNotContainsString('{', DiscoverCompetitors::noticeFor(new RuntimeException('{"raw":"json"}')));
    }

    private function fakeGeminiSearch(): void
    {
        config(['ai.providers.gemini.api_key' => 'test-key', 'ai.tasks.search' => 'gemini']);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => "```json\n".json_encode(['competitors' => [
                        ['domain' => 'https://www.rival.lk/', 'keywords' => ['courier sri lanka'], 'why' => 'Ranks top 3'],
                        ['domain' => 'facebook.com', 'keywords' => ['courier sri lanka'], 'why' => 'Social'],
                        ['domain' => 'parcel.lk', 'keywords' => ['courier sri lanka'], 'why' => 'Own site'],
                        ['domain' => 'invented-from-memory.lk', 'keywords' => ['courier'], 'why' => 'Not in sources'],
                    ]])."\n```"]]],
                    'groundingMetadata' => ['groundingChunks' => [
                        ['web' => ['uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc', 'title' => 'rival.lk']],
                        ['web' => ['uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/def', 'title' => 'facebook.com']],
                    ]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 20],
            ]),
            'https://parcel.lk/' => Http::response('<html lang="en"><head><title>Parcel</title></head><body><h1>Courier</h1><p>Short.</p></body></html>'),
            'https://rival.lk/' => Http::response('<html lang="en"><head><title>Rival</title></head><body><h1>Courier service</h1><p>'.str_repeat('Reliable courier delivery. ', 40).'</p></body></html>'),
            '*' => Http::response('', 500),
        ]);
    }

    public function test_gemini_search_finds_competitors_when_dataforseo_fails(): void
    {
        $project = $this->project();
        $project->keywords()->create(['keyword' => 'courier sri lanka', 'source' => 'manual']);
        $this->fakeGeminiSearch();

        $data = $this->createMock(KeywordDataProvider::class);
        $data->method('competitors')->willThrowException(new RuntimeException('DataForSEO login is not set'));
        $ai = $this->createMock(AiManager::class);
        $ai->method('run')->willThrowException(new RuntimeException('no AI summary in this test'));

        $step = $project->steps()->firstOrFail();
        (new DiscoverCompetitors($project->id, $step->id))->handle($data, $ai, app(SnapshotService::class), app(GeminiCompetitorFinder::class));

        // Only the site Google actually returned is kept: no social network, no own site, nothing from memory.
        $this->assertSame(['rival.lk'], $project->competitors()->pluck('domain')->all());
        $rival = $project->competitors()->firstOrFail();
        $this->assertSame('search', $rival->source);
        $this->assertSame(['courier sri lanka'], $rival->metrics['search']['keywords']);
        $this->assertTrue($rival->metrics['snapshot']['ok']);

        $step->refresh();
        $this->assertSame('review', $step->status);
        $this->assertStringContainsString('live Google searches', $step->data['notice']);

        $this->get("/projects/{$project->id}/plan/competitor_analysis")->assertOk()
            ->assertSee('Google search')->assertSee('Ranks for: courier sri lanka');
    }

    public function test_gemini_search_runs_when_dataforseo_finds_no_competitors(): void
    {
        $project = $this->project();
        $project->keywords()->create(['keyword' => 'courier sri lanka', 'source' => 'manual']);
        $this->fakeGeminiSearch();

        $data = $this->createMock(KeywordDataProvider::class);
        $data->method('competitors')->willReturn([['domain' => 'parcel.lk', 'shared_keywords' => 3, 'organic_keywords' => 5, 'estimated_traffic' => 1]]);
        $ai = $this->createMock(AiManager::class);
        $ai->method('run')->willThrowException(new RuntimeException('no AI summary in this test'));

        $step = $project->steps()->firstOrFail();
        (new DiscoverCompetitors($project->id, $step->id))->handle($data, $ai, app(SnapshotService::class), app(GeminiCompetitorFinder::class));

        $this->assertSame(['rival.lk'], $project->competitors()->pluck('domain')->all());
        $this->assertStringContainsString('DataForSEO has no ranking data for this site in these markets yet', $step->refresh()->data['notice']);
    }

    public function test_notice_says_why_gemini_backup_did_not_run(): void
    {
        $project = $this->project();
        $step = $project->steps()->firstOrFail();
        $data = $this->createMock(KeywordDataProvider::class);
        $data->method('competitors')->willThrowException(new RuntimeException('DataForSEO login is not set'));
        $ai = $this->createMock(AiManager::class);

        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid']], 400), '*' => Http::response('', 500)]);
        config(['ai.providers.gemini.api_key' => null]);
        (new DiscoverCompetitors($project->id, $step->id))->handle($data, $ai, app(SnapshotService::class), app(GeminiCompetitorFinder::class));
        $this->assertStringContainsString('add GEMINI_API_KEY', $step->fresh()->data['notice']);

        config(['ai.providers.gemini.api_key' => 'bad-key']);
        app()->forgetInstance(AiManager::class);
        (new DiscoverCompetitors($project->id, $step->id))->handle($data, $ai, app(SnapshotService::class), app(GeminiCompetitorFinder::class));
        $this->assertStringContainsString('did not accept the API key', $step->fresh()->data['notice']);
    }

    public function test_retired_gemini_model_falls_back_to_current_one(): void
    {
        config(['ai.providers.gemini.api_key' => 'k', 'ai.providers.gemini.model' => 'gemini-2.5-flash', 'ai.providers.gemini.search_model' => 'gemini-2.5-flash', 'ai.providers.gemini.fallback_model' => 'gemini-3.8-flash']);
        Http::fake(fn ($request) => str_contains($request->url(), 'gemini-2.5-flash')
            ? Http::response(['error' => ['message' => 'model not found']], 404)
            : Http::response(['candidates' => [['content' => ['parts' => [['text' => 'ok']]]]]]));

        $r = app(AiManager::class)->run('search', 'test', null, system: 's', prompt: 'p', options: ['google_search' => true]);

        $this->assertSame('ok', $r->text);
        $this->assertSame('gemini-3.8-flash', $r->model);
    }

    public function test_gemini_search_without_sources_finds_nothing(): void
    {
        $project = $this->project();
        config(['ai.providers.gemini.api_key' => 'test-key']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => '{"competitors":[{"domain":"rival.lk"}]}']]]]],
        ])]);

        $this->expectException(RuntimeException::class);
        app(GeminiCompetitorFinder::class)->find($project);
    }

    public function test_add_toggle_remove_competitors(): void
    {
        $project = $this->project();
        $url = "/projects/{$project->id}/plan/competitor_analysis";

        $this->from($url)->post("/projects/{$project->id}/competitors", ['domains' => "https://www.Rival.lk/about\nparcel.lk\nnot a domain\nother.com"])
            ->assertRedirect($url);
        $this->assertSame(['other.com', 'rival.lk'], $project->competitors()->orderBy('domain')->pluck('domain')->all());
        Queue::assertPushed(SnapshotCompetitor::class, 2);

        $rival = $project->competitors()->where('domain', 'rival.lk')->firstOrFail();
        $this->from($url)->patch("/projects/{$project->id}/competitors/{$rival->id}", ['included' => 0])->assertRedirect($url);
        $this->assertFalse($rival->fresh()->included);

        $this->from($url)->delete("/projects/{$project->id}/competitors/{$rival->id}")->assertRedirect($url);
        $this->assertSame(['other.com'], $project->competitors()->pluck('domain')->all());
    }

    public function test_approve_unlocks_next_step_and_reopen_works(): void
    {
        $project = $this->project();
        $step = $project->steps()->firstOrFail();
        $step->update(['status' => ProjectStep::REVIEW]);

        // Needs at least one included competitor.
        $this->post("/projects/{$project->id}/plan/competitor_analysis/approve")->assertSessionHasErrors('approve');

        $project->competitors()->create(['domain' => 'rival.lk', 'source' => 'manual']);
        $this->post("/projects/{$project->id}/plan/competitor_analysis/approve")
            ->assertRedirect("/projects/{$project->id}/plan/keyword_research");

        $this->assertSame('approved', $step->fresh()->status);
        $next = $project->steps()->where('key', 'keyword_research')->firstOrFail();
        $this->assertSame('generating', $next->status); // keyword research starts by itself
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Modules\Keywords\Jobs\ResearchKeywords::class);
        $next->update(['status' => ProjectStep::REVIEW]);

        $this->post("/projects/{$project->id}/plan/keyword_research/notes", ['notes' => 'Seed list agreed with client.'])->assertRedirect();
        $this->assertSame('Seed list agreed with client.', $next->fresh()->notes);
        $this->get("/projects/{$project->id}/plan/keyword_research")->assertOk()->assertSee('Seed list agreed with client.');

        $this->post("/projects/{$project->id}/plan/competitor_analysis/reopen")->assertRedirect();
        $this->assertSame('review', $step->fresh()->status);
    }

    public function test_refresh_restarts_generation(): void
    {
        $project = $this->project();
        $project->steps()->firstOrFail()->update(['status' => ProjectStep::REVIEW]);

        $this->post("/projects/{$project->id}/plan/competitor_analysis/refresh")->assertRedirect();
        $this->assertSame('generating', $project->steps()->firstOrFail()->status);
        Queue::assertPushed(DiscoverCompetitors::class, 2);
    }

    public function test_members_can_view_but_not_change_the_plan(): void
    {
        $project = $this->project('member');
        $project->steps()->firstOrFail()->update(['status' => ProjectStep::REVIEW]);

        $this->get("/projects/{$project->id}/plan/competitor_analysis")->assertOk()->assertDontSee('Approve step');
        $this->post("/projects/{$project->id}/plan/competitor_analysis/approve")->assertForbidden();
        $this->post("/projects/{$project->id}/competitors", ['domains' => 'rival.lk'])->assertForbidden();
    }

    public function test_other_workspaces_cannot_see_the_plan(): void
    {
        $project = $this->project();
        $this->actingAs(User::create(['name' => 'X', 'email' => 'x@example.com', 'password' => 'secret-password-2']));

        $this->get("/projects/{$project->id}/plan/competitor_analysis")->assertForbidden();
        $this->post("/projects/{$project->id}/competitors", ['domains' => 'rival.lk'])->assertForbidden();
    }
}
