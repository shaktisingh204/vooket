<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * A penalty charged to a delivery partner or a ride driver.
 *
 * The amount, reason and attribution are write-once. A waiver only moves the
 * status (applied -> waived | reversed) and records who waived it; whatever
 * was already recovered from the wallet is credited back
 * (PartnerPenaltyService::waive).
 */
class PartnerPenalty extends Model
{
    use WriteOnceRecord;

    public const PARTY_DELIVERY_PARTNER = 'delivery_partner';

    public const PARTY_DRIVER = 'driver';

    public const PARTY_TYPES = [self::PARTY_DELIVERY_PARTNER, self::PARTY_DRIVER];

    public const STATUS_APPLIED = 'applied';

    public const STATUS_WAIVED = 'waived';

    public const STATUS_REVERSED = 'reversed';

    public const STATUSES = [self::STATUS_APPLIED, self::STATUS_WAIVED, self::STATUS_REVERSED];

    public const SOURCE_AUTO = 'auto';

    public const SOURCE_ADMIN = 'admin';

    protected $fillable = [
        'penalty_number',
        'party_type',
        'delivery_partner_id',
        'driver_id',
        'user_id',
        'zone_id',
        'reason_id',
        'reason_code',
        'reason_label',
        'order_id',
        'ride_id',
        'event_key',
        'trigger',
        'description',
        'amount',
        'base_amount',
        'rule_snapshot',
        'status',
        'source',
        'created_by',
        'waived_by',
        'waived_reason',
        'waived_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'base_amount' => 'decimal:2',
            'rule_snapshot' => 'array',
            'waived_at' => 'datetime',
        ];
    }

    public function writeOnceLifecycleColumns(): array
    {
        return ['status', 'waived_by', 'waived_reason', 'waived_at'];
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

        return null;
    }

    /**
     * The wallet the penalty is recovered from.
     */
    public function walletType(): string
    {
        return $this->party_type === self::PARTY_DRIVER ? 'driver' : 'delivery_partner';
    }

    public function deliveryPartner()
    {
        return $this->belongsTo(DeliveryPartner::class);
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function zone()
    {
        return $this->belongsTo(Zone::class);
    }

    public function reason()
    {
        return $this->belongsTo(PartnerPenaltyReason::class, 'reason_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function ride()
    {
        return $this->belongsTo(Ride::class);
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
