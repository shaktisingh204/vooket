<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Admin-editable referral policy. The `customer` row drives Refer & Earn:
 * when a referred customer completes `min_orders_for_reward` delivered
 * orders (each worth at least `min_order_amount_threshold`) within
 * `window_days` of joining, the referee is credited `referee_reward` and the
 * referrer `referrer_reward` in their customer wallets. A referrer stops
 * earning once `max_rewards_per_referrer` rewarded referrals or
 * `max_earnings_per_referrer` rupees are reached (null = no cap). A code can
 * be applied after sign-up within `apply_within_days`, before any order.
 */
class ReferralRule extends Model
{
    use HasFactory;

    public const TYPE_CUSTOMER = 'customer';

    /**
     * Policy used when no customer row exists yet.
     *
     * @var array<string, mixed>
     */
    public const CUSTOMER_DEFAULTS = [
        'user_type' => self::TYPE_CUSTOMER,
        'referrer_reward' => '100.00',
        'referee_reward' => '50.00',
        'reward_type' => 'wallet',
        'min_orders_for_reward' => 1,
        'min_order_amount_threshold' => '100.00',
        'window_days' => 30,
        'apply_within_days' => 7,
        'max_rewards_per_referrer' => null,
        'max_earnings_per_referrer' => null,
        'is_active' => true,
    ];

    protected $fillable = [
        'user_type',
        'referrer_reward',
        'referee_reward',
        'reward_type',
        'min_orders_for_reward',
        'min_order_amount_threshold',
        'window_days',
        'apply_within_days',
        'max_rewards_per_referrer',
        'max_earnings_per_referrer',
        'is_active',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'referrer_reward' => 'decimal:2',
            'referee_reward' => 'decimal:2',
            'min_order_amount_threshold' => 'decimal:2',
            'max_earnings_per_referrer' => 'decimal:2',
            'min_orders_for_reward' => 'integer',
            'window_days' => 'integer',
            'apply_within_days' => 'integer',
            'max_rewards_per_referrer' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * The customer Refer & Earn rule, falling back to the defaults (unsaved).
     */
    public static function customer(): self
    {
        return static::where('user_type', self::TYPE_CUSTOMER)->orderBy('id')->first()
            ?? new static(self::CUSTOMER_DEFAULTS);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
