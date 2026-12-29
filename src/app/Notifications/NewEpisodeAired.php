<?php

namespace App\Notifications;

use App\Models\Episode;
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
class NewEpisodeAired extends Notification implements ShouldQueue, TracksNotificationSubject
{
    // SerializesModels so the queued job carries the episode's id (re-hydrated
    // on the worker) rather than the whole Episode instance — without it, every
    // subscriber's job serializes the full model (and its loaded `show`) into
    // the jobs table instead of a lightweight reference.
    use HasUnsubscribeLink, Queueable, SerializesModels;

    public function __construct(private readonly Episode $episode) {}

    /**
     * @return array<int, Episode>
     */
    public function subjects(): array
    {
        return [$this->episode];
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
        $show = $this->episode->show;

        $mail = (new MailMessage)
            ->subject($this->headline())
            ->line("{$this->episode->label()} of \"{$show->title}\" just aired.")
            ->action('Open Up Next', route('dashboard'));

        return $this->withUnsubscribeLink($mail, $notifiable);
    }

    public function toWebPush(object $notifiable, self $notification): WebPushMessage
    {
        $show = $this->episode->show;

        return (new WebPushMessage)
            ->title($this->headline())
            ->body("{$this->episode->label()} just aired.")
            ->icon($show->iconUrl())
            ->data(['url' => route('dashboard')])
            ->tag("episode-{$this->episode->id}");
    }

    private function headline(): string
    {
        return "New episode: {$this->episode->show->title}";
    }
}
