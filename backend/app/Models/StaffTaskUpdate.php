<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of a staff task's timeline: creation, a status change, an edit,
 * a reassignment or a comment. Append-only.
 */
class StaffTaskUpdate extends Model
{
    use WriteOnceRecord;

    public const UPDATED_AT = null;

    public const TYPE_CREATED = 'created';

    public const TYPE_STATUS_CHANGED = 'status_changed';

    public const TYPE_COMMENT = 'comment';

    public const TYPE_UPDATED = 'updated';

    public const TYPE_REASSIGNED = 'reassigned';

    public const TYPE_DELETED = 'deleted';

    protected $fillable = ['staff_task_id', 'user_id', 'type', 'from_status', 'to_status', 'comment', 'meta'];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<StaffTask, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(StaffTask::class, 'staff_task_id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
