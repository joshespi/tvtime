<?php

namespace Tests\Feature\Console;

use App\Models\Episode;
use App\Models\Show;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\FakesTmdb;
use Tests\TestCase;

class CheckNewEpisodesTest extends TestCase
{
    use FakesTmdb, RefreshDatabase;

    public function test_refreshes_tracked_shows_and_leaves_alerts_to_send_alerts(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $this->trackShow($user, $show, ['status' => 'watching']);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()]);

        $this->fakeTmdbShowRefresh('1396');

        $this->artisan('app:check-new-episodes')->assertSuccessful();

        $this->assertSame('A Show', $show->fresh()->title);
        Notification::assertNothingSent();
    }

    public function test_ignores_shows_nobody_tracks(): void
    {
        Notification::fake();

        Show::factory()->create(['tmdb_id' => '1396']);

        Http::fake();

        $this->artisan('app:check-new-episodes')->assertSuccessful();

        Http::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_continues_when_a_shows_refresh_fails(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $this->trackShow($user, $show, ['status' => 'watching']);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()]);

        Http::fake(['api.themoviedb.org/3/tv/*' => Http::response(null, 500)]);

        $this->artisan('app:check-new-episodes')->assertSuccessful();
    }

    public function test_skips_the_tmdb_fetch_for_an_ended_show_synced_after_its_last_episode(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $show = Show::factory()->create(['tmdb_id' => '1396', 'status' => 'Ended', 'synced_at' => now()->subDay()]);
        $this->trackShow($user, $show, ['status' => 'watching']);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()->subMonth()]);

        Http::fake();

        $this->artisan('app:check-new-episodes')
            ->expectsOutputToContain('skipped 1 settled')
            ->assertSuccessful();

        Http::assertNothingSent();
    }
}
