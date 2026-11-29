<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Admin-managed penalty reason for delivery partners and ride drivers.
 *
 * `amount` is rupees for a `fixed` reason and a percentage of the job's
 * earning (the partner's delivery earning or the driver's ride earning) for a
 * `percent` reason, clamped to min/max. A ₹0 amount leaves the amount to the
 * admin case by case. `auto_trigger` names the reliable app signal that may
 * charge this reason automatically; it only does so when `auto_apply` is on
 * and the global partner_penalties.auto_penalties_enabled switch is on.
 */
class PartnerPenaltyReason extends Model
{
    public const APPLIES_TO = ['delivery_partner', 'driver', 'all'];

    public const CHARGE_TYPES = ['fixed', 'percent'];

    /** A driver releases a ride after accepting it (RideService::releaseAssignment). */
    public const TRIGGER_REJECTED_AFTER_ACCEPT = 'rejected_after_accept';

    /**
     * Going offline with an active job. The apps refuse that switch today
     * (DeliveryPartnerController::toggleAvailability, PartnerPresenceService),
     * so nothing fires it yet; the code is kept so the reason can be wired
     * the day a forced-offline signal exists.
     */
    public const TRIGGER_OFFLINE_WITH_ACTIVE_ORDER = 'offline_with_active_order';

    /** R4-9d: fires when the partner's same-day cancellation count crosses the admin-set cap. */
    public const TRIGGER_DAILY_CANCEL_CAP = 'daily_cancel_cap';

    public const TRIGGERS = [
        self::TRIGGER_REJECTED_AFTER_ACCEPT,
        self::TRIGGER_OFFLINE_WITH_ACTIVE_ORDER,
        self::TRIGGER_DAILY_CANCEL_CAP,
    ];

    protected $fillable = [
        'code',
        'label',
        'description',
        'applies_to',
        'charge_type',
        'amount',
        'min_amount',
        'max_amount',
        'is_enabled',
        'requires_note',
        'auto_trigger',
        'auto_apply',
        'is_system',
        'sort_order',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'min_amount' => 'decimal:2',
            'max_amount' => 'decimal:2',
            'is_enabled' => 'boolean',
            'requires_note' => 'boolean',
            'auto_apply' => 'boolean',
            'is_system' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function appliesToParty(string $partyType): bool
    {
        return $this->applies_to === 'all' || $this->applies_to === $partyType;
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
