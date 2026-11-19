<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * A penalty charged to a vendor.
 *
 * The amount, reason and attribution are write-once. A waiver only moves the
 * status (applied -> waived | reversed) and records who waived it; the money
 * is given back through reversing settlement and wallet entries
 * (VendorPenaltyService::waive). `settlement_id` is the first settlement the
 * penalty was deducted from and is set at most once.
 */
class VendorPenalty extends Model
{
    use WriteOnceRecord;

    public const STATUS_APPLIED = 'applied';

    public const STATUS_WAIVED = 'waived';

    public const STATUS_REVERSED = 'reversed';

    public const STATUSES = [self::STATUS_APPLIED, self::STATUS_WAIVED, self::STATUS_REVERSED];

    public const SOURCE_AUTO = 'auto';

    public const SOURCE_ADMIN = 'admin';

    protected $fillable = [
        'penalty_number',
        'vendor_id',
        'order_id',
        'order_key',
        'reason',
        'trigger',
        'service',
        'description',
        'amount',
        'base_amount',
        'is_grace',
        'rule_snapshot',
        'status',
        'source',
        'created_by',
        'waived_by',
        'waived_reason',
        'waived_at',
        'settlement_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'base_amount' => 'decimal:2',
            'is_grace' => 'boolean',
            'rule_snapshot' => 'array',
            'waived_at' => 'datetime',
        ];
    }

    public function writeOnceLifecycleColumns(): array
    {
        return ['status', 'waived_by', 'waived_reason', 'waived_at', 'settlement_id'];
    }

    protected function writeOnceLifecycleViolation(): ?string
    {
        $from = (string) $this->getRawOriginal('status');

        if ($this->isDirty('status') && ! ($from === self::STATUS_APPLIED && in_array($this->status, [self::STATUS_WAIVED, self::STATUS_REVERSED], true))) {
            return "a {$from} penalty cannot move to {$this->status}";
        }

        if ($this->isDirty(['waived_by', 'waived_reason', 'waived_at']) && ! $this->isDirty('status')) {
            return 'the waiver is recorded only together with the status change';
        }

        if ($this->isDirty('settlement_id') && $this->getRawOriginal('settlement_id') !== null) {
            return 'the settlement link is set once';
        }

        return null;
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function settlement()
    {
        return $this->belongsTo(Settlement::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function waiver()
    {
        return $this->belongsTo(User::class, 'waived_by');
    }
}
