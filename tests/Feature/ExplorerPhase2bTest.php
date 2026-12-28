<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Crawler\Analysis\Extractor;
use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Engines\PhpCrawlEngine;
use App\Modules\Crawler\Jobs\CrawlChunk;
use App\Modules\Crawler\Models\Crawl;
use App\Modules\Crawler\Models\Page;
use App\Modules\Crawler\Services\CrawlCompare;
use App\Modules\Crawler\Services\CrawlIngestService;
use App\Modules\Crawler\Services\CrawlOptions;
use App\Modules\Crawler\Services\ElementViews;
use App\Modules\Crawler\Services\Fetcher;
use App\Modules\Mcp\Tools\SeoTools;
use App\Modules\Mcp\Tools\ToolError;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Services\ProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Crawl Explorer: element views, crawl comparison, crawl settings, schedules and custom extraction. */
class ExplorerPhase2bTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['crawler.delay_ms' => 0]);
        $this->user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($this->user->id, ['role' => 'owner']);
        $this->actingAs($this->user)->post('/projects', ['url' => 'shop.test', 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        $this->project = Project::firstOrFail();
        $this->project->crawls()->delete();
    }

    private function page(Crawl $crawl, string $url, array $o = []): Page
    {
        return $crawl->pages()->create(array_merge([
            'url' => $url, 'url_hash' => Page::hashUrl($url), 'status_code' => 200, 'depth' => 1, 'inlinks' => 1, 'indexable' => true,
            'title' => 'Title for '.$url, 'meta_description' => str_repeat('d', 100), 'h1' => ['H '.$url],
            'headings' => [['level' => 2, 'text' => 'Sub']], 'canonical' => $url, 'images' => [], 'schema_types' => [],
        ], $o));
    }

    /** Two finished crawls: an older one and a newer one with changes. */
    private function crawls(): array
    {
        $old = $this->project->crawls()->create(['status' => 'done', 'finished_at' => now()->subWeek(), 'seo_score' => 70]);
        $this->page($old, 'https://shop.test/', ['depth' => 0]);
        $a = $this->page($old, 'https://shop.test/a', ['title' => 'Old title']);
        $this->page($old, 'https://shop.test/gone');
        $this->page($old, 'https://shop.test/b', ['status_code' => 404, 'title' => null]);
        DB::table('issues')->insert(['crawl_id' => $old->id, 'page_id' => $a->id, 'code' => 'h1_missing', 'area' => 'seo', 'severity' => 'critical', 'message' => 'No H1']);

        $new = $this->project->crawls()->create(['status' => 'done', 'finished_at' => now(), 'seo_score' => 76,
            'state' => ['options' => ['rules' => [['name' => 'Price', 'type' => 'css', 'value' => '.price', 'output' => 'text']]]]]);
        $this->page($new, 'https://shop.test/', ['depth' => 0, 'schema_types' => ['Organization']]);
        $na = $this->page($new, 'https://shop.test/a', ['title' => 'Same title', 'h1' => [], 'custom' => ['Price' => ['£12']],
            'images' => [['src' => '/img/x.jpg', 'alt' => ''], ['src' => '/img/y.jpg', 'alt' => 'Nice']]]);
        $this->page($new, 'https://shop.test/b', ['title' => 'Same title', 'h1' => ['One', 'Two'], 'canonical' => 'https://shop.test/a', 'custom' => ['Price' => []]]);
        $this->page($new, 'https://shop.test/new', ['meta_description' => '', 'title' => str_repeat('Long ', 20)]);
        $this->page($new, 'https://shop.test/old-url', ['status_code' => 301, 'redirect_to' => 'https://shop.test/new', 'title' => null, 'h1' => []]);
        DB::table('links')->insert([
            ['crawl_id' => $new->id, 'from_hash' => $na->url_hash, 'to_url' => 'https://shop.test/missing', 'to_hash' => Page::hashUrl('https://shop.test/missing'), 'anchor' => 'Missing', 'internal' => 1, 'nofollow' => 0, 'status_code' => 404],
            ['crawl_id' => $new->id, 'from_hash' => $na->url_hash, 'to_url' => 'https://shop.test/old-url', 'to_hash' => Page::hashUrl('https://shop.test/old-url'), 'anchor' => '', 'internal' => 1, 'nofollow' => 0, 'status_code' => null],
            ['crawl_id' => $new->id, 'from_hash' => $na->url_hash, 'to_url' => 'https://other.test/', 'to_hash' => Page::hashUrl('https://other.test/'), 'anchor' => 'Other', 'internal' => 0, 'nofollow' => 1, 'status_code' => null],
        ]);
        DB::table('issues')->insert(['crawl_id' => $new->id, 'page_id' => $na->id, 'code' => 'title_dup', 'area' => 'seo', 'severity' => 'warning', 'message' => 'Duplicate title']);

        return [$old, $new];
    }

    private function counts(Crawl $crawl, string $view, array $rules = []): array
    {
        return ElementViews::select(app(ElementViews::class)->build($crawl, $view, $rules), 'all', '', null, 'asc')['counts'];
    }

    public function test_element_views_find_the_problems(): void
    {
        [, $new] = $this->crawls();

        $this->assertSame(['all' => 5, '2xx' => 4, '3xx' => 1], $this->counts($new, 'codes'));
        $titles = $this->counts($new, 'titles');
        $this->assertArrayNotHasKey('duplicate', $titles); // /b shares /a's title but names /a as its canonical
        $this->page($new, 'https://shop.test/c', ['title' => 'Same title']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame(2, $this->counts($new, 'titles')['duplicate']);
        $this->assertSame(1, $titles['too_long']);
        $this->assertSame(1, $this->counts($new, 'descriptions')['missing']);
        $headings = $this->counts($new, 'headings');
        $this->assertSame([1, 1], [$headings['h1_missing'], $headings['h1_multiple']]);
        $this->assertSame(['all' => 2, 'missing_alt' => 1], $this->counts($new, 'images'));
        $this->assertSame(1, $this->counts($new, 'canonicals')['canonicalised']);
        $this->assertSame(1, $this->counts($new, 'schema')['type:Organization']);
        $this->assertSame(1, $this->counts($new, 'custom', $new->state['options']['rules'])['found:Price']);

        $links = app(ElementViews::class)->linkCounts($new);
        $this->assertSame([3, 1, 1, 1, 1], [$links['all'], $links['broken'], $links['redirect'], $links['nofollow'], $links['external']]);
    }

    public function test_every_view_and_the_compare_page_render(): void
    {
        $this->crawls();
        foreach (array_merge(['pages'], array_keys(ElementViews::VIEWS)) as $view) {
            $this->get("/projects/{$this->project->id}/explorer?view={$view}")->assertOk()->assertSee('Crawl settings');
        }
        $this->get("/projects/{$this->project->id}/explorer?view=titles&sort=length&dir=desc")->assertOk()->assertSee('Same title');
        $this->get("/projects/{$this->project->id}/explorer?view=links&f=broken")->assertOk()->assertSee('/missing');
        $this->get("/projects/{$this->project->id}/compare")->assertOk()->assertSee('Status changed')->assertSee('/new');
        $this->get("/projects/{$this->project->id}/compare?list=removed")->assertOk()->assertSee('/gone');
    }

    public function test_compare_finds_changes_and_fixed_issues(): void
    {
        [$old, $new] = $this->crawls();
        $r = app(CrawlCompare::class)->compare($new, $old);

        $this->assertSame(['https://shop.test/new', 'https://shop.test/old-url'], array_column($r['lists']['added'], 'url'));
        $this->assertSame(['https://shop.test/gone'], array_column($r['lists']['removed'], 'url'));
        $this->assertSame([['url' => 'https://shop.test/b', 'before' => 404, 'after' => 200]], $r['lists']['status']);
        $this->assertSame(1, $r['counts']['canonical']);
        $this->assertSame(['h1_missing'], array_column($r['lists']['fixed_issues'], 'code'));
        $this->assertSame(['title_dup'], array_column($r['lists']['new_issues'], 'code'));
    }

    public function test_connector_compares_and_explores(): void
    {
        $this->crawls();
        $tools = app(SeoTools::class);

        $this->assertSame(1, $tools->call($this->user, 'compare_crawls', ['project' => 'shop.test'])['counts']['removed']);
        $first = $tools->call($this->user, 'explore_crawl', ['project' => 'shop.test', 'view' => 'titles']);
        $this->assertArrayHasKey('duplicate', $first['filters']);
        $rows = $tools->call($this->user, 'explore_crawl', ['project' => 'shop.test', 'view' => 'links', 'filter' => 'broken'])['rows'];
        $this->assertSame('https://shop.test/missing', $rows[0]['link_to']);

        $this->expectException(ToolError::class);
        $tools->call($this->user, 'explore_crawl', ['project' => 'shop.test', 'view' => 'titles', 'filter' => 'nope']);
    }

    public function test_settings_are_validated_and_saved(): void
    {
        $url = "/projects/{$this->project->id}/crawl-settings";
        $base = ['max_pages' => 100, 'speed' => 'gentle', 'user_agent' => 'mobile', 'schedule' => 'weekly'];

        $this->post($url, $base + ['exclude' => '/(unclosed/'])->assertSessionHasErrors('include');
        $this->post($url, $base + ['rules' => [['name' => 'X', 'type' => 'regex', 'value' => 'no-delimiters(']]])->assertSessionHasErrors('rules.0.value');

        $this->post($url, $base + ['max_depth' => 3, 'exclude' => "/tagged/\n?sort=", 'respect_robots' => 1, 'rules' => [
            ['name' => 'Price', 'type' => 'css', 'value' => '.price', 'output' => 'text'],
            ['name' => '', 'type' => 'contains', 'value' => 'sale'],
            ['name' => 'Empty', 'type' => 'xpath', 'value' => ''],
        ]])->assertSessionHasNoErrors();

        $saved = $this->project->fresh()->setting('crawl');
        $this->assertSame(['gentle', 'mobile', 'weekly', 3, ['/tagged/', '?sort=']], [$saved['speed'], $saved['user_agent'], $saved['schedule'], $saved['max_depth'], $saved['exclude']]);
        $this->assertSame(['Price', 'Rule 2'], array_column($saved['rules'], 'name'));
        $this->assertSame(100, $this->project->fresh()->setting('max_pages'));
    }

    public function test_clients_cannot_change_settings(): void
    {
        $this->project->workspace->users()->updateExistingPivot($this->user->id, ['role' => 'client']);
        $this->post("/projects/{$this->project->id}/crawl-settings", ['max_pages' => 100, 'speed' => 'normal', 'user_agent' => 'bot', 'schedule' => 'off'])->assertForbidden();
    }

    public function test_crawl_uses_settings_and_runs_extraction(): void
    {
        $this->project->forceFill(['url' => 'https://shop.test', 'settings' => array_merge($this->project->settings ?? [], ['crawl' => [
            'user_agent' => 'mobile', 'exclude' => ['/tagged/', '?sort='], 'max_depth' => 1,
            'rules' => [['name' => 'Price', 'type' => 'css', 'value' => '.price', 'output' => 'text'], ['name' => 'GA', 'type' => 'regex', 'value' => '/G-[A-Z0-9]+/', 'output' => 'text'], ['name' => 'Sale', 'type' => 'contains', 'value' => 'sale', 'output' => 'count']],
        ]])])->save();
        Http::fake(function (Request $r) {
            $html = fn ($body) => Http::response('<html><head><title>T</title></head><body><h1>H</h1>'.$body.'</body></html>', 200, ['Content-Type' => 'text/html']);

            return match (true) {
                str_ends_with($r->url(), '.txt') || str_contains($r->url(), 'sitemap') => Http::response('', 404),
                rtrim($r->url(), '/') === 'https://shop.test' => $html('<a href="/p/1">p</a><a href="/tagged/x">t</a><a href="/c?sort=a">s</a> SALE sale <script>gtag("G-ABC123")</script>'),
                default => $html('<span class="price">£19.99</span><a href="/p/1/deeper">d</a>'),
            };
        });

        $crawl = app(ProjectService::class)->startCrawl($this->project);
        app(PhpCrawlEngine::class)->start($crawl->fresh());
        $run = fn () => (new CrawlChunk($crawl->id))->handle(app(Fetcher::class), app(PageAnalyzer::class), app(CrawlIngestService::class));
        $run();
        $run();

        $this->assertSame(['https://shop.test', 'https://shop.test/p/1'], $crawl->frontier()->orderBy('id')->pluck('url')->all()); // excluded and too-deep links skipped
        $this->assertSame(['Price' => [], 'GA' => ['G-ABC123'], 'Sale' => 2], $crawl->pages()->where('depth', 0)->first()->custom);
        $this->assertSame(['£19.99'], $crawl->pages()->where('depth', 1)->first()->custom['Price']);
        Http::assertSent(fn (Request $r) => str_contains($r->header('User-Agent')[0] ?? '', 'Android'));
    }

    public function test_scheduled_crawls_start_when_due(): void
    {
        $settings = fn (string $s) => ['crawl' => ['schedule' => $s]];
        $this->project->forceFill(['settings' => array_merge($this->project->settings ?? [], $settings('weekly'))])->save();
        $this->project->crawls()->create(['status' => 'done', 'finished_at' => now()->subDays(3)]);
        $this->assertSame([], app(ProjectService::class)->startScheduledCrawls()); // only 3 days old

        $this->project->crawls()->update(['created_at' => now()->subDays(8)]);
        $this->assertSame([$this->project->id], app(ProjectService::class)->startScheduledCrawls());
        $this->assertSame([], app(ProjectService::class)->startScheduledCrawls()); // the new one is queued
    }

    public function test_extractor_rules(): void
    {
        $html = '<html><head><meta name="author" content="Ann"></head><body><span class="price">£5</span><span class="price"> £6 </span><b itemprop="sku">A1</b></body></html>';
        $out = Extractor::run([
            ['name' => 'css', 'type' => 'css', 'value' => '.price', 'output' => 'text'],
            ['name' => 'count', 'type' => 'css', 'value' => '.price', 'output' => 'count'],
            ['name' => 'attr', 'type' => 'css', 'value' => 'meta[name=author]::attr(content)', 'output' => 'text'],
            ['name' => 'xpath', 'type' => 'xpath', 'value' => '//b[@itemprop="sku"]', 'output' => 'text'],
            ['name' => 'regex', 'type' => 'regex', 'value' => '/£(\d+)/', 'output' => 'text'],
            ['name' => 'bad', 'type' => 'xpath', 'value' => '//[', 'output' => 'text'],
        ], $html);

        $this->assertSame(['£5', '£6'], $out['css']);
        $this->assertSame(2, $out['count']);
        $this->assertSame(['Ann'], $out['attr']);
        $this->assertSame(['A1'], $out['xpath']);
        $this->assertSame(['5', '6'], $out['regex']);
        $this->assertNotNull(Extractor::problem(['type' => 'xpath', 'value' => '//[']));
        $this->assertTrue(CrawlOptions::allows(['include' => ['/blog/'], 'exclude' => ['/\/page\/\d+/']], 'https://x.test/blog/a'));
        $this->assertFalse(CrawlOptions::allows(['include' => ['/blog/'], 'exclude' => ['/\/page\/\d+/']], 'https://x.test/blog/page/2'));
    }
}
