<?php

namespace Tests\Unit\Services;

use App\Services\Shows\TmdbClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TmdbClientTest extends TestCase
{
    private TmdbClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new TmdbClient;
    }

    public function test_show_maps_the_tmdb_response(): void
    {
        Http::fake([
            'api.themoviedb.org/3/tv/1396*' => Http::response([
                'id' => 1396,
                'name' => 'Breaking Bad',
                'poster_path' => '/poster.jpg',
                'number_of_seasons' => 5,
                'overview' => 'A chemistry teacher...',
                'status' => 'Ended',
                'vote_average' => 8.9,
                'genres' => [['name' => 'Drama'], ['name' => 'Crime']],
                'first_air_date' => '2008-01-20',
                'external_ids' => ['imdb_id' => 'tt0903747'],
                'credits' => [
                    'cast' => [
                        ['name' => 'Bryan Cranston', 'character' => 'Walter White', 'profile_path' => '/cranston.jpg'],
                    ],
                ],
                'videos' => [
                    'results' => [
                        ['site' => 'YouTube', 'type' => 'Trailer', 'official' => true, 'key' => 'abc123'],
                    ],
                ],
            ]),
        ]);

        $show = $this->client->show('1396');

        $this->assertSame([
            'id' => '1396',
            'title' => 'Breaking Bad',
            'poster_path' => '/poster.jpg',
            'number_of_seasons' => 5,
            'overview' => 'A chemistry teacher...',
            'status' => 'Ended',
            'vote_average' => 8.9,
            'genres' => ['Drama', 'Crime'],
            'date' => '2008-01-20',
            'imdb_id' => 'tt0903747',
            'cast' => [
                // No person id in the credits above, so there's nothing to look
                // an IMDB id up by — the member still maps, with imdb_id null.
                ['name' => 'Bryan Cranston', 'character' => 'Walter White', 'profile_path' => '/cranston.jpg', 'imdb_id' => null],
            ],
            'trailer_key' => 'abc123',
        ], $show);
    }

    public function test_show_imdb_id_is_null_when_external_ids_are_missing_or_empty(): void
    {
        Http::fake([
            'api.themoviedb.org/3/tv/1*' => Http::response(['id' => 1, 'name' => 'A', 'overview' => '', 'first_air_date' => '']),
            'api.themoviedb.org/3/tv/2*' => Http::response(['id' => 2, 'name' => 'B', 'overview' => '', 'first_air_date' => '', 'external_ids' => ['imdb_id' => '']]),
        ]);

        $this->assertNull($this->client->show('1', append: [])['imdb_id']);
        $this->assertNull($this->client->show('2')['imdb_id']);
    }

    public function test_show_returns_null_when_the_request_fails(): void
    {
        Http::fake([
            'api.themoviedb.org/3/tv/*' => Http::response(null, 404),
        ]);

        $this->assertNull($this->client->show('missing'));
    }

    public function test_show_returns_null_on_connection_exception(): void
    {
        Http::fake(function () {
            throw new ConnectionException('timed out');
        });

        $this->assertNull($this->client->show('1396'));
    }

    public function test_search_multi_keeps_only_shows_and_movies(): void
    {
        Http::fake([
            'api.themoviedb.org/3/search/multi*' => Http::response([
                'results' => [
                    ['media_type' => 'tv', 'id' => 1, 'name' => 'A Show', 'first_air_date' => '2020-01-01', 'poster_path' => '/a.jpg', 'overview' => 'o1', 'vote_average' => 7.5],
                    ['media_type' => 'movie', 'id' => 2, 'title' => 'A Movie', 'release_date' => '2021-01-01', 'poster_path' => '/b.jpg', 'overview' => 'o2', 'vote_average' => 6.1],
                    ['media_type' => 'person', 'id' => 3, 'name' => 'Someone'],
                ],
            ]),
        ]);

        $results = $this->client->searchMulti('query');

        $this->assertCount(2, $results);
        $this->assertSame('show', $results[0]['type']);
        $this->assertSame('1', $results[0]['id']);
        $this->assertSame('A Show', $results[0]['title']);
        $this->assertSame('2020-01-01', $results[0]['date']);
        $this->assertSame('movie', $results[1]['type']);
        $this->assertSame('A Movie', $results[1]['title']);
        $this->assertSame('2021-01-01', $results[1]['date']);
    }

    public function test_search_multi_returns_null_when_the_request_fails(): void
    {
        Http::fake([
            'api.themoviedb.org/3/search/multi*' => Http::response(null, 500),
        ]);

        $this->assertNull($this->client->searchMulti('query'));
    }

    public function test_movie_maps_the_tmdb_response(): void
    {
        Http::fake([
            'api.themoviedb.org/3/movie/603*' => Http::response([
                'id' => 603,
                'title' => 'The Matrix',
                'poster_path' => '/matrix.jpg',
                'overview' => 'A hacker...',
                'status' => 'Released',
                'vote_average' => 8.7,
                'genres' => [['name' => 'Action']],
                'release_date' => '1999-03-31',
                'imdb_id' => 'tt0133093',
                'credits' => [
                    'cast' => [
                        ['name' => 'Keanu Reeves', 'character' => 'Neo', 'profile_path' => '/reeves.jpg'],
                    ],
                ],
                'videos' => [
                    'results' => [
                        ['site' => 'YouTube', 'type' => 'Trailer', 'official' => true, 'key' => 'xyz789'],
                    ],
                ],
            ]),
        ]);

        $movie = $this->client->movie('603');

        $this->assertSame([
            'id' => '603',
            'title' => 'The Matrix',
            'poster_path' => '/matrix.jpg',
            'overview' => 'A hacker...',
            'status' => 'Released',
            'vote_average' => 8.7,
            'genres' => ['Action'],
            'date' => '1999-03-31',
            'imdb_id' => 'tt0133093',
            'cast' => [
                ['name' => 'Keanu Reeves', 'character' => 'Neo', 'profile_path' => '/reeves.jpg', 'imdb_id' => null],
            ],
            'trailer_key' => 'xyz789',
        ], $movie);
    }

    public function test_cast_members_with_a_person_id_get_their_imdb_id_resolved(): void
    {
        Http::fake([
            'api.themoviedb.org/3/person/288/external_ids*' => Http::response(['imdb_id' => 'nm0000288']),
            // Not every TMDB person has an IMDB id; an empty one maps to null
            // rather than the empty string.
            'api.themoviedb.org/3/person/999/external_ids*' => Http::response(['imdb_id' => '']),
            'api.themoviedb.org/3/movie/603*' => Http::response([
                'id' => 603,
                'title' => 'The Matrix',
                'overview' => 'A hacker...',
                'release_date' => '1999-03-31',
                'credits' => [
                    'cast' => [
                        ['id' => 288, 'name' => 'Keanu Reeves', 'character' => 'Neo', 'profile_path' => '/reeves.jpg'],
                        ['id' => 999, 'name' => 'Extra', 'character' => 'Extra', 'profile_path' => null],
                    ],
                ],
            ]),
        ]);

        $cast = $this->client->movie('603')['cast'];

        $this->assertSame('nm0000288', $cast[0]['imdb_id']);
        $this->assertNull($cast[1]['imdb_id']);
    }

    public function test_map_trailer_prefers_official_trailer_over_others(): void
    {
        Http::fake([
            'api.themoviedb.org/3/movie/603*' => Http::response([
                'id' => 603,
                'title' => 'The Matrix',
                'overview' => 'A hacker...',
                'release_date' => '1999-03-31',
                'genres' => [],
                'videos' => [
                    'results' => [
                        ['site' => 'YouTube', 'type' => 'Teaser', 'official' => true, 'key' => 'teaser'],
                        ['site' => 'YouTube', 'type' => 'Trailer', 'official' => false, 'key' => 'unofficial-trailer'],
                        ['site' => 'YouTube', 'type' => 'Trailer', 'official' => true, 'key' => 'official-trailer'],
                    ],
                ],
            ]),
        ]);

        $movie = $this->client->movie('603');

        $this->assertSame('official-trailer', $movie['trailer_key']);
    }

    public function test_movie_returns_null_when_the_request_fails(): void
    {
        Http::fake([
            'api.themoviedb.org/3/movie/*' => Http::response(null, 404),
        ]);

        $this->assertNull($this->client->movie('missing'));
    }

    public function test_episodes_folds_every_season_into_one_request(): void
    {
        $this->fakeShowEndpoint();

        $episodes = $this->client->episodes('1396', 2);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/tv/1396?')
            && $request['append_to_response'] === 'season/1,season/2');
        $this->assertCount(2, $episodes);
        $this->assertSame(['season' => 1, 'episode_number' => 1, 'title' => 'S1E1', 'air_date' => '2008-01-20', 'external_id' => '1001'], $episodes[0]);
        $this->assertSame(2, $episodes[1]['season']);
    }

    public function test_episodes_chunks_seasons_beyond_the_append_to_response_limit(): void
    {
        $this->fakeShowEndpoint();

        $episodes = $this->client->episodes('1396', 25);

        Http::assertSentCount(2);
        $appends = collect(Http::recorded())->map(fn (array $pair) => explode(',', $pair[0]['append_to_response']));
        $this->assertSame([20, 5], $appends->map(fn (array $seasons) => count($seasons))->sort()->reverse()->values()->all());
        $this->assertSame(range(1, 25), collect($episodes)->pluck('season')->all());
    }

    public function test_episodes_starts_at_the_given_season(): void
    {
        $this->fakeShowEndpoint();

        $episodes = $this->client->episodes('1396', 5, fromSeason: 4);

        Http::assertSent(fn (Request $request) => $request['append_to_response'] === 'season/4,season/5');
        $this->assertSame([4, 5], collect($episodes)->pluck('season')->all());
    }

    public function test_episodes_returns_empty_array_for_a_show_with_no_seasons(): void
    {
        Http::fake();

        $this->assertSame([], $this->client->episodes('1396', 0));
        Http::assertNothingSent();
    }

    public function test_episodes_skips_seasons_missing_from_the_response(): void
    {
        Http::fake([
            'api.themoviedb.org/3/tv/1396*' => Http::response([
                'season/2' => ['episodes' => [['episode_number' => 1, 'name' => 'Seven Thirty-Seven', 'air_date' => '2009-03-08', 'id' => 222]]],
            ]),
        ]);

        $episodes = $this->client->episodes('1396', 2);

        $this->assertCount(1, $episodes);
        $this->assertSame(2, $episodes[0]['season']);
    }

    public function test_episodes_skips_a_failed_request(): void
    {
        Http::fake(['api.themoviedb.org/3/tv/1396*' => Http::response(null, 500)]);

        $this->assertSame([], $this->client->episodes('1396', 2));
    }

    public function test_episodes_looks_up_season_count_when_not_provided(): void
    {
        $this->fakeShowEndpoint(seasons: 1);

        $episodes = $this->client->episodes('1396');

        $this->assertCount(1, $episodes);
    }

    public function test_refresh_shows_folds_details_and_the_highest_stored_season_into_one_request(): void
    {
        $this->fakeShowEndpoint(seasons: 3);

        $results = $this->client->refreshShows(['1396' => 3]);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['append_to_response'] === 'external_ids,season/3');
        $this->assertSame('Show 1396', $results['1396']['details']['title']);
        $this->assertSame([3], collect($results['1396']['episodes'])->pluck('season')->all());
    }

    public function test_refresh_shows_fetches_seasons_added_since_the_last_sync(): void
    {
        $this->fakeShowEndpoint(seasons: 5);

        $results = $this->client->refreshShows(['1396' => 3]);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['append_to_response'] === 'season/4,season/5');
        $this->assertSame([3, 4, 5], collect($results['1396']['episodes'])->pluck('season')->all());
    }

    public function test_refresh_shows_fetches_every_season_for_a_show_with_none_stored(): void
    {
        $this->fakeShowEndpoint(seasons: 2);

        $results = $this->client->refreshShows(['1396' => 0]);

        Http::assertSent(fn (Request $request) => $request['append_to_response'] === 'external_ids');
        Http::assertSent(fn (Request $request) => $request['append_to_response'] === 'season/1,season/2');
        $this->assertSame([1, 2], collect($results['1396']['episodes'])->pluck('season')->all());
    }

    public function test_refresh_shows_pools_every_show_and_reports_failures_as_null(): void
    {
        $this->fakeShowEndpoint(seasons: 1, failing: ['13']);

        $ids = array_map('strval', range(1, 13));
        $results = $this->client->refreshShows(array_fill_keys($ids, 1));

        // One request per show, nothing per season — 13 shows span two pool batches.
        Http::assertSentCount(13);
        $this->assertNull($results['13']);
        $this->assertSame('Show 12', $results['12']['details']['title']);
        $this->assertCount(13, $results);
    }

    public function test_movies_fetches_each_movie_once_without_cast_or_trailer_and_nulls_failures(): void
    {
        Http::fake([
            'api.themoviedb.org/3/movie/404*' => Http::response(null, 404),
            'api.themoviedb.org/3/movie/*' => fn (Request $request) => Http::response([
                'id' => (int) basename(parse_url($request->url(), PHP_URL_PATH)),
                'title' => 'A Movie',
                'release_date' => '1999-03-31',
            ]),
        ]);

        $results = $this->client->movies(['603', '604', '404']);

        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $request) => isset($request['append_to_response']));
        $this->assertSame('604', $results['604']['id']);
        $this->assertSame('1999-03-31', $results['603']['date']);
        $this->assertNull($results['404']);
    }

    /**
     * /tv/{id} answering like TMDB: the show's details plus whichever
     * `season/N` sections were asked for (up to $seasons), one episode each.
     *
     * @param  array<int, string>  $failing  Show ids that answer 500.
     */
    private function fakeShowEndpoint(int $seasons = 25, array $failing = []): void
    {
        Http::fake(['api.themoviedb.org/3/tv/*' => function (Request $request) use ($seasons, $failing) {
            $id = basename(parse_url($request->url(), PHP_URL_PATH));

            if (in_array($id, $failing, true)) {
                return Http::response(null, 500);
            }

            $payload = ['id' => (int) $id, 'name' => "Show {$id}", 'number_of_seasons' => $seasons, 'first_air_date' => '2008-01-20'];

            foreach (explode(',', $request['append_to_response'] ?? '') as $section) {
                if (preg_match('#^season/(\d+)$#', $section, $match) && (int) $match[1] <= $seasons) {
                    $payload[$section] = ['episodes' => [
                        ['episode_number' => 1, 'name' => "S{$match[1]}E1", 'air_date' => '2008-01-20', 'id' => 1000 + (int) $match[1]],
                    ]];
                }
            }

            return Http::response($payload);
        }]);
    }
}
