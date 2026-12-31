<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Crawler\Models\Issue;
use App\Modules\Crawler\Models\Link;
use App\Modules\Crawler\Models\Page;
use App\Modules\Mcp\Tools\WorkflowTools;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The SEO plan from Keyword Mapping to Redirection, on a small shop with something wrong for every step. */
class PlanWorklistTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'https://www.shop.example';

    private Project $project;

    private Workspace $workspace;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $this->workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $this->workspace->users()->attach($this->user->id, ['role' => 'owner']);
        $this->actingAs($this->user)->post('/projects', ['url' => self::SITE, 'country' => 'GB', 'language' => 'en', 'max_pages' => 50]);
        $this->project = Project::firstOrFail();
        $this->project->crawls()->delete();
        $this->crawl();
        $this->keyword('baby hats', 900, 12, '/blogs/news/hat-guide'); // Google shows the guide, not the collection
        $this->keyword('sun hats for babies', 100, null, null, 'baby hats');
        $this->keyword('baby blankets', 500, 30, '/collections/blankets');
        $this->keyword('baby sleep bags', 700); // no page yet
        $this->project->steps()->whereIn('key', ['competitor_analysis', 'keyword_research', 'intent_analysis', 'keyword_clustering', 'keywords_sitemap'])->update(['status' => 'approved', 'approved_at' => now()]);
        $this->step('keywords_sitemap')->update(['data' => ['choices' => [
            'baby hats' => ['action' => 'improve', 'path' => '/collections/hats'], 'baby blankets' => ['action' => 'improve', 'path' => '/collections/blankets'],
            'baby sleep bags' => ['action' => 'build', 'path' => '/collections/sleep-bags'],
        ]]]);
        $this->step('keyword_mapping')->update(['status' => 'review']);
        $this->travel(1)->minutes();
    }

    private function crawl(array $skipIssues = []): void
    {
        $crawl = $this->project->crawls()->create(['status' => 'done', 'max_pages' => 50, 'finished_at' => now()]);
        $long = str_repeat('Soft organic cotton for small heads and warm nights at home. ', 40);
        foreach ([
            ['/', 'The Shop | Shop Name', 'Welcome', 'Welcome to the shop.', 200, null],
            ['/collections/hats', 'Headwear | Shop Name', 'Headwear', "Our headwear is made in small batches. {$long}", 200, null],
            ['/collections/blankets', 'Baby Blankets in Organic Cotton | Shop Name', 'Baby Blankets', 'Our baby blankets are woven from soft organic cotton and made to last for years.', 200, null],
            ['/blogs/news/hat-guide', 'Hat guide | Shop Name', 'Hat guide', "How to choose baby hats and baby blankets for spring. {$long}", 200, null],
            ['/collections/old-hats', null, null, null, 301, '/collections/older-hats'],
            ['/collections/older-hats', null, null, null, 301, '/collections/hats'],
            ['/collections/blue-baby-blankets', null, null, null, 404, null],
            ['/collections/hats/products/red-felt-beret', null, null, null, 404, null],
            ['/blogs/news/ odd-link ', null, null, null, 404, null],
        ] as [$path, $title, $h1, $text, $status, $to]) {
            Page::create(['crawl_id' => $crawl->id, 'url' => self::SITE.$path, 'url_hash' => Page::hashUrl(self::SITE.$path), 'status_code' => $status, 'indexable' => $status === 200, 'title' => $title,
                'meta_description' => null, 'h1' => $h1 ? [$h1] : [], 'headings' => $h1 ? [['level' => 1, 'text' => $h1]] : [], 'body_text' => $text, 'redirect_to' => $to ? self::SITE.$to : null, 'inlinks' => 2, 'word_count' => 50]);
        }
        Link::create(['crawl_id' => $crawl->id, 'from_hash' => Page::hashUrl(self::SITE.'/'), 'to_url' => self::SITE.'/collections/blue-baby-blankets', 'to_hash' => Page::hashUrl(self::SITE.'/collections/blue-baby-blankets'), 'anchor' => 'Blue', 'internal' => true, 'status_code' => 404]);
        $home = $crawl->pages()->first();
        foreach (array_diff_key(['http_error' => 'critical', 'canonical_missing' => 'warning', 'no_author' => 'notice'], array_flip($skipIssues)) as $code => $severity) {
            Issue::create(['crawl_id' => $crawl->id, 'page_id' => $home->id, 'code' => $code, 'area' => 'seo', 'severity' => $severity, 'message' => 'Something is wrong.']);
        }
    }

    private function keyword(string $phrase, int $volume, ?int $position = null, ?string $ranking = null, ?string $cluster = null): void
    {
        $this->project->keywords()->create(['keyword' => $phrase, 'cluster' => $cluster ?? $phrase, 'volume' => $volume, 'intent' => 'transactional', 'position' => $position, 'ranking_url' => $ranking ? self::SITE.$ranking : null]);
    }

    private function step(string $key): ProjectStep
    {
        return $this->project->steps()->where('key', $key)->firstOrFail();
    }

    private function rows(string $key): array
    {
        $step = $this->step($key);

        return collect(app(\App\Modules\Plan\Services\PlanService::class)->handlerFor($step)->rows($step))->keyBy('id')->all();
    }

    private function url(string $key, string $what): string
    {
        return "/projects/{$this->project->id}/plan/{$key}/{$what}";
    }

    private function open(string $key): void
    {
        $this->project->steps()->where('position', '<', $this->step($key)->position)->update(['status' => 'approved', 'approved_at' => now()]);
        $this->step($key)->update(['status' => 'review']);
        $this->get("/projects/{$this->project->id}/plan/{$key}")->assertOk()->assertSee('js/worklist.js');
    }

    private function save(string $key, array ...$changes)
    {
        return $this->postJson($this->url($key, 'rows'), ['changes' => $changes]);
    }

    private function html(string $title, string $body = '', string $description = '')
    {
        return Http::response("<html><head><title>{$title}</title><meta name=\"description\" content=\"{$description}\"></head><body><main><h1>{$title}</h1><p>{$body}</p></main></body></html>", 200, ['Content-Type' => 'text/html']);
    }

    public function test_redirection_comes_after_the_technical_audit_also_in_older_projects(): void
    {
        $this->assertGreaterThan($this->step('technical_audit')->position, $this->step('redirection')->position);

        // As it was: Redirection sixth and open, Keyword Mapping still locked.
        $this->step('redirection')->update(['position' => 55, 'status' => 'review']);
        $this->step('keyword_mapping')->update(['status' => 'locked']);
        (require database_path('migrations/2026_12_31_000100_move_redirection_after_technical_audit.php'))->up();

        $keys = $this->project->steps()->pluck('key')->all();
        $this->assertSame(['keywords_sitemap', 'keyword_mapping'], array_slice($keys, 4, 2));
        $this->assertSame(['technical_audit', 'redirection', 'backlink_tracker'], array_slice($keys, 11, 3));
        $this->assertSame(['locked', 'review'], [$this->step('redirection')->status, $this->step('keyword_mapping')->status]);
    }

    public function test_mapping_finds_the_page_that_competes_and_points_the_tracker_at_the_plan(): void
    {
        $this->open('keyword_mapping');
        $rows = $this->rows('keyword_mapping');
        $this->assertSame(['conflict', 'todo'], [$rows['/collections/hats']['group'], $rows['/collections/hats']['status']]);
        $this->assertStringContainsString('/blogs/news/hat-guide', $rows['/collections/hats']['checks'][1]['text']);
        $this->assertSame('ok', $rows['/collections/blankets']['status']);

        $this->save('keyword_mapping', ['id' => '/collections/hats', 'values' => ['primary' => 'sun hats for babies', 'fix' => 'merge']])->assertOk();
        $this->save('keyword_mapping', ['id' => '/collections/hats', 'values' => ['primary' => 'not one of its keywords']])->assertStatus(422);
        $this->save('keyword_mapping', ['id' => '/nope', 'status' => 'done'])->assertStatus(422);

        $this->post($this->url('keyword_mapping', 'approve'))->assertRedirect();
        $this->assertSame(self::SITE.'/collections/hats', $this->project->keywords()->where('keyword', 'baby hats')->value('target_url'));
        $this->assertNull($this->project->keywords()->where('keyword', 'baby sleep bags')->value('target_url'));
        $this->assertSame('mapped', $this->project->keywords()->where('keyword', 'baby sleep bags')->value('stage'));
        $this->assertSame('review', $this->step('meta_titles')->status);
        $this->assertSame('sun hats for babies', $this->rows('meta_titles')['/collections/hats']['title']); // later steps use the chosen keyword
        $this->assertArrayHasKey('/blogs/news/hat-guide', $this->rows('redirection')); // and the merge
    }

    public function test_titles_are_suggested_edited_checked_and_seen_live(): void
    {
        $this->open('meta_titles');
        $rows = $this->rows('meta_titles');
        $this->assertSame('ok', $rows['/collections/blankets']['status']); // good as it is
        $this->assertSame('Baby Hats | Headwear | Shop Name', $rows['/collections/hats']['fields'][0]['value']);

        $this->save('meta_titles', ['id' => '/collections/hats', 'values' => ['title' => str_repeat('Baby Hats ', 9)]])->assertOk()->assertJsonCount(1, 'problems');
        $this->post($this->url('meta_titles', 'approve'))->assertSessionHasErrors('approve');
        $this->save('meta_titles', ['id' => '/collections/hats', 'values' => ['title' => 'Baby Hats in Organic Cotton | Shop Name']])->assertOk()->assertJsonCount(0, 'problems');

        Http::fake(['*/collections/hats' => $this->html('Baby Hats in Organic Cotton | Shop Name'), '*' => Http::response('', 404)]);
        $this->postJson($this->url('meta_titles', 'run'), ['action' => 'live', 'ids' => ['/collections/hats']])->assertOk();
        $this->assertSame('ok', $this->rows('meta_titles')['/collections/hats']['status']);

        $this->save('meta_titles', ['id' => '/collections/hats', 'reset' => true])->assertOk();
        $this->assertFalse($this->rows('meta_titles')['/collections/hats']['edited']);
    }

    public function test_the_main_keyword_is_the_one_the_page_is_named_after(): void
    {
        $this->keyword('baby presents', 5000, null, null, 'baby presents');
        $this->keyword('baby girl presents', 50, null, null, 'baby presents');
        $data = $this->step('keywords_sitemap')->data;
        $data['choices']['baby presents'] = ['action' => 'build', 'path' => '/collections/baby-girl-presents'];
        $this->step('keywords_sitemap')->update(['data' => $data]);
        $this->open('keyword_mapping');
        $this->assertSame('baby girl presents', $this->rows('keyword_mapping')['/collections/baby-girl-presents']['title']);
    }

    public function test_approving_again_uses_the_suggestions_of_today(): void
    {
        $this->open('keyword_mapping');
        $this->post($this->url('keyword_mapping', 'approve'));
        $this->assertSame('baby hats', $this->rows('meta_titles')['/collections/hats']['title']);
        $step = $this->step('keyword_mapping');
        $data = $step->data;
        $data['items']['/collections/hats']['values']['primary'] = 'sun hats for babies'; // an older rule chose this
        $step->update(['data' => $data]);
        $this->post($this->url('keyword_mapping', 'reopen'))->assertRedirect();
        $this->post($this->url('keyword_mapping', 'approve'))->assertRedirect();
        $this->assertSame('baby hats', $this->rows('meta_titles')['/collections/hats']['title']);
    }

    public function test_a_real_title_is_not_replaced_only_because_the_keyword_is_missing(): void
    {
        $this->project->crawls()->latest('id')->first()->pages()->where('url', 'like', '%collections/hats')->update(['title' => 'Warm Headwear for Little Ones | Shop Name']);
        $this->open('meta_titles');
        $row = $this->rows('meta_titles')['/collections/hats'];
        $this->assertSame(['Warm Headwear for Little Ones | Shop Name', 'todo', null], [$row['fields'][0]['value'], $row['status'], $row['fault']]);
        $this->save('meta_titles', ['id' => '/collections/hats', 'status' => 'done'])->assertOk();
        $this->assertSame('done', $this->rows('meta_titles')['/collections/hats']['status']);
        $this->post($this->url('meta_titles', 'approve'))->assertSessionHasNoErrors();
        $this->assertSame('', $this->rows('meta_descriptions')['/collections/sleep-bags']['fields'][0]['value']); // nothing to go on: no filler
        $this->post($this->url('meta_descriptions', 'approve'))->assertSessionHasNoErrors();
    }

    public function test_the_ai_writes_and_a_faulty_answer_is_not_used(): void
    {
        $this->open('meta_titles');
        config(['ai.providers.claude.api_key' => null, 'ai.providers.gemini.api_key' => 'x']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['items' => [
            ['n' => 1, 'text' => 'Baby Hats for Every Season | Shop Name'], ['n' => 2, 'text' => 'A title about nothing']]])]]]]]])]);
        $this->postJson($this->url('meta_titles', 'run'), ['action' => 'ai', 'ids' => ['/collections/hats', '/collections/sleep-bags']])->assertOk();
        $rows = $this->rows('meta_titles');
        $this->assertSame(['Baby Hats for Every Season | Shop Name', 'ai'], [$rows['/collections/hats']['fields'][0]['value'], $rows['/collections/hats']['by']]);
        $this->assertStringContainsString('Baby Sleep Bags', $rows['/collections/sleep-bags']['fields'][0]['value']);

        config(['ai.providers.gemini.api_key' => null]);
        app()->forgetInstance(\App\Modules\AI\AiManager::class); // it keeps the provider it made with the old key
        $this->postJson($this->url('meta_titles', 'run'), ['action' => 'ai', 'ids' => ['/collections/hats']])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'no AI key'));
    }

    public function test_descriptions_come_from_the_page_and_the_audit_scores_it(): void
    {
        $this->open('meta_descriptions');
        $this->assertSame('Our baby blankets are woven from soft organic cotton and made to last for years.', $this->rows('meta_descriptions')['/collections/blankets']['fields'][0]['value']);
        $this->post($this->url('meta_descriptions', 'approve'))->assertRedirect();

        $rows = $this->rows('onpage_audit');
        $this->assertSame(['weak', 'todo'], [$rows['/collections/hats']['group'], $rows['/collections/hats']['status']]);
        $this->assertSame('new', $rows['/collections/sleep-bags']['group']);
        $this->assertGreaterThan($rows['/collections/hats']['score'], $rows['/collections/blankets']['score']);

        Http::fake(['*' => $this->html('Baby Hats', 'Baby hats for all.', 'Baby hats.')]);
        $this->postJson($this->url('onpage_audit', 'run'), ['action' => 'live', 'ids' => ['/collections/hats']])->assertOk();
        $this->assertGreaterThan($rows['/collections/hats']['score'], $this->rows('onpage_audit')['/collections/hats']['score']);
    }

    public function test_briefs_and_links_come_from_the_pages(): void
    {
        $this->open('content_brief');
        $rows = $this->rows('content_brief');
        $this->assertSame(['new', 'thin', 'off'], [$rows['/collections/sleep-bags']['group'], $rows['/collections/blankets']['group'], $rows['/collections/hats']['group']]);
        $this->assertStringContainsString('MAIN KEYWORD: baby sleep bags', $rows['/collections/sleep-bags']['fields'][0]['value']);

        $this->open('internal_links');
        $id = '/blogs/news/hat-guide > /collections/hats';
        $this->assertSame('baby hats', $this->rows('internal_links')[$id]['fields'][0]['value']);
        Http::fake(['*' => Http::response('<a class="x" href="/collections/hats?a=1">baby hats</a>')]);
        $this->postJson($this->url('internal_links', 'run'), ['action' => 'live', 'ids' => [$id, '/blogs/news/hat-guide > /collections/blankets']])->assertOk();
        $this->assertSame(['ok', 'todo'], [$this->rows('internal_links')[$id]['status'], $this->rows('internal_links')['/blogs/news/hat-guide > /collections/blankets']['status']]);
    }

    public function test_a_critical_issue_blocks_until_done_and_comes_back_when_it_is_not(): void
    {
        $this->open('technical_audit');
        $this->assertSame(['critical:http_error', 'warning:canonical_missing'], array_keys($this->rows('technical_audit')));
        $this->post($this->url('technical_audit', 'approve'))->assertSessionHasErrors('approve');
        $this->save('technical_audit', ['id' => 'critical:http_error', 'status' => 'done'])->assertOk()->assertJsonPath('problems', []);

        $this->travel(1)->minutes();
        $this->crawl();
        $this->assertSame('todo', $this->rows('technical_audit')['critical:http_error']['status']);
        $this->crawl(['http_error']);
        $this->assertArrayNotHasKey('critical:http_error', $this->rows('technical_audit'));
        $this->post($this->url('technical_audit', 'approve'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('review', $this->step('redirection')->status);
    }

    public function test_redirects_find_a_target_refuse_circles_and_are_checked(): void
    {
        $this->open('redirection');
        $rows = $this->rows('redirection');
        $this->assertSame(['dead', '/collections/blankets'], [$rows['/collections/blue-baby-blankets']['group'], $rows['/collections/blue-baby-blankets']['fields'][0]['value']]);
        $this->assertSame('/collections/hats', $rows['/collections/hats/products/red-felt-beret']['fields'][0]['value']); // its own collection
        $this->save('redirection', ['id' => '/blogs/news/ odd-link', 'status' => 'skip'])->assertOk()->assertJsonCount(0, 'problems');
        $this->assertSame(['chain', '/collections/hats'], [$rows['/collections/old-hats']['group'], $rows['/collections/old-hats']['fields'][0]['value']]);
        $this->assertSame(['fine', 'ok'], [$rows['/collections/older-hats']['group'], $rows['/collections/older-hats']['status']]);

        $this->save('redirection', ['id' => '/collections/blue-baby-blankets', 'values' => ['to' => 'https://evil.example/x']])->assertStatus(422);
        $this->save('redirection', ['id' => '/collections/blue-baby-blankets', 'values' => ['to' => '/collections/blue-baby-blankets']])->assertOk()->assertJsonCount(1, 'problems');
        $this->save('redirection', ['id' => '/collections/blue-baby-blankets', 'values' => ['to' => '']])->assertOk()->assertJsonCount(1, 'problems');
        $this->save('redirection', ['id' => '/collections/blue-baby-blankets', 'status' => 'skip'])->assertOk()->assertJsonCount(0, 'problems');
    }

    public function test_members_read_but_do_not_change_and_an_approved_step_stays(): void
    {
        $this->open('meta_titles');
        $this->post($this->url('meta_titles', 'approve'))->assertRedirect();
        $this->save('meta_titles', ['id' => '/collections/hats', 'values' => ['title' => 'Baby Hats']])->assertStatus(422);
        $this->project->crawls()->latest('id')->first()->pages()->where('url', 'like', '%hats')->update(['h1' => json_encode(['Changed'])]);
        $this->assertSame('Baby Hats | Headwear | Shop Name', $this->rows('meta_titles')['/collections/hats']['fields'][0]['value']);

        $member = User::create(['name' => 'Member', 'email' => 'member@example.com', 'password' => 'secret-password-1']);
        $this->workspace->users()->attach($member->id, ['role' => 'member']);
        $this->actingAs($member)->get("/projects/{$this->project->id}/plan/meta_titles")->assertOk()->assertSee('data-edit="0"', false);
        $this->save('meta_descriptions', ['id' => '/collections/hats', 'status' => 'done'])->assertStatus(403);
        $this->postJson($this->url('meta_titles', 'run'), ['action' => 'live', 'ids' => ['/collections/hats']])->assertStatus(403);
    }

    public function test_the_connector_reads_and_saves_rows(): void
    {
        $this->open('meta_titles');
        $tools = app(WorkflowTools::class);
        $args = ['project' => 'shop.example', 'step' => 'Meta Titles'];
        $read = $tools->call($this->user, 'get_plan_step', $args + ['status' => 'todo']);
        $this->assertSame(['/collections/hats', '/collections/sleep-bags'], array_column($read['rows'], 'id'));
        $tools->call($this->user, 'update_plan_step', $args + ['changes' => [['id' => '/collections/hats', 'values' => ['title' => 'Baby Hats for Newborns | Shop Name']]]]);
        $this->assertSame('Baby Hats for Newborns | Shop Name', $this->rows('meta_titles')['/collections/hats']['fields'][0]['value']);
        $this->expectException(\App\Modules\Mcp\Tools\ToolError::class);
        $tools->call($this->user, 'update_plan_step', $args + ['changes' => [['id' => '/nope', 'status' => 'done']]]);
    }
}
