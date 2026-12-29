<?php

namespace App\Notifications\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Implemented by notifications whose delivery App\Listeners\RecordNotificationSent
 * logs to notifications_sent. That listener runs for every notification sent
 * app-wide (it's a generic Illuminate\Notifications\Events\NotificationSent
 * listener), so it checks for this interface rather than special-casing the
 * alert classes by name — any future notification that wants the same "tell
 * each user about a thing at most once" bookkeeping just implements this
 * instead of the listener needing to know about it.
 */
interface TracksNotificationSubject
{
    /**
     * Every episode/movie/etc. this notification tells the user about.
     *
     * @return array<int, Model>
     */
    public function subjects(): array;
}
