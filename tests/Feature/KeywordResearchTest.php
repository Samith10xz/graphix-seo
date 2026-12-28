<?php

namespace Tests\Feature;

use App\Contracts\KeywordDataProvider;
use App\Models\User;
use App\Models\Workspace;
use App\Modules\Keywords\Jobs\ResearchKeywords;
use App\Modules\Keywords\Services\KeywordResearch;
use App\Modules\Mcp\Tools\SeoTools;
use App\Modules\Mcp\Tools\ToolError;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GscQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** SEO plan step 2: candidate keywords from every source, scored, then chosen into the Keyword Map. */
class KeywordResearchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    private ProjectStep $step;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($this->user->id, ['role' => 'owner']);
        $this->actingAs($this->user)->post('/projects', ['url' => 'lucyandsam.com', 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        $this->project = Project::firstOrFail();
        $this->project->update(['niche' => 'organic baby clothes']);
        $this->project->steps()->where('key', 'competitor_analysis')->update(['status' => ProjectStep::APPROVED, 'approved_at' => now()]);
        $this->step = $this->project->steps()->where('key', 'keyword_research')->firstOrFail();
        $this->step->update(['status' => ProjectStep::REVIEW]);
        $this->project->competitors()->create(['domain' => 'babymori.com', 'source' => 'auto', 'shared_keywords' => 50, 'included' => true]);
        GscQuery::insert(['project_id' => $this->project->id, 'query' => 'lucy and sam', 'page' => 'https://lucyandsam.com/', 'clicks' => 40, 'impressions' => 300, 'ctr' => 0.13, 'position' => 1.2]);
    }

    private function provider(): KeywordDataProvider
    {
        $data = $this->createMock(KeywordDataProvider::class);
        $data->method('rankedKeywords')->willReturn([
            ['keyword' => 'Organic Baby Clothes', 'volume' => 1300, 'difficulty' => 20, 'cpc' => 0.8, 'intent' => 'commercial', 'rank' => 33, 'url' => 'https://lucyandsam.com/collections/organic-baby-clothes'],
        ]);
        $data->method('keywordIdeas')->willReturn([
            ['keyword' => 'organic baby clothes', 'volume' => 1300, 'difficulty' => 20, 'cpc' => 0.8, 'intent' => 'commercial'],
            ['keyword' => 'gender neutral baby clothes', 'volume' => 2900, 'difficulty' => 60, 'cpc' => 0.5, 'intent' => 'commercial'],
            ['keyword' => 'primark baby clothes', 'volume' => 9000, 'difficulty' => 30, 'cpc' => 0.2, 'intent' => 'navigational'],
        ]);
        $data->method('domainKeywords')->willReturn([
            ['keyword' => 'babymori sale', 'volume' => 500, 'difficulty' => 5, 'cpc' => null, 'intent' => 'navigational', 'rank' => 1, 'url' => null, 'other_rank' => null, 'other_url' => null],
            ['keyword' => 'baby sleeping bag', 'volume' => 40500, 'difficulty' => 8, 'cpc' => 1.1, 'intent' => 'transactional', 'rank' => 9, 'url' => null, 'other_rank' => null, 'other_url' => null],
        ]);

        return $data;
    }

    public function test_score_and_verdict_match_the_team_workbook(): void
    {
        // Rows from the team's Lucy & Sam keyword workbook.
        $this->assertSame(['score' => 194.3, 'verdict' => 'quick_win'], KeywordResearch::score(590, 20));
        $this->assertSame(['score' => 355.4, 'verdict' => 'strong'], KeywordResearch::score(2900, 34));
        $this->assertSame(['score' => 284.1, 'verdict' => 'long_game'], KeywordResearch::score(2400, 42));
        $this->assertSame('long_game', KeywordResearch::score(480, 28)['verdict']);
        $this->assertSame(['score' => null, 'verdict' => null], KeywordResearch::score(null, 10));
    }

    public function test_research_merges_sources_and_leaves_out_brands(): void
    {
        $research = new KeywordResearch($this->provider());
        $out = collect($research->build($this->project, ['organic baby clothes'], ['primark']))->keyBy('keyword');

        $this->assertFalse($out->has('babymori sale'));        // competitor's brand
        $this->assertFalse($out->has('primark baby clothes')); // team's exclusion
        $this->assertSame(['ranking', 'ideas'], $out['organic baby clothes']['sources']);
        $this->assertSame(33, $out['organic baby clothes']['rank']);
        $this->assertSame(['babymori.com'], $out['baby sleeping bag']['competitors']);
        $this->assertSame('quick_win', $out['baby sleeping bag']['verdict']);
        $this->assertSame(['search_console'], $out['lucy and sam']['sources']);
        $this->assertSame('baby sleeping bag', $out->keys()->first()); // best score first
    }

    public function test_a_failing_source_is_reported_and_the_rest_still_count(): void
    {
        $data = $this->createMock(KeywordDataProvider::class);
        $data->method('rankedKeywords')->willThrowException(new RuntimeException('DataForSEO login is not set'));
        $data->method('keywordIdeas')->willReturn([['keyword' => 'organic baby clothes', 'volume' => 1300, 'difficulty' => 20, 'cpc' => null, 'intent' => null]]);
        $data->method('domainKeywords')->willReturn([]);
        $research = new KeywordResearch($data);

        $this->assertCount(2, $research->build($this->project, ['organic baby clothes']));
        $this->assertStringContainsString('no DataForSEO login', $research->problems['ranking']);
    }

    public function test_page_runs_research_and_shows_scored_keywords(): void
    {
        $this->get("/projects/{$this->project->id}/plan/keyword_research")->assertOk()->assertSee('Find keywords')->assertSee('organic baby clothes');

        $this->post("/projects/{$this->project->id}/plan/keyword_research/research", ['seeds' => "organic baby clothes\nGOTS baby\nbaby sleeping bags", 'exclude' => 'primark'])
            ->assertRedirect("/projects/{$this->project->id}/plan/keyword_research");
        Queue::assertPushed(ResearchKeywords::class);
        $this->assertSame(['organic baby clothes', 'gots baby', 'baby sleeping bags'], $this->step->fresh()->data['seeds']);

        (new ResearchKeywords($this->step->id))->handle(new KeywordResearch($this->provider()));
        $step = $this->step->fresh();
        $this->assertSame('review', $step->status);
        $this->assertSame('GB', $step->data['market']['country']);

        $this->get("/projects/{$this->project->id}/plan/keyword_research")->assertOk()
            ->assertSee('baby sleeping bag')->assertSee('40,500')->assertSee('Quick win')->assertDontSee('primark baby clothes');
        $this->get("/projects/{$this->project->id}/plan/keyword_research?verdict=long_game")->assertOk()
            ->assertSee('gender neutral baby clothes')->assertDontSee('baby sleeping bag');
    }

    public function test_off_topic_keywords_from_big_general_rivals_are_set_aside(): void
    {
        $this->assertSame('marksandspencer', KeywordResearch::squash('Marks & Spencer'));
        $topic = KeywordResearch::topicWords(['organic baby clothes'], []);
        $this->assertTrue(KeywordResearch::onTopic(['keyword' => 'baby boy clothing', 'sources' => ['competitor']], $topic));
        $this->assertFalse(KeywordResearch::onTopic(['keyword' => 'baby bouncer', 'sources' => ['ideas']], $topic));
        $this->assertTrue(KeywordResearch::onTopic(['keyword' => 'newborn sleepsuits', 'sources' => ['ideas']], KeywordResearch::topicWords(['baby sleepsuits'])));
        $this->assertFalse(KeywordResearch::onTopic(['keyword' => 'marks & spencer near me', 'sources' => ['competitor']], $topic));
        $this->assertFalse(KeywordResearch::onTopic(['keyword' => 'lego', 'sources' => ['competitor']], $topic));
        $this->assertTrue(KeywordResearch::onTopic(['keyword' => 'lucy and sam', 'sources' => ['search_console']], $topic));

        $row = fn ($k, $v, $src) => ['keyword' => $k, 'volume' => $v, 'difficulty' => 10, 'cpc' => null, 'intent' => null, 'rank' => null, 'url' => null,
            'competitors' => [], 'gsc_clicks' => null, 'gsc_position' => null, 'sources' => [$src]] + KeywordResearch::score($v, 10);
        $this->step->update(['data' => ['seeds' => ['organic baby clothes'], 'market' => ['country' => 'GB', 'language' => 'en'], 'generated_at' => now()->toIso8601String(),
            'candidates' => [$row('shops near me', 1830000, 'competitor'), $row('organic baby sleepsuits', 880, 'competitor'), $row('lego', 1220000, 'competitor')]]]);

        $url = "/projects/{$this->project->id}/plan/keyword_research";
        $this->get($url)->assertOk()->assertSee('organic baby sleepsuits')->assertDontSee('shops near me')->assertDontSee('>lego<', false)->assertSee('Off topic');
        $this->get("{$url}?topic=off")->assertOk()->assertSee('shops near me')->assertDontSee('organic baby sleepsuits');
    }

    public function test_chosen_keywords_join_the_map_with_their_numbers_and_approval_needs_ten(): void
    {
        (new ResearchKeywords($this->step->id))->handle(new KeywordResearch($this->provider()));

        $this->post("/projects/{$this->project->id}/plan/keyword_research/choose", ['keywords' => ['organic baby clothes', 'baby sleeping bag']])->assertSessionHas('status');
        $k = $this->project->keywords()->where('keyword', 'organic baby clothes')->firstOrFail();
        $this->assertSame([1300, 20, 'commercial', 'research', 'https://lucyandsam.com/collections/organic-baby-clothes'],
            [$k->volume, $k->difficulty, $k->intent, $k->source, $k->target_url]);

        $this->post("/projects/{$this->project->id}/plan/keyword_research/approve")->assertSessionHasErrors('approve');
        $this->assertNotSame('approved', $this->step->fresh()->status);
    }

    public function test_connector_reads_runs_and_adds(): void
    {
        (new ResearchKeywords($this->step->id))->handle(new KeywordResearch($this->provider()));
        $tools = app(SeoTools::class);

        $quick = $tools->call($this->user, 'get_keyword_research', ['project' => 'lucyandsam.com', 'verdict' => 'quick_win']);
        $this->assertSame(['baby sleeping bag', 'organic baby clothes'], array_column($quick['keywords'], 'keyword'));

        $added = $tools->call($this->user, 'add_research_keywords', ['project' => 'lucyandsam.com', 'keywords' => ['Baby Sleeping Bag', 'not researched']]);
        $this->assertSame([1, ['not researched']], [$added['added'], $added['unknown']]);

        $this->assertTrue($tools->call($this->user, 'run_keyword_research', ['project' => 'lucyandsam.com', 'seeds' => ['muslin swaddle']])['started']);
        $this->assertSame(['muslin swaddle'], $this->step->fresh()->data['seeds']);

        $this->project->steps()->where('key', 'keyword_research')->update(['status' => ProjectStep::LOCKED]);
        $this->expectException(ToolError::class);
        $tools->call($this->user, 'get_keyword_research', ['project' => 'lucyandsam.com']);
    }
}
