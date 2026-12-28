<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Crawler\Services\SiteStructure;
use App\Modules\Mcp\Tools\SeoTools;
use App\Modules\Mcp\Tools\ToolError;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SiteStructureTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function crawled(): Project
    {
        $this->user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($this->user->id, ['role' => 'owner']);
        $this->actingAs($this->user)->post('/projects', ['url' => 'lucyandsam.com', 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        $project = Project::firstOrFail();
        $crawl = $project->crawls()->firstOrFail();
        $crawl->update(['status' => 'done', 'finished_at' => now()]);

        $page = fn ($url, $status, $depth, $inlinks, $indexable = true) => $crawl->pages()->create([
            'url' => $url, 'url_hash' => sha1($url), 'status_code' => $status, 'depth' => $depth, 'inlinks' => $inlinks, 'indexable' => $indexable,
        ]);
        $page('https://lucyandsam.com/', 200, 0, 0);
        $page('https://lucyandsam.com/collections/baby', 200, 1, 40);
        $page('https://lucyandsam.com/collections/unisex', 404, 1, 494);
        $orphan = $page('https://lucyandsam.com/blogs/news/gots-guide', 200, 2, 0);
        $page('https://lucyandsam.com/blogs/news/tagged/a/b', 200, 5, 1, false);
        $page('https://www.lucyandsam.com/pages/old', 301, 1, 3);
        $page('https://shop.lucyandsam.com/cart', 200, 1, 2);
        DB::table('issues')->insert([
            ['crawl_id' => $crawl->id, 'page_id' => $orphan->id, 'code' => 'h1_missing', 'area' => 'seo', 'severity' => 'warning', 'message' => 'No H1'],
            ['crawl_id' => $crawl->id, 'page_id' => $orphan->id, 'code' => 'img_alt', 'area' => 'seo', 'severity' => 'notice', 'message' => 'Alt'],
        ]);

        return $project;
    }

    public function test_tree_rolls_up_health_and_finds_orphans_and_deep_pages(): void
    {
        $project = $this->crawled();
        $s = app(SiteStructure::class)->build($project->crawls()->first(), $project->domain);

        $this->assertSame(7, $s['pages']);
        $this->assertSame('crit', $s['tree']['health']);
        $sections = collect($s['sections'])->keyBy('path');
        $this->assertSame(['pages' => 2, 'broken' => 1, 'health' => 'crit'], array_intersect_key($sections['/collections'], array_flip(['pages', 'broken', 'health'])));
        $this->assertSame(1, $sections['/blogs']['issues']);       // the warning counts, the notice does not
        $this->assertSame(1, $sections['/blogs']['noindex']);
        $this->assertSame(1, $sections['/pages']['redirects']);   // www. is the same site
        $this->assertArrayHasKey('shop.lucyandsam.com', $sections->all()); // another host gets its own branch
        $this->assertSame(1, $s['orphans']['count']);
        $this->assertSame('https://lucyandsam.com/blogs/news/gots-guide', $s['orphans']['examples'][0]['url']);
        $this->assertSame(1, $s['deep']['count']);
        $this->assertSame(5, $s['max_depth']);
    }

    public function test_page_renders_tree_and_lists(): void
    {
        $project = $this->crawled();
        $this->get("/projects/{$project->id}/structure")->assertOk()
            ->assertSee('Folder tree')->assertSee('Sections of the site')
            ->assertSee('/blogs/news/gots-guide')->assertSee('"name":"collections"', false);
    }

    public function test_page_without_finished_crawl_explains(): void
    {
        $project = $this->crawled();
        $project->crawls()->update(['status' => 'running', 'finished_at' => null]);
        $this->get("/projects/{$project->id}/structure")->assertOk()->assertSee('No finished crawl yet');
    }

    public function test_connector_returns_summary_and_branches(): void
    {
        $project = $this->crawled();
        $tools = app(SeoTools::class);

        $summary = $tools->call($this->user, 'get_site_structure', ['project' => 'lucyandsam.com']);
        $this->assertSame(7, $summary['pages']);
        $this->assertArrayNotHasKey('tree', $summary);

        $branch = $tools->call($this->user, 'get_site_structure', ['project' => 'lucyandsam.com', 'path' => '/collections']);
        $this->assertSame(['/collections/baby', '/collections/unisex'], array_column($branch['subfolders'], 'path'));
        $this->assertSame('shop.lucyandsam.com', $tools->call($this->user, 'get_site_structure', ['project' => $project->id, 'path' => 'shop.lucyandsam.com'])['branch']['path']);

        $this->expectException(ToolError::class);
        $tools->call($this->user, 'get_site_structure', ['project' => 'lucyandsam.com', 'path' => '/nope']);
    }
}
