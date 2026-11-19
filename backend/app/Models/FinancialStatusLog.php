<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per status a payment, refund, payout or settlement has been in:
 * the initial status when the record is created and every transition after
 * it, with who made it and why. Written by GuardsFinancialRecord in the same
 * save as the change itself, and never edited or deleted.
 */
class FinancialStatusLog extends Model
{
    use WriteOnceRecord;

    public const UPDATED_AT = null;

    protected $fillable = [
        'subject_type',
        'subject_id',
        'from_status',
        'to_status',
        'reason',
        'actor_id',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function subject()
    {
        return $this->morphTo();
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
