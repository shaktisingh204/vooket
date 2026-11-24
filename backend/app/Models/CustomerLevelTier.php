<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An admin-configurable customer rank (Bronze, Silver, Gold, Platinum, ...).
 * A customer reaches a tier once both their completed orders + rides count
 * and their spend meet its thresholds.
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
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'min_completed' => 'integer',
            'min_spend' => 'decimal:2',
            'sort_order' => 'integer',
            'benefits' => 'array',
        ];
    }
}
