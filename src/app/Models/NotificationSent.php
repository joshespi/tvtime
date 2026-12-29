<?php

namespace App\Models;

use Database\Factories\NotificationSentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NotificationSent extends Model
{
    /** @use HasFactory<NotificationSentFactory> */
    use HasFactory;

    protected $table = 'notifications_sent';

    protected $fillable = ['user_id', 'subject_type', 'subject_id', 'channel', 'sent_at'];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
        ];
    }

    /**
     * What $user has been told about one kind of thing. The type is required
     * because an episode and a movie can share an id.
     */
    public function scopeAbout(Builder $query, User $user, string $subjectType): Builder
    {
        return $query->where('user_id', $user->id)->where('subject_type', $subjectType);
    }
}
