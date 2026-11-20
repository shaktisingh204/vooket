<?php

namespace App\Models;

use Database\Factories\StaffTaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A task assigned to an admin staff member.
 *
 * `started_at`, `completed_at`, `time_spent_seconds` and `completed_on_time`
 * are maintained by StaffTaskService on status changes, never by clients.
 */
class StaffTask extends Model
{
    /** @use HasFactory<StaffTaskFactory> */
    use HasFactory, SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_ON_HOLD = 'on_hold';

    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_IN_PROGRESS, self::STATUS_ON_HOLD, self::STATUS_COMPLETED];

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_IN_PROGRESS => 'In Progress',
        self::STATUS_ON_HOLD => 'On Hold',
        self::STATUS_COMPLETED => 'Completed',
    ];

    public const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    protected $fillable = [
        'task_number',
        'title',
        'description',
        'department_id',
        'priority',
        'status',
        'assigned_to',
        'assigned_by',
        'due_at',
        'started_at',
        'completed_at',
        'last_started_at',
        'time_spent_seconds',
        'completed_on_time',
    ];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_started_at' => 'datetime',
            'time_spent_seconds' => 'integer',
            'completed_on_time' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
    }

    /**
     * @return BelongsTo<StaffDepartment, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(StaffDepartment::class, 'department_id');
    }

    /**
     * @return HasMany<StaffTaskUpdate, $this>
     */
    public function updates(): HasMany
    {
        return $this->hasMany(StaffTaskUpdate::class);
    }

    public function isOpen(): bool
    {
        return $this->status !== self::STATUS_COMPLETED;
    }

    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->due_at !== null && $this->due_at->isPast();
    }

    /**
     * Seconds worked so far, including the in-progress run that is still open.
     */
    public function workedSeconds(): int
    {
        $running = $this->status === self::STATUS_IN_PROGRESS && $this->last_started_at !== null
            ? max(0, (int) $this->last_started_at->diffInSeconds(now()))
            : 0;

        return (int) $this->time_spent_seconds + $running;
    }
}
