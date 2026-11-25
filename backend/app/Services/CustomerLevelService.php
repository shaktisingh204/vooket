<?php

namespace App\Services;

use App\Models\CustomerAccountEvent;
use App\Models\CustomerLevelTier;
use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Customer rank / level.
 *
 * A customer's tier is the highest admin-configured tier whose thresholds
 * are both met by:
 *  - completed activity: delivered orders + completed rides, and
 *  - spend: total of delivered orders + fares of completed rides.
 * An admin may pin a tier (`users.customer_level_override`); every override
 * is recorded in the customer account history.
 */
class CustomerLevelService
{
    /** @var list<string> */
    public const COMPLETED_ORDER_STATUSES = ['DELIVERED', 'delivered', 'COMPLETED', 'completed'];

    public const MAX_TIERS = 10;

    /** @var Collection<int, CustomerLevelTier>|null */
    private ?Collection $tiers = null;

    public function __construct(
        private CustomerAccountHistoryService $history,
        private AuditService $audit,
    ) {}

    /**
     * Tiers from lowest to highest.
     *
     * @return Collection<int, CustomerLevelTier>
     */
    public function tiers(): Collection
    {
        return $this->tiers ??= CustomerLevelTier::query()
            ->orderBy('sort_order')
            ->orderBy('min_completed')
            ->orderBy('min_spend')
            ->get();
    }

    /**
     * Adds the aggregates levelOf() reads, so a customer list is ranked
     * without one query per row.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function withLevelAggregates(Builder $query): Builder
    {
        return $query
            ->withCount([
                'orders as completed_orders_count' => fn ($q) => $q->whereIn('status', self::COMPLETED_ORDER_STATUSES),
                'rides as completed_rides_count' => fn ($q) => $q->where('status', Ride::STATUS_COMPLETED),
            ])
            ->withSum(['orders as completed_orders_spend' => fn ($q) => $q->whereIn('status', self::COMPLETED_ORDER_STATUSES)], 'total_amount')
            ->withSum(['rides as completed_rides_spend' => fn ($q) => $q->where('status', Ride::STATUS_COMPLETED)], 'final_fare');
    }

    /**
     * @return array{completed_orders: int, completed_rides: int, completed_count: int, spend: float}
     */
    public function statsOf(User $customer): array
    {
        if (array_key_exists('completed_orders_count', $customer->getAttributes())) {
            $orders = (int) $customer->getAttribute('completed_orders_count');
            $rides = (int) $customer->getAttribute('completed_rides_count');
            $spend = (float) $customer->getAttribute('completed_orders_spend') + (float) $customer->getAttribute('completed_rides_spend');
        } else {
            $orders = Order::query()->where('user_id', $customer->id)->whereIn('status', self::COMPLETED_ORDER_STATUSES)->count();
            $rides = Ride::query()->where('user_id', $customer->id)->where('status', Ride::STATUS_COMPLETED)->count();
            $spend = (float) Order::query()->where('user_id', $customer->id)->whereIn('status', self::COMPLETED_ORDER_STATUSES)->sum('total_amount')
                + (float) Ride::query()->where('user_id', $customer->id)->where('status', Ride::STATUS_COMPLETED)->sum('final_fare');
        }

        return [
            'completed_orders' => $orders,
            'completed_rides' => $rides,
            'completed_count' => $orders + $rides,
            'spend' => round($spend, 2),
        ];
    }

