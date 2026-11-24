<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Vooket Gold plan configured by an admin.
 *
 * @property list<array{rank: string, extra_discount_percent: float|int|string}>|null $rank_discounts
 * @property list<string>|null $included_ranks
 * @property list<int>|null $zone_ids
 * @property list<string>|null $features
 */
class MembershipPlan extends Model
{
    protected $fillable = [
        'name',
        'description',
        'price',
        'validity_days',
        'order_limit',
        'free_delivery_min_order',
        'discount_percent',
        'max_discount_per_order',
        'min_order_value',
        'min_completed_orders',
        'min_rank',
        'rank_discounts',
        'included_ranks',
        'zone_ids',
        'features',
        'is_active',
        'sort_order',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'validity_days' => 'integer',
            'order_limit' => 'integer',
            'free_delivery_min_order' => 'decimal:2',
            'discount_percent' => 'decimal:2',
            'max_discount_per_order' => 'decimal:2',
            'min_order_value' => 'decimal:2',
            'min_completed_orders' => 'integer',
            'rank_discounts' => 'array',
            'included_ranks' => 'array',
            'zone_ids' => 'array',
            'features' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(CustomerMembership::class);
    }

    /**
     * Whether the plan runs in the zone (a plan without zones runs everywhere).
     */
    public function runsInZone(?int $zoneId): bool
    {
        $zones = array_map('intval', (array) ($this->zone_ids ?? []));

        if ($zones === []) {
            return true;
        }

        return $zoneId !== null && in_array($zoneId, $zones, true);
    }

    /**
     * The values a membership freezes when it is activated.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'price' => (float) $this->price,
            'validity_days' => (int) $this->validity_days,
            'order_limit' => $this->order_limit === null ? null : (int) $this->order_limit,
            'free_delivery_min_order' => $this->free_delivery_min_order === null ? null : (float) $this->free_delivery_min_order,
            'discount_percent' => (float) $this->discount_percent,
            'max_discount_per_order' => $this->max_discount_per_order === null ? null : (float) $this->max_discount_per_order,
            'min_order_value' => (float) $this->min_order_value,
            'rank_discounts' => array_values((array) ($this->rank_discounts ?? [])),
            'zone_ids' => $this->zone_ids === null ? null : array_values(array_map('intval', $this->zone_ids)),
        ];
    }

    /**
     * Extra discount % a customer rank gets on top of the plan discount, read
     * from a plan row or a frozen snapshot.
     *
     * @param  list<array{rank?: string, extra_discount_percent?: float|int|string}>|null  $rankDiscounts
     */
    public static function extraDiscountFor(?array $rankDiscounts, ?string $rank): float
    {
        if ($rank === null) {
            return 0.0;
        }

        foreach ((array) $rankDiscounts as $row) {
            if (($row['rank'] ?? null) === $rank) {
                return (float) ($row['extra_discount_percent'] ?? 0);
            }
        }

        return 0.0;
    }
}
