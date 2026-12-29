<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ConfirmEmailAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/profile', [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
    }

    public function test_recommendations_can_be_disabled(): void
    {
        $user = User::factory()->create(['recommendations_enabled' => true]);

        $response = $this->actingAs($user)->patch('/profile/recommendations', []);

        $response->assertRedirect('/profile');
        $this->assertFalse($user->fresh()->recommendations_enabled);
    }

    public function test_recommendations_can_be_enabled(): void
    {
        $user = User::factory()->create(['recommendations_enabled' => false]);

        $response = $this->actingAs($user)->patch('/profile/recommendations', [
            'recommendations_enabled' => '1',
        ]);

        $response->assertRedirect('/profile');
        $this->assertTrue($user->fresh()->recommendations_enabled);
    }

    public function test_user_can_delete_their_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete('/profile', [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertNull($user->fresh());
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->delete('/profile', [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrorsIn('userDeletion', 'password')
            ->assertRedirect('/profile');

        $this->assertNotNull($user->fresh());
    }

    public function test_time_zone_can_be_changed(): void
    {
        $user = User::factory()->create(['timezone' => 'America/Denver']);

        $this->actingAs($user)
            ->patch('/profile', ['name' => $user->name, 'email' => $user->email, 'timezone' => 'Pacific/Auckland'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/profile');

        $this->assertSame('Pacific/Auckland', $user->fresh()->timezone);
    }

    public function test_an_unknown_time_zone_is_rejected(): void
    {
        $user = User::factory()->create(['timezone' => 'America/Denver']);

        $this->actingAs($user)
            ->patch('/profile', ['name' => $user->name, 'email' => $user->email, 'timezone' => 'Mars/Olympus_Mons'])
            ->assertSessionHasErrors('timezone');

        $this->assertSame('America/Denver', $user->fresh()->timezone);
    }

    public function test_the_time_zone_field_keeps_an_older_alias_selected(): void
    {
        $user = User::factory()->create(['timezone' => 'Asia/Calcutta']);

        $this->actingAs($user)->get('/profile')
            ->assertSee('<option value="Asia/Calcutta" selected>', escape: false);
    }

    public function test_changing_the_email_asks_for_confirmation_again(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/profile', ['name' => $user->name, 'email' => 'new@example.com'])
            ->assertRedirect('/profile');

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
        Notification::assertSentToTimes($user, ConfirmEmailAddress::class, 1);
    }

    public function test_keeping_the_email_keeps_it_confirmed(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->patch('/profile', ['name' => 'New Name', 'email' => $user->email])
            ->assertRedirect('/profile');

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        Notification::assertNothingSent();
    }
}
