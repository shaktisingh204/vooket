<?php

namespace App\Models;

use App\Models\Concerns\GuardsFinancialRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payout extends Model
{
    use GuardsFinancialRecord;
    use HasFactory;

    protected $fillable = [
        'payout_number',
        'party_type',
        'vendor_id',
        'driver_id',
        'delivery_partner_id',
        'amount',
        'currency',
        'bank_account_name',
        'bank_account_number',
        'bank_ifsc',
        'bank_name',
        'gateway',
        'provider_reference',
        'utr',
        'status',
        'mode',
        'gateway_response',
        'processed_at',
        'paid_by',
        'idempotency_key',
        'failure_reason',
        'admin_remark',
        'meta',
    ];

    public function writeOnceAmountColumns(): array
    {
        return ['amount', 'currency'];
    }

    /**
     * SUCCESS and FAILED are final.
     */
    public function statusTransitions(): array
    {
        return [
            'PENDING' => ['PROCESSING', 'SUCCESS', 'FAILED'],
            'PROCESSING' => ['SUCCESS', 'FAILED'],
        ];
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'bank_account_number' => 'encrypted',
            'bank_ifsc' => 'encrypted',
            'gateway_response' => 'array',
            'processed_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function settlements()
    {
        return $this->hasMany(Settlement::class);
    }

    /**
     * Every settlement this payout paid (fully or in part), with the amount
     * applied to each in `pivot.amount`.
     */
    public function linkedSettlements()
    {
        return $this->belongsToMany(Settlement::class, 'settlement_payouts')
            ->withPivot('amount')
            ->withTimestamps();
    }

    public function paidBy()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function deliveryPartner()
    {
        return $this->belongsTo(DeliveryPartner::class);
    }
}
