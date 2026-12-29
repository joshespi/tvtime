<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\Show;
use App\Models\User;
use App\Models\WatchStatus;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpNextControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_guests_are_redirected_to_login_from_airing_soon(): void
    {
        $this->get('/airing-soon')->assertRedirect('/login');
    }

    public function test_shows_the_earliest_unwatched_aired_episode_per_show(): void
    {
        $user = User::factory()->create();
        $show = Show::factory()->create(['title' => 'Breaking Bad']);
        $this->trackShow($user, $show, ['status' => 'watching']);

        Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 2, 'air_date' => today()->subDay(), 'title' => 'Second Aired']);
        Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1, 'air_date' => today()->subWeek(), 'title' => 'First Aired']);
        Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 3, 'air_date' => today()->addWeek(), 'title' => 'Not Aired Yet']);

        // A second watching show, to catch a regression to a single global
        // eager-load limit(1) instead of one per parent — that bug would pass
        // this test with only one show tracked.
        $otherShow = Show::factory()->create(['title' => 'The Wire']);
        $this->trackShow($user, $otherShow, ['status' => 'watching']);
        Episode::factory()->create(['show_id' => $otherShow->id, 'season' => 1, 'episode_number' => 1, 'air_date' => today()->subWeek(), 'title' => 'Other Show First Aired']);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $upNext = $response->viewData('upNext');
        $this->assertCount(2, $upNext);
        $titles = collect($upNext)->pluck('episode.title');
        $this->assertTrue($titles->contains('First Aired'));
        $this->assertTrue($titles->contains('Other Show First Aired'));
    }

    public function test_omits_shows_with_nothing_unwatched(): void
    {
        $user = User::factory()->create();
        $show = Show::factory()->create();
        $this->trackShow($user, $show, ['status' => 'watching']);
        $episode = Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()->subWeek()]);
        WatchStatus::factory()->watched()->create(['user_id' => $user->id, 'episode_id' => $episode->id]);

        $response = $this->actingAs($user)->get('/dashboard');

        $this->assertCount(0, $response->viewData('upNext'));
    }

    public function test_ignores_shows_that_are_not_actively_watching(): void
    {
        $user = User::factory()->create();
        $show = Show::factory()->create();
        $this->trackShow($user, $show, ['status' => 'paused']);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()->subWeek()]);

        $response = $this->actingAs($user)->get('/dashboard');

        $this->assertCount(0, $response->viewData('upNext'));
    }

    public function test_shows_the_full_movie_watchlist(): void
    {
        $user = User::factory()->create();
        $movie = Movie::factory()->create(['title' => 'A Movie']);
        $this->trackMovie($user, $movie);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $response->assertSee('A Movie');
    }

    public function test_lists_the_next_unaired_episode_per_watching_show(): void
    {
        $user = User::factory()->create();
        $show = Show::factory()->create();
        $this->trackShow($user, $show, ['status' => 'watching']);

        Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1, 'air_date' => today()->addWeek()]);
        Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 2, 'air_date' => today()->addWeeks(2)]);

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $airingSoon = $response->viewData('airingSoon');
        $this->assertCount(1, $airingSoon);
        $this->assertSame(1, $airingSoon[0]['episode']->episode_number);
    }

    public function test_dashboard_trims_airing_soon_to_one_row_and_links_to_the_full_list(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 4) as $i) {
            $show = Show::factory()->create();
            $this->trackShow($user, $show, ['status' => 'watching']);
            Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1, 'air_date' => today()->addDays($i)]);
        }

        $response = $this->actingAs($user)->get('/dashboard');

        $response->assertOk();
        $this->assertCount(3, $response->viewData('airingSoon'));
        $this->assertTrue($response->viewData('airingSoonHasMore'));
        $response->assertSee(route('airing-soon.index'), false);
    }

    public function test_airing_soon_index_lists_the_full_upcoming_list(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 4) as $i) {
            $show = Show::factory()->create();
            $this->trackShow($user, $show, ['status' => 'watching']);
            Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1, 'air_date' => today()->addDays($i)]);
        }

        $response = $this->actingAs($user)->get('/airing-soon');

        $response->assertOk();
        $this->assertCount(4, $response->viewData('airingSoon'));
    }

    public function test_airing_soon_index_is_empty_when_nothing_upcoming(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/airing-soon');

        $response->assertOk();
        $this->assertCount(0, $response->viewData('airingSoon'));
    }

    public function test_airing_soon_omits_shows_with_nothing_upcoming(): void
    {
        $user = User::factory()->create();
        $show = Show::factory()->create();
        $this->trackShow($user, $show, ['status' => 'watching']);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => today()->subWeek()]);

        $response = $this->actingAs($user)->get('/dashboard');

        $this->assertCount(0, $response->viewData('airingSoon'));
    }

    public function test_recommendations_are_empty_when_disabled(): void
    {
        $user = User::factory()->create(['recommendations_enabled' => false]);
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $this->trackShow($user, $show);

        $response = $this->actingAs($user)->get('/dashboard');

        $this->assertSame([], $response->viewData('recommendations'));
        Http::assertNothingSent();
    }

    public function test_recommendations_are_included_when_enabled(): void
    {
        $user = User::factory()->create(['recommendations_enabled' => true]);
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        $this->trackShow($user, $show);

        Http::fake([
            'api.themoviedb.org/3/tv/1396/recommendations*' => Http::response([
                'results' => [
                    ['id' => 2, 'name' => 'Better Call Saul', 'first_air_date' => '2015-02-08', 'poster_path' => null, 'overview' => 'o', 'vote_average' => 8.5],
                ],
            ]),
        ]);

        $response = $this->actingAs($user)->get('/dashboard');

        $this->assertCount(1, $response->viewData('recommendations'));
    }

    public function test_dashboard_shows_how_many_more_episodes_are_waiting(): void
    {
        $user = User::factory()->create();
        $show = Show::factory()->create();
        $this->trackShow($user, $show);

        foreach ([1, 2, 3, 4] as $number) {
            Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => $number, 'air_date' => today()->subDays(10 - $number)]);
        }

        $this->actingAs($user)->get('/dashboard')->assertSee('+3 more');
    }

    public function test_orders_episodes_by_recent_watching_then_by_air_date(): void
    {
        $user = User::factory()->create();

        $this->showWithHistory($user, 'Unstarted Old', today()->subWeeks(3));
        $this->showWithHistory($user, 'Watched Long Ago', today()->subWeek(), now()->subMonth());
        $this->showWithHistory($user, 'Unstarted New', today()->subDay());
        $this->showWithHistory($user, 'Watched Recently', today()->subMonth(), now()->subHour());

        $this->assertSame(
            ['Watched Recently', 'Watched Long Ago', 'Unstarted New', 'Unstarted Old'],
            $this->episodeShelfTitles($user),
        );
    }

    public function test_episode_order_ties_are_broken_by_title(): void
    {
        $user = User::factory()->create();
        $watchedAt = now()->subDay();

        // The later title gets the newer episode, so air date can't be what
        // orders the two watched shows.
        $this->showWithHistory($user, 'Delta', today()->subWeek());
        $this->showWithHistory($user, 'Charlie', today()->subWeek());
        $this->showWithHistory($user, 'Bravo', today()->subDay(), $watchedAt);
        $this->showWithHistory($user, 'Alpha', today()->subWeek(), $watchedAt);

        $this->assertSame(['Alpha', 'Bravo', 'Charlie', 'Delta'], $this->episodeShelfTitles($user));
    }

    public function test_episode_order_ignores_unwatched_rows_and_other_users_watches(): void
    {
        $user = User::factory()->create();
        $this->showWithHistory($user, 'Newer Episode', today()->subDay());
        $show = $this->showWithHistory($user, 'Older Episode', today()->subWeek());

        $episode = $show->episodes()->sole();
        WatchStatus::factory()->create(['user_id' => $user->id, 'episode_id' => $episode->id, 'watched_at' => null]);
        WatchStatus::factory()->watched()->create(['user_id' => User::factory()->create()->id, 'episode_id' => $episode->id]);

        $this->assertSame(['Newer Episode', 'Older Episode'], $this->episodeShelfTitles($user));
    }

    public function test_dashboard_query_count_does_not_grow_with_more_shows(): void
    {
        $user = User::factory()->create(['recommendations_enabled' => false]);
        $this->showWithHistory($user, 'First', today()->subWeek(), now()->subDay());

        $countQueries = function () use ($user): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user->fresh())->get('/dashboard')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $withOneShow = $countQueries();

        $this->showWithHistory($user, 'Second', today()->subWeek(), now()->subDays(2));
        $this->showWithHistory($user, 'Third', today()->subWeek());

        $this->assertSame($withOneShow, $countQueries());
    }

    /**
     * Tracks a show with one unwatched episode, preceded by a watched one when
     * $watchedAt is given.
     */
    private function showWithHistory(User $user, string $title, CarbonInterface $airDate, ?CarbonInterface $watchedAt = null): Show
    {
        $show = Show::factory()->create(['title' => $title]);
        $this->trackShow($user, $show);

        if ($watchedAt !== null) {
            $seen = Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1, 'air_date' => $airDate->copy()->subWeek()]);
            WatchStatus::factory()->create(['user_id' => $user->id, 'episode_id' => $seen->id, 'watched_at' => $watchedAt]);
        }

        Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 2, 'air_date' => $airDate]);

        return $show;
    }

    /** @return list<string> */
    private function episodeShelfTitles(User $user): array
    {
        $response = $this->actingAs($user)->get('/dashboard')->assertOk();

        return $response->viewData('upNext')->pluck('show.title')->all();
    }

    public function test_dashboard_welcomes_a_user_who_tracks_nothing(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/dashboard')->assertSee('Nothing is being tracked yet');
    }
}
