<?php

namespace App\Console\Commands;

use App\Models\Show;
use App\Services\Shows\ShowSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('app:check-new-episodes')]
#[Description('Refresh episode data for every tracked show')]
class CheckNewEpisodes extends Command
{
    public function handle(ShowSyncService $shows): void
    {
        // Only shows someone is still following: a paused or dropped show
        // costs a TMDB call per run to refresh data nobody is being notified
        // about. Resuming one picks its new episodes up on the next run.
        $tracked = Show::query()
            ->whereHas('userShows', fn ($query) => $query->active())
            ->get();

        // Pooled TMDB fetches; ended shows already synced past their last
        // episode are skipped. Per-show failures are logged inside.
        try {
            $counts = $shows->refreshAll($tracked);
        } catch (Throwable $e) {
            Log::error('Failed to refresh episodes', ['message' => $e->getMessage()]);
            $counts = ['refreshed' => 0, 'skipped' => 0, 'failed' => $tracked->count()];
        }

        $this->info("Refreshed episode data for {$counts['refreshed']} show(s), skipped {$counts['skipped']} settled, {$counts['failed']} failed.");
    }
}
