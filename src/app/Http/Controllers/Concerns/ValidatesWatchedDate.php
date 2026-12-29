<?php

namespace App\Http\Controllers\Concerns;

use App\Models\MovieWatch;
use App\Models\WatchStatus;
use App\Support\UserClock;
use Illuminate\Http\Request;

/** The "Edit date" form on a history entry, shared by the page and the two controllers that save it. */
trait ValidatesWatchedDate
{
    /**
     * The submitted day (Y-m-d), no later than today on the user's calendar.
     */
    protected function validatedWatchedDate(Request $request, MovieWatch|WatchStatus $entry): string
    {
        $today = app(UserClock::class)->today()->toDateString();

        return $request->validateWithBag($this->watchedDateBag($entry), [
            // MariaDB timestamps start in 1970, and an earlier date is a typo anyway.
            'watched_date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1970-01-02', "before_or_equal:{$today}"],
        ], ['watched_date.before_or_equal' => "The watched date can't be in the future."])['watched_date'];
    }

    /** Each entry has its own error bag, so a rejected date shows on that entry only. */
    protected function watchedDateBag(MovieWatch|WatchStatus $entry): string
    {
        return $entry instanceof MovieWatch ? "movie-watch-{$entry->id}" : "episode-{$entry->episode_id}";
    }
}
