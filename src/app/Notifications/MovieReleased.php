<?php

namespace App\Notifications;

use App\Models\Movie;
use App\Notifications\Concerns\HasUnsubscribeLink;
use App\Notifications\Concerns\TracksNotificationSubject;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * No longer sent: app:send-alerts sends DailyAlertEmail and TitleAlertPush
 * instead. Kept so that jobs queued before that release still run and get
 * recorded. It can be deleted in the release after, once no such job is left in
 * the jobs or failed_jobs tables.
 */
class MovieReleased extends Notification implements ShouldQueue, TracksNotificationSubject
{
    // See NewEpisodeAired's comment — same reasoning for Movie.
    use HasUnsubscribeLink, Queueable, SerializesModels;

    public function __construct(private readonly Movie $movie) {}

    /**
     * @return array<int, Movie>
     */
    public function subjects(): array
    {
        return [$this->movie];
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = $notifiable->email_alerts_enabled ? ['mail'] : [];

        // Push only for users with a subscription: otherwise the queued push
        // job just re-hydrates everything to send nothing.
        if ($notifiable->push_alerts_enabled && $notifiable->pushSubscriptions->isNotEmpty()) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->headline())
            ->line($this->body())
            ->action('Open My Movies', route('movies.index'));

        return $this->withUnsubscribeLink($mail, $notifiable);
    }

    public function toWebPush(object $notifiable, self $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($this->headline())
            ->body($this->body())
            ->icon($this->movie->iconUrl())
            ->data(['url' => route('movies.index')])
            ->tag("movie-{$this->movie->id}");
    }

    private function headline(): string
    {
        return "Released today: {$this->movie->title}";
    }

    private function body(): string
    {
        return "\"{$this->movie->title}\" is out today.";
    }
}
