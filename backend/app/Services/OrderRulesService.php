<?php

namespace App\Services;

use App\Exceptions\OrderRuleException;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Restaurant;
use App\Models\Store;
use App\Models\Vendor;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Customer-side ordering rules shared by the cart and order placement:
 * the outlet must be approved, open and inside its operating hours, a variant
 * must belong to its product, and the requested quantity must be in stock.
 */
class OrderRulesService
{
    public function __construct(private RestaurantOperatingHoursService $hours) {}

    /**
     * Reject the request unless the product's vendor/outlet can take an order now.
     *
     * @param  bool  $scheduled  true for a grocery order booked into a future
     *                           delivery slot: the store need not be open now.
     */
    public function assertOutletAcceptingOrders(Product $product, bool $scheduled = false, ?CarbonInterface $now = null): void
    {
        $vendor = $product->vendor_id ? Vendor::find($product->vendor_id) : null;

        if (! $this->isVendorApproved($vendor)) {
            throw new OrderRuleException('This store is not accepting orders right now.', 'vendor_not_approved');
        }

        $outlet = $this->outletFor($product);

        if ($outlet === null || $scheduled) {
            return;
        }

        $name = $outlet->name ?: $vendor->business_name;

        if (! $outlet->is_open) {
            throw new OrderRuleException("{$name} is currently closed and not accepting orders.", 'outlet_closed');
        }

        if (! $this->isWithinOperatingHours($outlet, $now)) {
            throw new OrderRuleException("{$name} is outside its operating hours. Please try again when it opens.", 'outside_hours');
        }
    }

    /**
     * Whether a grocery store can take scheduled orders while closed now.
     */
    public function supportsScheduledDelivery(Product $product): bool
    {
        $outlet = $this->outletFor($product);

        return $outlet instanceof Store && (bool) $outlet->supports_scheduled_delivery;
    }

    /**
     * whereHas('vendor', ...) constraint that keeps unapproved or deactivated
     * vendors out of customer listings.
     */
    public static function approvedVendor(): \Closure
    {
        return fn ($vendor) => $vendor->where('status', 'approved')->where('is_active', true);
    }

    public function isVendorApproved(?Vendor $vendor): bool
    {
        return $vendor !== null
            && $vendor->status === 'approved'
            && $vendor->is_active !== false;
    }

    /**
     * The variant must exist, be active and belong to the product.
     */
    public function resolveVariant(Product $product, mixed $variantId): ?ProductVariant
    {
        if ($variantId === null || $variantId === '') {
            return null;
        }

        $variant = ProductVariant::where('id', (int) $variantId)
            ->where('product_id', $product->id)
            ->first();

        if (! $variant) {
            throw new OrderRuleException('The selected variant does not belong to this product.', 'variant_mismatch');
        }

        if (! $variant->is_active || $variant->in_stock === false) {
            throw new OrderRuleException("The selected option of \"{$product->name}\" is no longer available.", 'variant_unavailable');
        }

        return $variant;
    }

    /**
     * Reject when tracked stock cannot cover the requested quantity.
     */
    public function assertStockAvailable(Product $product, ?int $variantId, int $quantity): void
    {
        if ($product->in_stock === false) {
            throw new OrderRuleException("\"{$product->name}\" is out of stock.", 'out_of_stock');
        }

        $inventory = Inventory::where('product_id', $product->id)
            ->where('product_variant_id', $variantId)
            ->first();

        if (! $inventory || ! $inventory->track_inventory) {
            return;
        }

        $available = (int) $inventory->available_quantity;

        if ($quantity > $available) {
            throw new OrderRuleException(
                $available > 0
                    ? "Only {$available} of \"{$product->name}\" left in stock."
                    : "\"{$product->name}\" is out of stock.",
                'out_of_stock',
                ['product_id' => $product->id, 'available' => $available, 'requested' => $quantity]
            );
        }
    }

    /**
     * Restaurant for food products, store for grocery products.
     */
    public function outletFor(Product $product): Restaurant|Store|null
    {
        if ($product->restaurant_id) {
            return Restaurant::find($product->restaurant_id);
        }

        if ($product->store_id) {
            return Store::find($product->store_id);
        }

        return null;
    }

    /**
     * Weekly hours ({day:0-6, open, close, closed}, as written by
     * PUT /vendor/hours and the admin dark-store form) win when configured,
     * evaluated exactly like the customer-facing is_open_now flag (including
     * yesterday's overnight window). Otherwise the single daily
     * opens_at/closes_at window when both are set. An outlet without any
     * configured hours is treated as always open.
     */
    public function isWithinOperatingHours(Model $outlet, ?CarbonInterface $now = null): bool
    {
        $now ??= now();
        $weekly = WeeklyOperatingHours::extract($outlet->opening_hours ?? null);

        if ($weekly !== null) {
            return WeeklyOperatingHours::isOpenAt($weekly, $now);
        }

        if (! $outlet->opens_at || ! $outlet->closes_at) {
            return true;
        }

        return $this->hours->isOpenNow($outlet->opens_at, $outlet->closes_at, $now);
    }
}
