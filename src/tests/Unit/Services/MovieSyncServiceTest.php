<?php

namespace Tests\Unit\Services;

use App\Models\Movie;
use App\Services\Movies\MovieSyncService;
use App\Services\Shows\TmdbClient;
use App\Services\TitleNotFoundException;
use App\Support\MediaType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesTmdb;
use Tests\TestCase;

class MovieSyncServiceTest extends TestCase
{
    use FakesTmdb;
    use RefreshDatabase;

    private MovieSyncService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(MovieSyncService::class);
    }

    public function test_store_creates_a_movie_from_tmdb(): void
    {
        $this->fakeTmdbMovie();

        $movie = $this->service->store('603');

        $this->assertSame('The Matrix', $movie->title);
        $this->assertSame('tt0133093', $movie->imdb_id);
        $this->assertSame('603', $movie->tmdb_id);
    }

    public function test_store_is_idempotent_for_the_same_external_id(): void
    {
        $this->fakeTmdbMovie();

        $first = $this->service->store('603');
        $second = $this->service->store('603');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Movie::query()->count());
    }

    public function test_store_throws_when_tmdb_has_no_match(): void
    {
        Http::fake(['api.themoviedb.org/3/movie/*' => Http::response(null, 404)]);

        $this->expectException(TitleNotFoundException::class);

        $this->service->store('missing');
    }

    public function test_refresh_metadata_updates_fields_from_tmdb(): void
    {
        $movie = Movie::factory()->create([
            'tmdb_id' => '603',
            'overview' => 'stale overview',
            'vote_average' => 1.0,
        ]);

        Http::fake([
            'api.themoviedb.org/3/movie/603*' => Http::response([
                'id' => 603,
                'title' => 'The Matrix',
                'overview' => 'fresh overview',
                'vote_average' => 8.7,
                'release_date' => '1999-03-31',
            ]),
        ]);

        $this->service->refreshMetadata($movie);

        $movie->refresh();
        $this->assertSame('fresh overview', $movie->overview);
        $this->assertSame(8.7, $movie->vote_average);
        $this->assertNotNull($movie->synced_at);
    }

    public function test_refresh_metadata_does_nothing_without_a_linked_tmdb_id(): void
    {
        $movie = Movie::factory()->create(['tmdb_id' => null]);

        Http::fake();

        $this->service->refreshMetadata($movie);

        Http::assertNothingSent();
    }

    public function test_refresh_metadata_does_nothing_when_the_tmdb_fetch_fails(): void
    {
        $movie = Movie::factory()->create(['tmdb_id' => '603', 'overview' => 'stale overview', 'synced_at' => null]);

        Http::fake(['api.themoviedb.org/3/movie/*' => Http::response(null, 404)]);

        $this->service->refreshMetadata($movie);

        $this->assertSame('stale overview', $movie->fresh()->overview);
        $this->assertNull($movie->fresh()->synced_at);
    }

    public function test_a_movie_is_due_near_its_release_without_a_date_or_when_stale(): void
    {
        $this->assertTrue($this->service->isDue(Movie::factory()->make(['release_date' => null, 'synced_at' => now()])));
        $this->assertTrue($this->service->isDue(Movie::factory()->make(['release_date' => today()->addDays(30), 'synced_at' => now()])));
        $this->assertTrue($this->service->isDue(Movie::factory()->make(['release_date' => today()->subDays(30), 'synced_at' => now()])));
        $this->assertTrue($this->service->isDue(Movie::factory()->make(['release_date' => '1999-03-31', 'synced_at' => now()->subDays(8)])));
        $this->assertTrue($this->service->isDue(Movie::factory()->make(['release_date' => '1999-03-31', 'synced_at' => null])));

        $this->assertFalse($this->service->isDue(Movie::factory()->make(['release_date' => '1999-03-31', 'synced_at' => now()->subDays(6)])));
        $this->assertFalse($this->service->isDue(Movie::factory()->make(['release_date' => today()->addDays(31), 'synced_at' => now()->subDay()])));
    }

    public function test_refresh_all_skips_movies_that_are_not_due_and_pools_the_rest(): void
    {
        $old = Movie::factory()->create(['tmdb_id' => '603', 'release_date' => '1999-03-31', 'synced_at' => now()->subDay()]);
        $soon = Movie::factory()->create(['tmdb_id' => '604', 'release_date' => today()->addWeek(), 'synced_at' => now()->subDay()]);
        $undated = Movie::factory()->create(['tmdb_id' => '605', 'release_date' => null, 'synced_at' => now()->subDay()]);

        Http::fake(['api.themoviedb.org/3/movie/*' => Http::response(['title' => 'Fresh title'])]);

        $counts = $this->service->refreshAll(Movie::query()->get());

        $this->assertSame(['skipped' => 1, 'refreshed' => 2, 'failed' => 0], $counts);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/movie/603'));
        $this->assertSame('Fresh title', $soon->fresh()->title);
        $this->assertSame('Fresh title', $undated->fresh()->title);
        $this->assertNotSame('Fresh title', $old->fresh()->title);
    }

    public function test_store_reuses_a_freshly_synced_catalog_row(): void
    {
        $movie = Movie::factory()->create(['tmdb_id' => '603', 'synced_at' => now()->subHour(), 'cast' => []]);

        Http::fake();

        $this->assertTrue($this->service->store('603')->is($movie));
        Http::assertNothingSent();
    }

    public function test_store_refetches_a_row_never_stored_with_cast(): void
    {
        Movie::factory()->create(['tmdb_id' => '603', 'title' => 'Old title', 'synced_at' => now(), 'cast' => null]);

        $this->fakeTmdbMovie();

        $this->assertSame('The Matrix', $this->service->store('603')->title);
    }

    public function test_store_reuses_the_cached_catalog_preview_payload(): void
    {
        $this->fakeTmdbMovie();

        app(TmdbClient::class)->cachedDetails(MediaType::Movie, '603');
        $this->service->store('603');

        Http::assertSentCount(1);
    }
}