    /**
     * The customer's level, the computed one, and progress to the next tier.
     *
     * @return array{slug: string|null, name: string|null, is_override: bool, computed_slug: string|null, computed_name: string|null, stats: array{completed_orders: int, completed_rides: int, completed_count: int, spend: float}, next: array{slug: string, name: string, min_completed: int, min_spend: float, remaining_completed: int, remaining_spend: float}|null}
     */
    public function levelOf(User $customer): array
    {
        $stats = $this->statsOf($customer);
        $tiers = $this->tiers();

        // Thresholds never decrease (replaceTiers enforces it), so the met
        // tiers form a prefix: the last met tier is the level and the first
        // unmet one is the next goal.
        $computed = null;
        $next = null;
        foreach ($tiers as $tier) {
            if ($stats['completed_count'] >= $tier->min_completed && (float) $tier->min_spend <= $stats['spend'] + 0.005) {
                $computed = $tier;
            } elseif ($next === null) {
                $next = $tier;
            }
        }

        $override = $customer->customer_level_override
            ? $tiers->firstWhere('slug', $customer->customer_level_override)
            : null;
        $effective = $override ?? $computed;

        return [
            'slug' => $effective?->slug,
            'name' => $effective?->name,
            'is_override' => $override !== null,
            'computed_slug' => $computed?->slug,
            'computed_name' => $computed?->name,
            'stats' => $stats,
            'next' => $next === null ? null : [
                'slug' => $next->slug,
                'name' => $next->name,
                'min_completed' => (int) $next->min_completed,
                'min_spend' => (float) $next->min_spend,
                'remaining_completed' => max(0, (int) $next->min_completed - $stats['completed_count']),
                'remaining_spend' => round(max(0, (float) $next->min_spend - $stats['spend']), 2),
            ],
        ];
    }

    /**
     * Replace the whole tier table. Tiers are given lowest first; both
     * thresholds must not decrease from one tier to the next.
     *
     * @param  list<array{slug: string, name: string, min_completed: int, min_spend: float|int|string, benefits?: list<string>|null, color?: string|null}>  $tiers
     * @return Collection<int, CustomerLevelTier>
     */
    public function replaceTiers(array $tiers, User $admin): Collection
    {
        if ($tiers === [] || count($tiers) > self::MAX_TIERS) {
            throw new InvalidArgumentException('Provide between 1 and '.self::MAX_TIERS.' tiers.');
        }

        $slugs = array_map(fn ($tier) => (string) $tier['slug'], $tiers);
        if (count(array_unique($slugs)) !== count($slugs)) {
            throw new InvalidArgumentException('Each tier needs a unique key.');
        }

        $previous = null;
        foreach ($tiers as $tier) {
            if ($previous !== null
                && ((int) $tier['min_completed'] < (int) $previous['min_completed'] || (float) $tier['min_spend'] < (float) $previous['min_spend'])) {
                throw new InvalidArgumentException('Each tier must need at least as many completed orders/rides and as much spend as the tier below it.');
            }
            $previous = $tier;
        }

        $before = $this->snapshot();

        DB::transaction(function () use ($tiers, $admin, $slugs) {
            CustomerLevelTier::query()->whereNotIn('slug', $slugs)->delete();

            // A pin on a removed tier would dangle: clear it and record the
            // change on each affected customer's history.
            User::query()
                ->whereNotNull('customer_level_override')
                ->whereNotIn('customer_level_override', $slugs)
                ->lockForUpdate()
                ->each(function (User $customer) use ($admin) {
                    $old = $customer->customer_level_override;
                    $customer->forceFill(['customer_level_override' => null])->save();
                    $this->history->record(
                        $customer,
                        CustomerAccountEvent::EVENT_LEVEL_OVERRIDDEN,
                        $admin,
                        "Level \"{$old}\" was removed from the customer levels; the computed level applies.",
                        ['customer_level_override' => $old],
                        ['customer_level_override' => null],
                    );
                });

            foreach (array_values($tiers) as $index => $tier) {
                CustomerLevelTier::query()->updateOrCreate(
                    ['slug' => (string) $tier['slug']],
                    [
                        'name' => (string) $tier['name'],
                        'min_completed' => (int) $tier['min_completed'],
                        'min_spend' => round((float) $tier['min_spend'], 2),
                        'sort_order' => $index + 1,
                        // Older clients send only thresholds: keep what is saved.
                        ...(array_key_exists('benefits', $tier) ? ['benefits' => self::cleanBenefits($tier['benefits'])] : []),
                        ...(array_key_exists('color', $tier) ? ['color' => blank($tier['color']) ? null : (string) $tier['color']] : []),
                        ...self::benefitValues($tier),
                        'updated_by' => $admin->id,
                    ]
                );
            }
        });

        $this->tiers = null;

        $this->audit->log(
            'customer_level_tiers_updated',
            CustomerLevelTier::class,
            null,
            ['tiers' => $before],
            ['tiers' => $this->snapshot()],
            'Customer level thresholds updated',
            'info',
            [],
            $admin,
        );

        return $this->tiers();
    }

