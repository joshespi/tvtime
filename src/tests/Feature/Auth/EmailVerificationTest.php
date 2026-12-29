<?php

namespace Tests\Feature\Auth;

use App\Models\NotificationSent;
use App\Models\User;
use App\Notifications\ConfirmEmailAddress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    /** Signed-in routes that stay open without a confirmed email, so nobody gets stuck. */
    private const OPEN_ROUTES = [
        'GET profile',
        'PATCH profile',
        'DELETE profile',
        'GET verify-email',
        'GET verify-email/{id}/{hash}',
        'POST verify-email',
        'GET confirm-password',
        'POST confirm-password',
        'PUT password',
        'POST logout',
    ];

    private function link(User $user): string
    {
        return (new ConfirmEmailAddress)->toMail($user)->actionUrl;
    }

    public function test_an_unverified_user_is_sent_from_the_dashboard_to_the_notice(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('verification.notice'));

        $this->actingAs($user)->get('/verify-email')
            ->assertOk()
            ->assertSee($user->email)
            ->assertSee(route('verification.send'))
            ->assertSee(route('logout'))
            ->assertSee(route('profile.edit'));
    }

    public function test_every_signed_in_route_requires_a_confirmed_email_except_the_open_ones(): void
    {
        $open = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => in_array('auth', $route->gatherMiddleware(), true))
            ->reject(fn (RoutingRoute $route) => in_array('verified', $route->gatherMiddleware(), true))
            ->map(fn (RoutingRoute $route) => $route->methods()[0].' '.$route->uri())
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing(self::OPEN_ROUTES, $open);
    }

    public function test_the_link_confirms_the_address(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get($this->link($user))->assertRedirect(route('dashboard'));

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->get('/dashboard')->assertOk();
    }

    public function test_the_link_survives_a_proxy_that_changes_the_scheme(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get(str_replace('http://', 'https://', $this->link($user)));

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_a_tampered_link_is_refused(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get($this->link($user).'0')->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_an_expired_link_is_refused(): void
    {
        $user = User::factory()->unverified()->create();
        $link = $this->link($user);

        $this->travel(61)->minutes();

        $this->actingAs($user)->get($link)->assertForbidden();
        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_another_users_link_confirms_nobody(): void
    {
        [$user, $other] = User::factory()->unverified()->count(2)->create();

        $this->actingAs($user)->get($this->link($other))->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        $this->assertFalse($other->fresh()->hasVerifiedEmail());
    }

    public function test_a_link_for_a_previous_address_is_refused(): void
    {
        $user = User::factory()->unverified()->create();
        $link = $this->link($user);
        $user->update(['email' => 'new@example.com']);

        $this->actingAs($user)->get($link)->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_the_message_can_be_sent_again(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->post('/verify-email')->assertRedirect(route('verification.notice'));

        Notification::assertSentToTimes($user, ConfirmEmailAddress::class, 1);
        $this->assertInstanceOf(ShouldQueue::class, new ConfirmEmailAddress);
    }

    public function test_a_verified_user_is_not_sent_another_message(): void
    {
        Notification::fake();

        $this->actingAs(User::factory()->create())->post('/verify-email')->assertRedirect(route('dashboard'));

        Notification::assertNothingSent();
    }

    public function test_resending_is_limited(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($user)->post('/verify-email')->assertRedirect();
        }

        $this->post('/verify-email')->assertTooManyRequests();
        Notification::assertSentToTimes($user, ConfirmEmailAddress::class, 10);
    }

    public function test_a_real_send_is_not_recorded_as_an_alert(): void
    {
        User::factory()->unverified()->create()->sendEmailVerificationNotification();

        $this->assertSame(0, NotificationSent::count());
    }

    public function test_the_profile_page_offers_an_unverified_user_only_what_works(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get('/profile')
            ->assertOk()
            ->assertSee(route('verification.send'))
            ->assertSee(route('profile.update'))
            ->assertSee(route('password.update'))
            ->assertSee(route('logout'))
            ->assertDontSee(route('shows.index'))
            ->assertDontSee(route('profile.stats'))
            ->assertDontSee(route('profile.notifications'))
            ->assertDontSee(route('donate'));

        $this->actingAs(User::factory()->create())->get('/profile')
            ->assertSee(route('shows.index'))
            ->assertSee(route('profile.stats'))
            ->assertDontSee(route('verification.send'));
    }

    public function test_the_migration_confirms_existing_accounts_and_undoing_it_keeps_them(): void
    {
        $verifiedAt = now()->subYear()->startOfSecond();
        $verified = User::factory()->create(['email_verified_at' => $verifiedAt]);
        $unverified = User::factory()->unverified()->create();
        $migration = require database_path('migrations/2026_12_28_000003_verify_existing_users.php');

        $migration->up();
        $migration->down();

        $this->assertTrue($unverified->fresh()->hasVerifiedEmail());
        $this->assertTrue($verifiedAt->equalTo($verified->fresh()->email_verified_at));
    }
}
