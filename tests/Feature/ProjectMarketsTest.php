<?php

namespace Tests\Feature;

use App\Contracts\KeywordDataProvider;
use App\Models\User;
use App\Models\Workspace;
use App\Modules\AI\AiManager;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Competitors\Services\SnapshotService;
use App\Modules\Mcp\Tools\SeoTools;
use App\Modules\Mcp\Tools\ToolError;
use App\Modules\Projects\Models\Project;
use App\Support\Markets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** Project markets: the main country and language, plus extra countries, used by Competitor Analysis. */
class ProjectMarketsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(['*' => Http::response('<html><head><title>T</title></head><body><h1>H</h1></body></html>')]);
    }

    private function project(string $role = 'owner'): Project
    {
        $this->user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($this->user->id, ['role' => 'owner']);
        $this->actingAs($this->user)->post('/projects', ['url' => 'elkabrands.com', 'country' => 'AE', 'language' => 'en', 'max_pages' => 50, 'suggest_competitors' => 1]);
        if ($role !== 'owner') {
            $workspace->users()->updateExistingPivot($this->user->id, ['role' => $role]);
        }

        return Project::firstOrFail();
    }

    public function test_every_country_has_its_dataforseo_location_code(): void
    {
        $this->assertGreaterThan(190, count(Markets::LIST));
        $this->assertSame([2826, 2840, 2144, 2784, 2276], array_map(fn ($c) => Markets::locationCode($c), ['GB', 'US', 'LK', 'AE', 'de']));
        $this->assertNull(Markets::locationCode('XX'));
        $this->assertSame('de', Markets::defaultLanguage('DE'));
        $this->assertSame([['country' => 'DE', 'language' => 'de'], ['country' => 'US', 'language' => 'en']],
            Markets::clean([['country' => 'de'], ['country' => 'GB'], ['country' => 'XX'], ['country' => 'US', 'language' => 'en'], ['country' => 'DE']], 'GB'));
    }

    public function test_new_projects_can_use_any_country(): void
    {
        $this->project();
        $this->post('/projects', ['url' => 'shop.de', 'country' => 'DE', 'language' => 'de', 'max_pages' => 50])->assertSessionHasNoErrors();
        $this->assertSame('DE', Project::where('domain', 'shop.de')->value('country'));
        $this->post('/projects', ['url' => 'nope.test', 'country' => 'XX', 'language' => 'en', 'max_pages' => 50])->assertSessionHasErrors('country');
    }

    public function test_settings_change_main_country_and_extra_markets(): void
    {
        $project = $this->project();
        $this->get("/projects/{$project->id}/settings")->assertOk()->assertSee('Extra markets')->assertSee('Germany')->assertSee('Common markets');

        $this->post("/projects/{$project->id}/settings", ['name' => 'Elka', 'country' => 'XX', 'language' => 'en'])->assertSessionHasErrors('country');

        $this->post("/projects/{$project->id}/settings", [
            'name' => 'Elka', 'niche' => 'ethical clothing manufacturer', 'country' => 'GB', 'language' => 'en',
            'markets' => [['country' => 'US', 'language' => ''], ['country' => 'DE'], ['country' => 'GB'], ['country' => '']],
            'refresh' => 1,
        ])->assertRedirect("/projects/{$project->id}/plan/competitor_analysis");

        $project->refresh();
        $this->assertSame(['GB', 'en', 'ethical clothing manufacturer'], [$project->country, $project->language, $project->niche]);
        $this->assertSame([['country' => 'GB', 'language' => 'en'], ['country' => 'US', 'language' => 'en'], ['country' => 'DE', 'language' => 'de']], $project->markets());
        Queue::assertPushed(DiscoverCompetitors::class);
        $this->get("/projects/{$project->id}")->assertSee('also United States, Germany');
    }

    public function test_clients_cannot_change_markets(): void
    {
        $project = $this->project('client');
        $this->get("/projects/{$project->id}/settings")->assertOk()->assertSee('Only owners and managers');
        $this->post("/projects/{$project->id}/settings", ['name' => 'X', 'country' => 'GB', 'language' => 'en'])->assertForbidden();
    }

    public function test_competitor_analysis_searches_every_market(): void
    {
        $project = $this->project();
        $project->forceFill(['country' => 'GB', 'settings' => array_merge($project->settings ?? [], ['markets' => [['country' => 'US', 'language' => 'en'], ['country' => 'DE', 'language' => 'de']]])])->save();

        $data = $this->createMock(KeywordDataProvider::class);
        $data->method('competitors')->willReturnCallback(fn ($domain, $country) => match ($country) {
            'GB' => [['domain' => 'maker.co.uk', 'shared_keywords' => 12, 'organic_keywords' => 300, 'estimated_traffic' => 900],
                ['domain' => 'both.com', 'shared_keywords' => 5, 'organic_keywords' => 100, 'estimated_traffic' => 50]],
            'US' => [['domain' => 'both.com', 'shared_keywords' => 30, 'organic_keywords' => 800, 'estimated_traffic' => 4000]],
            'DE' => throw new RuntimeException('DataForSEO: Invalid Field: location_code'),
        });
        $ai = $this->createMock(AiManager::class);
        $ai->method('run')->willThrowException(new RuntimeException('no AI in tests'));

        $step = $project->steps()->where('key', 'competitor_analysis')->firstOrFail();
        (new DiscoverCompetitors($project->id, $step->id))->handle($data, $ai, app(SnapshotService::class));

        $both = $project->competitors()->where('domain', 'both.com')->firstOrFail();
        $this->assertSame(5, $both->shared_keywords); // headline numbers from the main market (GB)
        $this->assertSame(['GB', 'US'], array_keys($both->metrics['markets']));
        $this->assertSame(30, $both->metrics['markets']['US']['shared_keywords']);
        $this->assertSame(2, $project->competitors()->count());
        $this->assertStringContainsString('No DataForSEO data for Germany', $step->refresh()->data['notice']);
        $this->get("/projects/{$project->id}/plan/competitor_analysis")->assertOk()->assertSee('Found in: United Kingdom (5 shared), United States (30 shared)');
    }

    public function test_connector_sets_markets(): void
    {
        $project = $this->project();
        $tools = app(SeoTools::class);

        $out = $tools->call($this->user, 'set_project_markets', ['project' => 'elkabrands.com', 'country' => 'gb', 'extra_markets' => [['country' => 'US'], ['country' => 'DE']]]);
        $this->assertSame(['GB', 'US', 'DE'], array_column($out['markets'], 'country'));
        $this->assertSame('Germany', $out['markets'][2]['name']);
        $this->assertSame([['country' => 'US', 'language' => 'en'], ['country' => 'DE', 'language' => 'de']],
            $tools->call($this->user, 'list_projects', [])['projects'][0]['extra_markets']);

        $this->expectException(ToolError::class);
        $tools->call($this->user, 'set_project_markets', ['project' => 'elkabrands.com', 'extra_markets' => [['country' => 'XX']]]);
    }
}
