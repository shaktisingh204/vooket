<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Active time one staff member spent on one admin section on one working
 * day, accumulated from admin panel heartbeats (StaffActivityService).
 */
class StaffPresenceDaily extends Model
{
    protected $table = 'staff_presence_daily';

    protected $fillable = ['user_id', 'activity_date', 'section', 'active_seconds', 'heartbeats', 'first_seen_at', 'last_seen_at'];

    protected function casts(): array
    {
        return [
            'activity_date' => 'date:Y-m-d',
            'active_seconds' => 'integer',
            'heartbeats' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
