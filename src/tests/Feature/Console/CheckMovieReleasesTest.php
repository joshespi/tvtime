<?php

namespace Tests\Feature\Console;

use App\Models\Movie;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\FakesTmdb;
use Tests\TestCase;

class CheckMovieReleasesTest extends TestCase
{
    use FakesTmdb, RefreshDatabase;

    public function test_refreshes_tracked_movies_and_leaves_alerts_to_send_alerts(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $movie = Movie::factory()->create(['tmdb_id' => '603', 'release_date' => today()]);
        $this->trackMovie($user, $movie);

        $this->fakeTmdbMovieRefresh('603');

        $this->artisan('app:check-movie-releases')->assertSuccessful();

        $this->assertSame('A Movie', $movie->fresh()->title);
        Notification::assertNothingSent();
    }

    public function test_ignores_movies_nobody_watchlisted(): void
    {
        Notification::fake();

        Movie::factory()->create(['tmdb_id' => '603', 'release_date' => today()]);

        Http::fake();

        $this->artisan('app:check-movie-releases')->assertSuccessful();

        Http::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_continues_when_a_movies_refresh_fails(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $movie = Movie::factory()->create(['tmdb_id' => '603', 'release_date' => today()]);
        $this->trackMovie($user, $movie);

        Http::fake(['api.themoviedb.org/3/movie/*' => Http::response(null, 500)]);

        $this->artisan('app:check-movie-releases')->assertSuccessful();
    }

    public function test_skips_the_tmdb_fetch_for_a_movie_far_from_release_and_recently_synced(): void
    {
        Notification::fake();

        $user = User::factory()->create();
        $movie = Movie::factory()->create(['tmdb_id' => '603', 'release_date' => '1999-03-31', 'synced_at' => now()->subDays(2)]);
        $this->trackMovie($user, $movie);

        Http::fake();

        $this->artisan('app:check-movie-releases')
            ->expectsOutputToContain('skipped 1 not due')
            ->assertSuccessful();

        Http::assertNothingSent();
    }
}
