<?php

namespace App\Console\Commands;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\NotificationSent;
use App\Models\User;
use App\Models\UserMovie;
use App\Models\UserShow;
use App\Notifications\Alert;
use App\Notifications\DailyAlertEmail;
use App\Notifications\TitleAlertPush;
use App\Support\UserClock;
use Carbon\CarbonInterface;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('app:send-alerts {--dry-run : List what would be sent now, without sending or changing anything}')]
#[Description('Alert each user once a day, from 8am their time, about new episodes and movies')]
class SendAlerts extends Command
{
    /** The hour, on the user's own clock, from which their alerts go out. */
    private const FROM_HOUR = 8;

    /**
     * How many of the user's calendar days an alert can cover, counting today:
     * 3 is today, yesterday and the day before. Anything older is left alone.
     * More than one day, so an alert that failed or a server that was down is
     * made up for the next morning.
     */
    private const WINDOW_DAYS = 3;

    public function handle(UserClock $clock): void
    {
        $dryRun = (bool) $this->option('dry-run');
        $queued = 0;

        // Loaded a page at a time. pushSubscriptions because via() reads them.
        foreach (User::query()->with('pushSubscriptions')->lazyById(200) as $user) {
            // Per user, so one failure can't stop everyone after them.
            try {
                $queued += $clock->for($user, fn () => $this->alertUser($user, $clock, $dryRun));
            } catch (Throwable $e) {
                Log::error('Failed to send alerts', ['user_id' => $user->id, 'message' => $e->getMessage()]);
                $this->error("User {$user->id}: failed, see the log.");
            }
        }

        $this->info($dryRun ? "Dry run: would queue {$queued} alert(s)." : "Queued {$queued} alert(s).");
    }

    /** @return int How many messages were queued, or would be. */
    private function alertUser(User $user, UserClock $clock, bool $dryRun): int
    {
        $today = $clock->today();

        if ($clock->now()->hour < self::FROM_HOUR || ! $this->claim($user, $today, $dryRun)) {
            return 0;
        }

        $from = $today->copy()->subDays(self::WINDOW_DAYS - 1);

        $userShows = $user->shows()
            ->active()
            ->whereHas('show.episodes', fn (Builder $query) => $query->airingBetween($from, $today))
            ->get();

        // A new episode un-finishes the show for anyone who had caught up, so it
        // leaves the Finished shelf. That's about their list, not their alerts,
        // so it comes before the checks on who gets a message. A dry run can
        // skip it: finished shows are active too, so they're listed either way.
        if (! $dryRun) {
            $userShows->each(fn (UserShow $userShow) => $userShow->setRelation('user', $user)->refreshFinishedStatus());
        }

        if (! $user->hasVerifiedEmail()) {
            return 0;
        }

        $alerts = $this->alertsFor(
            $user,
            $this->newEpisodes($user, $userShows, $clock, $from, $today),
            $this->newMovies($user, $clock, $from, $today),
        );

        foreach ($alerts as $alert) {
            $dryRun ? $this->describe($user, $alert) : $user->notify($alert);
        }

        return count($alerts);
    }

    /**
     * Takes the user's alerts for today, or returns false if that was already
     * done. One conditional update, made before anything is queued: of two runs
     * at once only one gets the row, and mail that is slow or failing isn't
     * queued again an hour later. It is tried again the next morning instead.
     *
     * The day is compared and stored as a plain Y-m-d string. MariaDB reads it as
     * a date; SQLite compares text, where "2026-01-02" sorts before
     * "2026-01-02 00:00:00", so binding a Carbon would let today match itself.
     */
    private function claim(User $user, CarbonInterface $today, bool $dryRun): bool
    {
        $day = $today->toDateString();

        // toBase() so that a claim doesn't bump updated_at on every user, daily.
        $unclaimed = User::query()
            ->whereKey($user->id)
            ->where(fn (Builder $query) => $query->whereNull('last_alerted_on')->orWhere('last_alerted_on', '<', $day))
            ->toBase();

        return $dryRun ? $unclaimed->exists() : $unclaimed->update(['last_alerted_on' => $day]) === 1;
    }

    /**
     * @param  Collection<int, UserShow>  $userShows
     * @return Collection<int, Episode>
     */
    private function newEpisodes(User $user, Collection $userShows, UserClock $clock, CarbonInterface $from, CarbonInterface $today): Collection
    {
        $byShow = $userShows->keyBy('show_id');

        return Episode::query()
            ->with('show')
            ->whereIn('show_id', $byShow->keys())
            ->airingBetween($from, $today)
            ->unwatchedBy($user->id)
            ->whereNotIn('id', $this->alreadySent($user, new Episode))
            ->orderBy('air_date')
            ->orderBy('season')
            ->orderBy('episode_number')
            ->get()
            ->filter(fn (Episode $episode) => $this->isSinceTracking($episode->air_date, $byShow[$episode->show_id], $clock))
            ->values();
    }

    /** @return Collection<int, Movie> */
    private function newMovies(User $user, UserClock $clock, CarbonInterface $from, CarbonInterface $today): Collection
    {
        $userMovies = $user->movies()->inWatchlist()->get()->keyBy('movie_id');

        return Movie::query()
            ->whereIn('id', $userMovies->keys())
            ->releasingBetween($from, $today)
            ->whereNotIn('id', $this->alreadySent($user, new Movie))
            ->orderBy('release_date')
            ->orderBy('title')
            ->get()
            ->filter(fn (Movie $movie) => $this->isSinceTracking($movie->release_date, $userMovies[$movie->id], $clock))
            ->values();
    }

    /** Ids already delivered to the user. Any channel counts: they were told once. */
    private function alreadySent(User $user, Episode|Movie $type): Builder
    {
        return NotificationSent::query()->about($user, $type->getMorphClass())->select('subject_id');
    }

    /** Whether the date is on or after the day, on the user's calendar, that they added the title. */
    private function isSinceTracking(CarbonInterface $date, UserShow|UserMovie $tracked, UserClock $clock): bool
    {
        $since = $clock->toLocal($tracked->created_at);

        return $since === null || $date->toDateString() >= $since->toDateString();
    }

    /**
     * One email for everything and one push per title, leaving out whatever the
     * user has turned off.
     *
     * @param  Collection<int, Episode>  $episodes
     * @param  Collection<int, Movie>  $movies
     * @return array<int, Alert>
     */
    private function alertsFor(User $user, Collection $episodes, Collection $movies): array
    {
        if ($episodes->isEmpty() && $movies->isEmpty()) {
            return [];
        }

        $alerts = [new DailyAlertEmail($episodes, $movies)];

        foreach ($episodes->groupBy('show_id') as $ofOneShow) {
            $alerts[] = new TitleAlertPush(episodes: $ofOneShow);
        }

        foreach ($movies as $movie) {
            $alerts[] = new TitleAlertPush(movies: new Collection([$movie]));
        }

        return array_values(array_filter($alerts, fn (Alert $alert) => $alert->via($user) !== []));
    }

    /** Names users by id only, so the output can be shared or logged. */
    private function describe(User $user, Alert $alert): void
    {
        $this->line("User {$user->id}: ".($alert instanceof DailyAlertEmail ? 'email' : 'push'));

        foreach ($alert->subjects() as $subject) {
            $this->line('  - '.($subject instanceof Episode
                ? "{$subject->show->title} {$subject->label()} ({$subject->air_date->toDateString()})"
                : "{$subject->title} ({$subject->release_date->toDateString()})"));
        }
    }
}
