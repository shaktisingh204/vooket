<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * R4-9a/b: one partner's commitment to a {@see PartnerShiftSlot}. Status
 * `booked` enforces R4-9b (cannot go offline without admin approval) until
 * the shift window ends; `admin_approved_offline = true` lets them pause.
 *
 * @property int $id
 * @property int $shift_id
 * @property string $party_type
 * @property int $subject_id
 * @property float $fee_paid
 * @property string $status
 * @property ?bool $admin_approved_offline
 */
class PartnerShiftBooking extends Model
{
    use HasFactory;

    public const PARTY_DELIVERY_PARTNER = 'delivery_partner';

    public const PARTY_DRIVER = 'driver';

    public const STATUS_BOOKED = 'booked';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_NO_SHOW = 'no_show';

    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'shift_id',
        'party_type',
        'subject_id',
        'fee_paid',
        'payment_reference',
        'status',
        'cancelled_reason',
        'admin_approved_offline',
        'offline_reason',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'fee_paid' => 'decimal:2',
            'admin_approved_offline' => 'boolean',
            'cancelled_at' => 'datetime',
        ];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(PartnerShiftSlot::class, 'shift_id');
    }

    public function isActiveNow(?Carbon $at = null): bool
    {
        if ($this->status !== self::STATUS_BOOKED) {
            return false;
        }

        $shift = $this->shift;

        if ($shift === null) {
            return false;
        }

        $moment = $at ?? now();
        $start = $shift->shift_date->copy()->setTimeFromTimeString($shift->starts_at->format('H:i:s'));
        $end = $shift->shift_date->copy()->setTimeFromTimeString($shift->ends_at->format('H:i:s'));

        if ($end->lte($start)) {
            $end->addDay();
        }

        return $moment->betweenIncluded($start, $end);
    }
}
