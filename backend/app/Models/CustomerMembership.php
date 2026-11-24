<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Vooket Gold activation for a customer: bought with the wallet or
 * granted by an admin. The plan values in force are frozen in plan_snapshot,
 * so an admin editing the plan never changes a membership already sold.
 *
 * @property array<string, mixed> $plan_snapshot
 */
class CustomerMembership extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_CANCELLED = 'cancelled';

    public const SOURCE_WALLET = 'wallet';

    public const SOURCE_ADMIN = 'admin';

    protected $fillable = [
        'user_id',
        'membership_plan_id',
        'status',
        'source',
        'amount_paid',
        'starts_at',
        'expires_at',
        'wallet_transaction_id',
        'granted_by',
        'reason',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'plan_snapshot',
        'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'amount_paid' => 'decimal:2',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'plan_snapshot' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id');
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Memberships in force right now.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCurrent(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE)
            ->where('starts_at', '<=', now())
            ->where('expires_at', '>', now());
    }
}
