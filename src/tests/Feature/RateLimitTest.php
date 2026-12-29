<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ConfirmEmailAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_reset_links_are_limited_apart_from_the_reset_itself(): void
    {
        Notification::fake();

        for ($i = 0; $i < 10; $i++) {
            $this->post('/forgot-password', ['email' => "person{$i}@example.com"])->assertRedirect();
        }

        $this->post('/forgot-password', ['email' => 'person@example.com'])->assertTooManyRequests();

        for ($i = 0; $i < 10; $i++) {
            $this->post('/reset-password', [])->assertRedirect();
        }

        $this->post('/reset-password', [])->assertTooManyRequests();
    }

    public function test_adding_titles_is_limited_per_user(): void
    {
        $this->actingAs(User::factory()->create());

        for ($i = 0; $i < 30; $i++) {
            $this->post('/search', [])->assertRedirect();
        }

        $this->post('/search', [])->assertTooManyRequests();
        $this->actingAs(User::factory()->create())->post('/search', [])->assertRedirect();
    }

    public function test_catalog_pages_are_limited(): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        $this->actingAs(User::factory()->create());

        for ($i = 0; $i < 60; $i++) {
            $this->get('/catalog/movie/1')->assertNotFound();
        }

        $this->get('/catalog/movie/1')->assertTooManyRequests();
    }

    #[DataProvider('searchPages')]
    public function test_only_page_loads_with_a_search_are_limited(string $page): void
    {
        Http::fake(['*' => Http::response(['results' => []])]);
        $this->actingAs(User::factory()->create());

        for ($i = 0; $i < 30; $i++) {
            $this->get("{$page}?q=lost")->assertOk();
        }

        $this->get("{$page}?q=lost")->assertTooManyRequests();
        $this->get($page)->assertOk();
        $this->get("{$page}?q=")->assertOk();
    }

    /** @return array<string, array{0: string}> */
    public static function searchPages(): array
    {
        return ['dashboard' => ['/dashboard'], 'shows' => ['/shows'], 'movies' => ['/movies']];
    }

    public function test_changing_the_email_shares_the_resend_limit_but_other_edits_do_not(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->actingAs($user);

        for ($i = 0; $i < 10; $i++) {
            $this->patch('/profile', ['name' => 'Name', 'email' => "address{$i}@example.com"])->assertRedirect('/profile');
        }

        $this->patch('/profile', ['name' => 'Name', 'email' => 'more@example.com'])->assertTooManyRequests();
        $this->post('/verify-email')->assertTooManyRequests();
        $this->patch('/profile', ['name' => 'Renamed', 'email' => 'address9@example.com'])->assertRedirect('/profile');

        $this->assertSame('Renamed', $user->fresh()->name);
        Notification::assertSentToTimes($user, ConfirmEmailAddress::class, 10);
    }
}
