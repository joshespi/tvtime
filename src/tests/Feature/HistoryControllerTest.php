<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\Show;
use App\Models\User;
use App\Models\UserMovie;
use App\Models\WatchStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HistoryControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/history')->assertRedirect('/login');
    }

    public function test_lists_watched_movies_and_episodes_sorted_by_most_recent(): void
    {
        $user = User::factory()->create();

        $movie = Movie::factory()->create(['title' => 'Old Movie']);
        UserMovie::factory()->watched(now()->subDays(2))->create([
            'user_id' => $user->id,
            'movie_id' => $movie->id,
        ]);

        $show = Show::factory()->create(['title' => 'Recent Show']);
        $episode = Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1]);
        WatchStatus::factory()->create([
            'user_id' => $user->id,
            'episode_id' => $episode->id,
            'watched_at' => now(),
        ]);

        $response = $this->actingAs($user)->get('/history');

        $response->assertOk();
        $history = $response->viewData('history');
        $this->assertSame(['show', 'movie'], $history->pluck('type')->all());
    }

    public function test_excludes_unwatched_items(): void
    {
        $user = User::factory()->create();
        $movie = Movie::factory()->create();
        $this->trackMovie($user, $movie);

        $response = $this->actingAs($user)->get('/history');

        $this->assertCount(0, $response->viewData('history'));
    }

    public function test_is_scoped_to_the_authenticated_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $movie = Movie::factory()->create();
        UserMovie::factory()->watched()->create(['user_id' => $other->id, 'movie_id' => $movie->id]);

        $response = $this->actingAs($user)->get('/history');

        $this->assertCount(0, $response->viewData('history'));
    }

    public function test_guests_are_redirected_to_login_for_export(): void
    {
        $this->get('/history/export')->assertRedirect('/login');
    }

    public function test_export_streams_a_csv_of_the_users_watch_history(): void
    {
        $user = User::factory()->create();

        $movie = Movie::factory()->create(['title' => 'Exported Movie']);
        UserMovie::factory()->watched()->create(['user_id' => $user->id, 'movie_id' => $movie->id]);

        $response = $this->actingAs($user)->get('/history/export');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('Exported Movie', $response->streamedContent());
    }

    public function test_export_rows_cover_both_types_newest_first_with_page_wording(): void
    {
        $user = User::factory()->create();

        $movie = Movie::factory()->create(['title' => 'Mid Movie', 'release_date' => '1999-03-31']);
        UserMovie::factory()->watched(now()->subDays(2))->create(['user_id' => $user->id, 'movie_id' => $movie->id]);

        $show = Show::factory()->create(['title' => 'New Show']);
        $newest = Episode::factory()->create(['show_id' => $show->id, 'season' => 2, 'episode_number' => 5, 'title' => 'Finale']);
        $oldest = Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1, 'title' => '=Pilot']);
        $unwatched = Episode::factory()->create(['show_id' => $show->id, 'title' => 'Skipped']);
        WatchStatus::factory()->create(['user_id' => $user->id, 'episode_id' => $newest->id, 'watched_at' => now()->subDay()]);
        WatchStatus::factory()->create(['user_id' => $user->id, 'episode_id' => $oldest->id, 'watched_at' => now()->subDays(3)]);
        WatchStatus::factory()->create(['user_id' => $user->id, 'episode_id' => $unwatched->id, 'watched_at' => null]);

        $csv = $this->actingAs($user)->get('/history/export')->streamedContent();
        $rows = array_map(fn ($line) => str_getcsv($line, escape: ''), array_filter(explode(PHP_EOL, $csv)));

        $this->assertSame(['Type', 'Title', 'Details', 'Watched At'], $rows[0]);
        $this->assertCount(4, $rows);
        $this->assertSame(['Show', 'New Show', 'S2E5 — Finale'], array_slice($rows[1], 0, 3));
        $this->assertSame(['Movie', 'Mid Movie', '1999'], array_slice($rows[2], 0, 3));
        $this->assertSame(['Show', 'New Show', 'S1E1 — =Pilot'], array_slice($rows[3], 0, 3));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $rows[1][3]);
    }

    public function test_export_is_scoped_to_the_authenticated_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $movie = Movie::factory()->create(['title' => 'Someone Elses Movie']);
        UserMovie::factory()->watched()->create(['user_id' => $other->id, 'movie_id' => $movie->id]);

        $response = $this->actingAs($user)->get('/history/export');

        $this->assertStringNotContainsString('Someone Elses Movie', $response->streamedContent());
    }

    public function test_history_says_when_it_is_capped(): void
    {
        $user = User::factory()->create();
        $show = Show::factory()->create();
        $this->trackShow($user, $show);

        $episodes = Episode::factory()->count(201)->create(['show_id' => $show->id]);
        WatchStatus::insert($episodes->map(fn ($episode) => [
            'user_id' => $user->id,
            'episode_id' => $episode->id,
            'watched_at' => now(),
        ])->all());

        $this->actingAs($user)->get('/history')->assertSee('Showing your latest 200 entries');
    }

    public function test_history_has_no_cap_note_below_the_limit(): void
    {
        $user = User::factory()->create();
        $episode = $this->trackedEpisode($user);
        WatchStatus::factory()->watched()->create(['user_id' => $user->id, 'episode_id' => $episode->id]);

        $this->actingAs($user)->get('/history')->assertDontSee('Showing your latest');
    }
}
