<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRerouteAttempt;
use App\Models\Product;
use App\Models\Vendor;
use Illuminate\Support\Collection;

/**
 * R4-7 (phase 1): identifies a nearby alternate vendor that carries the
 * same canonical dish as the rejected order's items and records the
 * attempt. The actual order transfer / re-quote flow is a follow-up and
 * requires a product decision on re-pricing UX.
 */
class OrderRerouteService
{
    public const MAX_ATTEMPTS_PER_ORDER = 2;

    /**
     * Record an attempt + return the best candidate vendor (or null). Does
     * not transfer the order.
     */
    public function attemptReroute(Order $order, string $reason): ?Vendor
    {
        $attemptsSoFar = OrderRerouteAttempt::where('order_id', $order->id)->count();

        if ($attemptsSoFar >= self::MAX_ATTEMPTS_PER_ORDER) {
            return null;
        }

        $candidate = $this->findCandidate($order);

        OrderRerouteAttempt::create([
            'order_id' => $order->id,
            'from_vendor_id' => $order->vendor_id,
            'to_vendor_id' => $candidate?->id,
            'reason' => $reason,
            'result' => $candidate !== null ? OrderRerouteAttempt::RESULT_CANDIDATE_FOUND : OrderRerouteAttempt::RESULT_NO_CANDIDATE,
            'meta' => [
                'attempt_index' => $attemptsSoFar + 1,
                'item_count' => $order->items()->count(),
            ],
        ]);

        return $candidate;
    }

    /**
     * Find an alternate vendor in the same zone whose menu covers every
     * canonical dish of the order. Returns null if none qualifies.
     */
    public function findCandidate(Order $order): ?Vendor
    {
        $canonicalIds = OrderItem::where('order_id', $order->id)
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->whereNotNull('products.canonical_dish_id')
            ->pluck('products.canonical_dish_id')
            ->unique()
            ->values();

        if ($canonicalIds->isEmpty()) {
            return null;
        }

        $zoneId = $order->vendor?->zone_id;

        if ($zoneId === null) {
            return null;
        }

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

    private function coverageScore(Vendor $vendor, Collection $canonicalIds): int
    {
        return Product::where('vendor_id', $vendor->id)
            ->whereIn('canonical_dish_id', $canonicalIds)
            ->distinct('canonical_dish_id')
            ->count();
    }
}
