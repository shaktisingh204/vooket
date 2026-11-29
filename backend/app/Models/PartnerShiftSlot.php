<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * R4-9a: a single bookable shift window for a zone + service on a given
 * date. A non-zero `slot_fee` turns the shift paid (scheduled delivery /
 * ride premium slots).
 *
 * @property int $id
 * @property Carbon $shift_date
 * @property ?int $zone_id
 * @property string $service
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property int $capacity
 * @property float $slot_fee
 */
class PartnerShiftSlot extends Model
{
    use HasFactory;

    protected $fillable = [
        'shift_date',
        'zone_id',
        'service',
        'starts_at',
        'ends_at',
        'capacity',
        'slot_fee',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'shift_date' => 'date',
            'starts_at' => 'datetime:H:i:s',
            'ends_at' => 'datetime:H:i:s',
            'slot_fee' => 'decimal:2',
            'capacity' => 'integer',
        ];
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(PartnerShiftBooking::class, 'shift_id');
    }

    public function activeBookingCount(): int
    {
        return $this->bookings()->whereIn('status', ['booked', 'completed'])->count();
    }

    public function hasCapacity(): bool
    {
        return $this->activeBookingCount() < (int) $this->capacity;
    }
}
