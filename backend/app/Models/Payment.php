<?php

namespace App\Models;

use App\Models\Concerns\GuardsFinancialRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use GuardsFinancialRecord;
    use HasFactory;

    protected $fillable = [
        'payment_number',
        'user_id',
        'payable_type',
        'payable_id',
        'amount',
        'amount_paise',
        'currency',
        'method',
        'gateway',
        'provider_reference',
        'provider_order_id',
        'provider_payment_id',
        'provider_signature',
        'status',
        'gateway_response',
        'idempotency_key',
        'duplicate_of_payment_id',
        'paid_at',
        'verified_at',
        'failed_at',
        'failure_reason',
    ];

    public function writeOnceAmountColumns(): array
    {
        return ['amount', 'amount_paise', 'currency'];
    }

    /**
     * A failed checkout can still be captured late; a refund that the gateway
     * later reports as failed puts the payment back to SUCCESS.
     */
    public function statusTransitions(): array
    {
        return [
            'INITIATED' => ['PENDING', 'SUCCESS', 'FAILED'],
            'PENDING' => ['SUCCESS', 'FAILED'],
            'FAILED' => ['SUCCESS'],
            'SUCCESS' => ['PARTIALLY_REFUNDED', 'REFUNDED'],
            'PARTIALLY_REFUNDED' => ['REFUNDED', 'SUCCESS'],
            'REFUNDED' => ['PARTIALLY_REFUNDED', 'SUCCESS'],
        ];
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'amount_paise' => 'integer',
            'gateway_response' => 'array',
            'paid_at' => 'datetime',
            'verified_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function payable()
    {
        return $this->morphTo();
    }

    public function paymentTransactions()
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }
}
