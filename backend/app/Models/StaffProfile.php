<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Staff details of an admin-panel user: department, staff ID, designation
 * and responsibilities, plus the presence the heartbeat keeps current.
 */
class StaffProfile extends Model
{
    protected $fillable = [
        'user_id',
        'department_id',
        'employee_code',
        'designation',
        'responsibilities',
        'last_active_at',
        'current_section',
        'current_path',
    ];

    protected function casts(): array
    {
        return [
            'responsibilities' => 'array',
            'last_active_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<StaffDepartment, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(StaffDepartment::class, 'department_id');
    }

    public function isOnline(): bool
    {
        return $this->last_active_at !== null
            && $this->last_active_at->gte(now()->subSeconds((int) config('staff.online_window_seconds', 180)));
    }
}
