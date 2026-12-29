<?php

namespace Tests\Feature\Console;

use App\Models\Episode;
use App\Models\User;
use App\Models\WatchStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PruneUnverifiedUsersTest extends TestCase
{
    use RefreshDatabase;

    private function oldUnverified(): User
    {
        return User::factory()->unverified()->create(['created_at' => now()->subDays(8), 'updated_at' => now()->subDays(8)]);
    }

    public function test_it_deletes_only_old_unconfirmed_accounts_that_track_nothing(): void
    {
        $abandoned = $this->oldUnverified();

        $young = User::factory()->unverified()->create(['created_at' => now()->subDays(6)]);
        $verified = User::factory()->create(['created_at' => now()->subYear()]);
        $this->trackShow($withShow = $this->oldUnverified());
        $this->trackMovie($withMovie = $this->oldUnverified());
        // An unwatched row (null watched_at) still counts as having used the app.
        WatchStatus::factory()->create([
            'user_id' => ($withWatch = $this->oldUnverified())->id,
            'episode_id' => Episode::factory()->create()->id,
            'watched_at' => null,
        ]);

        $this->artisan('app:prune-unverified-users')->assertSuccessful();

        $this->assertModelMissing($abandoned);

        foreach ([$young, $verified, $withShow, $withMovie, $withWatch] as $kept) {
            $this->assertModelExists($kept);
        }
    }

    public function test_an_old_account_gets_the_full_week_after_changing_its_email(): void
    {
        $user = User::factory()->create(['created_at' => now()->subYear(), 'updated_at' => now()->subYear()]);
        $this->actingAs($user)->patch('/profile', ['name' => $user->name, 'email' => 'new@example.com'])->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->email_verified_at);

        $this->artisan('app:prune-unverified-users')->assertSuccessful();
        $this->assertModelExists($user);

        $this->travel(8)->days();
        $this->artisan('app:prune-unverified-users')->assertSuccessful();
        $this->assertModelMissing($user);
    }

    public function test_it_logs_a_count_and_no_addresses(): void
    {
        $this->oldUnverified();
        $this->oldUnverified();

        Log::shouldReceive('info')->once()->with('Pruned unverified accounts.', ['count' => 2]);

        $this->artisan('app:prune-unverified-users')->assertSuccessful();
    }

    public function test_it_deletes_nothing_until_existing_accounts_are_marked_confirmed(): void
    {
        $user = $this->oldUnverified();
        DB::table('migrations')->where('migration', '2026_12_28_000003_verify_existing_users')->delete();

        $this->artisan('app:prune-unverified-users')->assertFailed();

        $this->assertModelExists($user);
    }
}
