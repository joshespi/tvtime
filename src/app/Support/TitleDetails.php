<?php

namespace App\Support;

use App\Models\Movie;
use App\Models\Show;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Everything the title detail header renders, in one shape whether it came
 * from a synced Show/Movie row or a TMDB payload for an untracked title — so a
 * new field is added here once instead of being threaded through each caller.
 */
final readonly class TitleDetails
{
    /**
     * @param  array<int, string>  $genres
     * @param  array<int, array{name: string, character: ?string, profile_path: ?string, imdb_id: ?string}>  $cast
     */
    public function __construct(
        public MediaType $type,
        public string $tmdbId,
        public string $title,
        public ?string $posterPath = null,
        public ?CarbonInterface $date = null,
        public ?string $status = null,
        public ?float $voteAverage = null,
        public array $genres = [],
        public ?string $overview = null,
        public array $cast = [],
        public ?string $trailerKey = null,
        public ?string $imdbId = null,
    ) {}

    public static function fromModel(Show|Movie $title): self
    {
        return new self(
            type: $title->mediaType(),
            tmdbId: (string) $title->tmdb_id,
            title: $title->title,
            posterPath: $title->poster_path,
            date: $title->releaseDate(),
            status: $title->status,
            voteAverage: $title->vote_average,
            genres: $title->genres ?? [],
            overview: $title->overview,
            cast: $title->cast ?? [],
            trailerKey: $title->trailer_key,
            imdbId: $title->imdb_id,
        );
    }

    /** From a TmdbClient::show()/movie() payload (which carries the normalised `date` key). */
    public static function fromTmdb(array $payload, MediaType $type): self
    {
        $date = $payload['date'] ?? null;

        return new self(
            type: $type,
            tmdbId: (string) ($payload['id'] ?? ''),
            title: $payload['title'] ?? '',
            posterPath: $payload['poster_path'] ?? null,
            date: $date ? Carbon::parse($date) : null,
            status: $payload['status'] ?? null,
            voteAverage: isset($payload['vote_average']) ? (float) $payload['vote_average'] : null,
            genres: $payload['genres'] ?? [],
            overview: $payload['overview'] ?? null,
            cast: $payload['cast'] ?? [],
            trailerKey: $payload['trailer_key'] ?? null,
            imdbId: $payload['imdb_id'] ?? null,
        );
    }

    public function posterUrl(string $size = TmdbImage::SIZE_DETAIL): ?string
    {
        return TmdbImage::url($this->posterPath, $size);
    }
}
