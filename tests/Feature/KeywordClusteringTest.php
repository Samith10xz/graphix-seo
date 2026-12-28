<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Keywords\Models\RankCheck;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** SEO plan step 4: keywords with shared Google results become one cluster (one page). */
class KeywordClusteringTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($user->id, ['role' => 'owner']);
        $this->actingAs($user)->post('/projects', ['url' => 'lucyandsam.com', 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        $this->project = Project::firstOrFail();
        $this->project->steps()->whereIn('key', ['competitor_analysis', 'keyword_research'])->update(['status' => ProjectStep::APPROVED, 'approved_at' => now()]);
        $this->project->steps()->where('key', 'intent_analysis')->update(['status' => ProjectStep::REVIEW, 'data' => ['analysed_at' => now()->toIso8601String()]]);
    }

    private function keyword(string $phrase, int $volume, array $urls, string $status = 'targeting')
    {
        $k = $this->project->keywords()->create(['keyword' => $phrase, 'volume' => $volume, 'intent' => 'transactional', 'status' => $status]);
        RankCheck::create(['keyword_id' => $k->id, 'checked_on' => now()->toDateString(), 'device' => 'mobile',
            'top_results' => array_map(fn ($u, $i) => ['rank' => $i + 1, 'domain' => 'x', 'url' => "https://www.{$u}?srsltid=abc"], $urls, array_keys($urls))]);

        return $k;
    }

    public function test_shared_results_group_keywords_and_approval_moves_them_on(): void
    {
        $newborn = ['a.co.uk/organic-newborn', 'b.co.uk/collections/newborn', 'c.co.uk/organic', 'd.co.uk/newborn'];
        $a = $this->keyword('organic newborn clothes', 1300, $newborn);
        $b = $this->keyword('organic newborn clothing', 900, array_merge(array_slice($newborn, 0, 3), ['z.co.uk/other']));
        $c = $this->keyword('newborn sleepsuits', 14800, ['s.co.uk/sleep', 't.co.uk/sleep', 'u.co.uk/sleep', 'a.co.uk/organic-newborn']);
        $d = $this->keyword('baby bouncer', 49500, $newborn, 'not_targeting');
        $e = $this->project->keywords()->create(['keyword' => 'gots baby clothes', 'volume' => 320, 'intent' => 'commercial']);

        $base = "/projects/{$this->project->id}/plan";
        $this->post("{$base}/intent_analysis/approve")->assertRedirect(); // opens step 4, which groups at once
        $step = $this->project->steps()->where('key', 'keyword_clustering')->first();
        $this->assertSame('review', $step->status);
        $this->assertSame(['organic newborn clothes', 'organic newborn clothes', 'newborn sleepsuits', 'gots baby clothes', null],
            [$a->fresh()->cluster, $b->fresh()->cluster, $c->fresh()->cluster, $e->fresh()->cluster, $d->fresh()->cluster]);

        $this->get("{$base}/keyword_clustering")->assertOk()->assertSee('One cluster = one page')->assertSee('2,200 searches/mo')->assertDontSee('baby bouncer');

        $this->post("{$base}/keyword_clustering/rename", ['from' => 'organic newborn clothes', 'to' => 'Organic newborn'])->assertSessionHas('status');
        $this->post("{$base}/keyword_clustering/move", ['keywords' => [$e->id], 'to' => 'Organic newborn'])->assertSessionHas('status');
        $this->post("{$base}/keyword_clustering/move", ['keywords' => [$c->id], 'to' => '__new', 'new_name' => 'Sleepsuits'])->assertSessionHas('status');
        $this->assertSame(['Organic newborn', 'Organic newborn', 'Sleepsuits'], [$b->fresh()->cluster, $e->fresh()->cluster, $c->fresh()->cluster]);

        $this->post("{$base}/keyword_clustering/approve")->assertRedirect();
        $this->assertSame('approved', $step->fresh()->status);
        $this->assertSame(['clustered', 'clustered', 'researched'], [$a->fresh()->stage, $c->fresh()->stage, $d->fresh()->stage]);
    }
}
