<?php

namespace App\Models;

use App\Models\Concerns\WriteOnceRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An append-only correction of a commission (a refund taking back part or all
 * of the platform's commission). The commission row itself is never edited;
 * its net value is commission_amount minus the sum of its reversals.
 */
class CommissionReversal extends Model
{
    use WriteOnceRecord;

    public const UPDATED_AT = null;

    protected $fillable = [
        'commission_id',
        'reversal_key',
        'amount',
        'ratio',
        'reason',
        'reference_type',
        'reference_id',
        'recorded_by',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'ratio' => 'decimal:6',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function commission(): BelongsTo
    {
        return $this->belongsTo(Commission::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
