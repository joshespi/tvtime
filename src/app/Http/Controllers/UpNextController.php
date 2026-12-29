<?php

namespace App\Http\Controllers;

use App\Models\Episode;
use App\Models\Show;
use App\Models\UserShow;
use App\Models\WatchStatus;
use App\Services\Catalog\CatalogSearchService;
use App\Services\Catalog\RecommendationService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class UpNextController extends Controller
{
    /**
     * How many Airing Soon cards the dashboard shows before linking out to the
     * full list — one row at the grid's widest breakpoint (xl:grid-cols-3 on
     * <x-card-grid>), so mobile isn't stuck scrolling past everything upcoming.
     */
    private const AIRING_SOON_PREVIEW = 3;

    public function __construct(
        private readonly CatalogSearchService $catalog,
        private readonly RecommendationService $recommendations,
    ) {}

    /**
     * Earliest unwatched aired episode per actively-watched show, plus the full
     * movie watchlist (movies have no "next episode", so unwatched = up next).
     */
    public function __invoke(Request $request): View
    {
        $userId = $request->user()->id;

        // Both episode selections are eager-loaded in one pass: `episodes` is
        // narrowed to the single next unwatched-aired one, and the next upcoming
        // one comes from its own relation so the two can't overwrite each other.
        $watchingShows = $request->user()->shows()->active()
            ->with([
                'show:id,title,poster_path',
                'show.episodes' => fn ($query) => $query
                    ->unwatchedAiredFor($userId)
                    ->orderBy('season')
                    ->orderBy('episode_number')
                    ->limit(1),
                'show.nextUpcomingEpisode',
            ])
            ->get();

        $upNext = $this->pairWithEpisode($watchingShows, fn (UserShow $userShow) => $userShow->show->episodes->first());
        $upNext = $this->byRecentWatching($upNext, $userId);
        $upNext = $this->withBacklog($upNext, $userId);

        $airingSoon = $this->airingSoonFor($watchingShows);

        $movieWatchlist = $request->user()->movies()
            ->inWatchlist()
            ->with('movie:id,tmdb_id,title,poster_path,release_date,vote_average')
            ->withCount('watches')
            ->latest()
            ->get();

        return view('up-next', [
            'upNext' => $upNext,
            'airingSoon' => $airingSoon->take(self::AIRING_SOON_PREVIEW),
            'airingSoonHasMore' => $airingSoon->count() > self::AIRING_SOON_PREVIEW,
            'movieWatchlist' => $movieWatchlist,
            // Only the empty state reads this, so don't ask the database
            // unless every shelf above it came back empty.
            'hasTracked' => $upNext->isNotEmpty() || $airingSoon->isNotEmpty() || $movieWatchlist->isNotEmpty()
                || $request->user()->shows()->exists() || $request->user()->movies()->exists(),
            'recommendations' => $this->recommendations->forUser($request->user()),
            ...$this->catalog->forRequest($request),
        ]);
    }

    /**
     * The full Airing Soon list, for the "see all" drill-in from the dashboard's
     * trimmed preview.
     */
    public function airingSoon(Request $request): View
    {
        $watchingShows = $request->user()->shows()->active()
            ->with(['show:id,title,poster_path', 'show.nextUpcomingEpisode'])
            ->get();

        return view('airing-soon', [
            'airingSoon' => $this->airingSoonFor($watchingShows),
        ]);
    }

    /**
     * @param  Collection<int, UserShow>  $watchingShows
     * @return Collection<int, array{show: Show, episode: Episode}>
     */
    private function airingSoonFor(Collection $watchingShows): Collection
    {
        return $this->pairWithEpisode($watchingShows, fn (UserShow $userShow) => $userShow->show->nextUpcomingEpisode)
            ->sortBy(fn (array $entry) => $entry['episode']->air_date)
            ->values();
    }

    /**
     * Puts the shows watched most recently first, since those are the ones
     * most likely to be picked up again. Shows never watched follow, newest
     * episode first, and titles settle ties. One grouped query for the whole
     * shelf rather than a query per show.
     *
     * @param  Collection<int, array{show: Show, episode: Episode}>  $entries
     * @return Collection<int, array{show: Show, episode: Episode}>
     */
    private function byRecentWatching(Collection $entries, int $userId): Collection
    {
        if ($entries->isEmpty()) {
            return $entries;
        }

        // Unwatching keeps the row with a null watched_at, so only watched rows
        // count: a show with nothing else is unstarted.
        $lastWatched = WatchStatus::query()
            ->watched()
            ->where('user_id', $userId)
            ->join('episodes', 'episodes.id', '=', 'watch_status.episode_id')
            ->whereIn('episodes.show_id', $entries->pluck('show.id'))
            ->selectRaw('episodes.show_id, max(watch_status.watched_at) as last_watched_at')
            ->groupBy('episodes.show_id')
            ->pluck('last_watched_at', 'show_id');

        return $entries->sort(function (array $a, array $b) use ($lastWatched) {
            $aWatched = $lastWatched->get($a['show']->id);
            $bWatched = $lastWatched->get($b['show']->id);

            // Operands are reversed for newest first, which also puts the
            // nulls of unstarted shows last. Air date only orders those.
            return ($bWatched <=> $aWatched)
                ?: ($aWatched === null ? $b['episode']->air_date <=> $a['episode']->air_date : 0)
                ?: strcasecmp($a['show']->title, $b['show']->title);
        })->values();
    }

    /**
     * Adds `backlog` to each entry: how many aired episodes are waiting after
     * the one shown, so a show that's five episodes behind doesn't look the
     * same as one that's just released its latest. One grouped count for the
     * whole shelf rather than a query per show.
     *
     * @param  Collection<int, array{show: Show, episode: Episode}>  $entries
     * @return Collection<int, array{show: Show, episode: Episode, backlog: int}>
     */
    private function withBacklog(Collection $entries, int $userId): Collection
    {
        if ($entries->isEmpty()) {
            return $entries;
        }

        $unwatched = Episode::query()
            ->whereIn('show_id', $entries->pluck('show.id'))
            ->unwatchedAiredFor($userId)
            ->selectRaw('show_id, count(*) as total')
            ->groupBy('show_id')
            ->pluck('total', 'show_id');

        return $entries->map(fn (array $entry) => [
            ...$entry,
            'backlog' => max(0, (int) $unwatched->get($entry['show']->id, 0) - 1),
        ]);
    }

    /**
     * Shows paired with one already-loaded episode, dropping shows that have none.
     *
     * @param  Collection<int, UserShow>  $watchingShows
     * @return Collection<int, array{show: Show, episode: Episode}>
     */
    private function pairWithEpisode(Collection $watchingShows, Closure $episode): Collection
    {
        return $watchingShows
            ->map(fn (UserShow $userShow) => ['show' => $userShow->show, 'episode' => $episode($userShow)])
            ->filter(fn (array $entry) => $entry['episode'] !== null)
            ->values();
    }
}
