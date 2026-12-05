<?php

namespace App\Services\Shows;

use App\Support\MediaType;
use App\Support\TmdbImage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TmdbClient
{
    /** How many cast members to keep off a show/movie's credits — TMDB returns the full cast, ordered by billing. */
    private const CAST_LIMIT = 10;

    /**
     * Ceiling on how many seasons episodes() will fan out to in one Http::pool()
     * call. number_of_seasons comes straight from TMDB, so this is a defensive
     * cap rather than a real-world limit — the longest current shows (soaps,
     * long-running late-night) top out well under this.
     */
    private const MAX_SEASONS_PER_FETCH = 75;

    /**
     * TMDB caps `append_to_response` at 20 entries, so seasons folded into a
     * /tv/{id} request go out in chunks of this many.
     */
    private const MAX_APPEND = 20;

    /**
     * How many titles the bulk refreshes (refreshShows()/movies()) send at once.
     * Concurrent, but bounded — a whole tracked library fired at once would
     * trip TMDB's rate limit (roughly 50 requests/second per IP).
     */
    private const POOL_SIZE = 10;

    /**
     * TMDB `append_to_response` sections a full show/movie detail fetch pulls in
     * beyond the base payload. Cast/trailer data barely changes once a title's
     * released, so the daily refresh jobs (which already re-fetch show()/movie()
     * for episode/status freshness) pass [] instead — only an initial store()
     * or an on-demand catalog preview needs the full set.
     */
    private const DETAIL_APPEND = ['credits', 'videos'];

    /**
     * Shape version of what show()/movie() return. Callers that cache those
     * payloads put it in their key, so bump it when a mapper gains a field —
     * otherwise entries cached before the deploy keep serving without it.
     * v3: first_air_date/release_date became the normalised `date` key.
     */
    private const PAYLOAD_VERSION = 3;

    /** How long a cachedDetails() payload is reused before re-hitting TMDB. */
    private const DETAIL_CACHE_TTL_HOURS = 6;

    private string $baseUrl;

    private string $key;

    /**
     * IMDB ids already resolved this request/command run, keyed by TMDB person
     * id (null for none or a failed lookup) — the layer in front of the app
     * cache in fetchImdbIds(). Only shared across callers because TmdbClient is
     * bound as a singleton in AppServiceProvider.
     */
    private array $imdbIdCache = [];

    public function __construct()
    {
        $this->baseUrl = config('services.tmdb.base_url');
        $this->key = (string) config('services.tmdb.key');
    }

    /**
     * @param  array<int, string>  $append  Which DETAIL_APPEND sections to request; pass [] to skip them.
     *                                      `external_ids` (the IMDB id) is always added: it costs no follow-up
     *                                      request, and a movie's is already in its base payload.
     * @param  bool  $strict  Throw TmdbUnavailableException on an outage instead of returning null, so "TMDB is down" can be told apart from "no such title".
     */
    public function show(string $id, array $append = self::DETAIL_APPEND, bool $strict = false): ?array
    {
        $data = $this->detail(MediaType::Show, $id, [...$append, 'external_ids'], $strict);

        return $data === null ? null : $this->mapShow($data);
    }

    /** @param  array<int, string>  $append  See show()'s docblock — same rationale applies to movies. */
    public function movie(string $id, array $append = self::DETAIL_APPEND, bool $strict = false): ?array
    {
        $data = $this->detail(MediaType::Movie, $id, $append, $strict);

        return $data === null ? null : $this->mapMovie($data);
    }

    /**
     * movie() for many ids at once, for the daily refresh: concurrent in
     * batches of POOL_SIZE rather than one request after another.
     *
     * @param  array<int, string>  $ids
     * @param  array<int, string>  $append
     * @return array<string, ?array> movie() payloads keyed by id; null where the fetch failed.
     */
    public function movies(array $ids, array $append = []): array
    {
        $results = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::POOL_SIZE) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $id) => $this->pooledClient($pool, $id)->get("/movie/{$id}", $this->params($append)),
                $chunk,
            ));

            foreach ($chunk as $id) {
                $data = $this->pooledJson($responses[$id] ?? null, 'TMDB movie lookup failed', ['id' => $id]);
                $results[$id] = $data === null ? null : $this->mapMovie($data);
            }
        }

        return $results;
    }

    /**
     * The daily show refresh in as few requests as TMDB allows: one
     * /tv/{id} per show with the highest season already stored folded in via
     * append_to_response, sent concurrently in batches of POOL_SIZE. Seasons
     * below that one are skipped — their episodes don't change once a later
     * season exists. Only a show that gained seasons since the last sync needs
     * a follow-up request (see episodes()).
     *
     * @param  array<string, int>  $fromSeasons  TMDB id => highest season stored locally (0 for none yet).
     * @return array<string, ?array{details: array, episodes: array<int, array{season: int, episode_number: int, title: ?string, air_date: ?string, external_id: string}>}> Keyed by id; null where the detail fetch failed.
     */
    public function refreshShows(array $fromSeasons): array
    {
        $results = [];

        foreach (array_chunk($fromSeasons, self::POOL_SIZE, preserve_keys: true) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => collect($chunk)
                ->map(fn (int $from, string|int $id) => $this->pooledClient($pool, (string) $id)->get(
                    "/tv/{$id}",
                    $this->params(['external_ids', ...($from > 0 ? ["season/{$from}"] : [])]),
                ))
                ->values()
                ->all());

            foreach ($chunk as $id => $from) {
                $id = (string) $id;
                $data = $this->pooledJson($responses[$id] ?? null, 'TMDB show lookup failed', ['id' => $id]);

                if ($data === null) {
                    $results[$id] = null;

                    continue;
                }

                $details = $this->mapShow($data);
                $seasons = (int) $details['number_of_seasons'];
                $episodes = $from > 0 ? $this->seasonEpisodes($id, $from, $data) : [];

                // New seasons since the last sync — rare, so one more request
                // for just this show rather than speculatively asking for
                // seasons that may not exist on every show.
                if ($seasons > $from) {
                    $episodes = [...$episodes, ...$this->episodes($id, $seasons, $from + 1)];
                }

                $results[$id] = ['details' => $details, 'episodes' => $episodes];
            }
        }

        return $results;
    }

    /** @return array<string, mixed> */
    private function mapShow(array $data): array
    {
        return [
            'id' => (string) ($data['id'] ?? ''),
            'title' => $data['name'] ?? '',
            'poster_path' => $data['poster_path'] ?? null,
            'number_of_seasons' => $data['number_of_seasons'] ?? 0,
            'overview' => ($data['overview'] ?? null) ?: null,
            'status' => $data['status'] ?? null,
            'vote_average' => $data['vote_average'] ?? null,
            'genres' => collect($data['genres'] ?? [])->pluck('name')->all(),
            'date' => $this->date($data, MediaType::Show),
            'imdb_id' => ($data['external_ids']['imdb_id'] ?? null) ?: null,
            ...$this->mapExtras($data),
        ];
    }

    /** @return array<string, mixed> */
    private function mapMovie(array $data): array
    {
        return [
            'id' => (string) ($data['id'] ?? ''),
            'title' => $data['title'] ?? '',
            'poster_path' => $data['poster_path'] ?? null,
            'overview' => ($data['overview'] ?? null) ?: null,
            'status' => $data['status'] ?? null,
            'vote_average' => $data['vote_average'] ?? null,
            'genres' => collect($data['genres'] ?? [])->pluck('name')->all(),
            'date' => $this->date($data, MediaType::Movie),
            'imdb_id' => ($data['imdb_id'] ?? null) ?: null,
            ...$this->mapExtras($data),
        ];
    }

    /**
     * show()/movie() with the default append, reused for a few hours — for
     * previews of titles that aren't stored locally. The key carries
     * PAYLOAD_VERSION so a deploy that adds a field doesn't keep serving
     * entries cached without it. Misses (null) are not cached by Cache::remember.
     *
     * Tracking a title reads it through here too, so tracking straight from a
     * catalog preview reuses the payload the preview just fetched.
     *
     * @param  bool  $strict  See show() — only affects a cache miss.
     */
    public function cachedDetails(MediaType $type, string $id, bool $strict = false): ?array
    {
        return Cache::remember(
            'catalog:v'.self::PAYLOAD_VERSION.":{$type->value}:{$id}",
            now()->addHours(self::DETAIL_CACHE_TTL_HOURS),
            fn () => match ($type) {
                MediaType::Show => $this->show($id, strict: $strict),
                MediaType::Movie => $this->movie($id, strict: $strict),
            }
        );
    }

    /**
     * Combined show+movie search via TMDB's /search/multi. Person results are dropped.
     *
     * Null (not an empty list) when TMDB failed, so callers can skip caching it.
     *
     * @return ?array<int, array{type: string, id: string, title: string, poster_path: ?string, poster_url: ?string, date: ?string, overview: ?string, vote_average: ?float, genres: array<int, string>}>
     */
    public function searchMulti(string $query): ?array
    {
        try {
            $response = $this->request()->get('/search/multi', ['query' => $query]);
        } catch (ConnectionException $e) {
            Log::warning('TMDB multi-search failed to connect', ['query' => $query, 'message' => $e->getMessage()]);

            return null;
        }

        if ($response->failed()) {
            Log::warning('TMDB multi-search failed', ['query' => $query, 'status' => $response->status()]);

            return null;
        }

        return collect($response->json('results', []))
            ->filter(fn (array $result) => in_array($result['media_type'] ?? null, ['tv', 'movie'], true))
            ->map(fn (array $result) => $this->mapResult($result, MediaType::fromTmdb($result['media_type'])))
            ->values()
            ->all();
    }

    /**
     * Recommendations for several seed titles at once. This runs inline while the
     * dashboard renders, so the seeds go out concurrently rather than one after
     * another. Recommendations are a nice-to-have, so a seed that fails degrades
     * to nothing instead of failing the page — but a failure comes back as null,
     * not an empty list, so RecommendationService can tell "TMDB errored" apart
     * from "TMDB said there's nothing" and skip caching the former. Caching a
     * failure the same as a real empty result would silently blank out that
     * seed's recommendations for the full 12h TTL over one blip.
     *
     * @param  array<int, array{type: MediaType, id: string}>  $seeds
     * @return array<int, ?array<int, array{type: string, id: string, title: string, poster_path: ?string, poster_url: ?string, date: ?string, overview: ?string, vote_average: ?float, genres: array<int, string>}>> Results per seed, in $seeds order; null where the fetch failed.
     */
    public function recommendations(array $seeds): array
    {
        if ($seeds === []) {
            return [];
        }

        $responses = Http::pool(fn ($pool) => collect($seeds)
            ->map(fn (array $seed) => $this->pooledClient($pool)->get("/{$seed['type']->tmdbPath()}/{$seed['id']}/recommendations"))
            ->all());

        return collect($seeds)
            ->map(function (array $seed, int $index) use ($responses) {
                $response = $responses[$index] ?? null;

                if (! $response instanceof Response || $response->failed()) {
                    Log::warning('TMDB recommendations failed', ['type' => $seed['type']->value, 'id' => $seed['id']]);

                    return null;
                }

                return collect($response->json('results', []))
                    ->map(fn (array $result) => $this->mapResult($result, $seed['type']))
                    ->values()
                    ->all();
            })
            ->all();
    }

    /**
     * Episodes for seasons $fromSeason through $numberOfSeasons. Seasons ride
     * on /tv/{id}'s append_to_response, MAX_APPEND to a request, so most shows
     * cost one request however many seasons they have; the chunks of a longer
     * show go out concurrently. Capped since $numberOfSeasons is TMDB-supplied
     * data, not a value this app controls.
     *
     * @param  ?int  $numberOfSeasons  Pass when already known, to avoid a redundant show() call.
     * @return array<int, array{season: int, episode_number: int, title: ?string, air_date: ?string, external_id: string}>
     */
    public function episodes(string $id, ?int $numberOfSeasons = null, int $fromSeason = 1): array
    {
        if ($numberOfSeasons === null) {
            $show = $this->show($id, append: []);

            if (! $show) {
                return [];
            }

            $numberOfSeasons = $show['number_of_seasons'];
        }

        $last = min($numberOfSeasons, self::MAX_SEASONS_PER_FETCH);
        $fromSeason = max(1, $fromSeason);

        if ($last < $fromSeason) {
            return [];
        }

        $chunks = array_chunk(range($fromSeason, $last), self::MAX_APPEND);
        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (array $seasons) => $this->pooledClient($pool)->get(
                "/tv/{$id}",
                $this->params(array_map(fn (int $season) => "season/{$season}", $seasons)),
            ),
            $chunks,
        ));

        $episodes = [];

        foreach ($chunks as $index => $seasons) {
            $data = $this->pooledJson($responses[$index] ?? null, 'TMDB season fetch failed', ['show' => $id, 'seasons' => $seasons]);

            if ($data === null) {
                continue;
            }

            foreach ($seasons as $season) {
                $episodes = [...$episodes, ...$this->seasonEpisodes($id, $season, $data)];
            }
        }

        return $episodes;
    }

    /**
     * One season's episodes off a /tv/{id} payload that appended `season/{n}`.
     * TMDB leaves the key out for a season it can't serve.
     *
     * @return array<int, array{season: int, episode_number: int, title: ?string, air_date: ?string, external_id: string}>
     */
    private function seasonEpisodes(string $id, int $season, array $data): array
    {
        if (! isset($data["season/{$season}"])) {
            Log::warning('TMDB season missing from response', ['show' => $id, 'season' => $season]);

            return [];
        }

        return array_map(fn (array $episode) => [
            'season' => $season,
            'episode_number' => $episode['episode_number'],
            'title' => $episode['name'] ?? null,
            'air_date' => ($episode['air_date'] ?? null) ?: null,
            'external_id' => (string) $episode['id'],
        ], $data["season/{$season}"]['episodes'] ?? []);
    }

    /**
     * The JSON body of a pooled response, or null (logged) when it failed —
     * a pool hands back the ConnectionException itself for a request that
     * couldn't connect, rather than throwing it.
     */
    private function pooledJson(mixed $response, string $message, array $context): ?array
    {
        if (! $response instanceof Response || $response->failed()) {
            Log::warning($message, [...$context, 'status' => $response instanceof Response ? $response->status() : null]);

            return null;
        }

        return $response->json();
    }

    private static function imdbCacheKey(int $personId): string
    {
        return "tmdb:person-imdb:{$personId}";
    }

    /**
     * Shared shape for search/recommendation results, poster URL included so that
     * every consumer of a TMDB result can render one without re-deriving it.
     * Genres are always empty here — these endpoints only carry genre_ids, so
     * names fill in once stored.
     *
     * @return array{type: string, id: string, title: string, poster_path: ?string, poster_url: ?string, date: ?string, overview: ?string, vote_average: ?float, genres: array<int, string>}
     */
    private function mapResult(array $result, MediaType $type): array
    {
        $posterPath = $result['poster_path'] ?? null;

        return [
            'type' => $type->value,
            'id' => (string) $result['id'],
            'title' => $result[$type->titleKey()] ?? '',
            'poster_path' => $posterPath,
            'poster_url' => TmdbImage::url($posterPath),
            'date' => $this->date($result, $type),
            'overview' => ($result['overview'] ?? null) ?: null,
            'vote_average' => $result['vote_average'] ?? null,
            'genres' => [],
        ];
    }

    /**
     * The raw payload for one detail endpoint. show() and movie() differ only in
     * the path they hit and the shape they map the result into, so the fetch —
     * timeouts, connection failure, non-2xx — lives here once rather than being
     * restated per title type.
     *
     * @param  array<int, string>  $append
     */
    private function detail(MediaType $type, string $id, array $append, bool $strict): ?array
    {
        $path = "/{$type->tmdbPath()}/{$id}";

        try {
            $response = $this->request()->get($path, $this->params($append));
        } catch (ConnectionException $e) {
            Log::warning("TMDB {$type->value} lookup failed to connect", ['path' => $path, 'message' => $e->getMessage()]);

            if ($strict) {
                throw new TmdbUnavailableException('TMDB could not be reached.', previous: $e);
            }

            return null;
        }

        if ($response->failed()) {
            Log::warning("TMDB {$type->value} lookup failed", ['path' => $path, 'status' => $response->status()]);

            if ($strict && ($response->serverError() || $response->status() === 429)) {
                throw new TmdbUnavailableException("TMDB answered {$response->status()}.");
            }

            return null;
        }

        return $response->json();
    }

    /** The type's release date off a TMDB payload, normalised to `date` (TMDB sends '' for unknown). */
    private function date(array $data, MediaType $type): ?string
    {
        return ($data[$type->dateKey()] ?? null) ?: null;
    }

    /**
     * Cast/trailer off a show/movie's `credits`/`videos` objects — only computed
     * when the corresponding section was actually requested (append_to_response),
     * so a caller that opted out (the daily refresh jobs) isn't doing work on
     * data it doesn't have.
     *
     * @return array{cast: array<int, array{name: string, character: ?string, profile_path: ?string, imdb_id: ?string}>, trailer_key: ?string}
     */
    private function mapExtras(array $data): array
    {
        return [
            'cast' => isset($data['credits']) ? $this->mapCast($data['credits']['cast'] ?? []) : [],
            'trailer_key' => isset($data['videos']) ? $this->mapTrailer($data['videos']['results'] ?? []) : null,
        ];
    }

    /**
     * Top-billed cast off a show/movie's `credits` object, already ordered by
     * TMDB's `order` field — full casts run to 50+ entries, only the leads matter here.
     *
     * @return array<int, array{name: string, character: ?string, profile_path: ?string, imdb_id: ?string}>
     */
    private function mapCast(array $cast): array
    {
        $topBilled = collect($cast)->take(self::CAST_LIMIT)->values();

        $imdbIds = $this->fetchImdbIds($topBilled->pluck('id')->all());

        return $topBilled
            ->map(fn (array $member, int $index) => [
                'name' => $member['name'] ?? 'Unknown',
                'character' => ($member['character'] ?? '') ?: null,
                'profile_path' => $member['profile_path'] ?? null,
                'imdb_id' => $imdbIds[$index] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * IMDB person ids for a batch of TMDB person ids, fetched concurrently (one
     * request per not-yet-cached cast member) via TMDB's `/person/{id}/external_ids`
     * — credits don't carry an IMDB id directly. Only ever reached alongside a
     * DETAIL_APPEND fetch (first track or an on-demand catalog preview), never
     * the daily refresh jobs.
     *
     * A credits entry can arrive without a person id; there's nothing to look up
     * for one, but it still occupies its slot in the returned list so the result
     * stays aligned with the cast mapCast() built it from.
     *
     * @param  array<int, ?int>  $personIds
     * @return array<int, ?string> Same order and length as $personIds; null on a missing id or failed lookup.
     */
    private function fetchImdbIds(array $personIds): array
    {
        $toFetch = collect($personIds)
            ->filter(fn (?int $id) => $id !== null)
            ->unique()
            ->reject(fn (int $id) => array_key_exists($id, $this->imdbIdCache))
            ->values();

        // A person's IMDb id never changes, so a found one is also kept in the
        // app cache for good — a recurring actor costs one request ever, not one
        // per title. '' records "TMDB has none" (a hit, not a miss), but only for
        // a month: TMDB fills ids in for newer actors over time. Failed lookups
        // only reach the in-memory cache, so they're retried next run.
        if ($toFetch->isNotEmpty()) {
            $cached = Cache::many($toFetch->map(fn (int $id) => self::imdbCacheKey($id))->all());

            $toFetch = $toFetch->reject(function (int $id) use ($cached) {
                $hit = $cached[self::imdbCacheKey($id)] ?? null;

                if ($hit !== null) {
                    $this->imdbIdCache[$id] = $hit ?: null;
                }

                return $hit !== null;
            })->values();
        }

        if ($toFetch->isNotEmpty()) {
            $responses = Http::pool(fn ($pool) => $toFetch
                ->map(fn (int $personId) => $this->pooledClient($pool)->get("/person/{$personId}/external_ids"))
                ->all());

            $found = [];
            $none = [];

            foreach ($toFetch as $index => $personId) {
                $response = $responses[$index] ?? null;
                $imdbId = $response instanceof Response && $response->successful()
                    ? ($response->json('imdb_id') ?: '')
                    : null;

                $this->imdbIdCache[$personId] = $imdbId ?: null;

                if ($imdbId === '') {
                    $none[self::imdbCacheKey($personId)] = '';
                } elseif ($imdbId !== null) {
                    $found[self::imdbCacheKey($personId)] = $imdbId;
                }
            }

            if ($found !== []) {
                Cache::putMany($found); // no TTL: kept forever
            }
            if ($none !== []) {
                Cache::putMany($none, now()->addMonth());
            }
        }

        return collect($personIds)
            ->map(fn (?int $id) => $id === null ? null : ($this->imdbIdCache[$id] ?? null))
            ->all();
    }

    /** A pool member configured like request(). Pass $key to name the response (Pool::as); omit it for a positionally-indexed one. */
    private function pooledClient(Pool $pool, int|string|null $key = null): PendingRequest
    {
        return $this->configure($key === null ? $pool->newRequest() : $pool->as((string) $key));
    }

    /**
     * A YouTube video key for a trailer off a show/movie's `videos` object —
     * just the key, not a full URL, since where that key gets turned into a
     * link (youtube.com vs. an embed) is a view concern. Prefers an official
     * trailer, falls back to any trailer, then to any YouTube video at all
     * (a "Teaser" beats no video) — `videos.results` isn't guaranteed to
     * contain a "Trailer"-typed entry at all.
     */
    private function mapTrailer(array $videos): ?string
    {
        $youtube = collect($videos)->filter(fn (array $video) => ($video['site'] ?? null) === 'YouTube');

        $trailers = $youtube->filter(fn (array $video) => ($video['type'] ?? null) === 'Trailer');

        $video = $trailers->firstWhere('official', true) ?? $trailers->first() ?? $youtube->first();

        return $video['key'] ?? null;
    }

    /**
     * @param  array<int, string>  $append
     * @return array{append_to_response?: string}
     */
    private function params(array $append): array
    {
        return $append === [] ? [] : ['append_to_response' => implode(',', $append)];
    }

    private function request(): PendingRequest
    {
        return $this->configure(Http::createPendingRequest());
    }

    /**
     * The one configuration every TMDB call gets, standalone or pooled — the
     * api_key rides along as a default query parameter so no call site can
     * forget it. Timeouts matter: catalog search runs inline during a page
     * render, so an unresponsive provider would otherwise hold a php-fpm worker
     * open for the default 30s.
     */
    private function configure(PendingRequest $request): PendingRequest
    {
        return $request
            ->baseUrl($this->baseUrl)
            ->acceptJson()
            ->connectTimeout(2)
            ->timeout(5)
            ->withQueryParameters(['api_key' => $this->key]);
    }
}
