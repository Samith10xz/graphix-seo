<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicPagesTest extends TestCase
{
    use RefreshDatabase;

    /** The crawler's user agent sends site owners to this address. */
    public function test_bot_page_explains_the_crawler(): void
    {
        $this->get('/bot')->assertOk()->assertSee('GraphixSEOBot')->assertSee('robots.txt');
    }

    public function test_pages_cannot_be_framed_by_other_sites(): void
    {
        $this->get('/bot')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }
}
