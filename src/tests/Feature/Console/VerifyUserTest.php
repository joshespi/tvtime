<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerifyUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_confirms_only_the_given_account(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'stuck@example.com']);
        $other = User::factory()->unverified()->create();

        $this->artisan('app:verify-user', ['email' => 'Stuck@Example.com'])->assertSuccessful();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertFalse($other->fresh()->hasVerifiedEmail());
    }

    public function test_it_fails_for_an_unknown_address(): void
    {
        $this->artisan('app:verify-user', ['email' => 'nobody@example.com'])
            ->expectsOutputToContain('No account uses')
            ->assertFailed();
    }

    public function test_it_leaves_an_already_confirmed_account_alone(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()->subYear()]);

        $this->artisan('app:verify-user', ['email' => $user->email])
            ->expectsOutputToContain('already confirmed')
            ->assertSuccessful();

        $this->assertTrue($user->email_verified_at->isSameDay($user->fresh()->email_verified_at));
    }
}
