<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DriverEarning extends Model
{
    use HasFactory;

    /**
     * The earned amounts are write-once; only the payout lifecycle (status,
     * payout link, paid time and notes) moves after insert. A wrong earning
     * is corrected with a wallet adjustment, never by rewriting the row.
     */
    use WriteOnceRecord;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    protected $fillable = [
        'driver_id',
        'ride_id',
        'trip_fare',
        'driver_percentage',
        'commission_percentage',
        'commission_amount',
        'earning_amount',
        'currency',
        'status',
        'meta',
    ];

    /**
     * @return list<string>
     */
    public function writeOnceLifecycleColumns(): array
    {
        return ['status', 'meta'];
    }

    protected function casts(): array
    {
        return [
            'trip_fare' => 'decimal:2',
            'driver_percentage' => 'decimal:2',
            'commission_percentage' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'earning_amount' => 'decimal:2',
            'meta' => 'array',
        ];
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function ride()
    {
        return $this->belongsTo(Ride::class);
    }
}
