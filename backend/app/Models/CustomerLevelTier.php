<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An admin-configurable customer rank (Bronze, Silver, Gold, Platinum, ...).
 * A customer reaches a tier once both their completed orders + rides count
 * and their spend meet its thresholds.
 *
 * Benefits: a member discount % on the item total (capped per order), free
 * delivery above an item total, and priority support. The discount is its
 * own "<Rank> member discount" bill line (CustomerRankBenefitService).
 */
class CustomerLevelTier extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'min_completed',
        'min_spend',
        'sort_order',
        'benefits',
        'color',
        'discount_percent',
        'max_discount',
        'free_delivery_min_order',
        'priority_support',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'min_completed' => 'integer',
            'min_spend' => 'decimal:2',
            'sort_order' => 'integer',
            'benefits' => 'array',
            'discount_percent' => 'decimal:2',
            'max_discount' => 'decimal:2',
            'free_delivery_min_order' => 'decimal:2',
            'priority_support' => 'boolean',
        ];
    }
}
