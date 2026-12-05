<?php

namespace App\Console\Commands;

use App\Models\Movie;
use App\Models\UserMovie;
use App\Notifications\MovieReleased;
use App\Services\Movies\MovieSyncService;
use App\Support\DedupedNotifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('app:check-movie-releases')]
#[Description('Refresh metadata for every tracked movie and notify users whose watchlisted movies release today')]
class CheckMovieReleases extends Command
{
    public function handle(MovieSyncService $movies): void
    {
        $tracked = Movie::query()->whereHas('userMovies')->get();

        // Pooled TMDB fetches, and only for movies that are due — near their
        // release date, undated, or not synced for a week. Per-movie failures
        // are logged inside.
        try {
            $counts = $movies->refreshAll($tracked);
        } catch (Throwable $e) {
            Log::error('Failed to refresh movie metadata', ['message' => $e->getMessage()]);
            $counts = ['refreshed' => 0, 'skipped' => 0, 'failed' => $tracked->count()];
        }

        $this->info("Refreshed metadata for {$counts['refreshed']} movie(s), skipped {$counts['skipped']} not due, {$counts['failed']} failed.");

        $releasingToday = $tracked->filter(
            fn (Movie $movie) => $movie->release_date?->isToday()
        );

        $alreadySent = DedupedNotifier::alreadySent($releasingToday);

        // One grouped query for every movie's watchlisters, rather than one per
        // movie inside the loop below.
        $watchlistedByMovie = UserMovie::query()
            ->whereIn('movie_id', $releasingToday->pluck('id'))
            ->inWatchlist()
            ->with('user.pushSubscriptions') // read by the notification's via()
            ->get()
            ->groupBy('movie_id');

        $notified = 0;

        foreach ($releasingToday as $movie) {
            foreach ($watchlistedByMovie->get($movie->id, collect()) as $userMovie) {
                if (DedupedNotifier::notifyOnce($alreadySent, $userMovie->user, new MovieReleased($movie))) {
                    $notified++;
                }
            }
        }

        $this->info("Sent {$notified} notification(s).");
    }
}
