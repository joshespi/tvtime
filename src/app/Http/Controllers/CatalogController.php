<?php

namespace App\Http\Controllers;

use App\Services\Shows\TmdbClient;
use App\Support\MediaType;
use App\Support\TitleDetails;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "See more details" for a title reached from search results or recommendations
 * — both of which only ever hand back a TMDB id, since neither guarantees the
 * title has been synced into the local shows/movies tables yet.
 */
class CatalogController extends Controller
{
    public function __construct(private readonly TmdbClient $tmdb) {}

    public function show(Request $request, MediaType $type, string $tmdbId): View|RedirectResponse
    {
        return match ($type) {
            MediaType::Movie => $this->movie($request, $tmdbId),
            MediaType::Show => $this->tvShow($request, $tmdbId),
        };
    }

    /**
     * A show already being tracked has a much richer page — full season/episode
     * lists and watched-state — so send it there instead of duplicating that view
     * here with less information.
     */
    private function tvShow(Request $request, string $tmdbId): View|RedirectResponse
    {
        $showId = $request->user()->shows()
            ->whereHas('show', fn ($query) => $query->where('tmdb_id', $tmdbId))
            ->value('show_id');

        if ($showId) {
            return redirect()->route('shows.show', $showId);
        }

        return $this->preview(MediaType::Show, $tmdbId);
    }

    /**
     * Movies have no separate tracked-detail page (unlike shows, there's no
     * per-episode data to show), so this page doubles as that for a movie the
     * user already tracks — $userMovie carries the watchlist/watched actions.
     *
     * A tracked movie's metadata is read from its already-synced local row
     * rather than TMDB again — MovieSyncService is the thing that keeps that
     * row current, and re-fetching independently here (on its own 6h cache)
     * would give /catalog/movie/X and /movies two separate copies of the same
     * title's overview/rating that can silently drift apart.
     */
    private function movie(Request $request, string $tmdbId): View
    {
        // Two queries: the row (with its watch count) and its movie.
        $userMovie = $request->user()->movies()
            ->withCount('watches')
            ->whereHas('movie', fn ($query) => $query->where('tmdb_id', $tmdbId))
            ->with('movie')
            ->first();

        if (! $userMovie) {
            return $this->preview(MediaType::Movie, $tmdbId);
        }

        return view('catalog.movie', [
            'details' => TitleDetails::fromModel($userMovie->movie),
            'userMovie' => $userMovie,
        ]);
    }

    /** The page for a title the user doesn't track, from (cached) TMDB data. */
    private function preview(MediaType $type, string $tmdbId): View
    {
        $payload = $this->tmdb->cachedDetails($type, $tmdbId);

        abort_if($payload === null, 404);

        return view("catalog.{$type->value}", [
            'details' => TitleDetails::fromTmdb($payload, $type),
            'userMovie' => null,
        ]);
    }
}
