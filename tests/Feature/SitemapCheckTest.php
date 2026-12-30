<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Crawler\Models\Page;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** SEO plan step 5: "Check live pages" opens the planned pages and says whether they are ready. */
class SitemapCheckTest extends TestCase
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
        $this->actingAs($user)->post('/projects', ['url' => 'https://www.shop.example', 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        $this->project = Project::firstOrFail();
        $this->project->steps()->whereIn('key', ['competitor_analysis', 'keyword_research', 'intent_analysis', 'keyword_clustering'])->update(['status' => ProjectStep::APPROVED, 'approved_at' => now()]);
        $this->project->steps()->where('key', 'keywords_sitemap')->first()->update(['status' => ProjectStep::REVIEW]);
        $this->base = "/projects/{$this->project->id}/plan/keywords_sitemap";
        $this->crawl(['/' => 'Baby shop', '/collections/hats' => 'Baby Hats', '/collections/bags' => 'Sleep things']);
        $this->project->keywords()->create(['keyword' => 'baby hats', 'cluster' => 'baby hats', 'volume' => 900, 'intent' => 'transactional']);
        $this->project->keywords()->create(['keyword' => 'baby sleep hats', 'cluster' => 'baby sleep hats', 'volume' => 500, 'intent' => 'transactional']);
        $this->travel(1)->minutes();
    }

    private function crawl(array $pages): void
    {
        $crawl = $this->project->crawls()->create(['status' => 'done', 'max_pages' => 50, 'finished_at' => now()]);
        foreach ($pages as $path => $title) {
            Page::create(['crawl_id' => $crawl->id, 'url' => 'https://www.shop.example'.$path, 'url_hash' => Page::hashUrl('https://www.shop.example'.$path),
                'status_code' => 200, 'indexable' => true, 'title' => $title, 'h1' => [$title]]);
        }
    }

    private function html(string $title, string $body = '', string $head = '<meta name="description" content="Soft things for babies.">')
    {
        return Http::response("<html><head><title>{$title}</title>{$head}</head><body><main><h1>{$title}</h1><p>{$body}</p></main></body></html>", 200, ['Content-Type' => 'text/html']);
    }

    private function check(string ...$paths)
    {
        return $this->postJson("{$this->base}/check", ['paths' => $paths]);
    }

    public function test_it_says_what_is_ready_missing_and_to_fix(): void
    {
        $this->get($this->base)->assertOk()->assertSee('sm-check');
        $this->postJson("{$this->base}/update", ['changes' => [['cluster' => 'baby sleep hats', 'action' => 'build', 'path' => '/baby-sleep-hats']]])->assertOk();
        Http::fake(['*/collections/hats' => $this->html('Baby Hats UK', 'All our baby hats.'), '*/baby-sleep-hats' => Http::response('gone', 404)]);

        $r = $this->check('/collections/hats', '/baby-sleep-hats', '/not-on-the-sitemap', 'https://evil.example/x')->assertOk()->assertJsonPath('problems', []);
        $this->assertSame(['ok', 'missing'], [$r->json('checks')['/collections/hats']['state'], $r->json('checks')['/baby-sleep-hats']['state']]);
        $this->assertCount(2, $r->json('checks'));
        Http::assertSentCount(2); // nothing outside the sitemap is opened
    }

    public function test_a_page_written_since_the_crawl_counts_at_once(): void
    {
        $path = collect($this->check('/x')->json('rows'))->firstWhere('cluster', 'baby sleep hats')['path'];
        $this->postJson("{$this->base}/update", ['changes' => [['cluster' => 'baby sleep hats', 'action' => 'build', 'path' => $path]]])->assertOk();
        Http::fake(["*{$path}" => $this->html('Baby Sleep Hats', 'Baby sleep hats for the night.')]);

        $row = collect($this->check($path)->assertOk()->json('rows'))->firstWhere('cluster', 'baby sleep hats');
        $this->assertSame(['improve', true, 'Baby Sleep Hats'], [$row['action'], $row['exists'], $row['title']]);
        $this->post("{$this->base}/approve")->assertRedirect();
        $this->assertSame('https://www.shop.example'.$path, $this->project->keywords()->where('keyword', 'baby sleep hats')->first()->target_url);
    }

    public function test_it_finds_hidden_moved_and_weak_pages(): void
    {
        $get = fn () => $this->check('/collections/hats')->assertOk();

        Http::fake(['*' => Http::sequence()
            ->pushResponse($this->html('Our shop', 'Nothing here.', ''))
            ->pushResponse($this->html('Baby Hats', 'Baby hats.', '<meta name="description" content="x"><meta name="robots" content="noindex">'))
            ->pushResponse($this->html('Baby Hats', 'Baby hats.', '<meta name="description" content="x"><link rel="canonical" href="https://www.shop.example/collections/all">'))
            ->push('busy', 503)
            ->pushResponse($this->html('Baby Hats', 'Baby hats.'))]);

        $weak = $get();
        $this->assertSame('fix', $weak->json('checks')['/collections/hats']['state']);
        $this->assertCount(3, $weak->json('checks')['/collections/hats']['problems']); // title, description, text
        $weak->assertJsonPath('problems', []); // work to do, but no reason to block approval

        $hidden = $get();
        $this->assertStringContainsString('noindex', $hidden->json('checks')['/collections/hats']['problems'][0]);
        $this->assertCount(1, $hidden->json('problems'));
        $this->from($this->base)->post("{$this->base}/approve")->assertSessionHasErrors('approve');

        $this->assertStringContainsString('canonical', $get()->json('checks')['/collections/hats']['problems'][0]);
        $busy = $get();
        $this->assertSame('unknown', $busy->json('checks')['/collections/hats']['state']);
        $busy->assertJsonPath('problems', []); // no answer says nothing about the page
        $this->assertSame('ok', $get()->json('checks')['/collections/hats']['state']);

        // A newer crawl has seen the site since: the old results no longer count.
        $this->travel(1)->minutes();
        $this->crawl(['/' => 'Baby shop', '/collections/hats' => 'Baby Hats']);
        $this->get($this->base)->assertOk();
        $this->assertSame([], \App\Modules\Plan\Handlers\KeywordsSitemapHandler::checks($this->project->steps()->where('key', 'keywords_sitemap')->first()));
    }

    public function test_only_managers_check_and_only_a_few_pages_at_a_time(): void
    {
        $this->check('/1', '/2', '/3', '/4', '/5', '/6')->assertStatus(422);
        $member = User::create(['name' => 'Member', 'email' => 'member@example.com', 'password' => 'secret-password-1']);
        $this->workspace->users()->attach($member->id, ['role' => 'member']);
        $this->actingAs($member);
        $this->check('/collections/hats')->assertStatus(403);
        $this->get($this->base)->assertOk()->assertSee('data-check=""', false);
    }
}
