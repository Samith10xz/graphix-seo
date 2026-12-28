<?php

namespace Tests\Feature;

use App\Contracts\RankTracker;
use App\Models\User;
use App\Models\Workspace;
use App\Modules\Keywords\Models\Keyword;
use App\Modules\Keywords\Models\RankCheck;
use App\Modules\Keywords\Ranks\RankService;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Weekly Google positions for the Keyword Map, and Not targeting keywords left out. */
class RankTrackingTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    public array $posted = [];

    public array $results = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($user->id, ['role' => 'owner']);
        $this->actingAs($user)->post('/projects', ['url' => 'lucyandsam.com', 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        $this->project = Project::firstOrFail();
        $this->project->keywords()->create(['keyword' => 'organic baby clothes', 'volume' => 1300]);
        $this->project->keywords()->create(['keyword' => 'baby bouncer', 'volume' => 49500, 'status' => 'not_targeting']);

        $test = $this;
        $this->app->instance(RankTracker::class, new class($test) implements RankTracker
        {
            public function __construct(private $test) {}

            public function post(array $keywords, string $country, string $language, string $device): array
            {
                $this->test->posted[] = compact('keywords', 'country', 'device');

                return collect($keywords)->mapWithKeys(fn ($k, $id) => [$id => "task-{$id}"])->all();
            }

            public function result(string $taskId): ?array
            {
                return $this->test->results[$taskId] ?? null;
            }
        });
    }

    private function serp(?int $rank): array
    {
        $items = [['type' => 'shopping', 'rank' => 1, 'domain' => 'google.com', 'url' => '']];
        $items[] = ['type' => 'organic', 'rank' => 1, 'domain' => 'www.next.co.uk', 'url' => 'https://www.next.co.uk/baby'];
        if ($rank) {
            $items[] = ['type' => 'organic', 'rank' => $rank, 'domain' => 'www.lucyandsam.com', 'url' => 'https://www.lucyandsam.com/collections/baby?srsltid=AY6E96abc'];
        }

        return ['items' => $items, 'cost' => 0.0006];
    }

    public function test_targeted_keywords_are_checked_weekly_on_mobile_in_the_main_market(): void
    {
        $ranks = app(RankService::class);
        $kw = $this->project->keywords()->where('keyword', 'organic baby clothes')->first();

        $this->assertSame(1, $ranks->queueDue($this->project));
        $this->assertSame([$kw->id => 'organic baby clothes'], $this->posted[0]['keywords']); // not the Not targeting one
        $this->assertSame(['GB', 'mobile'], [$this->posted[0]['country'], $this->posted[0]['device']]);
        $this->assertSame(0, $ranks->queueDue($this->project), 'a waiting task is not posted twice');

        $this->assertSame(0, $ranks->collect(), 'still in the queue');
        $this->results["task-{$kw->id}"] = $this->serp(14);
        $this->assertSame(1, $ranks->collect());
        $kw->refresh();
        $this->assertSame([14, 'https://www.lucyandsam.com/collections/baby', null], [$kw->position, $kw->ranking_url, $kw->rank_task_id]);
        $this->assertSame(['shopping'], RankCheck::first()->serp_features);
        $this->assertSame(0, $ranks->queueDue($this->project), 'checked this week');

        // A week later it moves up to 6.
        $this->travel(7)->days();
        $this->assertSame(1, $ranks->queueDue($this->project));
        $this->results["task-{$kw->id}"] = $this->serp(6);
        $ranks->collect();
        $kw->refresh();
        $this->assertSame([6, 14], [$kw->position, $kw->position_prev]);
        $this->assertSame(8, RankService::change($kw->position, $kw->position_prev, true));
        $this->assertSame('lost', RankService::change(null, 6, true));
        $this->assertSame('https://x.com/p?page=2', RankService::cleanUrl('https://x.com/p?srsltid=A1&page=2&utm_source=g'));

        $this->get("/projects/{$this->project->id}/keywords")->assertOk()
            ->assertSee('Google positions')->assertSee('▲ 8')->assertSee('/collections/baby')->assertSee('Not targeting');
    }

    public function test_position_numbers_filter_the_map_and_lists_are_paged(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->project->keywords()->create(['keyword' => "organic sleepsuit {$i}", 'position' => $i, 'ranked_on' => now()->toDateString()]);
        }
        $url = "/projects/{$this->project->id}/keywords";
        $this->get($url)->assertOk()->assertSee('Showing 1–20 of 26')->assertSee('?pos=top10', false)->assertSee('On-page check');
        $this->get("{$url}?pos=top10")->assertOk()->assertSee('On page 1 (top 10) <b>10</b>', false)
            ->assertSee('organic sleepsuit 10')->assertDontSee('organic sleepsuit 11<');
        $this->get("{$url}?pos=top3")->assertOk()->assertSee('organic sleepsuit 3')->assertDontSee('organic sleepsuit 4<');
        $this->get("{$url}?page=2")->assertOk()->assertSee('Showing 21–26 of 26');
    }

    public function test_not_in_top_100_is_recorded_as_no_position(): void
    {
        $ranks = app(RankService::class);
        $ranks->queueDue($this->project);
        $kw = $this->project->keywords()->where('keyword', 'organic baby clothes')->first();
        $this->results["task-{$kw->id}"] = $this->serp(null);
        $ranks->collect();
        $this->assertNull($kw->fresh()->position);
        $this->assertNotNull($kw->fresh()->ranked_on);
        $this->get("/projects/{$this->project->id}/keywords")->assertOk()->assertSee('100+');
    }

    public function test_not_targeting_stops_checks_and_can_be_undone(): void
    {
        $kw = $this->project->keywords()->where('keyword', 'organic baby clothes')->first();
        $this->patch("/projects/{$this->project->id}/keywords/{$kw->id}/status", ['status' => 'not_targeting'])->assertRedirect();
        $this->assertSame('not_targeting', $kw->fresh()->status);
        $this->assertSame(0, app(RankService::class)->queueDue($this->project));
        $this->get("/projects/{$this->project->id}/keywords?show=parked")->assertOk()->assertSee('organic baby clothes')->assertSee('Target again');
        $this->assertSame(0, Keyword::targeting()->count());

        $this->patch("/projects/{$this->project->id}/keywords/{$kw->id}/status", ['status' => 'targeting']);
        $this->post("/projects/{$this->project->id}/keywords/ranks")->assertSessionHas('status');
        $this->assertCount(1, $this->posted);
    }
}
