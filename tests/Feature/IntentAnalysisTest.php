<?php

namespace Tests\Feature;

use App\Contracts\KeywordDataProvider;
use App\Contracts\RankTracker;
use App\Models\User;
use App\Models\Workspace;
use App\Modules\Keywords\Jobs\AnalyseIntent;
use App\Modules\Keywords\Models\RankCheck;
use App\Modules\Keywords\Services\PageTypes;
use App\Modules\Plan\Models\ProjectStep;
use App\Modules\Projects\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** SEO plan step 3: intent for every Keyword Map keyword, the kind of page Google ranks, and whether the site's page fits. */
class IntentAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private ProjectStep $step;

    public array $posted = [];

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
        $this->step = $this->project->steps()->where('key', 'intent_analysis')->firstOrFail();
        $this->step->update(['status' => ProjectStep::READY]);

        $test = $this;
        $this->app->instance(RankTracker::class, new class($test) implements RankTracker
        {
            public function __construct(private $test) {}

            public function post(array $keywords, string $country, string $language, string $device): array
            {
                $this->test->posted[] = $keywords;

                return collect($keywords)->mapWithKeys(fn ($k, $id) => [$id => "t{$id}"])->all();
            }

            public function result(string $taskId): ?array
            {
                return null;
            }
        });
    }

    public function test_page_types_from_urls(): void
    {
        $this->assertSame('product', PageTypes::classify('https://www.lucyandsam.com/products/organic-romper'));
        $this->assertSame('category', PageTypes::classify('https://www.next.co.uk/shop/gender-baby-clothes'));
        $this->assertSame('article', PageTypes::classify('https://www.lucyandsam.com/blogs/news/best-organic-baby-clothes-uk'));
        $this->assertSame('home', PageTypes::classify('https://www.lucyandsam.com/'));
        $this->assertSame('forum', PageTypes::classify('https://www.mumsnet.com/talk/x'));
        $this->assertSame('article', PageTypes::classify('https://www.madeformums.com/baby/newborn-essentials-checklist'));
        $this->assertSame('article', PageTypes::classify('https://www.johnlewis.com/best-baby-monitors'));
        $this->assertSame('category', PageTypes::classify('https://www.johnlewis.com/browse/baby-child/newborn-essentials'));
        $this->assertSame('category', PageTypes::classify('https://www.next.co.uk/best-sellers'));
        $shops = [['url' => 'https://a.com/'], ['url' => 'https://b.com/'], ['url' => 'https://c.com/blog/x']];
        $this->assertSame('category', PageTypes::dominant($shops)['type'], 'shop home pages count as categories');
        $this->assertSame('home', PageTypes::dominant($shops, true)['type'], 'but not for a brand search');
        $this->assertTrue(PageTypes::fits('home', 'category'));
        $d = PageTypes::dominant([['url' => 'https://a.com/collections/x'], ['url' => 'https://b.com/category/y'], ['url' => 'https://c.com/blog/z']]);
        $this->assertSame(['category', 2, 3], [$d['type'], $d['share'], $d['total']]);
    }

    public function test_analysis_fills_intent_queues_google_and_shows_the_fit(): void
    {
        $organic = $this->project->keywords()->create(['keyword' => 'organic baby clothes', 'ranking_url' => 'https://www.lucyandsam.com/blogs/news/best-organic-baby-clothes-uk', 'position' => 14, 'ranked_on' => now()->toDateString()]);
        $sleep = $this->project->keywords()->create(['keyword' => 'baby sleepsuits', 'intent' => 'commercial', 'volume' => 7994]);
        $this->project->keywords()->create(['keyword' => 'baby bouncer', 'status' => 'not_targeting']);
        RankCheck::create(['keyword_id' => $organic->id, 'checked_on' => now()->toDateString(), 'device' => 'mobile', 'position' => 14,
            'top_results' => array_map(fn ($i) => ['rank' => $i, 'domain' => "s{$i}.co.uk", 'url' => "https://s{$i}.co.uk/collections/baby"], range(1, 10))]);

        $data = $this->createMock(KeywordDataProvider::class);
        $data->expects($this->once())->method('keywordMetrics')->willReturnCallback(function (array $keywords) {
            $this->assertEqualsCanonicalizing(['organic baby clothes', 'baby sleepsuits'], $keywords); // not the Not targeting one
            return ['organic baby clothes' => ['volume' => 1300, 'difficulty' => 20, 'cpc' => 0.8, 'intent' => 'transactional'],
                'baby sleepsuits' => ['volume' => 1, 'difficulty' => 30, 'cpc' => null, 'intent' => 'informational']];
        });
        $this->post("/projects/{$this->project->id}/plan/intent_analysis/analyse")->assertRedirect();
        Queue::assertPushed(AnalyseIntent::class);
        (new AnalyseIntent($this->step->id))->handle($data, app(\App\Modules\Keywords\Ranks\RankService::class));

        $this->assertSame(['transactional', 1300], [$organic->fresh()->intent, $organic->fresh()->volume]);
        $this->assertSame(['commercial', 7994, 30], [$sleep->fresh()->intent, $sleep->fresh()->volume, $sleep->fresh()->difficulty], 'team values are kept, blanks filled');
        $this->assertSame([[$sleep->id => 'baby sleepsuits']], $this->posted, 'only the keyword without saved top results is checked');
        $this->assertSame('review', $this->step->fresh()->status);

        $url = "/projects/{$this->project->id}/plan/intent_analysis";
        $this->get($url)->assertOk()->assertSee('Why people search each keyword')->assertSee('Wrong page type')
            ->assertSee('Google wants a collection (category) page')->assertSee('checking Google')->assertDontSee('baby bouncer');
        $organic->update(['position' => 6]);
        $this->get("{$url}?check=match")->assertOk()->assertSee('On page 1')->assertSee('organic baby clothes');
        $organic->update(['position' => 14]);
        $this->get("{$url}?intent=commercial")->assertOk()->assertSee('baby sleepsuits')->assertDontSee('organic baby clothes</td>', false);
    }

    public function test_bulk_changes_and_approval_moves_keywords_on(): void
    {
        $a = $this->project->keywords()->create(['keyword' => 'organic baby clothes', 'intent' => 'commercial']);
        $b = $this->project->keywords()->create(['keyword' => 'primark newborn clothes', 'intent' => 'navigational']);
        $c = $this->project->keywords()->create(['keyword' => 'gots baby clothes']);
        $this->step->update(['status' => ProjectStep::REVIEW, 'data' => ['analysed_at' => now()->toIso8601String()]]);
        $base = "/projects/{$this->project->id}/plan/intent_analysis";

        $this->post("{$base}/approve")->assertSessionHasErrors();
        $this->post("{$base}/keywords", ['keywords' => [$b->id], 'action' => 'not_targeting'])->assertSessionHas('status');
        $this->post("{$base}/keywords", ['keywords' => [$c->id], 'action' => 'transactional']);
        $this->assertSame(['not_targeting', 'transactional'], [$b->fresh()->status, $c->fresh()->intent]);

        $this->post("{$base}/approve")->assertRedirect();
        $this->assertSame('approved', $this->step->fresh()->status);
        $this->assertSame(['intent', 'intent', 'researched'], [$a->fresh()->stage, $c->fresh()->stage, $b->fresh()->stage]);
    }
}
