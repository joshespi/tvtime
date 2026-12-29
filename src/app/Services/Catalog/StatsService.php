<?php

namespace App\Services\Catalog;

use App\Models\User;
use App\Models\UserMovie;
use App\Models\UserShow;
use App\Support\TrackingStatus;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Backs the profile stats page: watch counts, genre "taste", show status
 * breakdown, and longest consecutive-day streak.
 */
class StatsService
{
    public function __construct(private readonly UserClock $clock) {}

    /** @return array{episodesWatchedTotal: int, episodesWatchedThisYear: int, moviesWatchedTotal: int, moviesWatchedThisYear: int, showStatusCounts: Collection, topGenres: Collection, longestStreak: int, memberSince: Carbon} */
    public function forUser(User $user): array
    {
        $episodesWatched = $user->watchStatuses()->watched();
        // Every viewing, not the current watched flag: a rewatch counts again,
        // and a movie re-queued via "Watch again" still counts once.
        $moviesWatched = $user->movieWatches();

        $episodeCounts = $this->watchCounts($episodesWatched);
        $movieCounts = $this->watchCounts($moviesWatched);

        // Genre "taste" comes from everything tracked (shows) or actually watched
        // at least once (movies) — an unwatched watchlist doesn't count, since
        // it's just intent. Only the genres column is selected; overviews and
        // posters stay put.
        $userShows = $user->shows()->with('show:id,genres')->get();
        $showGenres = $userShows->flatMap(fn (UserShow $userShow) => $userShow->show->genres);
        $movieGenres = $user->movies()->whereHas('watches')->with('movie:id,genres')->get()
            ->flatMap(fn (UserMovie $userMovie) => $userMovie->movie->genres);

        return [
            'episodesWatchedTotal' => $episodeCounts['total'],
            'episodesWatchedThisYear' => $episodeCounts['thisYear'],
            'moviesWatchedTotal' => $movieCounts['total'],
            'moviesWatchedThisYear' => $movieCounts['thisYear'],
            'showStatusCounts' => $this->showStatusCounts($userShows),
            'topGenres' => $showGenres->concat($movieGenres)->countBy()->sortDesc()->take(5),
            'longestStreak' => $this->longestStreak(
                $this->watchedDays($episodesWatched)->concat($this->watchedDays($moviesWatched))
            ),
            'memberSince' => $this->clock->toLocal($user->created_at),
        ];
    }

    /**
     * How many tracked shows sit at each status, keyed by the status value.
     *
     * Walked over cases() rather than returned straight from the query so the
     * rows come back in the enum's declared order rather than whatever the
     * GROUP BY happened to emit. Statuses with no rows are dropped, so a user
     * tracking nothing still gets an empty collection and the view's
     * "Nothing tracked yet" branch.
     *
     * @param  Collection<int, UserShow>  $userShows  The rows already loaded for the genre tally.
     * @return Collection<string, int> keyed by the status's display label
     */
    private function showStatusCounts(Collection $userShows): Collection
    {
        $counts = $userShows->countBy(fn (UserShow $userShow) => $userShow->status->value);

        return collect(TrackingStatus::cases())
            ->mapWithKeys(fn (TrackingStatus $status) => [$status->label() => (int) ($counts[$status->value] ?? 0)])
            ->filter(fn (int $count) => $count > 0);
    }

    /**
     * Lifetime and year-to-date counts in one aggregate query, so a long watch
     * history is never hydrated into models just to be counted.
     *
     * @return array{total: int, thisYear: int}
     */
    private function watchCounts(Relation $watched): array
    {
        $column = $this->watchedAtColumn($watched);

        // Back to UTC for the binding: it's sent as a bare date-time string, and
        // the column holds UTC.
        $yearStart = $this->clock->now()->startOfYear()->utc();

        $counts = $watched->clone()->toBase()->selectRaw(
            "count(*) as total, count(case when {$column} >= ? then 1 end) as this_year",
            [$yearStart],
        )->first();

        return ['total' => (int) $counts->total, 'thisYear' => (int) $counts->this_year];
    }

    /**
     * The distinct calendar days with activity in the user's zone, as Y-m-d
     * strings. Distinct days rather than rows: the streak only asks whether a
     * day had anything at all, and an active user has far more watch rows than
     * watch days.
     *
     * Grouped in PHP because SQLite and MariaDB share no time zone function, and
     * streamed so only the days are held, not every timestamp.
     *
     * @return Collection<int, string>
     */
    private function watchedDays(Relation $watched): Collection
    {
        $column = $this->watchedAtColumn($watched);

        // distinct() because marking a whole season stamps every row the same.
        $timestamps = $watched->clone()->toBase()
            ->distinct()
            ->select("{$column} as watched_at")
            ->cursor();

        $days = [];

        foreach ($timestamps as $row) {
            $days[$this->clock->toLocal(Carbon::parse($row->watched_at))->toDateString()] = true;
        }

        return collect(array_keys($days));
    }

    /**
     * Always table-qualified: movieWatches() is a has-many-through whose two
     * joined tables both carry a watched_at, so the bare column is ambiguous.
     * Derived from the relation rather than passed in, so callers don't have to
     * know which of them joins.
     */
    private function watchedAtColumn(Relation $watched): string
    {
        return $watched->getRelated()->qualifyColumn('watched_at');
    }

    /**
     * Longest run of consecutive calendar days with at least one episode or
     * movie marked watched, merging both watched-at sources.
     *
     * @param  Collection<int, string>  $days
     */
    private function longestStreak(Collection $days): int
    {
        // Compared as epoch day numbers: two days are consecutive iff they differ
        // by one, so no date object has to be built to walk the run.
        $epochDays = $days->map(fn (string $day) => (int) floor(strtotime($day.' UTC') / 86400))
            ->unique()
            ->sort()
            ->values();

        $longest = 0;
        $current = 0;
        $previous = null;

        foreach ($epochDays as $day) {
            $current = ($previous !== null && $day - $previous === 1) ? $current + 1 : 1;
            $longest = max($longest, $current);
            $previous = $day;
        }

        return $longest;
    }
}
