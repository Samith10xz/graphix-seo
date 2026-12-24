<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Modules\Plan\Handlers\AiVisibilityHandler;
use App\Modules\Plan\Handlers\RedirectionHandler;
use App\Modules\Plan\Models\FixTask;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Plan\Models\StepRow;
use App\Modules\Plan\Services\AiAnswers;
use App\Modules\Plan\Services\PlanService;
use App\Modules\Projects\Models\Project;
use App\Modules\SearchConsole\Models\GscDaily;
use App\Modules\SearchConsole\Models\GscQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The automated plan steps, end to end: a real crawl of a faked website, then the steps' own screens. */
class PlanStepsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string|array> URL => html, or [redirect status, target] */
    private array $site;

    /** @var list<Request> */
    private array $apiCalls = [];

    /** @var array<string, array|int> part of an API address => JSON answer, or an error status */
    private array $api = [];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config(['crawler.delay_ms' => 0, 'crawler.retries' => 0, 'services.dataforseo.login' => null, 'services.pagespeed.key' => null,
            'ai.providers.gemini.api_key' => null, 'ai.providers.claude.api_key' => null]);
        $filler = str_repeat('Parcels move across the island every day with care. ', 45);
        $menu = ['/services/courier-delivery/', '/blog/track-parcels/', '/about', '/contact/', '/old-courier-delivery/'];
        $this->site = [
            'https://shop.test' => $this->html('Shop Home', $menu, 'We offer courier delivery in every town. '.$filler),
            'https://shop.test/services/courier-delivery/' => $this->html('Courier Delivery', ['/'], $filler),
            'https://shop.test/blog/track-parcels/' => $this->html('How to track parcels', ['/'], 'Ask about cash on delivery when you book. '.$filler),
            'https://shop.test/about' => [301, 'https://shop.test/about/'],
            'https://shop.test/about/' => $this->html('About us', ['/services/cash-on-delivery/'], 'We do courier delivery with pride. '.$filler),
            'https://shop.test/services/cash-on-delivery/' => $this->html('Cash on delivery', ['/'], 'Pay at the door.'),
            'https://shop.test/contact/' => $this->html('Contact', ['/'], 'Call +94 11 234 5678. 12 Galle Road, Colombo.'),
        ];
        Http::fake(function (Request $request) {
            foreach ($this->api as $part => $answer) {
                if (str_contains($request->url(), $part)) {
                    $this->apiCalls[] = $request;

                    return is_int($answer) ? Http::response('{}', $answer) : Http::response($answer);
                }
            }
            $page = $this->site[$request->url()] ?? $this->site[rtrim($request->url(), '/')] ?? null;

            return match (true) {
                $page === null => Http::response('Not found', 404, ['Content-Type' => 'text/html']),
                is_array($page) => Http::response('', $page[0], ['Location' => $page[1]]),
                default => Http::response($page, 200, ['Content-Type' => 'text/html']),
            };
        });
    }

    private function html(string $title, array $links, string $text, string $head = ''): string
    {
        $a = implode(' ', array_map(fn ($l) => "<a href=\"{$l}\">Go</a>", $links));

        return "<html lang=\"en\"><head><title>{$title}</title>{$head}</head><body><h1>{$title}</h1><p>{$text}</p>{$a}</body></html>";
    }

    private function project(): Project
    {
        $this->user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'secret-password-1']);
        $workspace = Workspace::create(['name' => 'Graphix', 'slug' => 'graphix']);
        $workspace->users()->attach($this->user->id, ['role' => 'owner']);
        $this->actingAs($this->user)->post('/projects', ['url' => 'shop.test', 'country' => 'LK', 'language' => 'en', 'max_pages' => 50])
            ->assertSessionHasNoErrors();

        return Project::firstOrFail();
    }

    private function open(Project $project, string $key): ProjectStep
    {
        $this->post("/projects/{$project->id}/plan/{$key}/open")->assertRedirect();

        return $project->steps()->where('key', $key)->firstOrFail();
    }

    /** The one row whose column has this value. */
    private function row(ProjectStep $step, string $column, string $value): StepRow
    {
        $rows = $step->rows()->get()->filter(fn ($r) => ($r->data[$column] ?? null) === $value);
        $this->assertCount(1, $rows, "{$step->key}: no single row with {$column} = {$value}, found: ".$step->rows()->get()->pluck('data')->toJson());

        return $rows->first();
    }

    private function recrawl(Project $project): void
    {
        $this->post("/projects/{$project->id}/crawl")->assertRedirect();
        $this->assertSame('done', $project->fresh()->latestCrawl->status);
    }

    private function saveBrief(Project $project, array $more = []): void
    {
        $this->post("/projects/{$project->id}/client-brief", $more + ['business_name' => 'Island Couriers', 'services' => "Courier delivery\nCash on delivery",
            'areas' => "Colombo\nKandy", 'goal' => 'More quotes', 'phone' => '011 234 5678', 'address' => "12 Galle Road\nColombo", 'profiles' => 'https://facebook.com/island'])
            ->assertSessionHasNoErrors();
    }

    public function test_every_step_screen_opens_for_owners_and_members(): void
    {
        $project = $this->project();
        foreach ($project->steps()->get() as $step) {
            $this->get("/projects/{$project->id}/plan/{$step->key}")->assertOk();
            $this->open($project, $step->key);
            $this->get("/projects/{$project->id}/plan/{$step->key}")->assertOk()->assertSee($step->name)->assertDontSee('This step is locked');
        }
        $project->workspace->users()->updateExistingPivot($this->user->id, ['role' => 'member']);
        foreach ($project->steps()->get() as $step) {
            $this->get("/projects/{$project->id}/plan/{$step->key}")->assertOk()->assertDontSee('Save steps')->assertDontSee('Refresh data</button>', false);
        }
    }

    public function test_brief_is_needed_before_approval(): void
    {
        $project = $this->project();
        $this->post("/projects/{$project->id}/plan/client_brief/approve")->assertSessionHasErrors(['approve' => 'Fill in and save first: Business name, Services or products, Main goal.']);
        $this->saveBrief($project);
        $this->post("/projects/{$project->id}/plan/client_brief/approve")->assertSessionHasNoErrors()->assertRedirect("/projects/{$project->id}/plan/competitor_analysis");
        $this->post("/projects/{$project->id}/client-brief", ['goal' => 'x'])->assertStatus(422); // approved: reopen first
    }

    public function test_brief_suggestion_fills_only_empty_fields(): void
    {
        $project = $this->project();
        $this->post("/projects/{$project->id}/client-brief", ['business_name' => 'My own name']);
        config(['ai.providers.claude.api_key' => 'k', 'ai.providers.gemini.api_key' => 'k', 'ai.tasks.writing' => 'gemini']);
        $this->api['generativelanguage.googleapis.com'] = ['candidates' => [['content' => ['parts' => [['text' => json_encode([
            'business_name' => 'Wrong', 'services' => ['Courier', 'Cash on delivery'], 'areas' => 'Colombo', 'customers' => '', 'tone' => '', 'phone' => '', 'address' => ''])]]]]]];

        $this->post("/projects/{$project->id}/client-brief/suggest")->assertRedirect();

        $step = $project->steps()->where('key', 'client_brief')->firstOrFail();
        $this->assertSame('review', $step->status);
        $this->assertSame('My own name', $step->data['brief']['business_name']);
        $this->assertSame("Courier\nCash on delivery", $step->data['brief']['services']);
        $this->assertSame('Colombo', $step->data['brief']['areas']);
    }

    public function test_brief_suggestion_without_a_key_says_so(): void
    {
        $project = $this->project();
        $this->post("/projects/{$project->id}/client-brief/suggest")->assertRedirect();
        $step = $project->steps()->where('key', 'client_brief')->firstOrFail();
        $this->assertSame('review', $step->status);
        $this->assertStringContainsString('AI key', $step->data['notice']);
    }

    public function test_redirects_are_suggested_checked_and_confirmed(): void
    {
        $project = $this->project();
        GscQuery::create(['project_id' => $project->id, 'query' => 'x', 'page' => 'https://shop.test/very-old/', 'clicks' => 7, 'impressions' => 90, 'ctr' => 0.07, 'position' => 5]);
        $step = $this->open($project, 'redirection');

        $dead = $this->row($step, 'url', 'https://shop.test/old-courier-delivery/');
        $this->assertSame('https://shop.test/services/courier-delivery/', $dead->data['to']);
        $lost = $this->row($step, 'url', 'https://shop.test/very-old/');
        $this->assertSame(7, $lost->data['clicks']);
        $this->assertSame('', $lost->data['to']);
        $relink = $this->row($step, 'url', 'https://shop.test/about');
        $this->assertSame(RedirectionHandler::RELINK, $relink->data['action']);
        $this->assertSame('https://shop.test/about/', $relink->data['to']);

        // No approval while an address is missing. Edits must stay on this website.
        $url = "/projects/{$project->id}/plan/redirection";
        $this->post("{$url}/approve")->assertSessionHasErrors('approve');
        $this->patch("{$url}/rows/{$lost->id}", ['edits' => ['to' => 'https://evil.test/']])->assertSessionHasErrors('edits');
        $this->patch("{$url}/rows/{$lost->id}", ['edits' => ['to' => '/contact/', 'url' => 'https://changed.test/']])->assertSessionHasNoErrors();
        $this->assertSame(['to' => 'https://shop.test/contact/'], $lost->fresh()->edits);

        $this->post("{$url}/approve")->assertSessionHasNoErrors();
        $this->assertSame(3, $project->fixTasks()->count());
        $this->get($url)->assertOk()->assertSee('RedirectMatch 301 "^/old\-courier\-delivery/?$" "https://shop.test/services/courier-delivery/"');

        // The next crawl confirms the redirect that was added and the links that were changed.
        $this->site['https://shop.test/old-courier-delivery/'] = [301, 'https://shop.test/services/courier-delivery/'];
        $this->site['https://shop.test/very-old/'] = [301, 'https://shop.test/']; // wrong target
        $this->site['https://shop.test'] = str_replace('"/about"', '"/about/"', $this->site['https://shop.test']);
        $this->recrawl($project);
        $status = fn (StepRow $r) => FixTask::where('step_row_id', $r->id)->value('status');
        $this->assertSame('verified', $status($dead));
        $this->assertSame('open', $status($lost));
        $this->assertSame('verified', $status($relink));

        // The redirect disappears again: the task comes back.
        unset($this->site['https://shop.test/old-courier-delivery/']);
        $this->recrawl($project);
        $this->assertSame('reopened', $status($dead));
    }

    public function test_redirect_rules_leave_out_what_apache_cannot_match(): void
    {
        $row = fn (string $url, string $to) => new StepRow(['data' => ['url' => $url, 'action' => RedirectionHandler::REDIRECT, 'to' => $to]]);
        $r = RedirectionHandler::apacheRules([
            $row('https://shop.test/a.b/', 'https://shop.test/new/'), $row('https://shop.test/p?id=1', 'https://shop.test/new/'),
            $row('https://shop.test/x', "https://shop.test/\"\nevil"), $row('https://shop.test/', 'https://shop.test/new/'),
        ]);
        $this->assertSame('RedirectMatch 301 "^/a\.b/?$" "https://shop.test/new/"', $r['rules']);
        $this->assertSame(3, $r['skipped']);
    }

    public function test_internal_links_are_found_and_confirmed(): void
    {
        $project = $this->project();
        $project->keywords()->create(['keyword' => 'courier delivery', 'source' => 'manual', 'target_url' => 'https://shop.test/services/courier-delivery/']);
        $step = $this->open($project, 'internal_links');

        // The home page mentions the phrase too, but it already links there.
        $row = $this->row($step, 'to', 'https://shop.test/services/courier-delivery/');
        $this->assertSame('https://shop.test/about/', $row->data['from']);
        $this->assertStringContainsString('we do courier delivery with pride', $row->data['where']);
        // A page with one link, mentioned on the blog.
        $this->assertSame('https://shop.test/blog/track-parcels/', $this->row($step, 'to', 'https://shop.test/services/cash-on-delivery/')->data['from']);

        $this->post("/projects/{$project->id}/plan/internal_links/rows", ['rows' => [$row->id], 'state' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame(1, $project->fixTasks()->count());
        $this->site['https://shop.test/about/'] = str_replace('</body>', '<a href="/services/courier-delivery/">courier delivery</a></body>', $this->site['https://shop.test/about/']);
        $this->recrawl($project);
        $this->assertSame('verified', $project->fixTasks()->value('status'));
        $this->assertSame('approved', $row->fresh()->state); // the decision stays although the idea is no longer collected
    }

    public function test_audits_split_issues_and_follow_fixes(): void
    {
        $project = $this->project();
        $project->keywords()->create(['keyword' => 'island freight', 'source' => 'manual', 'target_url' => 'https://shop.test/services/cash-on-delivery/']);
        $project->keywords()->create(['keyword' => 'no page yet', 'source' => 'manual']);
        $this->post("/projects/{$project->id}/keywords/analyse");
        $technical = $this->open($project, 'technical_audit');
        $onpage = $this->open($project, 'onpage_audit');

        $codes = fn (ProjectStep $s) => $s->rows()->get()->pluck('data.code')->filter()->all();
        $this->assertContains('description_missing', $codes($onpage));
        $this->assertContains('thin_content', $codes($onpage));
        $this->assertNotContains('description_missing', $codes($technical));
        $this->assertNotEmpty($codes($technical));
        $this->assertSame([], array_intersect($codes($technical), $codes($onpage)));
        $this->assertStringContainsString('1 tracked keyword(s) have no target page', $onpage->data['notice']);
        $weak = $onpage->rows()->get()->first(fn ($r) => isset($r->data['keyword_id']));
        $this->assertStringContainsString('island freight', $weak->data['finding']);

        $thin = $this->row($onpage, 'code', 'thin_content');
        $this->post("/projects/{$project->id}/plan/onpage_audit/rows", ['rows' => [$thin->id], 'state' => 'approved']);
        $task = $project->fixTasks()->firstOrFail();

        // Someone says it is done, but the crawl still finds it.
        $this->patch("/projects/{$project->id}/fixes/{$task->id}", ['status' => 'done']);
        $this->travel(1)->hours();
        $this->recrawl($project);
        $this->assertSame('reopened', $task->fresh()->status);

        // Dismissing the row takes the unfinished task off the list.
        $this->post("/projects/{$project->id}/plan/onpage_audit/rows", ['rows' => [$thin->id], 'state' => 'dismissed']);
        $this->assertSame(0, $project->fixTasks()->count());
    }

    public function test_kpi_tracker_compares_first_and_latest_28_days(): void
    {
        $project = $this->project();
        for ($i = 0; $i < 60; $i++) {
            GscDaily::create(['project_id' => $project->id, 'date' => now()->subDays(60 - $i)->toDateString(), 'clicks' => $i < 30 ? 1 : 3, 'impressions' => 100, 'ctr' => 0.01, 'position' => $i < 30 ? 12 : 8]);
        }
        $this->post("/projects/{$project->id}/plan/kpi_tracker/refresh")->assertRedirect();
        $step = $project->steps()->where('key', 'kpi_tracker')->firstOrFail();

        $clicks = $this->row($step, 'kpi', 'Google clicks (28 days)');
        $this->assertSame(['28', '84', '+56', 'ok'], [$clicks->data['start'], $clicks->data['now'], $clicks->data['change'], $clicks->data['trend']]);
        $position = $this->row($step, 'kpi', 'Average Google position');
        $this->assertSame(['12.0', '8.0', '−4.0', 'ok'], [$position->data['start'], $position->data['now'], $position->data['change'], $position->data['trend']]);

        // Stays live after approval, and keeps the target the team typed.
        $this->patch("/projects/{$project->id}/plan/kpi_tracker/rows/{$clicks->id}", ['edits' => ['target' => '200']])->assertSessionHasNoErrors();
        $this->post("/projects/{$project->id}/plan/kpi_tracker/approve")->assertSessionHasNoErrors();
        GscDaily::where('project_id', $project->id)->orderByDesc('date')->first()->update(['clicks' => 10]);
        $this->recrawl($project);
        $this->assertSame('91', $clicks->fresh()->data['now']);
        $this->assertSame('200', $clicks->fresh()->value('target'));
        $this->assertSame('approved', $step->fresh()->status);
        $this->get("/projects/{$project->id}/plan/kpi_tracker")->assertOk()->assertSee('Month by month')->assertSee('Refresh data');
    }

    public function test_content_audit_is_careful(): void
    {
        $project = $this->project();
        $step = $this->open($project, 'content_audit');
        $this->assertNotContains('Remove', $step->rows()->get()->pluck('data.verdict')->all());
        $this->assertStringContainsString('Search Console is not connected', $step->data['notice']);

        GscQuery::create(['project_id' => $project->id, 'query' => 'q', 'page' => 'https://shop.test/blog/track-parcels/', 'clicks' => 2, 'impressions' => 400, 'ctr' => 0.005, 'position' => 9]);
        $this->post("/projects/{$project->id}/plan/content_audit/refresh");
        $verdict = fn (string $path) => $this->row($step, 'url', "https://shop.test{$path}")->data['verdict'];
        $this->assertSame('Improve', $verdict('/blog/track-parcels/'));
        $this->assertSame('Remove', $verdict('/services/cash-on-delivery/'));
        $this->assertSame('Keep', $verdict('/contact/')); // short, but every site needs it
        $this->assertSame('Keep', $verdict(''));

        $row = $this->row($step, 'url', 'https://shop.test/services/cash-on-delivery/');
        $url = "/projects/{$project->id}/plan/content_audit";
        $this->patch("{$url}/rows/{$row->id}", ['edits' => ['verdict' => 'Explode']])->assertStatus(422);
        $this->patch("{$url}/rows/{$row->id}", ['edits' => ['verdict' => 'Merge']]);
        $this->post("{$url}/approve")->assertSessionHasErrors('approve');
        $this->patch("{$url}/rows/{$row->id}", ['edits' => ['verdict' => 'Merge', 'into' => '/services/courier-delivery/']]);
        $this->post("{$url}/approve")->assertSessionHasNoErrors();
        $this->assertSame('redirect', $project->fixTasks()->where('step_row_id', $row->id)->firstOrFail()->check['type']);
        $this->assertSame(0, $project->fixTasks()->where('url', 'https://shop.test/contact/')->count()); // Keep = nothing to do
    }

    public function test_schema_uses_only_known_facts(): void
    {
        $this->site['https://shop.test/blog/track-parcels/'] = $this->html('Track </script><b>parcels', ['/'], 'x');
        $project = $this->project();
        $this->saveBrief($project);
        $step = $this->open($project, 'schema_markup');

        $json = fn (StepRow $r) => json_decode(preg_replace('#^<script[^>]*>|</script>$#', '', $r->data['code']), true, flags: JSON_THROW_ON_ERROR);
        $home = $json($this->row($step, 'url', 'https://shop.test'));
        $this->assertSame(['LocalBusiness', 'WebSite'], array_column($home['@graph'], '@type'));
        $this->assertSame('Island Couriers', $home['@graph'][0]['name']);
        $this->assertSame('12 Galle Road, Colombo', $home['@graph'][0]['address']);

        $service = $json($this->row($step, 'url', 'https://shop.test/services/courier-delivery/'));
        $this->assertSame('Service', $service['@type']);
        $this->assertSame(['Colombo', 'Kandy'], $service['areaServed']);

        $article = $this->row($step, 'url', 'https://shop.test/blog/track-parcels/');
        $this->assertSame(1, substr_count($article->data['code'], '</script>'));
        $this->assertArrayNotHasKey('datePublished', $json($article));
        $this->assertStringContainsString('Date published', $article->data['todo']);

        $this->patch("/projects/{$project->id}/plan/schema_markup/rows/{$article->id}", ['edits' => ['code' => '<script>{broken</script>']])->assertSessionHasErrors('edits');

        // Added to the site: the next crawl confirms it.
        $row = $this->row($step, 'url', 'https://shop.test/services/courier-delivery/');
        $this->post("/projects/{$project->id}/plan/schema_markup/rows", ['rows' => [$row->id], 'state' => 'approved']);
        $this->site['https://shop.test/services/courier-delivery/'] = str_replace('</head>', $row->data['code'].'</head>', $this->site['https://shop.test/services/courier-delivery/']);
        $this->recrawl($project);
        $this->assertSame('verified', $project->fixTasks()->value('status'));
    }

    public function test_local_seo_checks_the_site_against_the_brief(): void
    {
        $project = $this->project();
        $step = $this->open($project, 'local_seo');
        $this->assertStringContainsString('no phone, address, areas served', $step->data['notice']);
        $this->saveBrief($project);
        $this->post("/projects/{$project->id}/plan/local_seo/refresh");

        $status = fn (string $check) => $this->row($step, 'check', $check)->data['status'];
        $this->assertSame('Done', $status('The phone number is on the site')); // +94 11 … matches 011 …
        $this->assertSame('Done', $status('The address is on the site'));
        $this->assertSame('Fix', $status('The site links to Google Maps'));
        $this->assertSame('Fix', $status('A page is about Kandy'));
        $this->assertSame('Fix', $status('Google can read the business details (LocalBusiness schema)'));

        $url = "/projects/{$project->id}/plan/local_seo";
        $this->post("{$url}/approve")->assertSessionHasErrors('approve');
        foreach ($step->rows()->get()->where('data.status', 'To check') as $row) {
            $this->patch("{$url}/rows/{$row->id}", ['edits' => ['status' => 'Done']]);
        }
        $this->post("{$url}/refresh"); // a refresh keeps what the team found
        $this->post("{$url}/approve")->assertSessionHasNoErrors();
        $this->assertSame($step->rows()->get()->filter(fn ($r) => $r->value('status') === 'Fix')->count(), $project->fixTasks()->count());
    }

    public function test_page_speed_reads_scores_and_explains_a_missing_key(): void
    {
        $project = $this->project();
        $step = $this->open($project, 'page_speed');
        $this->assertSame('ready', $step->status);
        $this->assertStringContainsString('PAGESPEED_API_KEY', $step->data['needs']);
        $this->post("/projects/{$project->id}/plan/page_speed/approve")->assertSessionHasErrors('approve');
        $this->post("/projects/{$project->id}/plan/page_speed/notes", ['notes' => 'Client tests speed.']);
        $this->post("/projects/{$project->id}/plan/page_speed/approve")->assertSessionHasNoErrors();
        $this->post("/projects/{$project->id}/plan/page_speed/reopen");

        config(['services.pagespeed.key' => 'secret-key']);
        $this->api['pagespeedonline'] = [
            'loadingExperience' => ['metrics' => ['LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => 4200], 'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 150], 'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 12]]],
            'lighthouseResult' => ['categories' => ['performance' => ['score' => 0.47]], 'audits' => [
                'a' => ['title' => 'Reduce unused CSS', 'score' => 0, 'metricSavings' => ['LCP' => 300]],
                'b' => ['title' => 'Serve smaller images', 'score' => 0.5, 'metricSavings' => ['LCP' => 1200]],
                'c' => ['title' => 'Fine', 'score' => 1, 'metricSavings' => ['LCP' => 0]],
            ]],
        ];
        $this->post("/projects/{$project->id}/plan/page_speed/refresh")->assertRedirect();
        $home = $this->row($step, 'url', 'https://shop.test/');
        $this->assertSame([47, 'crit', '4.2 s', 'crit', '150 ms', 'ok', '0.12', 'warn'], [$home->data['mobile'], $home->data['mobile_rating'], $home->data['lcp'],
            $home->data['lcp_rating'], $home->data['inp'], $home->data['inp_rating'], $home->data['cls'], $home->data['cls_rating']]);
        $this->assertSame("Serve smaller images (about 1.2 s)\nReduce unused CSS (about 0.3 s)", $home->data['fix']);
        $this->assertSame(5, $step->rows()->count());
        $this->assertStringNotContainsString('secret-key', $this->apiCalls[0]->url()); // addresses end up in logs

        $this->api['pagespeedonline'] = 429;
        $this->post("/projects/{$project->id}/plan/page_speed/refresh");
        $this->assertStringContainsString('daily limit', $step->fresh()->data['needs']);
        $this->assertSame(5, $step->rows()->count()); // the last good results stay
    }

    public function test_ai_visibility_asks_each_engine_and_keeps_history(): void
    {
        $project = $this->project();
        $this->saveBrief($project);
        $step = $this->open($project, 'ai_visibility');
        $this->assertStringContainsString('Gemini key or DataForSEO', $step->data['needs']);

        config(['ai.providers.gemini.api_key' => 'k', 'services.dataforseo.login' => 'l', 'services.dataforseo.password' => 'p']);
        $task = fn (array $item) => ['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'cost' => 0.01, 'result' => [['items' => [$item]]]]]];
        $this->api = [
            'generativelanguage.googleapis.com' => ['candidates' => [['content' => ['parts' => [['text' => '**Island Couriers** and Rival are good.']]],
                'groundingMetadata' => ['groundingChunks' => [['web' => ['uri' => 'https://x.test', 'title' => 'rival.lk']]]]]]],
            'google/ai_mode' => $task(['type' => 'ai_overview', 'markdown' => 'Try [Rival](https://rival.lk/).', 'references' => [['domain' => 'www.rival.lk'], ['domain' => 'shop.test']]]),
            'chat_gpt/llm_responses' => $task(['type' => 'message', 'sections' => [['type' => 'text', 'text' => 'Rival is best.', 'annotations' => [['title' => 'R', 'url' => 'https://www.rival.lk/a']]]]]),
        ];
        $this->post("/projects/{$project->id}/ai-questions", ['questions' => "Best courier in Colombo?\n\nBest courier in Colombo?"])->assertSessionHasNoErrors();
        $this->post("/projects/{$project->id}/plan/ai_visibility/refresh")->assertRedirect();

        $by = $step->rows()->get()->keyBy('data.engine');
        $this->assertCount(3, $by);
        $this->assertSame('Yes', $by[AiAnswers::GEMINI]->data['mentioned']);
        $this->assertSame('Linked only', $by[AiAnswers::GOOGLE]->data['mentioned']);
        $this->assertSame('No', $by[AiAnswers::CHATGPT]->data['mentioned']);
        $this->assertSame('rival.lk', $by[AiAnswers::CHATGPT]->data['others']);
        $this->assertSame(['answers' => 3, 'named' => 2], array_intersect_key($step->fresh()->data['history'][0], ['answers' => 1, 'named' => 1]));
        foreach ($this->apiCalls as $call) {
            $this->assertStringNotContainsStringIgnoringCase('Island Couriers', $call->body()); // naming the client would lead the answer
        }
        $this->get("/projects/{$project->id}/plan/ai_visibility")->assertOk()->assertSee('of 3 answers');
    }

    public function test_ai_questions_come_from_the_brief(): void
    {
        $project = $this->project();
        $step = $project->steps()->where('key', 'ai_visibility')->firstOrFail();
        $this->assertSame([], app(AiVisibilityHandler::class)->questions($project, $step));
        $this->saveBrief($project);
        $this->assertSame('Which companies are best for Courier delivery in Colombo?', app(AiVisibilityHandler::class)->questions($project, $step)[0]);
    }

    public function test_fix_tracker_permissions_and_dates(): void
    {
        $project = $this->project();
        $task = $project->fixTasks()->create(['step_key' => 'technical_audit', 'title' => 'Fix it', 'url' => 'https://shop.test/']);
        $member = User::create(['name' => 'Member', 'email' => 'm@example.com', 'password' => 'secret-password-1']);
        $project->workspace->users()->attach($member->id, ['role' => 'member']);
        $stranger = User::create(['name' => 'Other', 'email' => 'o@example.com', 'password' => 'secret-password-1']);
        $url = "/projects/{$project->id}/fixes/{$task->id}";

        $this->patch($url, ['owner_id' => $stranger->id])->assertSessionHasErrors('owner_id');
        $this->patch($url, ['owner_id' => $member->id, 'due_on' => now()->subDay()->toDateString()])->assertSessionHasNoErrors();
        $this->get("/projects/{$project->id}/plan/fix_tracker")->assertOk()->assertSee('Overdue')->assertSee('Fix it');
        $this->post("/projects/{$project->id}/plan/fix_tracker/approve")->assertSessionHasErrors('approve');

        $this->actingAs($stranger)->patch($url, ['status' => 'done'])->assertForbidden();
        $this->actingAs($member)->patch($url, ['status' => 'done', 'owner_id' => null])->assertSessionHasNoErrors();
        $this->assertSame([FixTask::DONE, $member->id], [$task->fresh()->status, $task->fresh()->owner_id]); // may finish it, not hand it on
        $task->update(['owner_id' => null]);
        $this->patch($url, ['status' => 'open'])->assertForbidden();
        foreach (['plan/technical_audit/rows', 'plan/technical_audit/open', 'plan-steps', 'client-brief', 'ai-questions', 'plan/technical_audit/refresh'] as $path) {
            $this->post("/projects/{$project->id}/{$path}")->assertForbidden();
        }
    }

    public function test_rows_of_another_project_are_out_of_reach(): void
    {
        $project = $this->project();
        $this->open($project, 'onpage_audit');
        $other = Project::create(['workspace_id' => $project->workspace_id, 'name' => 'B', 'url' => 'https://b.test', 'domain' => 'b.test', 'country' => 'LK', 'language' => 'en', 'settings' => []]);
        app(PlanService::class)->initialize($other);
        $this->open($other, 'onpage_audit');
        $row = $project->steps()->where('key', 'onpage_audit')->firstOrFail()->rows()->firstOrFail();

        $this->patch("/projects/{$other->id}/plan/onpage_audit/rows/{$row->id}", ['edits' => ['fix' => 'x']])->assertNotFound();
        $this->post("/projects/{$other->id}/plan/onpage_audit/rows", ['rows' => [$row->id], 'state' => 'dismissed']);
        $this->assertSame('open', $row->fresh()->state);
    }

    public function test_export_is_safe_for_spreadsheets(): void
    {
        $project = $this->project();
        $step = $this->open($project, 'onpage_audit');
        $row = $step->rows()->firstOrFail();
        $row->update(['edits' => ['fix' => '=HYPERLINK("https://evil.test")']]);
        $csv = $this->get("/projects/{$project->id}/plan/onpage_audit/export")->assertOk()->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBFFinding,Impact", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    public function test_existing_projects_get_new_steps_switched_off_in_their_place(): void
    {
        $project = $this->project();
        $new = ['client_brief', 'content_audit', 'schema_markup', 'page_speed', 'local_seo', 'ai_visibility', 'fix_tracker'];
        $project->steps()->whereIn('key', $new)->delete();
        $project->steps()->update(['status' => 'locked']);
        foreach (['competitor_analysis', 'keyword_research', 'intent_analysis', 'keyword_clustering', 'keywords_sitemap', 'redirection', 'keyword_mapping', 'meta_titles', 'meta_descriptions', 'onpage_audit'] as $key) {
            $project->steps()->where('key', $key)->update(['status' => 'approved']);
        }
        $project->steps()->where('key', 'content_brief')->update(['status' => 'review']);

        $this->assertSame(7, app(PlanService::class)->sync($project));
        $this->assertSame(0, app(PlanService::class)->sync($project));
        $this->assertNotSame('locked', $project->steps()->where('key', 'kpi_tracker')->value('status'));
        $this->assertSame(array_column(config('seo_plan.steps'), 'key'), $project->steps()->pluck('key')->all());
        $this->assertSame(0, $project->steps()->whereIn('key', $new)->where('enabled', true)->count());
        $this->get("/projects/{$project->id}/plan")->assertRedirect("/projects/{$project->id}/plan/content_brief");
        $this->get("/projects/{$project->id}/plan/content_brief")->assertSee('7 not in use');

        // Switched on: the brief and tracker open at once, and so does a step the team has already passed.
        $this->post("/projects/{$project->id}/plan-steps", ['steps' => $project->steps()->pluck('key')->all()])->assertSessionHasNoErrors();
        $status = $project->steps()->pluck('status', 'key');
        $this->assertSame(['review', 'review', 'review', 'locked'], [$status['client_brief'], $status['fix_tracker'], $status['content_audit'], $status['page_speed']]);
        $this->post("/projects/{$project->id}/plan-steps", ['steps' => []])->assertSessionHasErrors('steps');
    }
}
