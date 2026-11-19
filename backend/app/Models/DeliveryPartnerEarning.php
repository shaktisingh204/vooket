<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DeliveryPartnerEarning extends Model
{
    use HasFactory;

    /**
     * The earned amounts are write-once; only the payout lifecycle (status,
     * payout link, paid time and notes) moves after insert. A wrong earning
     * is corrected with a wallet adjustment, never by rewriting the row.
     */
    use WriteOnceRecord;

    protected $fillable = [
        'delivery_partner_id',
        'order_id',
        'earning_number',
        'amount',
        'currency',
        'type',
        'status',
        'payout_id',
        'paid_at',
        'idempotency_key',
        'meta',
    ];

    /**
     * @return list<string>
     */
    public function writeOnceLifecycleColumns(): array
    {
        return ['status', 'payout_id', 'paid_at', 'meta'];
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function deliveryPartner()
    {
        return $this->belongsTo(DeliveryPartner::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function payout()
    {
        return $this->belongsTo(Payout::class);
    }
}
