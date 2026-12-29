<?php

namespace App\Notifications;

use App\Listeners\RecordNotificationSent;
use App\Models\Episode;
use App\Models\Movie;
use App\Models\NotificationSent;
use App\Models\User;
use App\Notifications\Concerns\TracksNotificationSubject;
use App\Support\UserClock;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * What the messages queued by app:send-alerts share: the episodes and movies
 * they are about, and a last check just before each one goes out.
 */
abstract class Alert extends Notification implements ShouldQueue, TracksNotificationSubject
{
    // SerializesModels so the queued job carries ids, not whole models. The
    // worker loads the rows again, along with the relations loaded here.
    use Queueable, SerializesModels;

    /**
     * @param  Collection<int, Episode>  $episodes  With `show` loaded, oldest first.
     * @param  Collection<int, Movie>  $movies
     */
    public function __construct(
        protected Collection $episodes = new Collection,
        protected Collection $movies = new Collection,
    ) {}

    /**
     * @return array<int, string>
     */
    abstract public function via(object $notifiable): array;

    /**
     * @return array<int, Episode|Movie>
     */
    public function subjects(): array
    {
        return [...$this->episodes, ...$this->movies];
    }

    /**
     * Runs on the worker right before sending, which can be long after the
     * alert was queued. The user may have turned the channel off since. If the
     * queue was stuck for a day, the next morning's alert covers the same items,
     * so whatever this channel already delivered is dropped here. So is anything
     * whose date has since moved into the future; it gets its alert on that day.
     */
    public function shouldSend(User $notifiable, string $channel): bool
    {
        if (! $notifiable->hasVerifiedEmail() || ! in_array($channel, $this->via($notifiable), true)) {
            return false;
        }

        $today = $this->today($notifiable);

        $this->episodes = $this->stillDue($this->episodes, $notifiable, $channel, fn (Episode $episode) => $episode->air_date?->lte($today));
        $this->movies = $this->stillDue($this->movies, $notifiable, $channel, fn (Movie $movie) => $movie->release_date?->lte($today));

        return $this->subjects() !== [];
    }

    private function stillDue(Collection $items, User $user, string $channel, Closure $isOut): Collection
    {
        if ($items->isEmpty()) {
            return $items;
        }

        $delivered = NotificationSent::query()
            ->about($user, $items->first()->getMorphClass())
            ->where('channel', RecordNotificationSent::channelLabel($channel))
            ->whereIn('subject_id', $items->modelKeys())
            ->pluck('subject_id');

        return $items->except($delivered->all())->filter($isOut)->values();
    }

    /** "S1E1 — Pilot is out today", worded for the user's own day at the time of sending. */
    protected function episodePhrase(Episode $episode, User $user): string
    {
        return $episode->label().' '.$this->when($episode->air_date, $user, 'aired');
    }

    protected function moviePhrase(Movie $movie, User $user): string
    {
        return "\"{$movie->title}\" ".$this->when($movie->release_date, $user, 'came out');
    }

    /** "3 new episodes" — only for more than one; a single episode is named instead. */
    protected function newEpisodesPhrase(): string
    {
        return "{$this->episodes->count()} new episodes";
    }

    private function when(CarbonInterface $date, User $user, string $verb): string
    {
        $daysAgo = (int) $date->diffInDays($this->today($user));

        return match (true) {
            $daysAgo <= 0 => 'is out today',
            $daysAgo === 1 => "{$verb} yesterday",
            $daysAgo < 7 => "{$verb} on {$date->format('l')}",
            default => "{$verb} on {$date->format('M j')}",
        };
    }

    /** A queued job has no signed-in user, so the clock has to be told whose day it is. */
    private function today(User $user): CarbonInterface
    {
        $clock = app(UserClock::class);

        return $clock->for($user, fn () => $clock->today());
    }
}
