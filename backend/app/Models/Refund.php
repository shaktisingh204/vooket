<?php

namespace App\Models;

use App\Models\Concerns\GuardsFinancialRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Refund extends Model
{
    use GuardsFinancialRecord;
    use HasFactory;

    protected $fillable = [
        'refund_number',
        'payment_id',
        'user_id',
        'refundable_type',
        'refundable_id',
        'amount',
        'currency',
        'reason',
        'notes',
        'status',
        'provider_reference',
        'approved_by',
        'approved_at',
        'processed_at',
        'idempotency_key',
        'meta',
    ];

    public function writeOnceAmountColumns(): array
    {
        return ['amount', 'currency'];
    }

    /**
     * FAILED can be retried; a gateway may report a COMPLETED refund as
     * failed afterwards. REJECTED is final.
     */
    public function statusTransitions(): array
    {
        return [
            'REQUESTED' => ['APPROVED', 'REJECTED', 'PROCESSING', 'COMPLETED', 'FAILED'],
            'APPROVED' => ['PROCESSING', 'COMPLETED', 'FAILED', 'REJECTED'],
            'PROCESSING' => ['COMPLETED', 'FAILED'],
            'FAILED' => ['PROCESSING', 'COMPLETED', 'REJECTED'],
            'COMPLETED' => ['FAILED'],
        ];
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'processed_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function refundable()
    {
        return $this->morphTo();
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
