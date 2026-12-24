<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Crawler\Jobs\CrawlChunk;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Page;
use App\Modules\Keywords\Models\KeywordPageUsage;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Whole crawls with the PHP engine (jobs run inline) against a faked website. */
class CrawlEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['crawler.delay_ms' => 0, 'crawler.retries' => 0]);
    }

    /** @param array<string, string|array{0:int,1:string}> $site URL => html, or [redirect status, target] */
    private function crawl(string $url, array $site, array $settings = []): Crawl
    {
        $this->fakeSite($site);
        $user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($user->id, ['role' => 'owner']);
        $this->actingAs($user)->post('/projects', $settings + [
            'url' => $url, 'country' => 'LK', 'language' => 'en', 'max_pages' => 50, 'respect_robots' => '1',
        ])->assertSessionHasNoErrors();

        return Crawl::firstOrFail();
    }

    private function fakeSite(array $site): void
    {
        Http::fake(function (Request $request) use ($site) {
            $page = $site[$request->url()] ?? $site[rtrim($request->url(), '/')] ?? null;

            return match (true) {
                $page === null => Http::response('Not found', 404, ['Content-Type' => 'text/html']),
                $page === 'down' => throw new ConnectionException('Could not resolve host'),
                is_array($page) => Http::response('', $page[0], ['Location' => $page[1]]),
                default => Http::response($page, 200, ['Content-Type' => str_starts_with($page, '<') ? 'text/html' : 'text/plain']),
            };
        });
    }

    private function html(string $title, array $links = []): string
    {
        $a = implode('', array_map(fn ($l) => "<a href=\"{$l}\">{$l}</a>", $links));

        return "<html lang=\"en\"><head><title>{$title}</title></head><body><h1>{$title}</h1>{$a}</body></html>";
    }

    public function test_site_that_redirects_to_www_is_crawled_there(): void
    {
        $crawl = $this->crawl('shop.test', [
            'https://shop.test' => [301, 'https://www.shop.test/'],
            'https://www.shop.test/' => $this->html('Home', ['/about/']),
            'https://www.shop.test/about/' => $this->html('About'),
        ]);

        $this->assertSame('done', $crawl->status);
        $this->assertEqualsCanonicalizing(['Home', 'About'], $crawl->pages()->whereNotNull('title')->pluck('title')->all());
    }

    public function test_redirect_to_another_website_is_explained(): void
    {
        $crawl = $this->crawl('old.test', [
            'https://old.test' => [301, 'https://brand-new.test/'],
            'https://brand-new.test/' => $this->html('New'),
        ]);

        $this->assertSame('failed', $crawl->status);
        $this->assertStringContainsString('brand-new.test', $crawl->error);
    }

    public function test_page_linked_without_its_trailing_slash_is_still_audited(): void
    {
        $crawl = $this->crawl('shop.test', [
            'https://shop.test' => $this->html('Home', ['/about']),
            'https://shop.test/about/' => $this->html('About', ['/team/']),
            'https://shop.test/about' => [301, 'https://shop.test/about/'],
            'https://shop.test/team/' => $this->html('Team'),
        ]);

        $about = Page::where('title', 'About')->first();
        $this->assertNotNull($about, 'The page behind the redirect was never audited');
        $this->assertSame(200, $about->status_code);
        $this->assertTrue($about->issues()->where('code', 'redirect')->exists());
        $this->assertTrue($crawl->pages()->where('title', 'Team')->exists());
    }

    public function test_robots_setting_is_honoured(): void
    {
        $site = [
            'https://shop.test/robots.txt' => "User-agent: *\nDisallow: /private/",
            'https://shop.test' => $this->html('Home', ['/private/']),
            'https://shop.test/private/' => $this->html('Private'),
        ];

        $crawl = $this->crawl('shop.test', $site);
        $this->assertFalse($crawl->pages()->where('title', 'Private')->exists());

        $project = Project::firstOrFail();
        $project->update(['settings' => array_merge($project->settings, ['respect_robots' => false])]);
        $this->post("/projects/{$project->id}/crawl");
        $this->assertTrue($project->fresh()->latestCrawl->pages()->where('title', 'Private')->exists());
    }

    public function test_unreachable_site_fails_with_a_reason_instead_of_scoring_zero(): void
    {
        $crawl = $this->crawl('down.test', ['https://down.test' => 'down']);

        $this->assertSame('failed', $crawl->status);
        $this->assertNull($crawl->seo_score);
        $this->assertStringContainsString('could not be reached', $crawl->error);
    }

    public function test_site_blocked_by_robots_fails_with_a_reason(): void
    {
        $crawl = $this->crawl('closed.test', [
            'https://closed.test/robots.txt' => "User-agent: *\nDisallow: /",
            'https://closed.test' => $this->html('Home'),
        ]);

        $this->assertSame('failed', $crawl->status);
        $this->assertStringContainsString('robots.txt', $crawl->error);
    }

    public function test_pages_of_an_interrupted_chunk_are_fetched_again(): void
    {
        $this->crawl('shop.test', $site = [
            'https://shop.test' => $this->html('Home', ['/a/', '/b/']),
            'https://shop.test/a/' => $this->html('A'),
            'https://shop.test/b/' => $this->html('B'),
        ]);
        $project = Project::firstOrFail();

        // The server killed the worker after it had claimed these URLs.
        $crawl = $project->crawls()->create(['status' => 'running', 'max_pages' => 50, 'state' => ['host' => 'shop.test']]);
        foreach (['', '/a/', '/b/'] as $i => $path) {
            $url = 'https://shop.test'.$path;
            $crawl->frontier()->create(['url' => $url, 'url_hash' => Page::hashUrl($url), 'depth' => (int) ($i > 0), 'status' => 'fetching']);
        }
        CrawlChunk::dispatch($crawl->id); // the queue's retry

        $this->assertSame('done', $crawl->fresh()->status);
        $this->assertSame(3, $crawl->pages()->count());
    }

    public function test_overlong_tags_do_not_break_the_crawl(): void
    {
        $crawl = $this->crawl('shop.test', ['https://shop.test' => $this->html(str_repeat('Very long title ', 200))]);

        $this->assertSame('done', $crawl->status);
        $this->assertSame(1024, mb_strlen($crawl->pages()->value('title')));
    }

    public function test_keyword_target_matches_after_the_site_moved_to_www(): void
    {
        $this->crawl('shop.test', [
            'https://shop.test' => [301, 'https://www.shop.test/'],
            'https://www.shop.test/' => $this->html('Home', ['/about/']),
            'https://www.shop.test/about/' => $this->html('About'),
        ]);
        $project = Project::firstOrFail();
        $this->assertSame('https://www.shop.test', $project->url);

        $this->post("/projects/{$project->id}/keywords", ['keywords' => 'our story, https://shop.test/about/']);
        $this->assertSame(1, KeywordPageUsage::where('is_target', true)->count());
    }

    public function test_page_detail_lists_only_links_that_are_really_broken(): void
    {
        $crawl = $this->crawl('shop.test', ['https://shop.test' => $this->html('Home')]);
        $page = $crawl->pages()->firstOrFail();
        foreach (['https://a.test/gone' => 404, 'https://b.test/walled' => 403, 'https://c.test/dead' => 0] as $url => $status) {
            $crawl->links()->create(['from_hash' => $page->url_hash, 'to_url' => $url, 'to_hash' => Page::hashUrl($url), 'internal' => false, 'status_code' => $status]);
        }

        $this->get("/projects/{$crawl->project_id}/explorer?p={$page->id}")->assertOk()
            ->assertSee('a.test/gone')->assertSee('c.test/dead')->assertDontSee('b.test/walled');
    }

    /** A job that outlives retry_after is handed to a second worker while the first still runs it. */
    public function test_queue_waits_longer_than_the_longest_job(): void
    {
        foreach (glob(app_path('Modules/*/Jobs/*.php')) as $file) {
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, strlen(app_path()) + 1));
            $timeout = (new \ReflectionClass($class))->getDefaultProperties()['timeout'] ?? 240;
            $this->assertGreaterThan($timeout, config('queue.connections.database.retry_after'), $class);
        }
    }
}
