<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An admin-configurable delivery partner rank (Starter, Pro, Elite, ...).
 * A partner reaches a tier once their completed deliveries, rating and
 * on-time percentage all meet its thresholds. Benefits: an earning incentive
 * % added to each delivery earning and a dispatch priority.
 */
class DeliveryPartnerRankTier extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'min_deliveries',
        'min_rating',
        'min_on_time_percent',
        'incentive_percent',
        'dispatch_priority',
        'benefits',
        'color',
        'sort_order',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'min_deliveries' => 'integer',
            'min_rating' => 'decimal:2',
            'min_on_time_percent' => 'decimal:2',
            'incentive_percent' => 'decimal:2',
            'dispatch_priority' => 'integer',
            'benefits' => 'array',
            'sort_order' => 'integer',
        ];
    }
}
