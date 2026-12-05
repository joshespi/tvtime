<?php

namespace App\Services\Movies;

use App\Models\Movie;
use App\Services\Concerns\MapsTmdbMetadata;
use App\Services\Shows\TmdbClient;
use App\Services\TitleNotFoundException;
use App\Support\MediaType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class MovieSyncService
{
    use MapsTmdbMetadata;

    /** Days either side of its release date that a movie is refreshed daily — dates and status still shift then. */
    private const RELEASE_WINDOW_DAYS = 30;

    /** Outside that window, how old synced_at gets before the movie is refreshed anyway. */
    private const STALE_AFTER_DAYS = 7;

    public function __construct(private readonly TmdbClient $tmdb) {}

    /**
     * The catalog row for a movie being tracked — reused as-is when synced
     * within the last day, otherwise built from cachedDetails(). See
     * ShowSyncService::store().
     */
    public function store(string $externalId): Movie
    {
        $existing = Movie::query()->where('tmdb_id', $externalId)->first();

        if ($existing && $this->isFresh($existing)) {
            return $existing;
        }

        $movie = $this->tmdb->cachedDetails(MediaType::Movie, $externalId, strict: true);

        if (! $movie) {
            throw TitleNotFoundException::for('movie', $externalId);
        }

        return Movie::updateOrCreate(['tmdb_id' => $externalId], [
            ...$this->storeAttributes($movie),
            'release_date' => $movie['date'] ?? null,
        ]);
    }

    /** Re-fetch metadata for one movie already in the catalog, due or not. */
    public function refreshMetadata(Movie $movie): void
    {
        $this->refreshMany(new Collection([$movie]));
    }

    /**
     * The daily refresh: only movies that are due (see isDue()), fetched in
     * pooled batches.
     *
     * @param  Collection<int, Movie>  $movies
     * @return array{refreshed: int, skipped: int, failed: int}
     */
    public function refreshAll(Collection $movies): array
    {
        $due = $movies->filter(fn (Movie $movie) => $this->isDue($movie));

        return ['skipped' => $movies->count() - $due->count(), ...$this->refreshMany($due)];
    }

    /**
     * Whether the daily job should re-fetch this movie: no release date yet,
     * a release within RELEASE_WINDOW_DAYS either way, or a sync older than
     * STALE_AFTER_DAYS. A decade-old film's metadata barely moves, so it's
     * picked up weekly instead of daily.
     */
    public function isDue(Movie $movie): bool
    {
        if ($movie->release_date === null || $movie->synced_at === null) {
            return true;
        }

        if (abs(today()->diffInDays($movie->release_date, false)) <= self::RELEASE_WINDOW_DAYS) {
            return true;
        }

        return $movie->synced_at->lt(now()->subDays(self::STALE_AFTER_DAYS));
    }

    /**
     * @param  Collection<int, Movie>  $movies
     * @return array{refreshed: int, failed: int}
     */
    private function refreshMany(Collection $movies): array
    {
        $movies = $movies->filter(fn (Movie $movie) => (bool) $movie->tmdb_id)->values();

        if ($movies->isEmpty()) {
            return ['refreshed' => 0, 'failed' => 0];
        }

        // Cast/trailer barely change once a title's out, so the refresh skips
        // that part of the payload — only store() asks for it.
        $results = $this->tmdb->movies($movies->map(fn (Movie $movie) => (string) $movie->tmdb_id)->all());

        $refreshed = 0;

        foreach ($movies as $movie) {
            $details = $results[(string) $movie->tmdb_id] ?? null;

            if ($details === null) {
                Log::warning('Skipping movie metadata refresh, TMDB fetch failed', ['movie_id' => $movie->id]);

                continue;
            }

            try {
                $movie->update([
                    ...$this->refreshAttributes($details, $movie),
                    'release_date' => $details['date'] ?? $movie->release_date,
                ]);

                $refreshed++;
            } catch (Throwable $e) {
                Log::error('Failed to refresh metadata for movie', ['movie_id' => $movie->id, 'message' => $e->getMessage()]);
            }
        }

        return ['refreshed' => $refreshed, 'failed' => $movies->count() - $refreshed];
    }

    /** Synced recently enough, with the full first-track payload (cast is NULL until a store() has run). */
    private function isFresh(Movie $movie): bool
    {
        return $movie->synced_at?->gt(now()->subDay()) === true
            && $movie->getRawOriginal('cast') !== null;
    }
}
