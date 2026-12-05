<?php

namespace App\Services\Shows;

use App\Models\Episode;
use App\Models\Show;
use App\Services\Concerns\MapsTmdbMetadata;
use App\Services\TitleNotFoundException;
use App\Support\MediaType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class ShowSyncService
{
    use MapsTmdbMetadata;

    /** TMDB statuses after which a show gets no new episodes (TMDB spells it "Canceled"; the other is cheap insurance). */
    private const FINISHED_STATUSES = ['Ended', 'Canceled', 'Cancelled'];

    /**
     * How often a settled show (see isSettled()) is re-checked anyway, so a
     * revival or a late metadata fix still lands eventually.
     */
    private const SETTLED_RECHECK_DAYS = 30;

    public function __construct(private readonly TmdbClient $tmdb) {}

    /**
     * The catalog row for a show being tracked. One synced within the last
     * day is used as-is — the daily job keeps tracked shows current — and the
     * details otherwise come through cachedDetails(), so tracking straight
     * from a catalog preview doesn't fetch the same payload twice.
     */
    public function store(string $externalId): Show
    {
        $existing = Show::query()->where('tmdb_id', $externalId)->first();

        if ($existing && $this->isFresh($existing)) {
            return $existing;
        }

        $show = $this->tmdb->cachedDetails(MediaType::Show, $externalId, strict: true);

        if (! $show) {
            throw TitleNotFoundException::for('show', $externalId);
        }

        $record = Show::updateOrCreate(['tmdb_id' => $externalId], [
            ...$this->storeAttributes($show),
            'first_air_date' => $show['date'] ?? null,
        ]);

        $this->syncEpisodes($record, $this->tmdb->episodes($externalId, $show['number_of_seasons'] ?? null));

        return $record;
    }

    /** Re-fetch one show already in the catalog, settled or not. */
    public function refreshEpisodes(Show $show): void
    {
        $this->refreshMany(new Collection([$show]));
    }

    /**
     * The daily refresh: every show that can still change, fetched in pooled
     * batches. Settled shows (see isSettled()) are skipped.
     *
     * @param  Collection<int, Show>  $shows
     * @return array{refreshed: int, skipped: int, failed: int}
     */
    public function refreshAll(Collection $shows): array
    {
        $this->loadEpisodeAggregates($shows);

        $due = $shows->reject(fn (Show $show) => $this->isSettled($show));

        return ['skipped' => $shows->count() - $due->count(), ...$this->refreshMany($due)];
    }

    /**
     * Ended or canceled, and synced at least once after its last episode
     * aired — nothing left to fetch until the monthly recheck. A show with no
     * episodes stored can't be judged, so it keeps refreshing.
     */
    public function isSettled(Show $show): bool
    {
        $this->loadEpisodeAggregates(new Collection([$show]));

        $lastAired = $show->episodes_max_air_date;

        return in_array($show->status, self::FINISHED_STATUSES, true)
            && $show->synced_at !== null
            && $lastAired !== null
            && $show->synced_at->toDateString() > substr((string) $lastAired, 0, 10)
            && $show->synced_at->gt(now()->subDays(self::SETTLED_RECHECK_DAYS));
    }

    /**
     * @param  Collection<int, Show>  $shows
     * @return array{refreshed: int, failed: int}
     */
    private function refreshMany(Collection $shows): array
    {
        $shows = $shows->filter(fn (Show $show) => (bool) $show->tmdb_id)->values();

        if ($shows->isEmpty()) {
            return ['refreshed' => 0, 'failed' => 0];
        }

        $this->loadEpisodeAggregates($shows);

        // Only the highest stored season onward: earlier seasons are done
        // once a later one exists. Cast/trailer are skipped too — they barely
        // change once a title's out. external_ids still comes along, which
        // fills in imdb_id for shows tracked before it existed.
        $results = $this->tmdb->refreshShows(
            $shows->mapWithKeys(fn (Show $show) => [(string) $show->tmdb_id => (int) $show->episodes_max_season])->all()
        );

        $refreshed = 0;

        foreach ($shows as $show) {
            $result = $results[(string) $show->tmdb_id] ?? null;

            if ($result === null) {
                Log::warning('Skipping episode sync, TMDB fetch failed', ['show_id' => $show->id]);

                continue;
            }

            try {
                $this->syncEpisodes($show, $result['episodes']);

                $show->update([
                    ...$this->refreshAttributes($result['details'], $show),
                    'first_air_date' => $result['details']['date'] ?? $show->first_air_date,
                ]);

                $refreshed++;
            } catch (Throwable $e) {
                Log::error('Failed to refresh episodes for show', ['show_id' => $show->id, 'message' => $e->getMessage()]);
            }
        }

        return ['refreshed' => $refreshed, 'failed' => $shows->count() - $refreshed];
    }

    /** Synced recently enough, with the full first-track payload (cast is NULL until a store() has run). */
    private function isFresh(Show $show): bool
    {
        return $show->synced_at?->gt(now()->subDay()) === true
            && $show->getRawOriginal('cast') !== null;
    }

    /** episodes_max_season / episodes_max_air_date, loaded once for the shows missing them. */
    private function loadEpisodeAggregates(Collection $shows): void
    {
        $missing = $shows->reject(fn (Show $show) => array_key_exists('episodes_max_season', $show->getAttributes()));

        if ($missing->isNotEmpty()) {
            $missing->loadMax('episodes', 'season')->loadMax('episodes', 'air_date');
        }
    }

    /**
     * @param  array<int, array{season: int, episode_number: int, title: ?string, air_date: ?string, external_id: ?string}>  $episodes
     */
    private function syncEpisodes(Show $show, array $episodes): void
    {
        if ($episodes === []) {
            return;
        }

        // toBase(): Eloquent's upsert() adds updated_at to the update columns,
        // which changes on every run and so forces MariaDB to rewrite every
        // episode of every show daily. Without it an unchanged row is skipped;
        // updated_at just keeps its insert time, and nothing reads it.
        $now = now();

        Episode::query()->toBase()->upsert(
            array_map(fn (array $episode) => [
                'show_id' => $show->id,
                'season' => $episode['season'],
                'episode_number' => $episode['episode_number'],
                'title' => $episode['title'],
                'air_date' => $episode['air_date'],
                'tmdb_id' => $episode['external_id'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $episodes),
            ['show_id', 'season', 'episode_number'],
            ['title', 'air_date', 'tmdb_id'],
        );
    }
}
