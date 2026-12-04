<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Admin-editable penalty policy, one row per reason.
 *
 * `amount` is rupees for a `fixed` rule and a percentage of the order value
 * (merchandise subtotal) for a `percent` rule, clamped to min/max. The first
 * `free_per_month` automatic penalties of the reason in a calendar month are
 * free (recorded at ₹0 as a warning). The `other` rule defaults to a fixed
 * ₹50 (client request: other issues are charged too); setting its amount to
 * 0 leaves the amount to the admin case by case, so nothing is charged
 * automatically.
 */
class VendorPenaltyRule extends Model
{
    public const REASON_OUT_OF_STOCK = 'out_of_stock';

    public const REASON_STORE_CLOSED = 'store_closed';

    public const REASON_OTHER = 'other';

    public const REASONS = [self::REASON_OUT_OF_STOCK, self::REASON_STORE_CLOSED, self::REASON_OTHER];

    public const CHARGE_TYPES = ['fixed', 'percent'];

    public const APPLIES_TO = ['food', 'grocery', 'all'];

    public const REASON_LABELS = [
        self::REASON_OUT_OF_STOCK => 'Out of stock',
        self::REASON_STORE_CLOSED => 'Store closed / too busy',
        self::REASON_OTHER => 'Other issue',
    ];

    protected $fillable = [
        'reason',
        'label',
        'description',
        'is_system',
        'is_enabled',
        'charge_type',
        'amount',
        'min_amount',
        'max_amount',
        'free_per_month',
        'applies_to',
        'updated_by',
    ];

    protected $casts = [
        'is_system' => 'boolean',
        'is_enabled' => 'boolean',
        'amount' => 'decimal:2',
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
        'free_per_month' => 'integer',
    ];

    /**
     * Per-state overrides of this rule's `amount` (R4-2b). An active override
     * whose `state_id` matches the charged vendor's registered state wins.
     */
    public function stateOverrides()
    {
        return $this->hasMany(VendorPenaltyRuleStateOverride::class, 'rule_id');
    }

    /**
     * The effective base amount for `$vendor`: either the active state
     * override for the vendor's `state_id`, or this rule's own `amount`.
     */
    public function effectiveAmountForVendor(?Vendor $vendor): string
    {
        if ($vendor?->state_id !== null) {
            $override = $this->stateOverrides()
                ->where('state_id', $vendor->state_id)
                ->where('is_active', true)
                ->first();

            if ($override !== null) {
                return (string) $override->amount;
            }
        }

        return (string) $this->amount;
    }

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'amount' => 'decimal:2',
            'min_amount' => 'decimal:2',
            'max_amount' => 'decimal:2',
            'free_per_month' => 'integer',
        ];
    }

    public function appliesToService(?string $service): bool
    {
        return $this->applies_to === 'all' || $service === null || $this->applies_to === $service;
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
