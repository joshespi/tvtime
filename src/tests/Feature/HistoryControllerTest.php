<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\MovieWatch;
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

    /** 60 episodes and 60 viewings of one movie, all in the same second. */
    public function test_every_entry_appears_exactly_once_across_the_pages(): void
    {
        $this->freezeSecond();
        $user = User::factory()->create();
        $show = Show::factory()->create();
        WatchStatus::insert(Episode::factory()->count(60)->create(['show_id' => $show->id])->map(fn ($episode) => [
            'user_id' => $user->id,
            'episode_id' => $episode->id,
            'watched_at' => now(),
        ])->all());
        $userMovie = $this->trackMovie($user);
        MovieWatch::factory()->count(60)->create(['user_movie_id' => $userMovie->id, 'watched_at' => now()]);

        $pages = collect([1, 2, 3])->map(fn (int $page) => $this->actingAs($user)->get("/history?page={$page}")
            ->assertOk()->viewData('history'));

        $this->assertSame([50, 50, 20], $pages->map->count()->all());
        $this->assertFalse($pages->last()->hasMorePages());
        $this->assertEqualsCanonicalizing(
            [
                ...WatchStatus::query()->pluck('episode_id')->map(fn ($id) => route('episodes.update-watched-date', $id)),
                ...MovieWatch::query()->pluck('id')->map(fn ($id) => route('movie-watches.update', $id)),
            ],
            $pages->flatMap(fn ($page) => $page->pluck('date_url'))->all(),
        );
    }

    public function test_entries_are_grouped_under_local_date_headings(): void
    {
        $this->travelTo('2026-02-02 12:00:00');
        $user = User::factory()->create(['timezone' => 'America/Denver']);
        // 10pm on Jan 31 and 1am on Feb 1 in Denver, both Feb 1 in UTC.
        WatchStatus::factory()->create(['user_id' => $user->id, 'watched_at' => '2026-02-01 05:00:00']);
        WatchStatus::factory()->create(['user_id' => $user->id, 'watched_at' => '2026-02-01 08:00:00']);

        $this->actingAs($user)->get('/history')
            ->assertSeeInOrder(['Sunday, February 1, 2026', 'Saturday, January 31, 2026']);
    }

    public function test_removing_the_only_entry_on_the_last_page_leads_to_the_previous_page(): void
    {
        $user = User::factory()->create();
        $userMovie = UserMovie::factory()->watched()->create(['user_id' => $user->id]);
        MovieWatch::factory()->count(49)->create(['user_movie_id' => $userMovie->id]);
        $oldest = MovieWatch::factory()->create(['user_movie_id' => $userMovie->id, 'watched_at' => now()->subYear()]);

        $this->actingAs($user)
            ->from('/history?page=2')
            ->delete("/movie-watches/{$oldest->id}")
            ->assertRedirect('/history?page=2');

        $this->get('/history?page=2')->assertRedirect('/history?page=1');
        // The confirmation outlives the extra redirect.
        $this->get('/history?page=1')->assertOk()->assertSee('Viewing removed from your history.');
    }

    public function test_an_empty_history_does_not_redirect_forever(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/history?page=9')->assertRedirect('/history?page=1');
        $this->get('/history?page=1')->assertOk()->assertSee('Nothing marked watched yet.');
    }

    public function test_a_rejected_date_is_shown_on_its_own_entry(): void
    {
        $this->travelTo('2026-02-01 12:00:00');
        $user = User::factory()->create();
        $wrong = $this->trackedEpisode($user);
        $other = $this->trackedEpisode($user);
        foreach ([$wrong, $other] as $episode) {
            WatchStatus::factory()->watched()->create(['user_id' => $user->id, 'episode_id' => $episode->id]);
        }

        $content = $this->actingAs($user)
            ->from('/history')
            ->followingRedirects()
            ->patch("/episodes/{$wrong->id}/watched-date", ['watched_date' => '2026-03-01'])
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($content, 'be in the future.'));
        $this->assertStringContainsString("id=\"episode-{$wrong->id}-date-error\"", $content);
        $this->assertStringNotContainsString("id=\"episode-{$other->id}-date-error\"", $content);
        $this->assertSame(1, substr_count($content, 'value="2026-03-01"'));
    }
}
