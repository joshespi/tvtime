<?php

namespace App\Console\Commands;

use App\Models\Movie;
use App\Services\Movies\MovieSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('app:check-movie-releases')]
#[Description('Refresh metadata for every tracked movie')]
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
    }
}
