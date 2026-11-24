<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Store;
use App\Services\AuditService;
use App\Services\Pricing\PlatformMarkupService;
use App\Support\MealTimes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CatalogController extends BaseController
{
    public function __construct(private readonly AuditService $audit) {}

    /**
     * Relations every outlet row needs to show who runs it and where it is.
     *
     * @var list<string>
     */
    protected const OUTLET_RELATIONS = [
        'vendor:id,business_name,vendor_type,logo,cover_image,status',
        'zone:id,name',
        'district:id,name',
        'state:id,name',
    ];

    // ============ RESTAURANTS ============

    public function restaurants(Request $request)
    {
        $query = Restaurant::with(self::OUTLET_RELATIONS)
            ->inGeography($request->query('state_id'), $request->query('district_id'), $request->query('zone_id'))
            ->withCount(['products', 'orders'])
            ->withSum(['orders' => fn ($q) => $q->where('payment_status', '!=', 'failed')], 'total_amount');

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('cuisine_type', 'like', "%{$search}%");
            });
        }
        if (($request->query('is_featured') ?? null) !== null) {
            $query->where('is_featured', filter_var($request->query('is_featured'), FILTER_VALIDATE_BOOL));
        }
        if (($request->query('is_open') ?? null) !== null) {
            $query->where('is_open', filter_var($request->query('is_open'), FILTER_VALIDATE_BOOL));
        }
        if ($vendorId = $request->query('vendor_id')) {
            $query->where('vendor_id', (int) $vendorId);
        }

        $query->latest();
        $restaurants = $query->paginate($request->integer('per_page', 20));

        return $this->success($restaurants->items(), 'Restaurants retrieved', 200, $this->paginationMeta($restaurants));
    }

    public function restaurantShow(Request $request, int $id)
    {
        $restaurant = Restaurant::with([...self::OUTLET_RELATIONS, 'products' => fn ($q) => $q->with('category:id,name,slug')])
            ->find($id);

        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        return $this->success($restaurant);
    }

    public function toggleRestaurant(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'field' => 'required|in:is_open,is_featured,dine_in,is_veg,is_halal',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $restaurant = Restaurant::find($id);
        if (! $restaurant) {
            return $this->error('Restaurant not found', null, 404);
        }

        $field = $request->input('field');
        $before = (bool) $restaurant->$field;
        $restaurant->update([$field => ! $before]);
        $this->auditToggle('restaurant', $restaurant, $field, $before, $request);

        return $this->success($restaurant->fresh(), 'Restaurant updated');
    }

    // ============ STORES ============

    public function stores(Request $request)
    {
        $query = Store::with(self::OUTLET_RELATIONS)
            ->inGeography($request->query('state_id'), $request->query('district_id'), $request->query('zone_id'))
            ->withCount(['products', 'orders'])
            ->withSum(['orders' => fn ($q) => $q->where('payment_status', '!=', 'failed')], 'total_amount');

        if ($search = $request->query('search')) {
            $query->where('name', 'like', "%{$search}%");
        }
        if ($type = $request->query('store_type')) {
            $query->where('store_type', $type);
        }
        // Dark stores (platform-run, admin-only) have their own admin page;
        // the grocery list hides them.
        if (($request->query('dark') ?? null) !== null) {
            filter_var($request->query('dark'), FILTER_VALIDATE_BOOL)
                ? $query->where('is_dark_store', true)
                : $query->where(fn (Builder $q) => $q->where('is_dark_store', false)->orWhereNull('is_dark_store'));
        }
        if ($vendorId = $request->query('vendor_id')) {
            $query->where('vendor_id', (int) $vendorId);
        }
        if (($request->query('is_featured') ?? null) !== null) {
            $query->where('is_featured', filter_var($request->query('is_featured'), FILTER_VALIDATE_BOOL));
        }

        $query->latest();
        $stores = $query->paginate($request->integer('per_page', 20));

        return $this->success($stores->items(), 'Stores retrieved', 200, $this->paginationMeta($stores));
    }

    public function storeShow(Request $request, int $id)
    {
        $store = Store::with(self::OUTLET_RELATIONS)->find($id);

        if (! $store) {
            return $this->error('Store not found', null, 404);
        }

        return $this->success($store);
    }

    public function toggleStore(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'field' => 'required|in:is_open,is_featured',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $store = Store::find($id);
        if (! $store) {
            return $this->error('Store not found', null, 404);
        }

        $field = $request->input('field');
        $before = (bool) $store->$field;
        $store->update([$field => ! $before]);
        $this->auditToggle('store', $store, $field, $before, $request);

        return $this->success($store->fresh(), 'Store updated');
    }

    // ============ PRODUCTS ============

    public function products(Request $request)
    {
        $query = Product::with([
            'vendor:id,business_name,vendor_type,logo,cover_image',
            'category:id,name,slug',
            'restaurant:id,name',
            'store:id,name',
            'inventory:id,product_id,quantity,reserved_quantity,low_stock_threshold,track_inventory',
        ]);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }
        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }
        if ($vendorId = $request->query('vendor_id')) {
            $query->where('vendor_id', $vendorId);
        }
        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', $categoryId);
        }
        if ($request->hasAny(['state_id', 'district_id', 'zone_id'])) {
            $geography = fn (Builder $outlet) => $outlet->inGeography(
                $request->query('state_id'),
                $request->query('district_id'),
                $request->query('zone_id'),
            );

            $query->where(fn (Builder $q) => $q->whereHas('restaurant', $geography)->orWhereHas('store', $geography));
        }
        if (($request->query('is_active') ?? null) !== null) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOL));
        }
        if ($request->boolean('low_stock')) {
            $query->whereHas('inventory', function ($q) {
                $q->where('track_inventory', true)
                    ->whereColumn('quantity', '<=', 'low_stock_threshold');
            });
        }

        $query->latest();
        $products = $query->paginate($request->integer('per_page', 20));

        // Admin sees both prices: the vendor's own and the customer price.
        return $this->success(PlatformMarkupService::exposeVendorPricing($products->items()), 'Products retrieved', 200, $this->paginationMeta($products));
    }

    public function toggleProduct(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'field' => 'required|in:is_active,is_available,is_featured',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $product = Product::find($id);
        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $field = $request->input('field');

        // "Available" flips the manual switch; stock-driven availability is
        // layered on top by the Product saving hook.
        if ($field === 'is_available') {
            $before = (bool) $product->manual_available;
            $product->update(['manual_available' => ! $before]);
            $this->auditToggle('product', $product, 'manual_available', $before, $request);
        } else {
            $before = (bool) $product->$field;
            $product->update([$field => ! $before]);
            $this->auditToggle('product', $product, $field, $before, $request);
        }

        return $this->success($product->fresh(), 'Product updated');
    }

    /**
     * PUT /admin/products/{id}/meal-times: set the meals a food dish fits on
     * the customer time-of-day rail. An empty list hands the dish back to
     * inference from its name.
     */
    public function updateProductMealTimes(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'meal_times' => 'present|nullable|array|max:4',
            'meal_times.*' => ['string', 'distinct', Rule::in(MealTimes::PERIODS)],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $product = Product::find($id);
        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        if ($product->type !== 'food') {
            return $this->error('Meal times apply to food dishes only.', ['meal_times' => ['Meal times apply to food dishes only.']], 422);
        }

        $before = ['meal_times' => $product->meal_times, 'meal_times_inferred' => (bool) $product->meal_times_inferred];
        $tags = MealTimes::normaliseTags($request->input('meal_times') ?? []);

        $product->meal_times = $tags === [] ? null : $tags;
        if ($tags === []) {
            // Force re-inference even when the stored tags were already chosen.
            $product->meal_times_inferred = true;
        }
        $product->save();

        $this->audit->log(
            action: 'catalog.product.meal_times_updated',
            entityType: Product::class,
            entityId: $product->id,
            oldValues: $before,
            newValues: ['meal_times' => $product->meal_times, 'meal_times_inferred' => (bool) $product->meal_times_inferred],
            description: "Meal times of [{$product->name}] changed by admin",
            meta: ['admin_id' => $request->user()?->id],
        );

        return $this->success(PlatformMarkupService::exposeVendorPricing($product->fresh()), 'Meal times updated');
    }

    /**
     * Attribute a catalogue switch flipped from the admin panel.
     */
    private function auditToggle(string $entity, Restaurant|Store|Product $model, string $field, bool $before, Request $request): void
    {
        $this->audit->log(
            action: "catalog.{$entity}.toggled",
            entityType: $model::class,
            entityId: $model->id,
            oldValues: [$field => $before],
            newValues: [$field => ! $before],
            description: ucfirst($entity)." [{$model->name}] {$field} ".($before ? 'disabled' : 'enabled').' by admin',
            actor: $request->user(),
        );
    }

    protected function paginationMeta($paginator): array
    {
        return [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
