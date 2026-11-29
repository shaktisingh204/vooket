<?php

namespace App\Models;

use App\Models\Concerns\RecordsAuditTrail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-state override of a {@see VendorPenaltyRule}'s `amount` (R4-2b). When
 * computing the penalty for a vendor whose `state_id` matches an active row
 * of the rule, the override's amount wins over the rule's own amount.
 *
 * @property int $id
 * @property int $rule_id
 * @property int $state_id
 * @property float $amount
 * @property bool $is_active
 */
class VendorPenaltyRuleStateOverride extends Model
{
    use HasFactory, RecordsAuditTrail;

    protected $fillable = [
        'rule_id',
        'state_id',
        'amount',
        'is_active',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function auditTrailName(): string
    {
        return 'vendor_penalty_rule_state_override';
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(VendorPenaltyRule::class, 'rule_id');
    }

    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }
}
