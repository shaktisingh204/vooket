<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit row for one attempt to reroute an order (R4-7) away from a vendor
 * that rejected or timed out. `result` records what happened:
 *  - candidate_found  — we picked a vendor but the transfer is pending;
 *  - no_candidate     — no nearby vendor carries the same canonical dish;
 *  - customer_declined — customer rejected the re-quote;
 *  - transferred      — the order moved to `to_vendor_id`.
 *
 * @property int $id
 * @property int $order_id
 * @property int $from_vendor_id
 * @property ?int $to_vendor_id
 * @property string $reason
 * @property string $result
 * @property ?array $meta
 */
class OrderRerouteAttempt extends Model
{
    use HasFactory;

    public const REASON_REJECTED = 'rejected';

    public const REASON_TIMEOUT = 'timeout';

    public const RESULT_CANDIDATE_FOUND = 'candidate_found';

    public const RESULT_NO_CANDIDATE = 'no_candidate';

    public const RESULT_CUSTOMER_DECLINED = 'customer_declined';

    public const RESULT_TRANSFERRED = 'transferred';

    protected $fillable = ['order_id', 'from_vendor_id', 'to_vendor_id', 'reason', 'result', 'meta'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function fromVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'from_vendor_id');
    }

    public function toVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'to_vendor_id');
    }
}
