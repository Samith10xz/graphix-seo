<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Models\RankCheck;
use App\Modules\Keywords\Services\KeywordSitemap;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** SEO plan step 5: every Step 4 cluster becomes one page, and the team's changes are kept on top. */
class KeywordsSitemapTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private Workspace $workspace;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $this->workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $this->workspace->users()->attach($user->id, ['role' => 'owner']);
        $this->actingAs($user)->post('/projects', ['url' => 'https://www.lucyandsam.com', 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        $this->project = Project::firstOrFail();
        $this->project->steps()->whereIn('key', ['competitor_analysis', 'keyword_research', 'intent_analysis'])->update(['status' => ProjectStep::APPROVED, 'approved_at' => now()]);
        $this->project->steps()->where('key', 'keyword_clustering')->first()->update(['status' => ProjectStep::REVIEW, 'data' => ['clustered_at' => now()->toIso8601String()]]);
        $this->base = "/projects/{$this->project->id}/plan/keywords_sitemap";

        $this->project->crawls()->delete();
        $crawl = $this->project->crawls()->create(['status' => 'done', 'max_pages' => 50, 'finished_at' => now()]);
        foreach ([
            '/' => 'Organic Baby Clothes', '/collections/organic-newborn-clothes' => 'Organic Newborn Clothes', '/collections/accessories' => 'Baby Hats and Blankets',
            '/collections/accessories?page=2' => 'Baby Hats and Blankets', '/products/cow-sleeping-bag' => 'Cow Sleeping Bag',
            '/pages/size-guide' => 'Baby Clothes Size Guide', '/blogs/news/newborn-checklist' => 'Newborn Checklist: Pram, Cot and Clothes',
        ] as $path => $title) {
            Page::create(['crawl_id' => $crawl->id, 'url' => 'https://www.lucyandsam.com'.$path, 'url_hash' => Page::hashUrl('https://www.lucyandsam.com'.$path),
                'status_code' => 200, 'indexable' => true, 'title' => $title, 'h1' => [$title]]);
        }
    }

    private function keyword(string $phrase, string $cluster, int $volume, array $more = [], string $google = 'collections')
    {
        $k = $this->project->keywords()->create(['keyword' => $phrase, 'cluster' => $cluster, 'volume' => $volume, 'intent' => 'transactional'] + $more);
        RankCheck::create(['keyword_id' => $k->id, 'checked_on' => now()->toDateString(), 'device' => 'mobile',
            'top_results' => array_map(fn ($i) => ['rank' => $i, 'domain' => 'x', 'url' => "https://shop{$i}.example/{$google}/x"], range(1, 10))]);

        return $k;
    }

    private function rows(): array
    {
        $step = $this->project->steps()->where('key', 'keywords_sitemap')->first();

        return collect(app(KeywordSitemap::class)->rows($this->project, \App\Modules\Plan\Handlers\KeywordsSitemapHandler::choices($step)))->keyBy('cluster')->all();
    }

    private function openStep(): void
    {
        $this->post("/projects/{$this->project->id}/plan/keyword_clustering/approve")->assertRedirect($this->base);
    }

    public function test_the_sitemap_fills_itself_from_the_clusters(): void
    {
        $this->keyword('newborn checklist uk', 'newborn checklist', 900, ['position' => 8, 'ranking_url' => 'https://www.lucyandsam.com/blogs/news/newborn-checklist'], 'blog');
        $this->keyword('organic newborn clothing', 'organic newborn clothing', 1300);
        $this->keyword('baby sleeping bag', 'baby sleeping bag', 40500);
        $this->keyword('baby pram', 'baby pram', 22200); // only a blog post mentions prams
        $this->keyword('zara kids', 'zara kids', 49500, ['intent' => 'navigational']);
        $this->openStep();

        $rows = $this->rows();
        $this->assertSame(['keep', '/blogs/news/newborn-checklist'], [$rows['newborn checklist']['action'], $rows['newborn checklist']['path']]);
        $this->assertSame(['improve', '/collections/organic-newborn-clothes'], [$rows['organic newborn clothing']['action'], $rows['organic newborn clothing']['path']]);
        $this->assertSame(['build', '/collections/baby-sleeping-bag', false], [$rows['baby sleeping bag']['action'], $rows['baby sleeping bag']['path'], $rows['baby sleeping bag']['exists']]);
        $this->assertSame(['skip', 'skip'], [$rows['baby pram']['action'], $rows['zara kids']['action']]);

        $this->get($this->base)->assertOk()->assertSee('planned from the Step 4 clusters')->assertSee('js/sitemap.js');

        // It follows Step 4: a cluster added there is on the sitemap at once, a keyword marked Not targeting is gone.
        $this->keyword('baby blanket', 'baby blanket', 27100);
        $this->project->keywords()->where('keyword', 'zara kids')->update(['status' => 'not_targeting']);
        $rows = $this->rows();
        $this->assertSame('/collections/accessories', $rows['baby blanket']['path']);
        $this->assertArrayNotHasKey('zara kids', $rows);
    }

    public function test_changes_are_saved_checked_and_reset(): void
    {
        $this->keyword('baby sleeping bag', 'baby sleeping bag', 40500);
        $this->keyword('organic newborn clothing', 'organic newborn clothing', 1300);
        $this->openStep();
        $url = "{$this->base}/update";

        // Merge onto a live page: "build" makes no sense there, so it becomes "improve".
        $this->postJson($url, ['changes' => [['cluster' => 'baby sleeping bag', 'action' => 'build', 'path' => 'https://lucyandsam.com/collections/accessories/?x=1']]])
            ->assertOk()->assertJsonPath('rows.0.action', 'improve')->assertJsonPath('rows.0.path', '/collections/accessories')->assertJsonPath('rows.0.edited', true);
        // A page that is not there has to be built.
        $this->postJson($url, ['changes' => [['cluster' => 'baby sleeping bag', 'action' => 'keep', 'path' => '/collections/sleep']]])->assertOk()->assertJsonPath('rows.0.action', 'build');

        $this->postJson($url, ['changes' => [['cluster' => 'baby sleeping bag', 'action' => 'build', 'path' => 'https://other.example/x']]])->assertStatus(422);
        $this->postJson($url, ['changes' => [['cluster' => 'baby sleeping bag', 'action' => 'build', 'path' => '/a"><script>']]])->assertStatus(422);
        $this->postJson($url, ['changes' => [['cluster' => 'no such cluster', 'action' => 'build', 'path' => '/x']]])->assertStatus(422);
        $this->postJson($url, ['changes' => [['cluster' => 'baby sleeping bag', 'action' => 'delete', 'path' => '/x']]])->assertStatus(422);
        $this->assertSame('/collections/sleep', $this->rows()['baby sleeping bag']['path']);

        $this->postJson($url, ['changes' => [['cluster' => 'baby sleeping bag', 'reset' => true]]])->assertOk()->assertJsonPath('rows.0.edited', false)->assertJsonPath('rows.0.path', '/collections/baby-sleeping-bag');
        $this->postJson($url, ['changes' => [['cluster' => 'baby sleeping bag', 'action' => 'skip', 'path' => '/x']]])->assertOk();
        $this->post("{$this->base}/reset")->assertRedirect();
        $this->assertFalse($this->rows()['baby sleeping bag']['edited']);
    }

    public function test_approving_keeps_the_sitemap_and_sets_target_pages(): void
    {
        $live = $this->keyword('organic newborn clothing', 'organic newborn clothing', 1300);
        $set = $this->keyword('newborn organic clothes', 'organic newborn clothing', 100, ['target_url' => 'https://www.lucyandsam.com/']);
        $new = $this->keyword('baby sleeping bag', 'baby sleeping bag', 40500);
        $this->openStep();
        $this->post("{$this->base}/approve")->assertRedirect();

        $this->assertSame('approved', $this->project->steps()->where('key', 'keywords_sitemap')->first()->status);
        $this->assertSame('https://www.lucyandsam.com/collections/organic-newborn-clothes', $live->fresh()->target_url);
        $this->assertSame('https://www.lucyandsam.com/', $set->fresh()->target_url); // the team's own target stays
        $this->assertNull($new->fresh()->target_url); // nothing to rank until it is built

        // Approved: a later crawl does not change it, nobody can edit it, and our suggestions are not shown as edits.
        Page::where('url', 'like', '%organic-newborn-clothes')->delete();
        $this->assertSame('/collections/organic-newborn-clothes', $this->rows()['organic newborn clothing']['path']);
        $this->assertFalse($this->rows()['organic newborn clothing']['edited']);
        $this->postJson("{$this->base}/update", ['changes' => [['cluster' => 'baby sleeping bag', 'reset' => true]]])->assertStatus(422);

        // Reopened: it follows the site again.
        $this->post("{$this->base}/reopen")->assertRedirect();
        $this->assertNotSame('/collections/organic-newborn-clothes', $this->rows()['organic newborn clothing']['path']);
    }

    public function test_it_cannot_be_approved_empty_and_members_cannot_change_it(): void
    {
        $this->keyword('zara kids', 'zara kids', 49500, ['intent' => 'navigational']);
        $this->openStep();
        $this->from($this->base)->post("{$this->base}/approve")->assertSessionHasErrors('approve');

        $member = User::create(['name' => 'Member', 'email' => 'member@example.com', 'password' => 'secret-password-1']);
        $this->workspace->users()->attach($member->id, ['role' => 'member']);
        $this->actingAs($member)->get($this->base)->assertOk()->assertDontSee('Reset my changes');
        $this->postJson("{$this->base}/update", ['changes' => [['cluster' => 'zara kids', 'reset' => true]]])->assertStatus(403);
    }
}
