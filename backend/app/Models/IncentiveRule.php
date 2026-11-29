<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R4-9c: admin-configured incentive rule. Evaluated by a periodic worker
 * (not shipped in this cut) that credits bonuses when a partner crosses
 * the `threshold` of the `trigger` metric.
 */
class IncentiveRule extends Model
{
    use HasFactory;

    public const TRIGGER_ORDERS_COMPLETED = 'orders_completed';

    public const TRIGGER_EARNINGS_CROSSED = 'earnings_crossed';

    public const TRIGGER_ON_TIME_STREAK = 'on_time_streak';

    /** @var list<string> */
    public const TRIGGERS = [self::TRIGGER_ORDERS_COMPLETED, self::TRIGGER_EARNINGS_CROSSED, self::TRIGGER_ON_TIME_STREAK];

    protected $fillable = [
        'name',
        'effective_from',
        'effective_until',
        'zone_id',
        'service',
        'trigger',
        'threshold',
        'bonus_amount',
        'weather_multiplier',
        'festival_multiplier',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_until' => 'date',
            'threshold' => 'decimal:2',
            'bonus_amount' => 'decimal:2',
            'weather_multiplier' => 'decimal:2',
            'festival_multiplier' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }
}
