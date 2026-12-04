<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Concerns\CreatesPosData;
use Tests\TestCase;

// Item 2: after Log out, the Back button must not show a cached owner page.
// Every page for a logged-in user is sent with Cache-Control: no-store (App\Http\Middleware\NoStoreForUsers).
class NoCacheHeadersTest extends TestCase
{
    use CreatesPosData;
    use DatabaseTransactions;

    private function assertNoStore($response): void
    {
        $cache = $response->headers->get('Cache-Control');

        foreach (['no-store', 'no-cache', 'must-revalidate', 'private'] as $part) {
            $this->assertStringContainsString($part, $cache, "Cache-Control is missing {$part}: {$cache}");
        }
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
    }

    public function test_owner_pages_are_never_cached(): void
    {
        $this->actingAs($this->makeUser('OWNER'));

        foreach (['/dashboard', '/sales', '/inventory', '/audit-log', '/reports', '/alerts'] as $url) {
            $this->assertNoStore($this->get($url)->assertOk());
        }
    }

    public function test_cashier_pos_is_never_cached(): void
    {
        $this->actingAs($this->makeUser('CASHIER'));

        $this->assertNoStore($this->get('/pos')->assertOk());
    }

    public function test_after_logout_the_owner_page_asks_for_login_again(): void
    {
        $owner = $this->makeUser('OWNER');
        $this->actingAs($owner);
        $this->assertNoStore($this->get('/sales')->assertOk());

        $this->post(route('logout'))->assertRedirect(route('login'));

        // What the Back button does once the page is not in the cache: ask the server again.
        $this->get('/sales')->assertRedirect(route('login'));
    }

    public function test_login_page_for_guests_keeps_the_normal_header(): void
    {
        $cache = $this->get(route('login'))->assertOk()->headers->get('Cache-Control');

        $this->assertStringNotContainsString('no-store', $cache);
    }
}
