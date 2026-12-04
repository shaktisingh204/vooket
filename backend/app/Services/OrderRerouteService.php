<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRerouteAttempt;
use App\Models\Product;
use App\Models\Vendor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * R4-7: identifies a nearby alternate vendor that carries the same canonical
 * dish as the rejected order's items, records the attempt, and (on admin
 * confirmation) transfers the order to the picked vendor.
 */
class OrderRerouteService
{
    public const MAX_ATTEMPTS_PER_ORDER = 2;

    /**
     * Record an attempt + return the best candidate vendor (or null). Does
     * not transfer the order; an admin confirms the transfer via
     * {@see self::confirmTransfer()}.
     */
    public function attemptReroute(Order $order, string $reason): ?Vendor
    {
        $attemptsSoFar = OrderRerouteAttempt::where('order_id', $order->id)->count();

        if ($attemptsSoFar >= self::MAX_ATTEMPTS_PER_ORDER) {
            return null;
        }

        $meta = [
            'attempt_index' => $attemptsSoFar + 1,
            'item_count' => $order->items()->count(),
        ];

        $candidate = $this->findCandidate($order, $meta);

        OrderRerouteAttempt::create([
            'order_id' => $order->id,
            'from_vendor_id' => $order->vendor_id,
            'to_vendor_id' => $candidate?->id,
            'reason' => $reason,
            'result' => $candidate !== null ? OrderRerouteAttempt::RESULT_CANDIDATE_FOUND : OrderRerouteAttempt::RESULT_NO_CANDIDATE,
            'meta' => $meta,
        ]);

        return $candidate;
    }

    /**
     * Admin confirms the reroute: flip orders.vendor_id to the candidate and
     * mark the attempt as transferred. Fires an order-transferred event the
     * existing notification pipeline can observe.
     */
    public function confirmTransfer(OrderRerouteAttempt $attempt): OrderRerouteAttempt
    {
        return DB::transaction(function () use ($attempt) {
            $order = Order::query()->whereKey($attempt->order_id)->lockForUpdate()->firstOrFail();
            $fromVendor = Vendor::query()->whereKey($attempt->from_vendor_id)->first();
            $toVendorId = $attempt->to_vendor_id;

            if ($toVendorId === null) {
                throw new \RuntimeException('Reroute attempt has no candidate vendor to transfer to.');
            }

            $toVendor = Vendor::query()->whereKey($toVendorId)->firstOrFail();

            $order->vendor_id = $toVendorId;
            $order->save();

            $meta = $attempt->meta ?? [];
            $meta['confirmed_at'] = now()->toIso8601String();
            $attempt->update([
                'result' => OrderRerouteAttempt::RESULT_TRANSFERRED,
                'meta' => $meta,
            ]);

            // Fire a string-named event the OrderNotificationObserver (or any
            // future listener) can hook; using `event()` with a string avoids
            // introducing a new event class file inside this scoped fix.
            event('order.transferred_to_vendor', [$order->fresh(), $fromVendor, $toVendor]);

            return $attempt->fresh();
        });
    }

    /**
     * Find an alternate vendor in the same zone whose menu covers every
     * canonical dish of the order. When every item lacks a canonical mapping
     * we fall back to matching on product category + similar name so the
     * operator at least sees a candidate instead of a silent "no_candidate".
     * Returns null if nothing qualifies.
     *
     * @param  array<string,mixed>|null  $meta  Receives diagnostic flags such
     *                                          as `no_canonical_mapping` so
     *                                          the attempt row records the
     *                                          coverage gap.
     */
    public function findCandidate(Order $order, ?array &$meta = null): ?Vendor
    {
        $meta = $meta ?? [];

        $canonicalIds = OrderItem::where('order_id', $order->id)
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->whereNotNull('products.canonical_dish_id')
            ->pluck('products.canonical_dish_id')
            ->unique()
            ->values();

        $zoneId = $order->vendor?->zone_id;

        if ($zoneId === null) {
            return null;
        }

        if ($canonicalIds->isNotEmpty()) {
            return Vendor::query()
                ->where('id', '!=', $order->vendor_id)
                ->where('zone_id', $zoneId)
                ->where('is_active', true)
                ->where('status', 'approved')
                ->whereHas('products', function ($q) use ($canonicalIds) {
                    $q->whereIn('canonical_dish_id', $canonicalIds);
                })
                ->get()
                ->sortByDesc(fn (Vendor $v) => $this->coverageScore($v, $canonicalIds))
                ->first();
        }

        // Fallback: no item is canonically mapped. Match on category + name
        // similarity across sibling vendors and surface the coverage gap.
        $meta['no_canonical_mapping'] = true;

        $items = OrderItem::where('order_id', $order->id)
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->select('products.category_id', 'products.name')
            ->get();

        if ($items->isEmpty()) {
            return null;
        }

        $categoryIds = $items->pluck('category_id')->filter()->unique()->values();
        $names = $items->pluck('name')->filter()->unique()->values();

        return Vendor::query()
            ->where('id', '!=', $order->vendor_id)
            ->where('zone_id', $zoneId)
            ->where('is_active', true)
            ->where('status', 'approved')
            ->whereHas('products', function ($q) use ($categoryIds, $names) {
                $q->where(function ($qq) use ($categoryIds, $names) {
                    if ($categoryIds->isNotEmpty()) {
                        $qq->whereIn('category_id', $categoryIds);
                    }
                    if ($names->isNotEmpty()) {
                        $qq->orWhere(function ($qqq) use ($names) {
                            foreach ($names as $name) {
                                $qqq->orWhere('name', 'LIKE', '%'.$name.'%');
                            }
                        });
                    }
                });
            })
            ->first();
    }

    private function coverageScore(Vendor $vendor, Collection $canonicalIds): int
    {
        return Product::where('vendor_id', $vendor->id)
            ->whereIn('canonical_dish_id', $canonicalIds)
            ->distinct('canonical_dish_id')
            ->count();
    }
}
