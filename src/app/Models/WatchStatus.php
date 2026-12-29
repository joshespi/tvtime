<?php

namespace App\Models;

use App\Support\UserClock;
use Database\Factories\WatchStatusFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WatchStatus extends Model
{
    /** @use HasFactory<WatchStatusFactory> */
    use HasFactory;

    protected $table = 'watch_status';

    protected $fillable = ['user_id', 'episode_id', 'watched_at'];

    protected function casts(): array
    {
        return [
            'watched_at' => 'datetime',
        ];
    }

    /**
     * Marks the given episodes watched now for a user, creating or refreshing
     * their watch rows in one statement.
     *
     * @param  iterable<int>  $episodeIds
     */
    public static function markWatched(int $userId, iterable $episodeIds): void
    {
        $now = now();
        $rows = [];

        foreach ($episodeIds as $episodeId) {
            $rows[] = ['user_id' => $userId, 'episode_id' => $episodeId, 'watched_at' => $now];
        }

        if ($rows !== []) {
            static::upsert($rows, ['user_id', 'episode_id'], ['watched_at']);
        }
    }

    /**
     * Moves a watched episode to another day on the user's calendar ($date is
     * Y-m-d); see UserClock::timestampOnDate() for the time it gets. The show's
     * status only depends on what is watched, not when, so it isn't re-derived.
     */
    public function changeWatchedDate(string $date): void
    {
        $watchedAt = app(UserClock::class)->timestampOnDate($this->watched_at, $date);

        if ($watchedAt !== null) {
            $this->update(['watched_at' => $watchedAt]);
        }
    }

    /** Rows that currently count as watched — unwatching nulls watched_at rather than deleting. */
    public function scopeWatched(Builder $query): Builder
    {
        return $query->whereNotNull('watched_at');
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(Episode::class);
    }
}
