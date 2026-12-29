<?php

namespace App\Listeners;

use App\Models\NotificationSent;
use App\Notifications\Concerns\TracksNotificationSubject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Events\NotificationSent as NotificationSentEvent;
use NotificationChannels\WebPush\WebPushChannel;

/**
 * Records notifications_sent once a notification has actually been delivered
 * on a channel, not when it is queued. Each channel is its own queued job (see
 * Illuminate\Notifications\NotificationSender::queueNotification()), retried
 * independently by the worker, and a job that uses up its retries (a mail
 * server blip, say) has delivered nothing. Leaving no row for it is what lets
 * app:send-alerts pick the same items up again the next morning. Delivery on
 * any one channel counts as told, so only one that failed everywhere comes back.
 *
 * Auto-discovered by Laravel's event system (this class lives under
 * app/Listeners and its handle() is typed to the event it listens for) —
 * nothing to register in a service provider.
 *
 * Registered for every notification sent app-wide, not just the alerts —
 * TracksNotificationSubject is what scopes this down, so a
 * future unrelated notification (e.g. Laravel's own password-reset mail)
 * passes through untouched instead of needing this listener to know about it.
 */
class RecordNotificationSent
{
    /** Event channel name (or channel class) → the label stored in notifications_sent.channel. */
    private const CHANNEL_LABELS = [
        'mail' => 'mail',
        WebPushChannel::class => 'push',
    ];

    public function handle(NotificationSentEvent $event): void
    {
        $notification = $event->notification;

        if (! $notification instanceof TracksNotificationSubject) {
            return;
        }

        $now = now();

        // insertOrIgnore rather than insert: notifications_sent_unique is keyed
        // on (user, subject, channel), so this is only ever a real duplicate if
        // this channel's job runs to completion twice for the same item (e.g. a
        // queue/infra hiccup re-delivers a job whose prior attempt did complete)
        // — insertOrIgnore makes that a no-op for that item, and still records
        // the others, instead of an uncaught exception inside the job.
        NotificationSent::insertOrIgnore(array_map(fn (Model $subject) => [
            'user_id' => $event->notifiable->getKey(),
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'channel' => self::channelLabel($event->channel),
            'sent_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ], $notification->subjects()));
    }

    public static function channelLabel(string $channel): string
    {
        return self::CHANNEL_LABELS[$channel] ?? $channel;
    }
}
