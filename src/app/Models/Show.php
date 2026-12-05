<?php

namespace App\Models;

use App\Casts\JsonList;
use App\Models\Concerns\HasTmdbPoster;
use App\Models\Contracts\Title;
use App\Support\MediaType;
use Carbon\CarbonInterface;
use Database\Factories\ShowFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class Show extends Model implements Title
{
    /** @use HasFactory<ShowFactory> */
    use HasFactory, HasTmdbPoster;

    protected $fillable = [
        'tmdb_id', 'title', 'poster_path', 'overview', 'status', 'vote_average',
        'genres', 'first_air_date', 'synced_at', 'cast', 'trailer_key', 'imdb_id',
    ];

    protected function casts(): array
    {
        return [
            'synced_at' => 'datetime',
            'first_air_date' => 'date',
            'vote_average' => 'float',
            'genres' => JsonList::class,
            'cast' => JsonList::class,
        ];
    }

    public function mediaType(): MediaType
    {
        return MediaType::Show;
    }

    public function detailUrl(): string
    {
        return route('shows.show', $this);
    }

    public function releaseDate(): ?CarbonInterface
    {
        return $this->first_air_date;
    }

    public function episodes(): HasMany
    {
        return $this->hasMany(Episode::class);
    }

    public function userShows(): HasMany
    {
        return $this->hasMany(UserShow::class);
    }

    /**
     * The soonest episode that hasn't aired yet — what "Next:" and the countdown
     * badges mean. A relation rather than a constrained eager-load of `episodes`
     * so views can say what they mean, and so it can sit alongside other episode
     * selections in one `with()` without either overwriting the other.
     */
    public function nextUpcomingEpisode(): HasOne
    {
        // id breaks ties: two episodes of a season routinely share an air_date.
        return $this->hasOne(Episode::class)->ofMany(
            ['air_date' => 'min', 'id' => 'min'],
            fn (Builder $query) => $query->upcoming(),
        );
    }

    /**
     * Episodes annotated with `watched` and `hasUnwatchedBefore` (an earlier
     * unwatched episode exists) — the latter drives the "mark through here" prompt.
     *
     * The annotations are plain dynamic attributes for the view to read: these
     * models are display-only and must never be save()d.
     */
    public function episodesWithWatchState(int $userId): Collection
    {
        $episodes = $this->episodes()
            ->orderBy('season')
            ->orderBy('episode_number')
            ->get();

        // Just the ids: a long-running show would otherwise hydrate one
        // WatchStatus model per episode only to test watched_at.
        $watched = WatchStatus::query()
            ->where('user_id', $userId)
            ->watched()
            ->whereIn('episode_id', $this->episodes()->select('id'))
            ->pluck('episode_id')
            ->flip();

        $hasUnwatchedBefore = false;

        foreach ($episodes as $episode) {
            $episode->watched = isset($watched[$episode->id]);
            $episode->hasUnwatchedBefore = $hasUnwatchedBefore;

            if (! $episode->watched) {
                $hasUnwatchedBefore = true;
            }
        }

        return $episodes;
    }
}
