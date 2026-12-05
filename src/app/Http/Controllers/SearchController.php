<?php

namespace App\Http\Controllers;

use App\Services\Catalog\CatalogSearchService;
use App\Services\Movies\MovieSyncService;
use App\Services\Shows\ShowSyncService;
use App\Services\Shows\TmdbUnavailableException;
use App\Services\TitleNotFoundException;
use App\Support\MediaType;
use App\Support\TrackingStatus;
use App\Support\WatchCount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class SearchController extends Controller
{
    private const SUGGESTION_LIMIT = 8;

    private const UNAVAILABLE = 'TMDB is not responding right now. Try again in a moment.';

    public function __construct(
        private readonly CatalogSearchService $catalog,
        private readonly ShowSyncService $shows,
        private readonly MovieSyncService $movies,
    ) {}

    /**
     * Backs the typeahead dropdown; full result cards are rendered server-side
     * by the embedding page via CatalogSearchService::forRequest() instead.
     */
    public function suggest(Request $request): JsonResponse
    {
        $query = $this->catalog->queryFrom($request);

        if (mb_strlen($query) < 2) {
            return response()->json([]);
        }

        $results = $this->catalog->search($query);

        return response()->json(
            collect($results)
                ->take(self::SUGGESTION_LIMIT)
                ->map(fn (array $result) => Arr::only($result, ['type', 'id', 'title', 'date', 'poster_url']))
                ->values()
        );
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::enum(MediaType::class)],
            'external_id' => ['required', 'integer', 'min:1'],
        ]);

        $type = MediaType::from($validated['type']);

        try {
            return match ($type) {
                MediaType::Movie => $this->storeMovie($request, $validated['external_id']),
                MediaType::Show => $this->storeShow($request, $validated['external_id']),
            };
        } catch (TitleNotFoundException) {
            return $this->respondError($request, "Could not find that {$type->value} on TMDB.");
        } catch (TmdbUnavailableException) {
            return $this->respondError($request, self::UNAVAILABLE);
        }
    }

    private function storeShow(Request $request, string $externalId): RedirectResponse|JsonResponse
    {
        $show = $this->shows->store($externalId);

        $request->user()->shows()->firstOrCreate(['show_id' => $show->id], ['status' => TrackingStatus::Watching]);

        return $this->respondSuccess($request, "Now tracking \"{$show->title}\".", 'shows.index');
    }

    private function storeMovie(Request $request, string $externalId): RedirectResponse|JsonResponse
    {
        $movie = $this->movies->store($externalId);

        $userMovie = $request->user()->movies()->firstOrCreate(['movie_id' => $movie->id]);

        // Adding a movie that was already watched is a rewatch, not a no-op:
        // without this the button would report success while the movie stayed
        // on the Finished shelf and never reappeared on the watchlist.
        if ($userMovie->isFinished()) {
            $watches = $userMovie->timesWatched();
            $userMovie->requeue();

            return $this->respondSuccess(
                $request,
                "\"{$movie->title}\" is back on your watchlist — you've watched it ".WatchCount::phrase($watches).' before.',
                'movies.index',
            );
        }

        return $this->respondSuccess($request, "Added \"{$movie->title}\" to your watchlist.", 'movies.index');
    }

    private function respondError(Request $request, string $message): RedirectResponse|JsonResponse
    {
        return $request->wantsJson()
            ? response()->json(['message' => $message], 422)
            : back()->withErrors(['external_id' => $message]);
    }

    private function respondSuccess(Request $request, string $message, string $route): RedirectResponse|JsonResponse
    {
        return $request->wantsJson()
            ? response()->json(['message' => $message])
            : redirect()->route($route)->with('status', $message);
    }
}
