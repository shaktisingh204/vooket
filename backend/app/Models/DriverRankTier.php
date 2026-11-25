<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An admin-configurable ride driver (rider) rank (Starter, Pro, Elite, ...).
 * A driver reaches a tier once their completed rides, rating and acceptance
 * % meet its minimums and their cancellation % is at or below its maximum.
 * Benefits: an incentive % added to each ride earning and a dispatch
 * priority.
 */
class DriverRankTier extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'min_rides',
        'min_rating',
        'min_acceptance_percent',
        'max_cancellation_percent',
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
            'min_rides' => 'integer',
            'min_rating' => 'decimal:2',
            'min_acceptance_percent' => 'decimal:2',
            'max_cancellation_percent' => 'decimal:2',
            'incentive_percent' => 'decimal:2',
            'dispatch_priority' => 'integer',
            'benefits' => 'array',
            'sort_order' => 'integer',
        ];
    }
}
