<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_landing_page_renders_for_guests(): void
    {
        $this->get('/')->assertOk()->assertSee('Open source &amp; ad-free', false);
    }

    public function test_the_landing_page_renders_for_signed_in_users(): void
    {
        $this->actingAs(User::factory()->create())->get('/')->assertOk();
    }

    public function test_the_manifest_is_served_as_a_webmanifest_with_the_app_name_as_json(): void
    {
        config(['app.name' => 'Show "Tracker" & Co']);

        $response = $this->get('/manifest.webmanifest');

        $response->assertOk();
        $this->assertStringContainsString('application/manifest+json', $response->headers->get('Content-Type'));
        $this->assertSame('Show "Tracker" & Co', $response->json('name'));
    }

    public function test_the_manifest_is_cacheable_and_starts_no_session(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $this->assertStringContainsString('max-age=86400', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('public', $response->headers->get('Cache-Control'));
        $response->assertCookieMissing(config('session.cookie'));
    }

    public function test_the_donate_page_hides_the_bitcoin_section_without_an_address(): void
    {
        config(['donate.btc_address' => '']);

        $this->actingAs(User::factory()->create())->get('/donate')
            ->assertOk()
            ->assertDontSee('BTC address');
    }

    public function test_the_donate_page_shows_the_bitcoin_address_when_configured(): void
    {
        config(['donate.btc_address' => 'bc1qexampleaddress']);

        $this->actingAs(User::factory()->create())->get('/donate')
            ->assertOk()
            ->assertSee('bc1qexampleaddress');
    }

    public function test_the_donate_page_shows_venmo(): void
    {
        $this->actingAs(User::factory()->create())->get('/donate')
            ->assertOk()
            ->assertSee('@Josh-Espinoza-18')
            ->assertDontSee('@@Josh-Espinoza-18')
            ->assertSee('https://venmo.com/u/Josh-Espinoza-18');
    }

    public function test_tmdb_is_credited_on_the_landing_page_and_inside_the_app(): void
    {
        $notice = 'and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.';

        $this->get('/')->assertSee($notice)->assertSee('https://www.themoviedb.org/')->assertSee('brand/tmdb.svg');
        $this->actingAs(User::factory()->create())->get('/donate')->assertSee($notice)->assertSee('https://www.themoviedb.org/')->assertSee('brand/tmdb.svg');
    }
}
