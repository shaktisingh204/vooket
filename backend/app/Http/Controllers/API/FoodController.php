<?php

namespace App\Http\Controllers\API;

use App\Models\Category;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\VendorCategory;
use App\Services\Delivery\FoodRestaurantEtaService;
use App\Services\Delivery\FoodServiceabilityService;
use App\Services\Food\ProductAvailabilityService;
use App\Services\Food\RestaurantInsightsService;
use App\Services\Food\RestaurantOpenAlertService;
use App\Services\Food\RestaurantOpeningSchedule;
use App\Services\OrderRulesService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class FoodController extends BaseController
{
    public function __construct(
        private FoodRestaurantEtaService $eta,
        private FoodServiceabilityService $serviceability,
        private RestaurantInsightsService $insights,
        private RestaurantOpeningSchedule $openingSchedule,
    ) {}

    public function restaurants(Request $request)
    {
        // Restaurants the vendor has switched off are still listed (the app
        // badges them "Closed" from `is_open` / `is_open_now`) but sort after
        // the open ones. Ordering stays blocked server-side by OrderRulesService.
        $query = Restaurant::query()
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->with(['vendor:id,business_name,logo,cover_image,zone_id'])
            ->withAvg(['reviews as avg_rating' => fn ($q) => $q->whereIn('status', RestaurantInsightsService::VISIBLE_REVIEW_STATUSES)], 'rating')
            ->withCount(['reviews as review_count' => fn ($q) => $q->whereIn('status', RestaurantInsightsService::VISIBLE_REVIEW_STATUSES)])
            ->orderByDesc('is_open');

        // Zone-based visibility: an unresolvable or unserviceable location
        // yields no restaurants at all (the backend never falls back to a full
        // list), and only outlets inside the resolved Food zone / search radius
        // are listed.
        $resolved = $this->serviceability->resolveFromRequest($request);
        $this->serviceability->constrain($query, $resolved);

        $cuisine = trim((string) $request->input('cuisine', ''));

        if ($cuisine !== '' && strtolower($cuisine) !== 'all') {
            $this->whereServesCuisine($query, $cuisine);
        }

        if ($request->has('search')) {
            $query->where('name', 'like', "%{$request->search}%");
        }

        $categoryIds = $this->resolveCategoryIds($request->input('category'));

        if ($categoryIds !== null) {
            $query->whereHas('products', function ($products) use ($categoryIds) {
                $products->where('is_active', true)
                    ->where('is_available', true)
                    ->where('type', 'food')
                    ->whereIn('category_id', $categoryIds);
            });
        }

        if ($request->has('latitude') && $request->has('longitude')) {
            $query->orderByRaw('ABS(latitude - ?) + ABS(longitude - ?)', [
                $request->latitude,
                $request->longitude,
            ]);
        } else {
            $query->orderBy('is_featured', 'desc');
        }

        $restaurants = $query->paginate($request->get('per_page', 15));

        $this->eta->attach($restaurants->getCollection(), FoodRestaurantEtaService::destinationFrom($request));

        // Listing rows are already limited to restaurants serving this location.
        $this->insights->decorateRestaurants($restaurants->getCollection(), [
            'serviceable' => (bool) ($resolved['serviceable'] ?? false),
            'user' => $request->user('sanctum'),
        ]);

        return $this->success($restaurants, '', 200, [
            'serviceability' => $this->serviceability->payload($resolved),
        ]);
    }

    public function restaurantDetail(Request $request, $id)
    {
        $restaurant = Restaurant::with(['vendor:id,business_name,logo,cover_image,zone_id'])
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->withAvg(['reviews as avg_rating' => fn ($q) => $q->whereIn('status', RestaurantInsightsService::VISIBLE_REVIEW_STATUSES)], 'rating')
            ->withCount(['reviews as review_count' => fn ($q) => $q->whereIn('status', RestaurantInsightsService::VISIBLE_REVIEW_STATUSES)])
            ->find($id);

        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        $restaurant->load([
            'products' => fn ($q) => $q->where('vendor_id', $restaurant->vendor_id)->where('is_active', true)->where('is_available', true),
            'products.category',
            'products.variationOptions' => fn ($opts) => $opts->with('values'),
        ]);

        $this->eta->attach([$restaurant], FoodRestaurantEtaService::destinationFrom($request));

        // Serviceability is only known when the customer location was sent.
        $serviceable = null;
        if ($request->filled('latitude') && $request->filled('longitude')) {
            $serviceable = $this->serviceability->restaurantIsServiceable(
                $restaurant,
                $this->serviceability->resolveFromRequest($request)
            );
        }

        $this->insights->decorateRestaurants([$restaurant], [
            'serviceable' => $serviceable,
            'user' => $request->user('sanctum'),
            'detail' => true,
        ]);
        $this->insights->decorateProducts($restaurant, $restaurant->products);

        return $this->success($restaurant);
    }

    /**
     * Every coupon usable at this restaurant right now (the restaurant's own
     * and the platform's food coupons), best first: the "Offers" sheet of the
     * restaurant page. Codes are applied in the cart.
     */
    public function restaurantOffers($id)
    {
        $restaurant = Restaurant::with(['vendor:id,zone_id'])
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->find($id);

        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        $offers = $this->insights->restaurantOffers($restaurant);

        return $this->success([
            'restaurant_id' => (int) $restaurant->id,
            'count' => count($offers),
            'offers' => $offers,
        ]);
    }

    /**
     * Bookable delivery slots for a scheduled order (next two days, 30-minute
     * slots inside opening hours, at least the minimum lead time ahead).
     */
    public function scheduleSlots($id)
    {
        $restaurant = Restaurant::whereHas('vendor', OrderRulesService::approvedVendor())->find($id);

        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        $status = $this->openingSchedule->status($restaurant);

        return $this->success([
            'restaurant_id' => $restaurant->id,
            'supports_scheduling' => $this->openingSchedule->supportsScheduling($restaurant),
            'is_open_now' => $status['is_open_now'],
            'opens_at_label' => $status['opens_at_label'],
            'timezone' => $this->openingSchedule->timezone(),
            'schedule_slots' => $this->openingSchedule->scheduleSlots($restaurant),
        ]);
    }

    /**
     * Subscribe the customer to a one-time alert when this closed
     * restaurant opens again.
     */
    public function notifyWhenOpen(Request $request, RestaurantOpenAlertService $alerts, $id)
    {
        $restaurant = Restaurant::whereHas('vendor', OrderRulesService::approvedVendor())->find($id);

        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        if ($restaurant->is_open_now) {
            return $this->error("{$restaurant->name} is open now.", ['reason' => ['already_open']], 422);
        }

        $alerts->subscribe($request->user(), $restaurant);

        return $this->success([
            'restaurant_id' => $restaurant->id,
            'notify_subscribed' => true,
            'opens_at_label' => $this->openingSchedule->status($restaurant)['opens_at_label'],
        ], "We'll notify you when {$restaurant->name} opens");
    }

    public function cancelNotifyWhenOpen(Request $request, RestaurantOpenAlertService $alerts, $id)
    {
        $restaurant = Restaurant::find($id);

        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        $alerts->unsubscribe($request->user(), $restaurant);

        return $this->success([
            'restaurant_id' => $restaurant->id,
            'notify_subscribed' => false,
        ], 'Notification turned off');
    }

    public function menu($id)
    {
        $restaurant = Restaurant::whereHas('vendor', OrderRulesService::approvedVendor())->find($id);

        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        // Only the restaurant's own vendor's products: a row whose
        // restaurant_id points at someone else's outlet never reaches this menu.
        $vendorId = $restaurant->vendor_id;

        $categories = Category::whereHas('products', function ($q) use ($id, $vendorId) {
            $q->where('restaurant_id', $id)->where('vendor_id', $vendorId)->where('is_active', true);
        })
            ->with(['products' => function ($q) use ($id, $vendorId) {
                $q->where('restaurant_id', $id)
                    ->where('vendor_id', $vendorId)
                    ->where('is_active', true)
                    ->where('is_available', true)
                    ->with(['addons', 'variants'])
                    ->with(['variationOptions' => fn ($opts) => $opts->orderBy('sort_order')->with('values')]);
            }])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $this->insights->decorateProducts(
            $restaurant,
            $categories->flatMap(fn (Category $category) => $category->products)
        );

        return $this->success($this->groupByMenuSections($categories, $restaurant) ?? $categories);
    }

    /**
     * A restaurant that sorts its dishes into its own menu sections (vendor
     * categories: "Starters", "Breads"...) shows its menu in those sections,
     * in the order it set. Inactive sections are not shown as headings; their
     * dishes, and dishes without a section, are listed under "More items".
     * Returns null when the restaurant uses no active section, so the menu
     * stays grouped by platform category.
     *
     * @param  Collection<int, Category>  $categories
     * @return Collection<int, array<string, mixed>>|null
     */
    private function groupByMenuSections(Collection $categories, Restaurant $restaurant): ?Collection
    {
        $products = $categories->flatMap(fn (Category $category) => $category->products)->values();
        $sectionIds = $products->pluck('vendor_category_id')->filter()->unique()->values();

        if ($sectionIds->isEmpty()) {
            return null;
        }

        $sections = VendorCategory::forVendor($restaurant->vendor_id)
            ->whereIn('id', $sectionIds)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('restaurant_id')->orWhere('restaurant_id', $restaurant->id))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        if ($sections->isEmpty()) {
            return null;
        }

        $productsBySection = $products->groupBy('vendor_category_id');
        $menu = $sections->map(fn (VendorCategory $section) => [
            'id' => $section->id,
            'name' => $section->name,
            'slug' => $section->slug,
            'description' => $section->description,
            'is_menu_section' => true,
            'products' => $productsBySection->get($section->id, collect())->values(),
        ]);

        $unsectioned = $products->reject(fn ($product) => $sections->contains('id', $product->vendor_category_id))->values();
        if ($unsectioned->isNotEmpty()) {
            $menu->push([
                'id' => 0,
                'name' => 'More items',
                'slug' => 'more-items',
                'description' => null,
                'is_menu_section' => false,
                'products' => $unsectioned,
            ]);
        }

        return $menu->values();
    }

    /**
     * Food category rail.
     *
     * With the customer's coordinates (`latitude` / `longitude`) only the
     * categories actually served there are returned: a category (or one of
     * its sub-categories) must hold an active, available dish of a restaurant
     * that delivers to that location, so every tile leads to at least one
     * restaurant (the same rule `/food/restaurants?category=` filters by).
     * Each row carries `restaurant_count`. An unserviceable location gets an
     * empty rail. Without coordinates every active top-level food category
     * is returned (search screen, older clients).
     *
     * A category without its own artwork, or with a seeded placeholder
     * (picsum.photos), shows a photo of one of its dishes instead.
     */
    public function categories(Request $request)
    {
        $categories = Category::where('is_active', true)
            ->whereNull('parent_id')
            ->where(function ($q) {
                $q->where('type', 'food')->orWhereNull('type');
            })
            ->with(['children' => fn ($children) => $children->where('is_active', true)])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $meta = [];
        $restaurants = Restaurant::query()->whereHas('vendor', OrderRulesService::approvedVendor());
        $located = $request->filled('latitude') && $request->filled('longitude');

        if ($located) {
            $resolved = $this->serviceability->resolveFromRequest($request);
            $meta['serviceability'] = $this->serviceability->payload($resolved);

            if (! ($resolved['serviceable'] ?? false)) {
                return $this->success([], '', 200, $meta);
            }

            $this->serviceability->constrain($restaurants, $resolved);
        }

        $dishes = Product::query()
            ->where('type', 'food')
            ->where('is_active', true)
            ->where('is_available', true)
            ->availableNow()
            ->whereNotNull('category_id')
            ->whereIn('restaurant_id', $restaurants->select('restaurants.id'));

        // category id => restaurant ids serving it.
        $servedBy = (clone $dishes)
            ->select('category_id', 'restaurant_id')
            ->distinct()
            ->get()
            ->groupBy('category_id')
            ->map(fn (Collection $rows) => $rows->pluck('restaurant_id')->map(fn ($id) => (int) $id)->all());

        // category id => a dish photo (raw stored value) for the fallback.
        $dishImages = (clone $dishes)
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->selectRaw('category_id, MAX(image) as dish_image')
            ->groupBy('category_id')
            ->pluck('dish_image', 'category_id');

        $rail = $categories
            ->map(function (Category $category) use ($servedBy, $dishImages, $located) {
                $children = $category->children;
                if ($located) {
                    $children = $children->filter(fn (Category $child) => $servedBy->has($child->id))->values();
                    $category->setRelation('children', $children);
                }

                $subtree = array_merge([$category->id], $children->pluck('id')->all());
                $restaurantIds = collect($subtree)->flatMap(fn ($id) => $servedBy->get($id, []))->unique();

                if ($this->isPlaceholderImage($category->getRawOriginal('image'))) {
                    $fallback = collect($subtree)->map(fn ($id) => $dishImages->get($id))->filter()->first();
                    $category->setRawAttributes(array_merge($category->getAttributes(), ['image' => $fallback]));
                }

                $category->setAttribute('restaurant_count', $restaurantIds->count());

                return $category;
            })
            ->when($located, fn (Collection $rows) => $rows->filter(fn (Category $category) => $category->restaurant_count > 0))
            ->sortBy([
                fn (Category $a, Category $b) => (int) $a->sort_order <=> (int) $b->sort_order,
                fn (Category $a, Category $b) => $b->restaurant_count <=> $a->restaurant_count,
                fn (Category $a, Category $b) => strcasecmp((string) $a->name, (string) $b->name),
            ])
            ->values();

        return $this->success($rail, '', 200, $meta);
    }

    /**
     * No artwork, or a seeded stock placeholder that has nothing to do with
     * the category (e.g. picsum.photos/seed/cat-starters).
     */
    private function isPlaceholderImage(mixed $raw): bool
    {
        $raw = trim((string) $raw);

        return $raw === '' || str_contains(strtolower($raw), 'picsum.photos');
    }

    /**
     * Single food item for shared / deep links (`/product/{id}?service=food`).
     *
     * Only an active dish of an approved vendor, sold by a restaurant that
     * vendor owns, is ever exposed. A dish that is temporarily unavailable
     * (sold out or switched off) is still returned with `is_available = false`
     * so the app can say so instead of "not found". When the customer's
     * location cannot be served by the restaurant the item comes back as
     * `data = null` with the Food serviceability reason, mirroring the grocery
     * store/product detail endpoints.
     */
    public function productDetail(Request $request, $id)
    {
        $product = Product::query()
            ->where('type', 'food')
            ->where('is_active', true)
            ->whereNotNull('restaurant_id')
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->whereHas('restaurant', fn ($restaurant) => $restaurant->whereColumn('restaurants.vendor_id', 'products.vendor_id'))
            ->with([
                'category',
                'addons',
                'variants',
                'availabilityWindows',
                'restaurant:id,vendor_id,name,slug,logo,cover_image,is_open,latitude,longitude,cuisine_type',
            ])
            ->withOptionGroups()
            ->find($id);

        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $resolved = $this->serviceability->resolveFromRequest($request);
        $meta = ['serviceability' => $this->serviceability->payload($resolved)];

        if (! $this->serviceability->restaurantIsServiceable($product->restaurant, $resolved)) {
            return $this->success(null, 'Item not available at this location', 200, $meta);
        }

        // The serviceability check lazy-loads the owning vendor; it is an
        // internal record and never part of the public item payload.
        $product->restaurant->makeHidden('vendor');

        // R4-5: expose the scheduled availability window state so the client
        // can render "Available again at …" when the dish is off-schedule.
        $availability = app(ProductAvailabilityService::class)->evaluate($product);
        $product->setAttribute('availability', $availability);
        $product->setAttribute('next_available_at', $availability['next_available_at']);

        return $this->success($product, '', 200, $meta);
    }

    /**
     * Distinct individual cuisines. Restaurants store a comma-separated list
     * ("North Indian, Mughlai"), so each entry is split into its own cuisine
     * and de-duplicated case-insensitively. With a coordinate pair the list is
     * limited to restaurants that can deliver there.
     */
    public function cuisines(Request $request)
    {
        $query = Restaurant::where('is_open', true)
            ->whereHas('vendor', OrderRulesService::approvedVendor())
            ->whereNotNull('cuisine_type');

        $meta = [];

        if ($request->filled('latitude') && $request->filled('longitude')) {
            $resolved = $this->serviceability->resolveFromRequest($request);
            $this->serviceability->constrain($query, $resolved);
            $meta['serviceability'] = $this->serviceability->payload($resolved);
        }

        // Ordered so the spelling shown for a cuisine listed with different
        // casing ("North Indian" / "north indian") is stable: the oldest
        // restaurant's wins.
        $cuisines = $query->orderBy('restaurants.id')->pluck('cuisine_type')
            ->flatMap(fn ($value) => explode(',', (string) $value))
            ->map(fn ($cuisine) => trim($cuisine))
            ->filter()
            ->unique(fn ($cuisine) => mb_strtolower($cuisine))
            ->sort(fn ($a, $b) => strcasecmp($a, $b))
            ->values();

        return $this->success($cuisines, '', 200, $meta);
    }

    /**
     * Match one cuisine against the restaurant's comma-separated
     * `cuisine_type`, as a whole entry: "Indian" never matches "North Indian".
     * Comparison ignores case and spacing so "north indian" matches
     * "North Indian, Mughlai".
     */
    private function whereServesCuisine(Builder $query, string $cuisine): void
    {
        $token = mb_strtolower(preg_replace('/\s+/u', '', $cuisine) ?? '');
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $token);
        $column = "LOWER(REPLACE(restaurants.cuisine_type, ' ', ''))";

        $query->where(function ($match) use ($column, $token, $escaped) {
            $match->whereRaw("{$column} = ?", [$token])
                ->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$escaped.',%'])
                ->orWhereRaw("{$column} LIKE ? ESCAPE '!'", ['%,'.$escaped])
                ->orWhereRaw("{$column} LIKE ? ESCAPE '!'", ['%,'.$escaped.',%']);
        });
    }

    /**
     * Resolve the optional `category` query parameter (a Food category ID or
     * slug) into the category tree IDs used to filter restaurants by the food
     * products they actually sell.
     *
     * Returns null when no category filter is requested, so callers keep the
     * default unfiltered listing. An unknown category resolves to an empty
     * array, which intentionally matches no restaurants instead of falling back
     * to the full list.
     *
     * @return array<int, int>|null
     */
    private function resolveCategoryIds(mixed $category): ?array
    {
        if ($category === null || $category === '') {
            return null;
        }

        if (is_string($category) && strtolower($category) === 'all') {
            return null;
        }

        $model = Category::query()
            ->where('type', 'food')
            ->where(fn ($query) => $query->where('id', $category)->orWhere('slug', $category))
            ->first();

        if (! $model) {
            return [];
        }

        return $model->subtreeIds();
    }
}
