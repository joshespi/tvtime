<?php

namespace Tests\Unit\Services;

use App\Models\Episode;
use App\Models\Show;
use App\Services\Shows\ShowSyncService;
use App\Services\Shows\TmdbClient;
use App\Services\TitleNotFoundException;
use App\Support\MediaType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesTmdb;
use Tests\TestCase;

class ShowSyncServiceTest extends TestCase
{
    use FakesTmdb;
    use RefreshDatabase;

    private ShowSyncService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(ShowSyncService::class);
    }

    public function test_store_creates_a_show_and_its_episodes_from_tmdb(): void
    {
        $this->fakeTmdbShow();

        $show = $this->service->store('1396');

        $this->assertSame('Breaking Bad', $show->title);
        $this->assertSame('tt0903747', $show->imdb_id);
        $this->assertSame('1396', $show->tmdb_id);
        $this->assertDatabaseHas('episodes', ['show_id' => $show->id, 'season' => 1, 'episode_number' => 1, 'title' => 'Pilot']);
    }

    public function test_store_is_idempotent_for_the_same_external_id(): void
    {
        $this->fakeTmdbShow();

        $first = $this->service->store('1396');
        $second = $this->service->store('1396');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Show::query()->count());
    }

    public function test_store_throws_when_tmdb_has_no_match(): void
    {
        Http::fake(['api.themoviedb.org/3/tv/*' => Http::response(null, 404)]);

        $this->expectException(TitleNotFoundException::class);

        $this->service->store('missing');
    }

    public function test_refresh_episodes_refetches_from_tmdb(): void
    {
        $show = Show::factory()->create(['tmdb_id' => '1396']);

        $this->fakeTmdbShow();

        $this->service->refreshEpisodes($show);

        $this->assertDatabaseHas('episodes', ['show_id' => $show->id, 'season' => 1, 'episode_number' => 1]);
        $this->assertNotNull($show->fresh()->synced_at);
    }

    public function test_refresh_episodes_does_nothing_without_a_linked_tmdb_id(): void
    {
        $show = Show::factory()->create(['tmdb_id' => null]);

        Http::fake();

        $this->service->refreshEpisodes($show);

        Http::assertNothingSent();
    }

    public function test_refresh_episodes_skips_when_the_tmdb_fetch_fails(): void
    {
        $show = Show::factory()->create(['tmdb_id' => '1396', 'synced_at' => null]);

        Http::fake(['api.themoviedb.org/3/tv/*' => Http::response(null, 404)]);

        $this->service->refreshEpisodes($show);

        $this->assertNull($show->fresh()->synced_at);
    }

    public function test_refresh_only_fetches_from_the_highest_stored_season(): void
    {
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1]);
        Episode::factory()->create(['show_id' => $show->id, 'season' => 3, 'episode_number' => 1]);

        $this->fakeTmdbShow(seasons: 3);

        $this->service->refreshEpisodes($show);

        // Details and season 3 in one request; seasons 1–2 are never asked for.
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['append_to_response'] === 'external_ids,season/3');
        $this->assertDatabaseHas('episodes', ['show_id' => $show->id, 'season' => 3, 'tmdb_id' => '1003']);
    }

    public function test_refresh_picks_up_a_new_season(): void
    {
        $show = Show::factory()->create(['tmdb_id' => '1396']);
        Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1]);

        $this->fakeTmdbShow(seasons: 2);

        $this->service->refreshEpisodes($show);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['append_to_response'] === 'season/2');
        $this->assertDatabaseHas('episodes', ['show_id' => $show->id, 'season' => 2, 'episode_number' => 1]);
    }

    public function test_refresh_all_skips_an_ended_show_synced_after_its_last_episode(): void
    {
        $ended = Show::factory()->create(['tmdb_id' => '1396', 'status' => 'Ended', 'synced_at' => now()->subDays(3)]);
        Episode::factory()->create(['show_id' => $ended->id, 'season' => 1, 'air_date' => today()->subYear()]);

        Http::fake();

        $counts = $this->service->refreshAll(new Collection([$ended]));

        Http::assertNothingSent();
        $this->assertSame(['skipped' => 1, 'refreshed' => 0, 'failed' => 0], $counts);
    }

    public function test_refresh_all_still_refreshes_shows_that_are_not_settled(): void
    {
        // Ended, but its finale aired after the last sync.
        $finale = Show::factory()->create(['tmdb_id' => '1396', 'status' => 'Ended', 'synced_at' => now()->subDays(3)]);
        Episode::factory()->create(['show_id' => $finale->id, 'season' => 1, 'air_date' => today()->subDay()]);
        // Ended and synced since, but not for over a month.
        $overdue = Show::factory()->create(['tmdb_id' => '2', 'status' => 'Canceled', 'synced_at' => now()->subDays(31)]);
        Episode::factory()->create(['show_id' => $overdue->id, 'season' => 1, 'air_date' => today()->subYears(2)]);
        // Still running.
        $running = Show::factory()->create(['tmdb_id' => '3', 'status' => 'Returning Series', 'synced_at' => now()->subDay()]);
        Episode::factory()->create(['show_id' => $running->id, 'season' => 1, 'air_date' => today()->subYear()]);

        Http::fake(['api.themoviedb.org/3/tv/*' => Http::response(['name' => 'A Show', 'number_of_seasons' => 1, ...$this->fakeSeasons(1)])]);

        $counts = $this->service->refreshAll(Show::query()->get());

        Http::assertSentCount(3);
        $this->assertSame(['skipped' => 0, 'refreshed' => 3, 'failed' => 0], $counts);
    }

    public function test_store_reuses_a_freshly_synced_catalog_row(): void
    {
        $show = Show::factory()->create(['tmdb_id' => '1396', 'synced_at' => now()->subHour(), 'cast' => []]);

        Http::fake();

        $this->assertTrue($this->service->store('1396')->is($show));
        Http::assertNothingSent();
    }

    public function test_store_refetches_a_stale_catalog_row(): void
    {
        Show::factory()->create(['tmdb_id' => '1396', 'title' => 'Old title', 'synced_at' => now()->subDays(2), 'cast' => []]);

        $this->fakeTmdbShow();

        $this->assertSame('Breaking Bad', $this->service->store('1396')->title);
    }

    public function test_store_reuses_the_cached_catalog_preview_payload(): void
    {
        $this->fakeTmdbShow(seasons: 2);

        app(TmdbClient::class)->cachedDetails(MediaType::Show, '1396');
        Http::assertSentCount(1);

        $this->service->store('1396');

        // Only the seasons request: the details came from the preview's cache entry.
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['append_to_response'] === 'season/1,season/2');
    }
}
