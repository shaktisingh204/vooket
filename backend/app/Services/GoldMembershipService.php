<?php

namespace App\Services;

use App\Exceptions\MembershipException;
use App\Models\CustomerLevelTier;
use App\Models\CustomerMembership;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\User;
use App\Services\Pricing\PlatformMarkupService;
use App\Services\Pricing\PricingOptionsService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Vooket Gold membership.
 *
 * A customer gets Gold benefits from either
 *  - a membership in force (bought with the wallet or granted by an admin),
 *    priced from the plan values frozen when it was activated, or
 *  - an active plan that includes the customer's rank for free.
 *
 * Benefits are applied by the cart and order pricing as one separate
 * "Gold discount" bill line, after the platform markup has set the customer
 * item prices:
 *  - extra % off the item total (plus the rank's extra %), capped per order.
 *    An admin chooses (Settings > Pricing options) whether the % is taken on
 *    the full item total before the coupon (default) or on the item total
 *    left after the coupon;
 *  - free delivery (delivery fee and its GST) at or above the plan threshold.
 * The discount is platform-funded: it never reduces the vendor's share or
 * the delivery partner's earning.
 */
class GoldMembershipService
{
    public const BRAND = 'Vooket Gold';

    public const EVENT_PURCHASED = 'gold_membership_purchased';

    public const EVENT_GRANTED = 'gold_membership_granted';

    public const EVENT_CANCELLED = 'gold_membership_cancelled';

    /** Order statuses that do not use up one of the membership's orders. */
    private const NOT_COUNTED_STATUSES = ['CANCELLED', 'cancelled', 'REJECTED', 'rejected', 'FAILED', 'failed', 'EXPIRED', 'expired'];

    public function __construct(
        private CustomerLevelService $levels,
        private WalletService $wallets,
        private CustomerAccountHistoryService $history,
        private AuditService $audit,
        private PricingOptionsService $pricingOptions,
    ) {}

    /**
     * Active plans, in display order.
     *
     * @return EloquentCollection<int, MembershipPlan>
     */
    public function activePlans(): EloquentCollection
    {
        return MembershipPlan::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('price')
            ->get();
    }

    /**
     * The membership in force now (the one that started last).
     */
    public function currentMembership(User $customer): ?CustomerMembership
    {
        return CustomerMembership::query()
            ->where('user_id', $customer->id)
            ->current()
            ->orderByDesc('starts_at')
            ->first();
    }

    /**
     * Orders placed with Gold benefits on this membership.
     */
    public function ordersUsed(CustomerMembership $membership): int
    {
        return Order::query()
            ->where('customer_membership_id', $membership->id)
            ->whereNotIn('status', self::NOT_COUNTED_STATUSES)
            ->count();
    }

    /**
     * Where the customer's Gold benefits come from in a zone, or null.
     *
     * @return array{membership_id: int|null, plan_id: int|null, plan_name: string, source: string, discount_percent: float, max_discount_per_order: float|null, min_order_value: float, free_delivery_min_order: float|null, rank_discounts: list<array<string, mixed>>}|null
     */
    public function benefitSource(?User $customer, ?int $zoneId): ?array
    {
        if ($customer === null) {
            return null;
        }

        $membership = $this->currentMembership($customer);
        if ($membership !== null) {
            $plan = $membership->plan_snapshot;
            $limit = $plan['order_limit'] ?? null;
            $zones = array_map('intval', (array) ($plan['zone_ids'] ?? []));
            $inZone = $zones === [] || ($zoneId !== null && in_array($zoneId, $zones, true));

            if ($inZone && ($limit === null || $this->ordersUsed($membership) < (int) $limit)) {
                return [
                    'membership_id' => $membership->id,
                    'plan_id' => $membership->membership_plan_id,
                    'plan_name' => (string) ($plan['name'] ?? self::BRAND),
                    'source' => 'membership',
                    'discount_percent' => (float) ($plan['discount_percent'] ?? 0),
                    'max_discount_per_order' => isset($plan['max_discount_per_order']) ? (float) $plan['max_discount_per_order'] : null,
                    'min_order_value' => (float) ($plan['min_order_value'] ?? 0),
                    'free_delivery_min_order' => isset($plan['free_delivery_min_order']) ? (float) $plan['free_delivery_min_order'] : null,
                    'rank_discounts' => array_values((array) ($plan['rank_discounts'] ?? [])),
                ];
            }
        }

        $plans = $this->activePlans()->filter(fn (MembershipPlan $plan) => ! empty($plan->included_ranks));
        if ($plans->isEmpty()) {
            return null;
        }

        $rank = $this->levels->levelOf($customer)['slug'];
        $included = $plans->first(fn (MembershipPlan $plan) => $rank !== null
            && in_array($rank, (array) $plan->included_ranks, true)
            && $plan->runsInZone($zoneId));

        if ($included === null) {
            return null;
        }

        return [
            'membership_id' => null,
            'plan_id' => $included->id,
            'plan_name' => $included->name,
            'source' => 'rank',
            'discount_percent' => (float) $included->discount_percent,
            'max_discount_per_order' => $included->max_discount_per_order === null ? null : (float) $included->max_discount_per_order,
            'min_order_value' => (float) $included->min_order_value,
            'free_delivery_min_order' => $included->free_delivery_min_order === null ? null : (float) $included->free_delivery_min_order,
            'rank_discounts' => array_values((array) ($included->rank_discounts ?? [])),
        ];
    }

    /**
     * The "Gold discount" bill line for a cart or order.
     *
     * @param  float  $subtotal  item total at customer (post-markup) prices
     * @param  float  $couponDiscount  the coupon discount on the same items
     * @param  float  $deliveryFee  every delivery charge Gold free delivery waives (base fee + extra distance charge)
     * @param  float  $deliveryGstAmount  the delivery GST on those charges only (never the GST on the weather surcharge)
     * @return array{amount: float, items_discount: float, delivery_waiver: float, free_delivery: bool, discount_percent: float, applies: string, discount_base: float, membership_id: int|null, plan_id: int|null, plan_name: string, source: string}|null
     */
    public function quote(
        ?User $customer,
        ?int $zoneId,
        float $subtotal,
        float $couponDiscount,
        float $deliveryFee,
        float $deliveryGstAmount,
    ): ?array {
        $source = $this->benefitSource($customer, $zoneId);
        if ($source === null || $subtotal <= 0) {
            return null;
        }

        $percent = $source['discount_percent'];
        if ($source['rank_discounts'] !== []) {
            $percent += MembershipPlan::extraDiscountFor($source['rank_discounts'], $this->levels->levelOf($customer)['slug']);
        }
        $percent = min(100.0, max(0.0, $percent));

        // Bill order is an admin choice. Before the coupon (default): Gold is
        // priced on the full markup-priced item total. After the coupon: on
        // the item total left once the coupon is taken off. Either way the
        // coupon line is the customer's own redemption and is never shrunk,
        // the plan cap applies to the Gold line, and the Gold line never
        // takes the items below zero.
        $applies = $this->pricingOptions->goldDiscountApplies();
        $afterCoupon = max(0.0, $subtotal - max(0.0, $couponDiscount));
        $discountBase = $applies === PricingOptionsService::GOLD_AFTER_COUPON ? $afterCoupon : $subtotal;

        $itemsDiscount = 0.0;
        if ($percent > 0 && $subtotal + 0.005 >= $source['min_order_value']) {
            $itemsDiscount = $discountBase * $percent / 100;
            if ($source['max_discount_per_order'] !== null) {
                $itemsDiscount = min($itemsDiscount, $source['max_discount_per_order']);
            }
            $itemsDiscount = min(
                PlatformMarkupService::roundCustomerAmount($itemsDiscount),
                $afterCoupon
            );
        }

        $freeDelivery = $source['free_delivery_min_order'] !== null
            && $subtotal + 0.005 >= $source['free_delivery_min_order']
            && $deliveryFee + $deliveryGstAmount > 0;
        $deliveryWaiver = $freeDelivery ? round($deliveryFee + $deliveryGstAmount, 2) : 0.0;

        $amount = round($itemsDiscount + $deliveryWaiver, 2);
        if ($amount <= 0) {
            return null;
        }

        return [
            'amount' => $amount,
            'items_discount' => round($itemsDiscount, 2),
            'delivery_waiver' => $deliveryWaiver,
            'free_delivery' => $freeDelivery,
            'discount_percent' => round($percent, 2),
            'applies' => $applies,
            'discount_base' => round($discountBase, 2),
            'membership_id' => $source['membership_id'],
            'plan_id' => $source['plan_id'],
            'plan_name' => $source['plan_name'],
            'source' => $source['source'],
        ];
    }

    /**
     * The home strip for a zone: the first active plan running there that
     * gives free delivery, or null.
     *
     * @return array{plan_id: int, plan_name: string, free_delivery_min_order: float, discount_percent: float, text: string}|null
     */
    public function stripForZone(?int $zoneId): ?array
    {
        $plan = $this->activePlans()
            ->first(fn (MembershipPlan $plan) => $plan->free_delivery_min_order !== null && $plan->runsInZone($zoneId));

        if ($plan === null) {
            return null;
        }

        $threshold = (float) $plan->free_delivery_min_order;

        return [
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'free_delivery_min_order' => $threshold,
            'discount_percent' => (float) $plan->discount_percent,
            'text' => $threshold > 0
                ? 'FREE delivery with Gold above ₹'.self::rupees($threshold).' at your location.'
                : 'FREE delivery with Gold at your location.',
        ];
    }

    /**
     * Everything the customer Membership screen shows.
     *
     * @return array<string, mixed>
     */
    public function overview(User $customer, ?int $zoneId): array
    {
        $level = $this->levels->levelOf($customer);
        $tiers = $this->levels->tiers()->values();
        $currentIndex = $level['slug'] === null ? -1 : $tiers->search(fn (CustomerLevelTier $tier) => $tier->slug === $level['slug']);

        $plans = $this->activePlans();

        $rankChart = $tiers->map(function (CustomerLevelTier $tier, int $index) use ($currentIndex, $plans) {
            return [
                'slug' => $tier->slug,
                'name' => $tier->name,
                'color' => $tier->color,
                'min_completed' => (int) $tier->min_completed,
                'min_spend' => (float) $tier->min_spend,
                'benefits' => $tier->benefits ?? [],
                // What the rank gives on every order, applied in pricing.
                'perks' => CustomerRankBenefitService::perks($tier),
                'is_current' => $index === $currentIndex,
                'is_reached' => $currentIndex !== false && $index <= $currentIndex,
                'gold' => $plans->map(fn (MembershipPlan $plan) => [
                    'plan_id' => $plan->id,
                    'included' => in_array($tier->slug, (array) ($plan->included_ranks ?? []), true),
                    'extra_discount_percent' => $plan->extraDiscountFor($plan->rank_discounts, $tier->slug),
                ])->values()->all(),
            ];
        })->all();

        $next = $level['next'];
        $progress = null;
        if ($next !== null) {
            $stats = $level['stats'];
            $parts = [];
            if ($next['min_completed'] > 0) {
                $parts[] = min(1, $stats['completed_count'] / $next['min_completed']);
            }
            if ($next['min_spend'] > 0) {
                $parts[] = min(1, $stats['spend'] / $next['min_spend']);
            }
            $progress = $parts === [] ? 100 : (int) floor(min($parts) * 100);
        }

        $membership = $this->currentMembership($customer);
        $upcoming = CustomerMembership::query()
            ->where('user_id', $customer->id)
            ->where('status', CustomerMembership::STATUS_ACTIVE)
            ->where('starts_at', '>', now())
            ->orderBy('starts_at')
            ->get();

        return [
            'brand' => self::BRAND,
            'rank' => $level + ['progress_percent' => $progress],
            'rank_chart' => $rankChart,
            'plans' => $plans->map(fn (MembershipPlan $plan) => $this->planForCustomer($plan, $customer, $level, $zoneId, $tiers))->values()->all(),
            'membership' => $membership === null ? null : $this->membershipPayload($membership),
            'upcoming' => $upcoming->map(fn (CustomerMembership $row) => $this->membershipPayload($row))->values()->all(),
            'benefit' => $this->benefitSource($customer, $zoneId),
            'wallet_balance' => round((float) $this->wallets->getAvailableBalance($customer, 'customer')->major(), 2),
            'strip' => $this->stripForZone($zoneId),
        ];
    }

    /**
     * Buy a plan with the customer wallet. A purchase while a membership is
     * in force starts when that one ends.
     */
    public function purchase(User $customer, MembershipPlan $plan, ?string $idempotencyKey = null): CustomerMembership
    {
        if ($idempotencyKey !== null) {
            $existing = CustomerMembership::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                if ((int) $existing->user_id !== (int) $customer->id) {
                    throw new MembershipException('This request was already used.', 'idempotency_conflict');
                }

                return $existing;
            }
        }

        $this->assertEligible($customer, $plan);

        $price = round((float) $plan->price, 2);
        $balance = (float) $this->wallets->getAvailableBalance($customer, 'customer')->major();
        if ($price > 0 && $balance + 0.005 < $price) {
            throw new MembershipException(
                'Not enough money in your wallet. Add money to your wallet to join '.self::BRAND.'.',
                'insufficient_wallet_balance',
                ['wallet_balance' => round($balance, 2), 'price' => $price],
            );
        }

        return DB::transaction(function () use ($customer, $plan, $price, $idempotencyKey) {
            User::query()->whereKey($customer->id)->lockForUpdate()->first();

            $startsAt = $this->nextStart($customer);
            $membership = CustomerMembership::create([
                'user_id' => $customer->id,
                'membership_plan_id' => $plan->id,
                'status' => CustomerMembership::STATUS_ACTIVE,
                'source' => CustomerMembership::SOURCE_WALLET,
                'amount_paid' => $price,
                'starts_at' => $startsAt,
                'expires_at' => $startsAt->copy()->addDays((int) $plan->validity_days),
                'plan_snapshot' => $plan->snapshot(),
                'idempotency_key' => $idempotencyKey,
            ]);

            if ($price > 0) {
                try {
                    $transaction = $this->wallets->debit(
                        $customer,
                        'customer',
                        $price,
                        'DEBIT',
                        CustomerMembership::class,
                        $membership->id,
                        self::BRAND." membership: {$plan->name}",
                        'membership:purchase:'.$membership->id,
                        ['membership_id' => $membership->id, 'plan_id' => $plan->id],
                    );
                } catch (RuntimeException $e) {
                    throw new MembershipException('Not enough money in your wallet. Add money to your wallet to join '.self::BRAND.'.', 'insufficient_wallet_balance');
                }

                $membership->forceFill(['wallet_transaction_id' => $transaction->id])->save();
            }

            $this->history->recordByCustomer(
                $customer,
                self::EVENT_PURCHASED,
                self::BRAND." bought: {$plan->name}",
                [],
                ['membership_id' => $membership->id, 'plan' => $plan->name, 'expires_at' => $membership->expires_at->toIso8601String()],
                ['amount_paid' => $price],
            );

            return $membership;
        });
    }

    /**
     * Activate a plan for a customer without payment (admin grant).
     */
    public function grant(User $customer, MembershipPlan $plan, User $admin, string $reason, ?int $days = null): CustomerMembership
    {
        return DB::transaction(function () use ($customer, $plan, $admin, $reason, $days) {
            User::query()->whereKey($customer->id)->lockForUpdate()->first();

            $startsAt = $this->nextStart($customer);
            $membership = CustomerMembership::create([
                'user_id' => $customer->id,
                'membership_plan_id' => $plan->id,
                'status' => CustomerMembership::STATUS_ACTIVE,
                'source' => CustomerMembership::SOURCE_ADMIN,
                'amount_paid' => 0,
                'starts_at' => $startsAt,
                'expires_at' => $startsAt->copy()->addDays($days ?? (int) $plan->validity_days),
                'granted_by' => $admin->id,
                'reason' => Str::limit($reason, 500, ''),
                'plan_snapshot' => $plan->snapshot(),
            ]);

            $values = ['membership_id' => $membership->id, 'plan' => $plan->name, 'expires_at' => $membership->expires_at->toIso8601String()];
            $this->history->record($customer, self::EVENT_GRANTED, $admin, $reason, [], $values);
            $this->audit->log('gold_membership_granted', CustomerMembership::class, $membership->id, [], $values, $reason, 'info', [], $admin);

            return $membership;
        });
    }

    /**
     * End a membership now. Wallet purchases are not refunded automatically;
     * an admin refunds through the wallet adjustment when needed.
     */
    public function cancel(CustomerMembership $membership, User $admin, string $reason): CustomerMembership
    {
        if ($membership->status !== CustomerMembership::STATUS_ACTIVE || $membership->expires_at->lte(now())) {
            throw new MembershipException('This membership is not active.', 'not_active');
        }

        return DB::transaction(function () use ($membership, $admin, $reason) {
            $membership->forceFill([
                'status' => CustomerMembership::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $admin->id,
                'cancel_reason' => Str::limit($reason, 500, ''),
            ])->save();

            $customer = $membership->user;
            $values = ['membership_id' => $membership->id, 'status' => CustomerMembership::STATUS_CANCELLED];
            if ($customer !== null) {
                $this->history->record($customer, self::EVENT_CANCELLED, $admin, $reason, ['status' => CustomerMembership::STATUS_ACTIVE], $values);
            }
            $this->audit->log('gold_membership_cancelled', CustomerMembership::class, $membership->id, ['status' => CustomerMembership::STATUS_ACTIVE], $values, $reason, 'warning', [], $admin);

            return $membership;
        });
    }

    /**
     * Why the customer cannot buy the plan, or null when they can.
     *
     * @param  array<string, mixed>|null  $level
     */
    public function ineligibleReason(User $customer, MembershipPlan $plan, ?array $level = null): ?string
    {
        if (! $plan->is_active) {
            return 'This plan is not available right now.';
        }

        $level ??= $this->levels->levelOf($customer);

        if ($level['slug'] !== null && in_array($level['slug'], (array) ($plan->included_ranks ?? []), true)) {
            return "Already included with your {$level['name']} rank.";
        }

        if ($plan->min_completed_orders > 0 && $level['stats']['completed_orders'] < $plan->min_completed_orders) {
            $remaining = $plan->min_completed_orders - $level['stats']['completed_orders'];

            return "Complete {$remaining} more ".Str::plural('order', $remaining).' to unlock this plan.';
        }

        if ($plan->min_rank !== null) {
            $tiers = $this->levels->tiers()->values();
            $required = $tiers->search(fn (CustomerLevelTier $tier) => $tier->slug === $plan->min_rank);
            $current = $level['slug'] === null ? -1 : $tiers->search(fn (CustomerLevelTier $tier) => $tier->slug === $level['slug']);

            if ($required !== false && ($current === false || $current < $required)) {
                return 'Reach the '.$tiers[$required]->name.' rank to unlock this plan.';
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function membershipPayload(CustomerMembership $membership): array
    {
        $plan = $membership->plan_snapshot;
        $used = $this->ordersUsed($membership);
        $limit = isset($plan['order_limit']) ? (int) $plan['order_limit'] : null;

        return [
            'id' => $membership->id,
            'plan_id' => $membership->membership_plan_id,
            'plan_name' => $plan['name'] ?? self::BRAND,
            'status' => $membership->status,
            'source' => $membership->source,
            'amount_paid' => (float) $membership->amount_paid,
            'starts_at' => $membership->starts_at?->toIso8601String(),
            'expires_at' => $membership->expires_at?->toIso8601String(),
            'days_left' => $membership->expires_at === null ? 0 : max(0, (int) ceil(now()->diffInSeconds($membership->expires_at, false) / 86400)),
            'orders_used' => $used,
            'order_limit' => $limit,
            'orders_left' => $limit === null ? null : max(0, $limit - $used),
            'discount_percent' => (float) ($plan['discount_percent'] ?? 0),
            'free_delivery_min_order' => isset($plan['free_delivery_min_order']) ? (float) $plan['free_delivery_min_order'] : null,
            'max_discount_per_order' => isset($plan['max_discount_per_order']) ? (float) $plan['max_discount_per_order'] : null,
            'reason' => $membership->reason,
            'cancelled_at' => $membership->cancelled_at?->toIso8601String(),
            'cancel_reason' => $membership->cancel_reason,
            'created_at' => $membership->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $level
     * @param  Collection<int, CustomerLevelTier>  $tiers
     * @return array<string, mixed>
     */
    private function planForCustomer(MembershipPlan $plan, User $customer, array $level, ?int $zoneId, $tiers): array
    {
        $rankName = fn (?string $slug) => $slug === null ? null : ($tiers->firstWhere('slug', $slug)?->name ?? $slug);
        $reason = $this->ineligibleReason($customer, $plan, $level);
        $extra = $plan->extraDiscountFor($plan->rank_discounts, $level['slug']);

        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'description' => $plan->description,
            'price' => (float) $plan->price,
            'validity_days' => (int) $plan->validity_days,
            'order_limit' => $plan->order_limit,
            'free_delivery_min_order' => $plan->free_delivery_min_order === null ? null : (float) $plan->free_delivery_min_order,
            'discount_percent' => (float) $plan->discount_percent,
            'your_discount_percent' => round((float) $plan->discount_percent + $extra, 2),
            'max_discount_per_order' => $plan->max_discount_per_order === null ? null : (float) $plan->max_discount_per_order,
            'min_order_value' => (float) $plan->min_order_value,
            'min_completed_orders' => (int) $plan->min_completed_orders,
            'min_rank' => $plan->min_rank,
            'min_rank_name' => $rankName($plan->min_rank),
            'features' => $plan->features ?? [],
            'available_in_your_area' => $plan->runsInZone($zoneId),
            'included_with_your_rank' => $level['slug'] !== null && in_array($level['slug'], (array) ($plan->included_ranks ?? []), true),
            'can_buy' => $reason === null,
            'ineligible_reason' => $reason,
            // Rank-wise list, lowest rank first.
            'rank_benefits' => $tiers->map(fn (CustomerLevelTier $tier) => [
                'rank' => $tier->slug,
                'rank_name' => $tier->name,
                'included' => in_array($tier->slug, (array) ($plan->included_ranks ?? []), true),
                'extra_discount_percent' => $plan->extraDiscountFor($plan->rank_discounts, $tier->slug),
                'total_discount_percent' => round((float) $plan->discount_percent + $plan->extraDiscountFor($plan->rank_discounts, $tier->slug), 2),
                'is_yours' => $tier->slug === $level['slug'],
            ])->values()->all(),
        ];
    }

    private function assertEligible(User $customer, MembershipPlan $plan): void
    {
        $reason = $this->ineligibleReason($customer, $plan);
        if ($reason !== null) {
            throw new MembershipException($reason, 'not_eligible');
        }
    }

    /**
     * A new activation starts now, or when the last queued one ends.
     */
    private function nextStart(User $customer): Carbon
    {
        $latest = CustomerMembership::query()
            ->where('user_id', $customer->id)
            ->where('status', CustomerMembership::STATUS_ACTIVE)
            ->where('expires_at', '>', now())
            ->max('expires_at');

        return $latest === null ? now() : Carbon::parse($latest);
    }

    private static function rupees(float $amount): string
    {
        return fmod($amount, 1.0) === 0.0 ? number_format($amount, 0, '.', ',') : number_format($amount, 2, '.', ',');
    }
}
