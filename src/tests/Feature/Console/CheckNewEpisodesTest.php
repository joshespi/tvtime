<?php

namespace Tests\Feature\Console;

use App\Models\Episode;
use App\Models\NotificationSent;
use App\Models\Show;
use App\Models\User;
use App\Notifications\NewEpisodeAired;
use App\Support\TrackingStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\FakesTmdb;
use Tests\TestCase;

class CheckNewEpisodesTest extends TestCase
{
    use FakesTmdb, RefreshDatabase;

    public function test_notifies_watching_users_about_episodes_airing_today(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $this->trackShow($user, $show, ['status' => 'watching']);
        $episode = Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()]);

        $this->fakeTmdbShowRefresh('1396');

        $this->artisan('app:check-new-episodes')->assertSuccessful();

        // notifications_sent is no longer written at queue-time — it's written
        // by App\Listeners\RecordNotificationSent once a channel actually
        // delivers, which Notification::fake() intentionally bypasses (see that
        // listener's own test). This asserts the command queued the send.
        Notification::assertSentTo($user, NewEpisodeAired::class);
    }

    public function test_does_not_notify_for_episodes_not_airing_today(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $this->trackShow($user, $show, ['status' => 'watching']);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()->subDay()]);

        $this->fakeTmdbShowRefresh('1396');

        $this->artisan('app:check-new-episodes')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_does_not_notify_users_who_are_not_actively_watching(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $this->trackShow($user, $show, ['status' => 'paused']);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()]);

        $this->fakeTmdbShowRefresh('1396');

        $this->artisan('app:check-new-episodes')->assertSuccessful();

        Notification::assertNothingSent();
    }

    public function test_does_not_notify_the_same_user_twice_for_the_same_episode(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $this->trackShow($user, $show, ['status' => 'watching']);
        $episode = Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()]);

        NotificationSent::factory()->create([
            'user_id' => $user->id,
            'subject_type' => Episode::class,
            'subject_id' => $episode->id,
            'channel' => 'mail',
        ]);

        $this->fakeTmdbShowRefresh('1396');

        $this->artisan('app:check-new-episodes')->assertSuccessful();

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

    public function test_a_finished_show_with_an_episode_airing_today_goes_back_to_watching(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $userShow = $this->trackShow($user, $show, ['status' => 'finished']);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()]);

        $this->fakeTmdbShowRefresh('1396');

        $this->artisan('app:check-new-episodes')->assertSuccessful();

        $this->assertSame(TrackingStatus::Watching, $userShow->fresh()->status);
    }

    public function test_finished_status_is_only_rechecked_for_shows_with_something_airing_today(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $userShow = $this->trackShow($user, $show, ['status' => 'finished']);
        // Unwatched, but it aired yesterday — today's run leaves the status be.
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()->subDay()]);

        $this->fakeTmdbShowRefresh('1396');

        $this->artisan('app:check-new-episodes')->assertSuccessful();

        $this->assertSame(TrackingStatus::Finished, $userShow->fresh()->status);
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
