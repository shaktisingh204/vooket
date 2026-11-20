<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A restaurant / store referred to the platform by a vendor, delivery
 * partner or rider.
 *
 * Lifecycle: pending (recorded at registration) -> approved (the referred
 * vendor is approved; the qualifying window starts) -> completed (the
 * qualifying condition is met and the incentive is credited to the
 * referrer's wallet, exactly once). An admin may reject a referral that is
 * not completed; an approved referral whose window passes unmet expires.
 */
class VendorReferral extends Model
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
        'referred_vendor_id',
        'referred_user_id',
        'status',
        'source',
        'incentive_amount',
        'required_orders',
        'window_days',
        'qualifying_orders',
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
            'required_orders' => 'integer',
            'window_days' => 'integer',
            'qualifying_orders' => 'integer',
            'approved_at' => 'datetime',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    /**
     * Wallet the incentive is credited to for a referrer type.
     */
    public static function walletTypeFor(string $referrerType): string
    {
        return match ($referrerType) {
            VendorReferralRule::TYPE_DELIVERY_PARTNER => 'delivery_partner',
            VendorReferralRule::TYPE_DRIVER => 'driver',
            default => 'vendor',
        };
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_user_id');
    }

    public function referredVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'referred_vendor_id');
    }

    public function referredUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_user_id');
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
