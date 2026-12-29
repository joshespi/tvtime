<?php

namespace App\Notifications;

use App\Models\Movie;
use App\Models\Show;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/** One push about a single title: either the new episodes of one show, or one movie. */
class TitleAlertPush extends Alert
{
    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // Only for users with a subscription: otherwise the queued push job just
        // re-hydrates everything to send nothing.
        return $notifiable->push_alerts_enabled && $notifiable->pushSubscriptions->isNotEmpty()
            ? [WebPushChannel::class]
            : [];
    }

    public function toWebPush(object $notifiable, self $notification): WebPushMessage
    {
        $movie = $this->movies->first();

        if ($movie !== null) {
            return $this->message($movie, "New movie: {$movie->title}", $this->moviePhrase($movie, $notifiable))
                ->tag("movie-{$movie->id}");
        }

        $latest = $this->episodes->last();
        $phrase = $this->episodePhrase($latest, $notifiable);

        // Tagged by episode, not show: a browser silently replaces a
        // notification that has the same tag, which would hide tomorrow's.
        return ($this->episodes->count() === 1
            ? $this->message($latest->show, "New episode: {$latest->show->title}", $phrase)
            : $this->message($latest->show, "{$this->newEpisodesPhrase()}: {$latest->show->title}", "Latest: {$phrase}")
        )->tag("episode-{$latest->id}");
    }

    private function message(Show|Movie $title, string $headline, string $body): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($headline)
            ->body("{$body}.")
            ->icon($title->iconUrl())
            ->data(['url' => $title->detailUrl()]);
    }
}
