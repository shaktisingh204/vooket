<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A vendor change that waits for an admin: new weekly opening hours, or a
 * changed payout bank account. Nothing in `payload` takes effect until an
 * admin approves the request (VendorChangeRequestService::approve).
 */
class VendorChangeRequest extends Model
{
    public const TYPE_OPENING_HOURS = 'opening_hours';

    public const TYPE_BANK_DETAILS = 'bank_details';

    /** @var list<string> */
    public const TYPES = [self::TYPE_OPENING_HOURS, self::TYPE_BANK_DETAILS];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** Replaced by a newer request of the same type before review. */
    public const STATUS_SUPERSEDED = 'superseded';

    /** The vendor went back to the values already in force. */
    public const STATUS_CANCELLED = 'cancelled';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_SUPERSEDED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'vendor_id',
        'type',
        'status',
        'payload',
        'previous',
        'requested_by',
        'reviewed_by',
        'reviewed_at',
        'review_note',
    ];

    /**
     * Requested values are only exposed through the presenters, which mask
     * bank details for the vendor.
     *
     * @var list<string>
     */
    protected $hidden = ['payload', 'previous'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'previous' => 'encrypted:array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @param  Builder<VendorChangeRequest>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
