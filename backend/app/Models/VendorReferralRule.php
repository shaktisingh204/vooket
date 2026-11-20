<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Admin-editable restaurant referral policy, one row per referrer type.
 *
 * A referral from a type whose rule is disabled is not accepted. When the
 * referred vendor delivers `min_delivered_orders` orders within `window_days`
 * of its approval, the referrer is credited `incentive_amount` (₹0 means the
 * referral is tracked without a payout).
 */
class VendorReferralRule extends Model
{
    public const TYPE_VENDOR = 'vendor';

    public const TYPE_DELIVERY_PARTNER = 'delivery_partner';

    public const TYPE_DRIVER = 'driver';

    public const TYPES = [self::TYPE_VENDOR, self::TYPE_DELIVERY_PARTNER, self::TYPE_DRIVER];

    public const TYPE_LABELS = [
        self::TYPE_VENDOR => 'Restaurant / store',
        self::TYPE_DELIVERY_PARTNER => 'Delivery partner',
        self::TYPE_DRIVER => 'Rider (driver)',
    ];

    /**
     * Policy used when no row exists yet for a type.
     *
     * @var array{is_enabled: bool, incentive_amount: string, min_delivered_orders: int, window_days: int}
     */
    public const DEFAULTS = [
        'is_enabled' => true,
        'incentive_amount' => '500.00',
        'min_delivered_orders' => 10,
        'window_days' => 60,
    ];

    protected $fillable = [
        'referrer_type',
        'is_enabled',
        'incentive_amount',
        'min_delivered_orders',
        'window_days',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'incentive_amount' => 'decimal:2',
            'min_delivered_orders' => 'integer',
            'window_days' => 'integer',
        ];
    }

    /**
     * The rule for a referrer type, falling back to the defaults (unsaved).
     */
    public static function forType(string $type): self
    {
        return static::where('referrer_type', $type)->first()
            ?? new static(['referrer_type' => $type] + self::DEFAULTS);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
