<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Competitors\Jobs\DiscoverCompetitors;
use App\Modules\Competitors\Models\Competitor;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PlanStepScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $ws = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $ws->users()->attach($this->user->id, ['role' => 'owner']);

        $this->project = app(ProjectService::class)->create($ws, $this->user, [
            'url' => 'elkabrands.com', 'country' => 'AE', 'language' => 'en',
            'settings' => ['max_pages' => 250, 'suggest_competitors' => true, 'respect_robots' => true],
        ]);
        // What the queued job leaves behind when it finds nothing.
        $this->step()->update(['status' => ProjectStep::REVIEW, 'data' => ['insights' => "- **No competitors yet.**\n- Add some."]]);
    }

    private function step(string $key = 'competitor_analysis'): ProjectStep
    {
        return $this->project->steps()->where('key', $key)->firstOrFail();
    }

    public function test_settings_change_the_market_and_rerun_step_one(): void
    {
        $this->actingAs($this->user)->get("/projects/{$this->project->id}/settings")->assertOk()->assertSee('Target country');

        $this->actingAs($this->user)->put("/projects/{$this->project->id}/settings", [
            'country' => 'GB', 'language' => 'en', 'niche' => 'Clothing manufacturer', 'max_pages' => 500,
            'respect_robots' => '1', 'suggest_competitors' => '1', 'rerun_competitors' => '1',
        ])->assertRedirect("/projects/{$this->project->id}/settings");

        $project = $this->project->fresh();
        $this->assertSame('GB', $project->country);
        $this->assertSame('Clothing manufacturer', $project->niche);
        $this->assertSame(500, $project->setting('max_pages'));
        $this->assertSame(ProjectStep::GENERATING, $this->step()->status);
        Queue::assertPushed(DiscoverCompetitors::class, 2); // creation + re-run

        $this->actingAs($this->user)->put("/projects/{$this->project->id}/settings", ['country' => 'ZZ', 'language' => 'en', 'max_pages' => 250])
            ->assertSessionHasErrors('country');
    }

    public function test_competitor_step_screen_add_keep_drop_and_approve(): void
    {
        $step = $this->step();
        $url = "/projects/{$this->project->id}/plan/{$step->id}";

        $this->actingAs($this->user)->get($url)->assertOk()->assertSee('No competitors yet')->assertSee('<strong>No competitors yet.</strong>', false);

        // Nothing kept: approval is refused.
        $this->actingAs($this->user)->post("{$url}/approve")->assertSessionHasErrors('approve');

        $this->actingAs($this->user)->post("{$url}/competitors", ['domain' => 'https://www.Example-Factory.co.uk/about'])->assertRedirect();
        $competitor = Competitor::firstOrFail();
        $this->assertSame('example-factory.co.uk', $competitor->domain);
        $this->assertSame('manual', $competitor->source);

        $this->actingAs($this->user)->post("{$url}/competitors", ['domain' => 'elkabrands.com'])->assertSessionHasErrors('domain');

        $this->actingAs($this->user)->patch("{$url}/competitors/{$competitor->id}")->assertRedirect();
        $this->assertFalse($competitor->fresh()->included);
        $this->actingAs($this->user)->patch("{$url}/competitors/{$competitor->id}");
        $this->assertTrue($competitor->fresh()->included);

        $this->actingAs($this->user)->post("{$url}/notes", ['notes' => 'UK market only'])->assertRedirect();
        $this->assertSame('UK market only', $step->fresh()->notes);

        $next = $this->step('keyword_research');
        $this->actingAs($this->user)->post("{$url}/approve")->assertRedirect("/projects/{$this->project->id}/plan/{$next->id}");
        $this->assertSame(ProjectStep::APPROVED, $step->fresh()->status);
        $this->assertNotSame(ProjectStep::LOCKED, $next->fresh()->status);

        $this->actingAs($this->user)->get($url)->assertOk()->assertSee('Reopen');
        $this->actingAs($this->user)->get('/projects/'.$this->project->id)->assertOk()->assertSee($url, false);
    }

    public function test_locked_steps_and_other_workspaces_are_protected(): void
    {
        $locked = $this->project->steps()->where('status', ProjectStep::LOCKED)->orderBy('position')->firstOrFail();
        $this->actingAs($this->user)->get("/projects/{$this->project->id}/plan/{$locked->id}")->assertOk()->assertSee('This step is locked');
        $this->actingAs($this->user)->post("/projects/{$this->project->id}/plan/{$locked->id}/approve")->assertStatus(422);

        $other = User::create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'secret-password-1']);
        $ws = Workspace::create(['name' => 'Other', 'slug' => 'other']);
        $ws->users()->attach($other->id, ['role' => 'owner']);
        $step = $this->step();
        $this->actingAs($other)->get("/projects/{$this->project->id}/plan/{$step->id}")->assertForbidden();
        $this->actingAs($other)->get("/projects/{$this->project->id}/settings")->assertForbidden();
    }
}
