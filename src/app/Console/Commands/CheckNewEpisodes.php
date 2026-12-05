<?php

namespace App\Console\Commands;

use App\Models\Episode;
use App\Models\Show;
use App\Notifications\NewEpisodeAired;
use App\Services\Shows\ShowSyncService;
use App\Support\DedupedNotifier;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('app:check-new-episodes')]
#[Description('Refresh episode data for every tracked show and notify users whose episodes just aired')]
class CheckNewEpisodes extends Command
{
    public function handle(ShowSyncService $shows): void
    {
        // Only shows someone is still following: a paused or dropped show
        // costs a TMDB call per run to refresh data nobody is being notified
        // about. Resuming one picks its new episodes up on the next run.
        //
        // with('user') here rather than a second query below: these are exactly
        // the rows the notification loop needs to address. pushSubscriptions
        // because the notifications' via() checks them.
        $tracked = Show::query()
            ->whereHas('userShows', fn ($query) => $query->active())
            ->with(['userShows' => fn ($query) => $query->active()->with('user.pushSubscriptions')])
            ->get()
            ->keyBy('id');

        // Pooled TMDB fetches; ended shows already synced past their last
        // episode are skipped. Per-show failures are logged inside.
        try {
            $counts = $shows->refreshAll($tracked);
        } catch (Throwable $e) {
            Log::error('Failed to refresh episodes', ['message' => $e->getMessage()]);
            $counts = ['refreshed' => 0, 'skipped' => 0, 'failed' => $tracked->count()];
        }

        $this->info("Refreshed episode data for {$counts['refreshed']} show(s), skipped {$counts['skipped']} settled, {$counts['failed']} failed.");

        // with('show') because NewEpisodeAired is queued and dereferences
        // $episode->show when the worker renders it — without this, every job
        // re-fetches the same show row.
        $newlyAiredByShow = Episode::query()
            ->with('show')
            ->whereIn('show_id', $tracked->pluck('id'))
            ->airingOn(today())
            ->get()
            ->groupBy('show_id');

        // A newly aired episode un-finishes the show for anyone who had caught
        // up, so it leaves the Finished shelf the day it returns. Only a show
        // with something airing today can have changed that.
        foreach ($newlyAiredByShow->keys() as $showId) {
            foreach ($tracked[$showId]->userShows as $userShow) {
                $userShow->refreshFinishedStatus();
            }
        }

        $alreadySent = DedupedNotifier::alreadySent($newlyAiredByShow->flatten());

        $notified = 0;

        foreach ($newlyAiredByShow as $showId => $newlyAired) {
            foreach ($newlyAired as $episode) {
                // Already loaded above — $newlyAiredByShow is scoped to $tracked.
                foreach ($tracked[$showId]->userShows as $userShow) {
                    if (DedupedNotifier::notifyOnce($alreadySent, $userShow->user, new NewEpisodeAired($episode))) {
                        $notified++;
                    }
                }
            }
        }

        $this->info("Sent {$notified} notification(s).");
    }
}