    /**
     * Pin a tier on a customer (or clear the pin with null). Recorded in the
     * customer account history.
     */
    public function override(User $customer, ?string $slug, User $admin, string $reason): User
    {
        if ($slug !== null && ! $this->tiers()->contains('slug', $slug)) {
            throw new InvalidArgumentException('Unknown customer level.');
        }

        $old = $customer->customer_level_override;

        if ($old === $slug) {
            throw new InvalidArgumentException('The customer already has this level setting.');
        }

        DB::transaction(function () use ($customer, $slug, $admin, $reason, $old) {
            $customer->forceFill(['customer_level_override' => $slug])->save();

            $this->history->record(
                $customer,
                CustomerAccountEvent::EVENT_LEVEL_OVERRIDDEN,
                $admin,
                $reason,
                ['customer_level_override' => $old],
                ['customer_level_override' => $slug],
            );

            $this->audit->log(
                'customer_level_overridden',
                User::class,
                $customer->id,
                ['customer_level_override' => $old],
                ['customer_level_override' => $slug],
                $reason,
                'info',
                [],
                $admin,
            );
        });

        return $customer;
    }

    /**
     * The rank benefit values a tier payload carries (member discount %, its
     * per-order cap, free delivery threshold, priority support). A field
     * left out keeps what is saved.
     *
     * @param  array<string, mixed>  $tier
     * @return array<string, mixed>
     */
    private static function benefitValues(array $tier): array
    {
        $values = [];
        if (array_key_exists('discount_percent', $tier)) {
            $values['discount_percent'] = round((float) ($tier['discount_percent'] ?? 0), 2);
        }
        foreach (['max_discount', 'free_delivery_min_order'] as $field) {
            if (array_key_exists($field, $tier)) {
                $values[$field] = $tier[$field] === null || $tier[$field] === '' ? null : round((float) $tier[$field], 2);
            }
        }
        if (array_key_exists('priority_support', $tier)) {
            $values['priority_support'] = (bool) $tier['priority_support'];
        }

        return $values;
    }

    /**
     * Trimmed, non-empty benefit lines (null when there are none).
     *
     * @return list<string>|null
     */
    public static function cleanBenefits(mixed $benefits): ?array
    {
        $lines = array_values(array_filter(
            array_map(fn ($line) => trim((string) $line), is_array($benefits) ? $benefits : []),
            fn (string $line) => $line !== ''
        ));

        return $lines === [] ? null : $lines;
    }

    /**
     * @return list<array{slug: string, name: string, min_completed: int, min_spend: float, benefits: list<string>|null}>
     */
    private function snapshot(): array
    {
        return CustomerLevelTier::query()->orderBy('sort_order')->get()
            ->map(fn (CustomerLevelTier $tier) => [
                'slug' => $tier->slug,
                'name' => $tier->name,
                'min_completed' => (int) $tier->min_completed,
                'min_spend' => (float) $tier->min_spend,
                'benefits' => $tier->benefits,
                'discount_percent' => (float) $tier->discount_percent,
                'max_discount' => $tier->max_discount === null ? null : (float) $tier->max_discount,
                'free_delivery_min_order' => $tier->free_delivery_min_order === null ? null : (float) $tier->free_delivery_min_order,
                'priority_support' => (bool) $tier->priority_support,
            ])->values()->all();
    }
}
