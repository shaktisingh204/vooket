<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Admin-editable partner / rider referral policy, one row per REFERRED type.
 *
 * When a referred delivery partner (or rider) completes `min_completed_jobs`
 * deliveries (or rides) within `window_days` of their approval, the referrer
 * is credited `incentive_amount` (₹0 tracks the referral without a payout).
 * A referral for a type whose rule is disabled is not accepted.
 */
class FleetReferralRule extends Model
{
    public const TYPE_DELIVERY_PARTNER = 'delivery_partner';

    public const TYPE_DRIVER = 'driver';

    public const TYPES = [self::TYPE_DELIVERY_PARTNER, self::TYPE_DRIVER];

    public const TYPE_LABELS = [
        self::TYPE_DELIVERY_PARTNER => 'Delivery partner',
        self::TYPE_DRIVER => 'Rider (driver)',
    ];

    /**
     * Policy used when no row exists yet for a type.
     *
     * @var array{is_enabled: bool, incentive_amount: string, min_completed_jobs: int, window_days: int}
     */
    public const DEFAULTS = [
        'is_enabled' => true,
        'incentive_amount' => '300.00',
        'min_completed_jobs' => 20,
        'window_days' => 30,
    ];

    protected $fillable = [
        'referred_type',
        'is_enabled',
        'incentive_amount',
        'min_completed_jobs',
        'window_days',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'incentive_amount' => 'decimal:2',
            'min_completed_jobs' => 'integer',
            'window_days' => 'integer',
        ];
    }

    /**
     * The rule for a referred type, falling back to the defaults (unsaved).
     */
    public static function forType(string $type): self
    {
        return static::where('referred_type', $type)->first()
            ?? new static(['referred_type' => $type] + self::DEFAULTS);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
