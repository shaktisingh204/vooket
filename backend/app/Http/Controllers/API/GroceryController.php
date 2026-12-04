<?php

namespace App\Http\Controllers\API;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\Delivery\FoodRestaurantEtaService;
use App\Services\Delivery\GroceryServiceabilityService;
use App\Services\Delivery\GroceryStoreEtaService;
use App\Services\DeliverySlotService;
use App\Services\Food\ProductAvailabilityService;
use App\Services\OrderRulesService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Customer-facing grocery catalogue.
 *
 * Every endpoint below resolves the requested delivery location with
 * {@see GroceryServiceabilityService} and reports the verdict in
 * `meta.serviceability`. When the location cannot be served by Grocery the
 * data collapses to an empty result — the controller never falls back to an
 * unfiltered store, category or product list.
 */
class GroceryController extends BaseController
{
    public function __construct(
        private DeliverySlotService $deliverySlotService,
        private GroceryServiceabilityService $serviceability,
        private GroceryStoreEtaService $storeEta,
    ) {}

    public function stores(Request $request)
    {
        $resolved = $this->serviceability->resolveFromRequest($request);

        $query = Store::where('is_open', true)
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->withAvg('reviews as avg_rating', 'rating');

        $this->serviceability->constrainStores($query, $resolved);

        if ($request->has('search')) {
            $query->where('name', 'like', "%{$request->search}%");
        }

        if ($request->has('latitude') && $request->has('longitude')) {
            $query->orderByRaw('ABS(latitude - ?) + ABS(longitude - ?)', [
                $request->latitude,
                $request->longitude,
            ]);
        } else {
            $query->orderBy('is_featured', 'desc');
        }

        $stores = $query->paginate($request->get('per_page', 15));

        // Server distance/ETA quote per store for the requested location.
        $this->storeEta->attach($stores->getCollection(), FoodRestaurantEtaService::destinationFrom($request));

        return $this->success($stores, '', 200, [
            'serviceability' => $this->serviceability->payload($resolved),
        ]);
    }

    /**
     * A store that exists but cannot deliver to the requested location comes
     * back as `data = null` with the serviceability reason, so clients can
     * render the unavailable-location state instead of a store they may not
     * shop from. A store that does not exist keeps its 404.
     */
    public function storeDetail(Request $request, $id)
    {
        $store = Store::withAvg('reviews as avg_rating', 'rating')
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->withCount('reviews as review_count')
            ->find($id);

        if (! $store) {
            return $this->error('Store not found', null, 404);
        }

        $resolved = $this->serviceability->resolveFromRequest($request);
        $payload = $this->serviceability->payload($resolved);

        if (! $this->serviceability->storeIsServiceable($store, $resolved)) {
            return $this->success(null, 'Store not available at this location', 200, [
                'serviceability' => $payload,
            ]);
        }

        $this->storeEta->attach([$store], FoodRestaurantEtaService::destinationFrom($request));

        return $this->success($store, '', 200, [
            'serviceability' => $payload,
        ]);
    }

    /**
     * Single grocery product for shared / deep links (`/product/{id}`).
     *
     * Only an active product of an approved vendor, listed in a store that
     * vendor owns, is exposed. A product that is sold out or switched off is
     * still returned (with `in_stock = false`) so the app can show it as out of
     * stock instead of "not found". Stock fields match the catalogue listing.
     * A store that cannot deliver to the requested location yields
     * `data = null` with the serviceability reason, exactly like storeDetail.
     */
    public function productDetail(Request $request, $id)
    {
        $product = Product::query()
            ->where('type', 'grocery')
            ->where('is_active', true)
            ->availableNow()
            ->whereNotNull('store_id')
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->whereHas('store', fn ($store) => $store->whereColumn('stores.vendor_id', 'products.vendor_id'))
            ->with([
                'category',
                'brand',
                'inventory',
                'availabilityWindows',
                'store:id,vendor_id,name,slug,logo,cover_image,is_open,latitude,longitude,order_type',
            ])
            ->withOptionGroups()
            ->find($id);

        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $resolved = $this->serviceability->resolveFromRequest($request);
        $meta = ['serviceability' => $this->serviceability->payload($resolved)];

        if (! $this->serviceability->storeIsServiceable($product->store, $resolved)) {
            return $this->success(null, 'Product not available at this location', 200, $meta);
        }

        // The serviceability check lazy-loads the owning vendor; it is an
        // internal record and never part of the public product payload.
        $product->store->makeHidden('vendor');
        $this->attachStock(collect([$product]));

        if (! $product->is_available) {
            $product->setAttribute('in_stock', false);
        }

        return $this->success($product, '', 200, $meta);
    }

