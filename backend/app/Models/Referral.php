<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer referred to Vooket by another customer (Refer & Earn).
 *
 * Lifecycle: pending (the referee joined with the code) -> rewarded (the
 * referee completed the qualifying order in time; both wallets credited,
 * exactly once) or expired (the window passed first). A referral the fraud
 * checks stop (same device, same phone / email) is recorded as rejected; an
 * admin can reject a pending one or restore a rejected one.
 */
class Referral extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_REWARDED = 'rewarded';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_REWARDED,
        self::STATUS_EXPIRED,
        self::STATUS_REJECTED,
    ];

    public const SOURCE_SIGNUP = 'signup';

    public const SOURCE_APPLIED = 'applied';

    protected $fillable = [
        'referrer_id',
        'referee_id',
        'referral_code',
        'status',
        'award_amount',
        'award_type',
        'rewarded_at',
        'referrer_reward',
        'referee_reward',
        'required_orders',
        'min_order_amount',
        'source',
        'device_id',
        'signup_ip',
        'expires_at',
        'qualifying_order_id',
        'referrer_transaction_id',
        'referee_transaction_id',
        'referrer_capped',
        'rejection_reason',
        'reviewed_by',
    ];

    protected function casts(): array
    {
        return [
            'award_amount' => 'decimal:2',
            'referrer_reward' => 'decimal:2',
            'referee_reward' => 'decimal:2',
            'min_order_amount' => 'decimal:2',
            'required_orders' => 'integer',
            'referrer_capped' => 'boolean',
            'rewarded_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referee_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function qualifyingOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'qualifying_order_id');
    }
}
