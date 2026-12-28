<?php

namespace Tests\Unit;

use App\Modules\Crawler\Analysis\PageAnalyzer;
use App\Modules\Crawler\Analysis\SiteAnalyzer;
use App\Modules\Crawler\Services\Fetcher;
use App\Modules\Keywords\Services\KeywordService;
use App\Modules\Keywords\Services\KeywordUsageAnalyzer;
use App\Modules\Projects\Models\Project;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Regression tests for the problems found in the December 2026 QA of lucyandsam.com and elkabrands.com. */
class QaFixesTest extends TestCase
{
    private function page(string $head, string $body): string
    {
        return '<html lang=en><head><meta name=viewport content="width=device-width">'.$head.'</head><body>'.$body.'</body></html>';
    }

    public function test_bot_check_and_rate_limit_are_throttled_not_pages(): void
    {
        $challenge = '<html><head><title>Verifying your connection...</title></head><body><h1>Your connection needs to be verified</h1></body></html>';

        $this->assertTrue(Fetcher::isThrottled(429));
        $this->assertTrue(Fetcher::isThrottled(503, $challenge));
        $this->assertTrue(Fetcher::isThrottled(403, '<title>Just a moment...</title>'));
        $this->assertFalse(Fetcher::isThrottled(403, '<title>Forbidden</title>'));
        $this->assertFalse(Fetcher::isThrottled(200, $challenge));
        $this->assertFalse(Fetcher::isThrottled(404));
    }

    public function test_only_real_failures_count_as_broken_links(): void
    {
        foreach ([0, 400, 404, 410, 500, 502] as $s) {
            $this->assertTrue(Fetcher::isBroken($s), "status {$s}");
        }
        foreach ([200, 301, 401, 402, 403, 405, 429, 503, 999] as $s) {
            $this->assertFalse(Fetcher::isBroken($s), "status {$s}");
        }
    }

    public function test_sign_in_pages_are_not_link_checked(): void
    {
        foreach (['https://shopify.com/9345272/account/orders', 'https://shop.test/account', 'https://shop.test/cart?x=1',
            'https://shop.test/checkouts/abc', 'https://site.test/wp-login.php', 'https://site.test/my-account/'] as $url) {
            $this->assertTrue(Fetcher::isPrivateArea($url), $url);
        }
        foreach (['https://shop.test/', 'https://shop.test/blogs/accountability', 'https://shop.test/products/cart-toy'] as $url) {
            $this->assertFalse(Fetcher::isPrivateArea($url), $url);
        }
    }

    public function test_error_page_gets_no_score(): void
    {
        $r = (new PageAnalyzer)->analyze('https://x.com/gone', 404, [], $this->page('<title>404 Not Found</title>', '<h1>Page not found</h1>'));

        $this->assertSame(['seo' => null, 'ai' => null], $r['scores']);
        $this->assertSame(['http_error'], array_column($r['issues'], 'code'));
    }

    public function test_noindex_on_a_tag_archive_is_a_notice_and_skips_on_page_checks(): void
    {
        $html = $this->page('<title>GOTS | ELKA</title><meta name=robots content="noindex, follow">', '<h1>GOTS</h1><p>Short archive.</p>');
        $r = (new PageAnalyzer)->analyze('https://elkabrands.com/tag/gots/', 200, [], $html);

        $this->assertSame(['noindex'], array_column($r['issues'], 'code'));
        $this->assertSame('notice', $r['issues'][0]['severity']);
        $this->assertFalse($r['indexable']);
    }

    public function test_noindex_severity_depends_on_the_page(): void
    {
        $this->assertSame('critical', PageAnalyzer::noindexSeverity('https://x.com/')[0]);
        $this->assertSame('critical', PageAnalyzer::noindexSeverity('https://x.com')[0]);
        $this->assertSame('warning', PageAnalyzer::noindexSeverity('https://x.com/services/workwear/')[0]);
        foreach (['/tag/gots/', '/category/news/', '/author/sam/', '/blog/page/2/', '/cart', '/my-account/', '/search'] as $path) {
            $this->assertSame('notice', PageAnalyzer::noindexSeverity('https://x.com'.$path)[0], $path);
        }
    }

