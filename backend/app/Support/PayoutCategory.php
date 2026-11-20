<?php

namespace App\Support;

use App\Models\DeliveryBatch;
use App\Models\Order;
use App\Models\Payout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The four categories the admin payouts page is split into.
 *
 *  - vendor:                   payouts with party_type `vendor`.
 *  - rider:                    payouts with party_type `driver` (ride drivers).
 *  - grocery_schedule_partner: payouts with party_type `delivery_partner` whose
 *                              partner has delivered at least one scheduled
 *                              grocery order (an `order_type = grocery` order
 *                              booked into a delivery slot, the only kind of
 *                              order grocery batching carries) or completed a
 *                              grocery delivery batch.
 *  - partner:                  every other `delivery_partner` payout (food and
 *                              on-demand grocery delivery partners).
 *
 * Partner and grocery schedule partner never overlap: a partner who has done
 * any scheduled grocery delivery is listed under grocery schedule partner
 * only. The rule is read from delivery history, so it holds for payouts
 * requested before the partner's first slot delivery too.
 */
final class PayoutCategory
{
    public const VENDOR = 'vendor';

    public const PARTNER = 'partner';

    public const RIDER = 'rider';

    public const GROCERY_SCHEDULE_PARTNER = 'grocery_schedule_partner';

    public const ALL = [self::VENDOR, self::PARTNER, self::RIDER, self::GROCERY_SCHEDULE_PARTNER];

    public const LABELS = [
        self::VENDOR => 'Vendor',
        self::PARTNER => 'Partner',
        self::RIDER => 'Rider',
        self::GROCERY_SCHEDULE_PARTNER => 'Grocery Schedule Partner',
    ];

    /**
     * Restrict a payout query to one category.
     *
     * @param  Builder<Payout>  $query
     * @return Builder<Payout>
     */
    public static function apply(Builder $query, string $category): Builder
    {
        return match ($category) {
            self::VENDOR => $query->where('payouts.party_type', 'vendor'),
            self::RIDER => $query->where('payouts.party_type', 'driver'),
            self::GROCERY_SCHEDULE_PARTNER => $query->where('payouts.party_type', 'delivery_partner')
                ->whereIn('payouts.delivery_partner_id', self::scheduledGroceryPartnerIds()),
            self::PARTNER => $query->where('payouts.party_type', 'delivery_partner')
                ->where(fn ($q) => $q->whereNull('payouts.delivery_partner_id')
                    ->orWhereNotIn('payouts.delivery_partner_id', self::scheduledGroceryPartnerIds())),
            default => throw new \InvalidArgumentException("Unknown payout category [{$category}]"),
        };
    }

    /**
     * The category of one payout, given the set of scheduled-grocery partner
     * ids (see scheduledGroceryPartnerIdsAmong()). Null for payouts outside the
     * four categories (customer wallet withdrawals).
     *
     * @param  array<int, true>  $scheduledPartnerIds
     */
    public static function of(Payout $payout, array $scheduledPartnerIds): ?string
    {
        return match ($payout->party_type) {
            'vendor' => self::VENDOR,
            'driver' => self::RIDER,
            'delivery_partner' => $payout->delivery_partner_id !== null && isset($scheduledPartnerIds[(int) $payout->delivery_partner_id])
                ? self::GROCERY_SCHEDULE_PARTNER
                : self::PARTNER,
            default => null,
        };
    }

    /**
     * Ids of partners with scheduled grocery delivery history. Never contains
     * NULL, so it is safe inside NOT IN.
     */
    public static function scheduledGroceryPartnerIds(): QueryBuilder
    {
        return DB::query()
            ->fromSub(
                Order::query()
                    ->toBase()
                    ->select('delivery_partner_id')
                    ->where('order_type', 'grocery')
                    ->whereNotNull('delivery_slot_id')
                    ->where('status', 'DELIVERED')
                    ->whereNotNull('delivery_partner_id')
                    ->union(
                        DeliveryBatch::query()
                            ->toBase()
                            ->select('delivery_partner_id')
                            ->where('order_type', 'grocery')
                            ->where('status', DeliveryBatch::STATUS_COMPLETED)
                            ->whereNotNull('delivery_partner_id')
                    ),
                'scheduled_grocery_partners'
            )
            ->select('delivery_partner_id');
    }

    /**
     * Scheduled grocery delivery figures for the given partners, keyed by
     * partner id: delivered slot orders, completed batches and the latest slot
     * delivery. Partners without any are left out.
     *
     * @param  list<int>  $partnerIds
     * @return array<int, array{scheduled_orders_delivered: int, batches_completed: int, last_scheduled_delivery_at: string|null}>
     */
    public static function scheduledGroceryStats(array $partnerIds): array
    {
        if ($partnerIds === []) {
            return [];
        }

        $stats = [];

        Order::query()
            ->toBase()
            ->select('delivery_partner_id', DB::raw('COUNT(*) as delivered_count'), DB::raw('MAX(delivered_at) as last_delivered_at'))
            ->whereIn('delivery_partner_id', $partnerIds)
            ->where('order_type', 'grocery')
            ->whereNotNull('delivery_slot_id')
            ->where('status', 'DELIVERED')
            ->groupBy('delivery_partner_id')
            ->get()
            ->each(function ($row) use (&$stats) {
                $stats[(int) $row->delivery_partner_id] = [
                    'scheduled_orders_delivered' => (int) $row->delivered_count,
                    'batches_completed' => 0,
                    'last_scheduled_delivery_at' => $row->last_delivered_at ? (string) $row->last_delivered_at : null,
                ];
            });

        DeliveryBatch::query()
            ->toBase()
            ->select('delivery_partner_id', DB::raw('COUNT(*) as batch_count'))
            ->whereIn('delivery_partner_id', $partnerIds)
            ->where('order_type', 'grocery')
            ->where('status', DeliveryBatch::STATUS_COMPLETED)
            ->groupBy('delivery_partner_id')
            ->get()
            ->each(function ($row) use (&$stats) {
                $id = (int) $row->delivery_partner_id;
                $stats[$id] ??= ['scheduled_orders_delivered' => 0, 'batches_completed' => 0, 'last_scheduled_delivery_at' => null];
                $stats[$id]['batches_completed'] = (int) $row->batch_count;
            });

        return $stats;
    }
}
