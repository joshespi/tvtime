<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;

/**
 * What day it is for the person the code is working for. Timestamps are stored
 * in UTC, so "today" and "watched on" have to be asked here rather than of
 * today() or now(), which roll over in the middle of a US evening.
 *
 * Bound as scoped: the SetUserClock middleware sets it once per request.
 * Commands and queued jobs have no signed-in user and must use for().
 */
class UserClock
{
    private ?User $user = null;

    public function setUser(?User $user): void
    {
        $this->user = $user;
    }

    /**
     * Runs $callback on $user's clock, then puts the previous user back — even
     * after an exception, so one failure in a loop over many users can't leave
     * the rest on the wrong day.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function for(User $user, Closure $callback): mixed
    {
        $previous = $this->user;
        $this->user = $user;

        try {
            return $callback();
        } finally {
            $this->user = $previous;
        }
    }

    /** Read from the user each time, so a zone saved mid-request applies at once. */
    public function timezone(): string
    {
        return $this->user?->timezone ?: config('app.schedule_timezone');
    }

    /** The current moment, in the user's zone. */
    public function now(): Carbon
    {
        return Carbon::now($this->timezone());
    }

    /**
     * The user's calendar date, at midnight UTC rather than their own midnight:
     * air_date and release_date are plain dates that load as midnight UTC, so
     * this is the form that compares correctly against them.
     */
    public function today(): Carbon
    {
        return Carbon::parse($this->now()->toDateString(), 'UTC');
    }

    /**
     * A stored UTC timestamp in the user's zone, for display, export and day
     * grouping. Not for air_date or release_date: those are dates, not moments,
     * and converting them would move them to the day before.
     */
    public function toLocal(?CarbonInterface $utc): ?CarbonInterface
    {
        return $utc?->copy()->setTimezone($this->timezone());
    }

    /**
     * The UTC timestamp that puts $utc on $date (Y-m-d) of the user's calendar.
     * The real time isn't known, so it is noon there, or now if noon is still to
     * come: a viewing in the future would sort above ones made after it. Null if
     * it is on that day already, so the caller can keep the original time.
     */
    public function timestampOnDate(CarbonInterface $utc, string $date): ?Carbon
    {
        return $this->toLocal($utc)->toDateString() === $date
            ? null
            : Carbon::parse("{$date} 12:00", $this->timezone())->min(Carbon::now())->utc();
    }
}