    public function products(Request $request, $id)
    {
        $store = Store::whereHas('vendor', OrderRulesService::approvedVendor())->find($id);

        if (! $store) {
            return $this->error('Store not found', null, 404);
        }

        $resolved = $this->serviceability->resolveFromRequest($request);

        // Only the store's own vendor's products: a row whose store_id points
        // at someone else's store must never appear in this catalogue.
        $query = Product::where('store_id', $id)
            ->where('vendor_id', $store->vendor_id)
            ->where('is_active', true)
            ->where('is_available', true)
            ->availableNow()
            ->with(['category', 'brand', 'inventory'])
            ->with(['variationOptions' => fn ($opts) => $opts->with('values')]);

        // A store that cannot deliver to the requested location exposes no
        // catalogue at all, even when its id is called directly.
        if (! $this->serviceability->storeIsServiceable($store, $resolved)) {
            $query->whereRaw('1 = 0');
        }

        if ($request->has('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->has('brand_id')) {
            $query->where('brand_id', $request->brand_id);
        }

        if ($request->has('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', "%{$request->search}%")
                    ->orWhere('description', 'like', "%{$request->search}%");
            });
        }

        if ($request->has('is_veg')) {
            $query->where('is_veg', $request->boolean('is_veg'));
        }

        $products = $query->orderBy('name')->paginate($request->get('per_page', 20));
        $this->attachStock($products->getCollection());

