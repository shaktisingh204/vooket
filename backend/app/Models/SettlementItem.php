<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SettlementItem extends Model
{
    use HasFactory;

    /**
     * A settlement line is never edited: a changed amount is booked as an
     * adjustment line (CommissionService) and a refund as a debit line.
     */
    use WriteOnceRecord;

    protected $fillable = [
        'settlement_id',
        'source_type',
        'source_id',
        'amount',
        'direction',
        'description',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'meta' => 'array',
        ];
    }

    public function settlement()
    {
        return $this->belongsTo(Settlement::class);
    }
}
