<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\TogglesWatched;
use App\Http\Controllers\Concerns\ValidatesWatchedDate;
use App\Models\Episode;
use App\Models\Show;
use App\Models\UserShow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WatchStatusController extends Controller
{
    use TogglesWatched, ValidatesWatchedDate;

    public function toggle(Request $request, Episode $episode): RedirectResponse
    {
        $userShow = $request->user()->trackedShow($episode->show);

        if ($userShow !== null) {
            // Only looked up when the request doesn't name the state it wants.
            $watched = $this->requestedWatched($request, fn () => $userShow->isWatched($episode));

            $watched ? $userShow->markWatched([$episode->id]) : $userShow->markUnwatched($episode);
        } else {
            // Removing a show keeps its watch history, so an entry the user
            // already has can still be changed. It can't add a new one.
            $entry = $request->user()->watchStatuses()->where('episode_id', $episode->id)->first() ?? abort(403);
            $watched = $this->requestedWatched($request, $entry->watched_at !== null);

            $entry->update(['watched_at' => $watched ? now() : null]);
        }

        return $this->withUndo(
            $this->backToEpisode($episode),
            "{$episode->show->title} {$episode->code()}",
            $watched,
            route('episodes.toggle-watched', $episode),
        );
    }

    /**
     * Corrects the day an already-watched episode was watched, from its history
     * entry. The entry being theirs is enough: it outlives removing the show.
     */
    public function updateDate(Request $request, Episode $episode): RedirectResponse
    {
        $entry = $request->user()->watchStatuses()->watched()->where('episode_id', $episode->id)->firstOrFail();

        $entry->changeWatchedDate($this->validatedWatchedDate($request, $entry));

        return back()->with('status', "Watched date saved for {$episode->show->title} {$episode->code()}.");
    }

    /**
     * Marks every episode up through and including the given one as watched,
     * spanning prior seasons — for clearing a gap of earlier unwatched episodes.
     */
    public function markThrough(Request $request, Episode $episode): RedirectResponse
    {
        $userShow = $this->trackedOrFail($request, $episode->show);
        // Only the still-unwatched ones: re-marking a watched episode would reset
        // its watched_at, shifting history order, yearly counts and streaks.
        $userShow->markWatched(
            Episode::query()->upThrough($episode)->unwatchedBy($userShow->user_id)->pluck('id')
        );

        return $this->backToEpisode($episode)
            ->with('status', "{$userShow->show->title} marked watched through {$episode->code()}.");
    }

    /**
     * Marks every episode of a season that has already aired as watched. Future
     * episodes are left alone so a currently-airing season doesn't collect
     * watch marks for episodes that haven't aired yet.
     */
    public function markSeason(Request $request, Show $show, int $season): RedirectResponse
    {
        $userShow = $this->trackedOrFail($request, $show);

        $episodeIds = $show->episodes()
            ->where('season', $season)
            ->unwatchedAiredFor($userShow->user_id)
            ->pluck('id');

        $userShow->markWatched($episodeIds);

        return $this->backToAnchor($show->id, "season-{$season}")->with(
            'status',
            $episodeIds->isEmpty()
                ? "{$show->title} season {$season} has nothing left to mark."
                : "{$show->title} season {$season} marked watched.",
        );
    }

    private function backToEpisode(Episode $episode): RedirectResponse
    {
        return $this->backToAnchor($episode->show_id, "episode-{$episode->id}");
    }

    /**
     * Back to where the request came from — and, when that was the show page
     * (whatever its query string), to the given element on it, so marking
     * something deep in a long show doesn't dump the user back at the top.
     */
    private function backToAnchor(int $showId, string $anchor): RedirectResponse
    {
        $previous = strtok(url()->previous(), '#');

        if (parse_url($previous, PHP_URL_PATH) === parse_url(route('shows.show', $showId), PHP_URL_PATH)) {
            return redirect()->to("{$previous}#{$anchor}");
        }

        return back();
    }

    /**
     * Episodes and shows have no owning-user column of their own to check
     * against — a watch status belongs to the user, not the catalog row — so
     * there's no Model for Gate::authorize() to hand a policy. This is the
     * equivalent check: without it, any authenticated user could POST an
     * arbitrary episode or show id and record a watch (and skew their own
     * stats/streaks) for a show they never tracked.
     */
    private function trackedOrFail(Request $request, Show $show): UserShow
    {
        return $request->user()->trackedShow($show) ?? abort(403);
    }
}