        return $this->success($products, '', 200, [
            'serviceability' => $this->serviceability->payload($resolved),
        ]);
    }

    public function allProducts(Request $request)
    {
        $resolved = $this->serviceability->resolveFromRequest($request);

        $query = Product::where('is_active', true)
            ->where('is_available', true)
            ->availableNow()
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->with(['category', 'brand', 'inventory'])
            ->with(['variationOptions' => fn ($opts) => $opts->with('values')]);

        // Products are only reachable through the store that may deliver to the
        // requested location: an ineligible store's catalogue disappears here
        // just like it does on the store listing.
        $this->serviceability->constrainProducts($query, $resolved);

        if ($request->has('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->has('brand_id')) {
            $query->where('brand_id', $request->brand_id);
        }

        if ($request->has('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', "%{$request->search}%")
                    ->orWhere('description', 'like', "%{$request->search}%");
            });
        }

        if ($request->has('sort')) {
            match ($request->sort) {
                'low' => $query->orderBy('price', 'asc'),
                'high' => $query->orderBy('price', 'desc'),
                default => $query->orderBy('name'),
            };
        } else {
            $query->orderBy('name');
        }

        $products = $query->paginate($request->get('per_page', 20));
        $this->attachStock($products->getCollection());

        return $this->success($products, '', 200, [
            'serviceability' => $this->serviceability->payload($resolved),
        ]);
    }

    public function categories(Request $request)
    {
        $resolved = $this->serviceability->resolveFromRequest($request);

        // The grocery taxonomy only exists for locations Grocery serves; an
        // unserviceable location gets an empty tree rather than a rail it can
        // never get results from.
        if (! ($resolved['serviceable'] ?? false)) {
            return $this->success([], '', 200, [
                'serviceability' => $this->serviceability->payload($resolved),
            ]);
        }

        /**
         * Optional `placement` filter (comma-separated) so a consumer can ask
         * for a single surface, e.g. `?placement=top_navigation,both`. Unknown
         * values are ignored and the payload always exposes each category's
         * `display_placement` so clients may filter the full list themselves.
         */
        $placements = array_values(array_intersect(
            array_map('trim', explode(',', (string) $request->query('placement'))),
            Category::DISPLAY_PLACEMENTS
        ));

        /**
         * The full active grocery tree, not just one level. The Blinkit-style
         * category detail screen reads the selected category's own children
         * (e.g. "Atta, Rice & Dal" -> Atta / Rice / Dal) for its left sidebar,
         * so every nested level must come back with its children. The same
         * active + grocery-type + placement rules apply at every depth, and
         * ordering follows the admin `sort_order` (then name), mirroring the
         * existing `children` relation.
         */
        $all = Category::where('is_active', true)
            ->where(function ($q) {
                $q->where('type', 'grocery')->orWhereNull('type');
            })
            ->when($placements, fn ($q) => $q->whereIn('display_placement', $placements))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $byParent = [];
        foreach ($all as $category) {
            $byParent[(string) $category->parent_id][] = $category;
        }

        $build = function (?int $parentId) use (&$build, $byParent): array {
            $children = [];

            foreach ($byParent[(string) $parentId] ?? [] as $category) {
                $node = $category->toTreeNode();
                $node['children'] = $build((int) $category->id);
                $children[] = $node;
            }

            return $children;
        };

        return $this->success($build(null), '', 200, [
            'serviceability' => $this->serviceability->payload($resolved),
        ]);
    }

    public function brands(Request $request)
    {
        $resolved = $this->serviceability->resolveFromRequest($request);

        $brands = ($resolved['serviceable'] ?? false)
            ? Brand::where('is_active', true)
                ->orderBy('name')
                ->get()
            : collect();

        return $this->success($brands, '', 200, [
            'serviceability' => $this->serviceability->payload($resolved),
        ]);
    }

    /**
     * Bookable delivery slots for a grocery store, grouped by local date.
     *
     * Returns only slots a customer can still take right now: active, inside
     * the booking window, and with spare capacity past the lead time.
     */
    /**
     * Customer-facing stock fields read by the app's "Only N left" /
     * out-of-stock badges: available_quantity = on-hand - reserved (null when
     * the product's stock is not tracked), low_stock_threshold and in_stock.
     * Raw on-hand/reserved counts stay hidden.
     *
     * The grocery listings pass through {@see Product::scopeAvailableNow()}
     * so every row is already in-window; `next_available_at` is still carried
     * on the payload (null for backward compatibility) so the customer app
     * can render "Available at …" wherever an off-schedule product surfaces.
     *
     * @param  Collection<int, Product>  $products
     */
    private function attachStock($products): void
    {
        $availability = app(ProductAvailabilityService::class);

        $products->each(function (Product $product) use ($availability): void {
            $inventory = $product->relationLoaded('inventory') ? $product->inventory : null;
            $tracked = $inventory !== null && $inventory->track_inventory;
            $available = $tracked ? (int) $inventory->available_quantity : null;

            $product->setAttribute('available_quantity', $available);
            $product->setAttribute('low_stock_threshold', $tracked ? $inventory->low_stock_threshold : null);
            $product->setAttribute('in_stock', (bool) ($product->in_stock ?? true) && ($available === null || $available > 0));
            $product->makeHidden('inventory');

            // Listings pass through `availableNow()` so this is null on
            // every in-window row; the field is still carried for forward
            // compatibility and used by the single-product endpoints when
            // the scheduled availability windows are eagerly loaded.
            $nextAvailableAt = null;
            if ($product->relationLoaded('availabilityWindows') && $product->availabilityWindows->isNotEmpty()) {
                $nextAvailableAt = $availability->evaluate($product)['next_available_at'];
            }
            $product->setAttribute('next_available_at', $nextAvailableAt);
        });
    }

    public function deliverySlots(Request $request, ?int $store = null)
    {
        $request->validate([
            'store_id' => 'sometimes|integer|exists:stores,id',
            'days' => 'sometimes|integer|min:1',
        ]);

        $storeId = $store ?? $request->integer('store_id');

        if (! $storeId) {
            return $this->error('store_id is required', null, 422);
        }

        $storeModel = Store::find($storeId);

        if (! $storeModel) {
            return $this->error('Store not found', null, 404);
        }

        // Slots are part of the store's delivery promise: a store the location
        // cannot reach offers no bookable window either.
        $resolved = $this->serviceability->resolveFromRequest($request);

        if (! $this->serviceability->storeIsServiceable($storeModel, $resolved)) {
            return $this->error('Store not available at this location', null, 404);
        }

        $slots = $this->deliverySlotService->availabilityForStore(
            $storeModel,
            $request->has('days') ? $request->integer('days') : null
        );

        return $this->success($slots, '', 200, [
            'serviceability' => $this->serviceability->payload($resolved),
        ]);
    }
}
