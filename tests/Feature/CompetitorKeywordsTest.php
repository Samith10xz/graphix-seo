<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Competitors\Models\Competitor;
use App\Modules\Mcp\Tools\SeoTools;
use App\Modules\Mcp\Tools\ToolError;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** A competitor's keywords: shared with the project, and the gap where only the competitor ranks. */
class CompetitorKeywordsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    private Competitor $competitor;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['services.dataforseo.login' => 'login', 'services.dataforseo.password' => 'pw']);
        $this->user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($this->user->id, ['role' => 'owner']);
        $this->actingAs($this->user)->post('/projects', ['url' => 'lucyandsam.com', 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        $this->project = Project::firstOrFail();
        $this->project->forceFill(['settings' => array_merge($this->project->settings ?? [], ['markets' => [['country' => 'US', 'language' => 'en']]])])->save();
        $this->competitor = $this->project->competitors()->create(['domain' => 'babymori.com', 'source' => 'auto']);
        $this->project->keywords()->create(['keyword' => 'organic baby clothes', 'source' => 'manual']);
    }

    /** DataForSEO domain_intersection, shaped like the real answer. */
    private function fakeDataForSeo(): void
    {
        $item = fn ($kw, $vol, $kd, $first, $second) => [
            'keyword_data' => ['keyword' => $kw, 'keyword_info' => ['search_volume' => $vol, 'cpc' => 1.2], 'keyword_properties' => ['keyword_difficulty' => $kd], 'search_intent_info' => ['main_intent' => 'commercial']],
            'first_domain_serp_element' => $first ? ['rank_group' => $first, 'url' => 'https://first.test/p'] : null,
            'second_domain_serp_element' => $second ? ['rank_group' => $second, 'url' => 'https://second.test/p'] : null,
        ];
        Http::fake(function (Request $r) use ($item) {
            $task = $r->data()[0];
            $items = $task['intersections']
                ? [$item('organic baby clothes', 5400, 45, 7, 3), $item('gots baby clothes', 880, 20, 15, 4)]
                : [$item('merino baby sleepsuit', 1900, 30, 5, null)];

            return Http::response(['tasks' => [['status_code' => 20000, 'result' => [['items' => $items, 'location' => $task['location_code']]]]]]);
        });
    }

    public function test_shared_tab_shows_both_positions_and_marks_tracked_keywords(): void
    {
        $this->fakeDataForSeo();
        $this->get("/projects/{$this->project->id}/competitors/{$this->competitor->id}/keywords")->assertOk()
            ->assertSee('lucyandsam.com vs')->assertSee('gots baby clothes')->assertSee('5,400')->assertSee('Already tracked', false)
            ->assertSee('United States');

        Http::assertSent(fn (Request $r) => $r->data()[0]['target1'] === 'lucyandsam.com' && $r->data()[0]['target2'] === 'babymori.com'
            && $r->data()[0]['intersections'] === true && $r->data()[0]['location_code'] === 2826);
    }

    public function test_gap_tab_asks_for_keywords_only_the_competitor_has_in_the_chosen_market(): void
    {
        $this->fakeDataForSeo();
        $this->get("/projects/{$this->project->id}/competitors/{$this->competitor->id}/keywords?tab=gap&market=US")->assertOk()
            ->assertSee('merino baby sleepsuit')->assertSee('1,900');

        Http::assertSent(fn (Request $r) => $r->data()[0]['target1'] === 'babymori.com' && $r->data()[0]['intersections'] === false && $r->data()[0]['location_code'] === 2840);
    }

    public function test_chosen_keywords_go_to_the_tracker(): void
    {
        $this->post("/projects/{$this->project->id}/competitors/{$this->competitor->id}/keywords", ['keywords' => ['merino baby sleepsuit', 'organic baby clothes']])
            ->assertSessionHas('status');
        $this->assertSame(['merino baby sleepsuit', 'organic baby clothes'], $this->project->keywords()->orderBy('keyword')->pluck('keyword')->all());
    }

    public function test_dataforseo_problems_are_explained(): void
    {
        Http::fake(['*' => Http::response(['status_message' => 'Payment Required'], 402)]);
        $this->get("/projects/{$this->project->id}/competitors/{$this->competitor->id}/keywords")->assertOk()->assertSee('no credit left');
    }

    public function test_another_projects_competitor_is_not_found(): void
    {
        $otherProject = Project::create(['workspace_id' => $this->project->workspace_id, 'name' => 'Other', 'url' => 'https://other.test', 'domain' => 'other.test', 'country' => 'GB', 'language' => 'en']);
        $other = $otherProject->competitors()->create(['domain' => 'x.com', 'source' => 'manual']);
        $this->get("/projects/{$this->project->id}/competitors/{$other->id}/keywords")->assertNotFound();
    }

    public function test_connector_returns_shared_and_gap_keywords(): void
    {
        $this->fakeDataForSeo();
        $tools = app(SeoTools::class);

        $shared = $tools->call($this->user, 'get_competitor_keywords', ['project' => 'lucyandsam.com', 'competitor' => 'https://www.babymori.com/']);
        $this->assertSame(['organic baby clothes', 7, 3, true], [$shared['keywords'][0]['keyword'], $shared['keywords'][0]['your_rank'], $shared['keywords'][0]['their_rank'], $shared['keywords'][0]['tracked']]);
        $gap = $tools->call($this->user, 'get_competitor_keywords', ['project' => 'lucyandsam.com', 'competitor' => 'babymori.com', 'type' => 'gap', 'market' => 'us']);
        $this->assertSame('merino baby sleepsuit', $gap['keywords'][0]['keyword']);

        $this->expectException(ToolError::class);
        $tools->call($this->user, 'get_competitor_keywords', ['project' => 'lucyandsam.com', 'competitor' => 'babymori.com', 'market' => 'DE']);
    }
}
