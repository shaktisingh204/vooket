<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A delivery partner or rider referred to the platform by an approved
 * delivery partner or rider.
 *
 * Lifecycle: pending (recorded at registration) -> approved (the referred
 * partner is approved; the qualifying window starts) -> completed (the
 * required deliveries / rides are done in time and the incentive is credited
 * to the referrer's wallet, exactly once). An admin may reject a referral
 * that is not completed; an approved referral whose window passes unmet
 * expires.
 */
class FleetReferral extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_COMPLETED,
        self::STATUS_REJECTED,
        self::STATUS_EXPIRED,
    ];

    public const SOURCE_REGISTRATION = 'registration';

    public const SOURCE_ADMIN = 'admin';

    protected $fillable = [
        'referrer_user_id',
        'referrer_type',
        'referral_code',
        'referred_type',
        'referred_profile_id',
        'referred_user_id',
        'status',
        'source',
        'incentive_amount',
        'required_jobs',
        'window_days',
        'qualifying_jobs',
        'approved_at',
        'expires_at',
        'completed_at',
        'rejected_at',
        'rejection_reason',
        'wallet_transaction_id',
        'created_by',
        'reviewed_by',
    ];

    protected function casts(): array
    {
        return [
            'incentive_amount' => 'decimal:2',
            'referred_profile_id' => 'integer',
            'required_jobs' => 'integer',
            'window_days' => 'integer',
            'qualifying_jobs' => 'integer',
            'approved_at' => 'datetime',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    /**
     * The referred partner's profile (DeliveryPartner or Driver).
     */
    public function referredProfile(): DeliveryPartner|Driver|null
    {
        return $this->referred_type === FleetReferralRule::TYPE_DRIVER
            ? Driver::find($this->referred_profile_id)
            : DeliveryPartner::find($this->referred_profile_id);
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_user_id');
    }

    public function referredUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_user_id');
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
