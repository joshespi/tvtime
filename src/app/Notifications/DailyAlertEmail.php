<?php

namespace App\Notifications;

use App\Notifications\Concerns\HasUnsubscribeLink;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;

/** One email a day listing everything new, however much there is. */
class DailyAlertEmail extends Alert
{
    use HasUnsubscribeLink;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable->email_alerts_enabled ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->headline());

        foreach ($this->episodes->groupBy('show_id') as $episodes) {
            foreach ($episodes as $episode) {
                $mail->line($this->plain("\"{$episode->show->title}\" {$this->episodePhrase($episode, $notifiable)}."));
            }
        }

        foreach ($this->movies as $movie) {
            $mail->line($this->plain("{$this->moviePhrase($movie, $notifiable)}."));
        }

        $titles = $this->episodes->pluck('show')->unique('id')->concat($this->movies);

        if ($titles->count() === 1) {
            $mail->action("Open {$titles->first()->title}", $titles->first()->detailUrl());
        } elseif ($this->episodes->isEmpty()) {
            $mail->action('Open My Movies', route('movies.index'));
        } else {
            $mail->action('Open Up Next', route('dashboard'));
        }

        return $this->withUnsubscribeLink($mail, $notifiable);
    }

    /**
     * Mail lines are Markdown, which would turn M*A*S*H into italics. Written as
     * HTML entities, the characters show as they are in both the HTML and the
     * plain text version of the email.
     */
    private function plain(string $line): HtmlString
    {
        return new HtmlString(strtr(htmlspecialchars($line, ENT_NOQUOTES), [
            '\\' => '&#92;', '*' => '&#42;', '_' => '&#95;', '`' => '&#96;', '~' => '&#126;', '[' => '&#91;', ']' => '&#93;',
        ]));
    }

    private function headline(): string
    {
        $shows = $this->episodes->pluck('show.title', 'show_id');

        $episodes = match (true) {
            $this->episodes->isEmpty() => null,
            $this->episodes->count() === 1 => "New episode: {$shows->first()}",
            $shows->count() === 1 => "{$this->newEpisodesPhrase()}: {$shows->first()}",
            default => $this->newEpisodesPhrase(),
        };

        $movies = match ($this->movies->count()) {
            0 => null,
            1 => "New movie: {$this->movies->first()->title}",
            default => "{$this->movies->count()} new movies",
        };

        return implode(', ', array_filter([$episodes, $movies]));
    }
}
