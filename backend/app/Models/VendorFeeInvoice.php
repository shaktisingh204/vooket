<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One row per vendor-onboarding-fee invoice: either a single prepay invoice
 * (kind='prepay') or one installment of an EMI schedule (kind='emi'). The
 * running sum of PAID invoices is what populates `vendors.onboarding_fee_paid`.
 *
 * @property int $id
 * @property int $vendor_id
 * @property string $kind
 * @property int|null $installment_number
 * @property string $amount
 * @property string $status
 * @property string|null $source
 * @property string|null $gateway_order_id
 * @property string|null $gateway_payment_id
 * @property int|null $payout_id
 * @property Carbon|null $paid_at
 * @property array|null $meta
 */
class VendorFeeInvoice extends Model
{
    use HasFactory;

    public const KIND_PREPAY = 'prepay';

    public const KIND_EMI = 'emi';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_FAILED = 'failed';

    public const STATUS_WAIVED = 'waived';

    protected $fillable = [
        'vendor_id',
        'kind',
        'installment_number',
        'amount',
        'status',
        'source',
        'gateway_order_id',
        'gateway_payment_id',
        'payout_id',
        'paid_at',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function payout(): BelongsTo
    {
        return $this->belongsTo(Payout::class);
    }
}