    public function test_body_text_is_the_main_content_not_the_menu(): void
    {
        $menu = '<header><nav>'.str_repeat('<a href="/x">Shop all collections and gifts</a> ', 30).'</nav></header>';
        $intro = 'The right clothing manufacturer for your brand is the one that makes your product type well, accepts your quantities and tells you the truth about timelines.';
        $html = $this->page('<title>How to Find a Clothing Manufacturer | ELKA</title>',
            $menu.'<main><h1>How to Find a Clothing Manufacturer</h1><p>'.$intro.'</p></main><footer>Footer links</footer>');

        $r = (new PageAnalyzer)->analyze('https://elkabrands.com/how-to-find-a-clothing-manufacturer/', 200, [], $html);

        $this->assertStringContainsString('clothing manufacturer for your brand', $r['body_text']);
        $this->assertStringNotContainsString('Shop all collections', $r['body_text']);
        $this->assertStringNotContainsString('Footer links', $r['body_text']);

        $usage = (new KeywordUsageAnalyzer)->analyze('clothing manufacturer', [
            'url' => $r['url'], 'title' => $r['title'], 'h1' => $r['h1'], 'headings' => $r['headings'], 'body_text' => $r['body_text'],
        ]);
        $this->assertTrue($usage['checks']['first_100_words']);
    }

    public function test_body_text_skips_buttons_and_screen_reader_labels(): void
    {
        $html = $this->page('<title>Peacock Two Pack Leggings | Lucy & Sam</title>',
            '<main><a class="skip-to-content-link visually-hidden" href="#p">Skip to product information</a>'
            .'<button>Open media 1 in modal</button><h1>Peacock Two Pack Leggings</h1>'
            .'<p>'.str_repeat('Soft GOTS organic cotton leggings for babies and toddlers. ', 4).'</p>'
            .'<form><button>Add to cart</button></form></main>');
        $r = (new PageAnalyzer)->analyze('https://www.lucyandsam.com/products/peacock-two-pack-leggings', 200, [], $html);

        $this->assertStringStartsWith('Peacock Two Pack Leggings Soft GOTS', $r['body_text']);
        $this->assertStringNotContainsString('Add to cart', $r['body_text']);
    }

    public function test_body_text_falls_back_to_the_whole_page_without_landmarks(): void
    {
        $words = str_repeat('Plain page text without any landmarks at all. ', 5);
        $r = (new PageAnalyzer)->analyze('https://x.com/a', 200, [], $this->page('<title>A plain page title for testing</title>', '<div>'.$words.'</div>'));

        $this->assertStringContainsString('Plain page text', $r['body_text']);
    }

    public function test_home_page_passes_the_url_slug_check(): void
    {
        $check = fn (string $url) => (new KeywordUsageAnalyzer)->analyze('ethical clothing manufacturer', ['url' => $url])['checks']['url'];

        $this->assertTrue($check('https://elkabrands.com/'));
        $this->assertTrue($check('https://elkabrands.com'));
        $this->assertFalse($check('https://elkabrands.com/about-us/'));
    }

    public function test_site_scores_ignore_error_pages_and_duplicates_respect_canonicals(): void
    {
        $page = fn ($url, $title, $seo, $canonical = '') => [
            'url' => $url, 'title' => $title, 'description' => null, 'indexable' => $seo !== null, 'canonical' => $canonical,
            'scores' => ['seo' => $seo, 'ai' => $seo], 'issues' => [],
        ];
        $pages = [
            $page('https://x.com/pages/faq', 'FAQs | Lucy & Sam', 90, 'https://x.com/pages/faq'),
            $page('https://x.com/pages/faq?_pos=23&_ss=r', 'FAQs | Lucy & Sam', 90, 'https://x.com/pages/faq'),
            $page('https://x.com/a', 'Same Title', 80),
            $page('https://x.com/b', 'Same Title', 80),
            $page('https://x.com/products/blocked', 'Verifying your connection...', null),
        ];

        $r = (new SiteAnalyzer)->analyze($pages, "User-agent: *\nAllow: /", true, true, [], 12);

        // Average of the audited pages (90, 90, 80, 80 = 85), minus 6 for the duplicate-title warning
        // and 6 for the throttled warning. The blocked page has no score and does not count as 0.
        $this->assertSame(73, $r['scores']['seo']);
        $this->assertSame(5, $r['pages_crawled']);
        $this->assertSame(12, $r['throttled']);
        $this->assertSame([['value' => 'Same Title', 'urls' => ['https://x.com/a', 'https://x.com/b']]], $r['duplicate_titles']);
        $this->assertContains('crawl_throttled', array_column($r['issues'], 'code'));
    }

    public function test_keyword_target_must_be_on_the_project_site(): void
    {
        $project = new Project;
        $project->domain = 'elkabrands.com';
        $project->url = 'https://elkabrands.com';

        $this->assertSame('https://elkabrands.com/what-is-a-tech-pack/', KeywordService::absoluteUrl($project, '/what-is-a-tech-pack/'));
        $this->assertSame('https://www.elkabrands.com/x/', KeywordService::absoluteUrl($project, 'https://www.elkabrands.com/x/'));

        $this->expectException(InvalidArgumentException::class);
        KeywordService::absoluteUrl($project, 'https://example.com/not-this-site');
    }
}
