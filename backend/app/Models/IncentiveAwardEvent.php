<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * R4-9c: one earned bonus. Unique per (rule, party, awarded_at) so the
 * cron can be rerun safely.
 */
class IncentiveAwardEvent extends Model
{
    use HasFactory;

    protected $fillable = ['rule_id', 'party_type', 'subject_id', 'awarded_at', 'amount', 'calc_meta'];

    protected function casts(): array
    {
        return [
            'awarded_at' => 'datetime',
            'amount' => 'decimal:2',
            'calc_meta' => 'array',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(IncentiveRule::class, 'rule_id');
    }
}
