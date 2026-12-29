<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

#[Signature('app:prune-unverified-users')]
#[Description('Delete week-old accounts that never confirmed their email and track nothing')]
class PruneUnverifiedUsers extends Command
{
    private const GRACE_DAYS = 7;

    /** Marks every account from before confirmation existed as confirmed. */
    private const REQUIRED_MIGRATION = '2026_12_28_000003_verify_existing_users';

    public function handle(): int
    {
        // The scheduler picks up new code before a deploy has migrated. Until this
        // migration has run (or if it failed), long-standing accounts look
        // unconfirmed too, and would be deleted.
        if (! DB::table('migrations')->where('migration', self::REQUIRED_MIGRATION)->exists()) {
            $this->error('Existing accounts have not been marked as confirmed yet. Run the migrations first.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays(self::GRACE_DAYS);

        // Tracking anything spares an account: changing the email on a profile
        // also clears the confirmation, and that person's list must survive it.
        // updated_at gives an older account that just changed its email the full
        // grace period too, rather than none.
        // One statement, so an account confirmed or used while this runs can't be
        // picked first and deleted afterwards.
        $deleted = User::query()
            ->whereNull('email_verified_at')
            ->where('created_at', '<', $cutoff)
            ->where('updated_at', '<', $cutoff)
            ->whereDoesntHave('shows')
            ->whereDoesntHave('movies')
            ->whereDoesntHave('watchStatuses')
            ->delete();

        // A count only: addresses don't belong in the log.
        Log::info('Pruned unverified accounts.', ['count' => $deleted]);

        $this->info("Deleted {$deleted} unverified account(s).");

        return self::SUCCESS;
    }
}
