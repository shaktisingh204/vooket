<?php

namespace App\Http\Controllers\API\Vendor;

use App\Exceptions\StaleInventoryException;
use App\Http\Controllers\API\BaseController;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\VendorCategory;
use App\Services\AuditService;
use App\Services\InventoryService;
use App\Services\Pricing\PlatformMarkupService;
use App\Services\ProductOptionService;
use App\Support\MealTimes;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductController extends BaseController
{
    /**
     * Values accepted by the products.unit_type column.
     *
     * @var list<string>
     */
    private const UNIT_TYPES = ['item', 'kg', 'g', 'l', 'ml', 'pack', 'dozen', 'piece'];

    public function index(Request $request)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $query = Product::where('vendor_id', $vendor->id)
            ->with(['category:id,name,slug', 'vendorCategory:id,name', 'inventory'])
            ->withCount('variants')
            ->withCount('variationOptions as option_groups_count');

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%");
            });
        }
        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', $categoryId);
        }
        if (($request->query('is_active') ?? null) !== null) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOL));
        }
        if (($request->query('is_available') ?? null) !== null) {
            $query->where('is_available', filter_var($request->query('is_available'), FILTER_VALIDATE_BOOL));
        }
        // stock=low: tracked stock at/below its threshold but not sold out; stock=out: sold out.
        if ($request->query('stock') === 'low') {
            $query->where('in_stock', true)->whereHas('inventory', fn ($inventory) => $inventory->lowStock());
        } elseif ($request->query('stock') === 'out') {
            $query->where('in_stock', false);
        }

        $products = $query->latest()->paginate($request->integer('per_page', 20));

        return $this->success(PlatformMarkupService::exposeVendorPricing($products->items()), 'Products retrieved', 200, [
            'pagination' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ],
        ]);
    }

    public function categories(Request $request)
    {
        $vendor = $request->user()->vendor;
        $type = $vendor && $vendor->vendor_type === 'grocery' ? 'grocery' : 'food';

        return $this->success(Category::where('type', $type)->orderBy('sort_order')->get());
    }

    /**
     * The markup this vendor's prices get, so the product form can show a
     * read-only "Customer price" preview next to each price input. The
     * preview uses the same rounding as the server (above ₹0.50 up).
     */
    public function pricing(Request $request)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $markup = app(PlatformMarkupService::class);
        $service = $vendor->vendor_type === 'grocery' ? 'grocery' : 'food';
        $enabled = $markup->isEnabled() && ! $vendor->is_dark_store;

        return $this->success([
            'enabled' => $enabled,
            'service' => $service,
            'markup_percent' => $enabled ? $markup->rateFor($vendor, $service) : '0.00',
            'mrp_cap' => $service === 'grocery' && $markup->capsAtMrp(),
            'rounding' => 'A calculated price above ₹0.50 rounds up to the next rupee; ₹0.50 or below rounds down.',
        ]);
    }

    public function uploadImage(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'image' => 'required|image|mimes:jpeg,png,webp,gif|max:4096',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $path = $request->file('image')->store('products', 'public');

            return $this->success(['image' => $this->imageUrl($path)], 'Image uploaded');
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function deleteImage(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;

        $product = Product::where('vendor_id', $vendor->id)->find($id);
        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $this->deleteStoredImage($product->image, $product->id);
        $product->update(['image' => null]);

        return $this->success(PlatformMarkupService::exposeVendorPricing($product->fresh(['category', 'inventory'])), 'Image removed');
    }

    public function store(Request $request)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $type = $vendor->vendor_type === 'grocery' ? 'grocery' : 'food';

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'category_id' => 'required|exists:categories,id',
            'vendor_category_id' => 'sometimes|nullable|integer',
            // The vendor's own price. `price` is the older field name and is
            // read as the vendor price too; the customer price is derived.
            'vendor_price' => 'required_without:price|numeric|min:0|max:1000000',
            'price' => 'required_without:vendor_price|numeric|min:0|max:1000000',
            'compare_at_price' => 'sometimes|nullable|numeric|min:0',
            'cost_price' => 'sometimes|numeric|min:0',
            'description' => 'sometimes|nullable|string|max:5000',
            'image' => 'sometimes|string|max:500',
            'is_veg' => 'sometimes|boolean',
            'is_featured' => 'sometimes|boolean',
            // false = excluded from coupon discounts ("Not eligible for coupons").
            'coupon_eligible' => 'sometimes|boolean',
            'is_available' => 'sometimes|boolean',
            'unit_type' => ['sometimes', 'nullable', Rule::in(self::UNIT_TYPES)],
            'unit_value' => 'sometimes|nullable|numeric|min:0',
            'unit_label' => 'sometimes|nullable|string|max:30',
            'tax_rate' => 'sometimes|numeric|min:0|max:100',
            'min_order_qty' => 'sometimes|integer|min:1',
            'max_order_qty' => 'sometimes|nullable|integer|min:1',
            'preparation_time_min' => 'sometimes|nullable|integer|min:1',
            // Meals the dish fits on the time-of-day rail; empty = infer from the name.
            'meal_times' => 'sometimes|nullable|array|max:4',
            'meal_times.*' => ['string', 'distinct', Rule::in(MealTimes::PERIODS)],
            // An outlet must belong to this vendor: otherwise the product would
            // be listed in another vendor's catalogue while orders and payouts
            // still go to this vendor.
            'restaurant_id' => ['sometimes', 'nullable', 'integer', Rule::exists('restaurants', 'id')->where('vendor_id', $vendor->id)],
            'store_id' => ['sometimes', 'nullable', 'integer', Rule::exists('stores', 'id')->where('vendor_id', $vendor->id)],
            'track_inventory' => 'sometimes|boolean',
            'quantity' => 'sometimes|integer|min:0',
            'low_stock_threshold' => 'sometimes|integer|min:0',
            'product_type' => 'sometimes|in:simple,variable',
            'option_groups' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        $outlet = $type === 'grocery'
            ? $vendor->stores()->first()
            : $vendor->restaurants()->first();

        if ($type === 'grocery') {
            $data['tax_rate'] = 0;
            $data['store_id'] = $data['store_id'] ?? $outlet?->id;
            $data['restaurant_id'] = null;
        } else {
            $data['restaurant_id'] = $data['restaurant_id'] ?? $outlet?->id;
            $data['store_id'] = null;
        }

        $data = $this->mapManualAvailability($data);
        $data = $this->mapCouponEligibility($data);
        $data = $this->mapMealTimes($data, $type);
        $data['vendor_id'] = $vendor->id;
        $data['type'] = $type;
        $data['slug'] = Str::slug($data['name']).'-'.Str::lower(Str::random(5));
        $data['is_active'] = $data['is_active'] ?? true;

        if (! empty($data['vendor_category_id'])
            && ! VendorCategory::forVendor($vendor->id)->whereKey($data['vendor_category_id'])->exists()) {
            return $this->error('Vendor category does not belong to this vendor.', ['vendor_category_id' => ['Invalid vendor category.']], 422);
        }

        $data['vendor_price'] = $data['vendor_price'] ?? $data['price'];
        unset($data['price']);

        $data = $this->normalizeUnitType($data);
        if ($pricingErrors = $this->pricingAndQuantityErrors($data)) {
            return $this->error('Validation failed', $pricingErrors, 422);
        }

        $data = array_merge($data, app(PlatformMarkupService::class)->productAttributes(
            $vendor,
            $type,
            $data['vendor_price'],
            $data['compare_at_price'] ?? null,
        ));

        $inventoryData = [
            'track_inventory' => $data['track_inventory'] ?? false,
            'quantity' => $data['quantity'] ?? 0,
            'low_stock_threshold' => $data['low_stock_threshold'] ?? 10,
        ];
        unset($data['track_inventory'], $data['quantity'], $data['low_stock_threshold']);

        $optionGroups = $data['option_groups'] ?? [];
        $declaredProductType = $data['product_type'] ?? null;
        unset($data['option_groups'], $data['product_type']);

        if ($declaredProductType === 'simple' && $optionGroups !== []) {
            return $this->error('Simple products cannot have option groups.', ['option_groups' => ['Switch to Variable product to add option groups.']], 422);
        }

        if ($declaredProductType === 'variable' && $optionGroups === []) {
            return $this->error('A variable product needs at least one option group.', ['option_groups' => ['Add at least one option group.']], 422);
        }

        try {
            $optionService = app(ProductOptionService::class);
            $normalizedGroups = $optionGroups === [] ? [] : $optionService->validateAndNormalizeGroups($optionGroups);

            $product = Product::create($data);

            if ($inventoryData['track_inventory']) {
                app(InventoryService::class)->setStock(
                    $product,
                    (int) $inventoryData['quantity'],
                    (int) $inventoryData['low_stock_threshold'],
                    true,
                    $request->user()->id,
                );
            }

            $optionService->syncOptionGroups($product, $normalizedGroups);

            return $this->success(PlatformMarkupService::exposeVendorPricing($product->fresh(['category', 'inventory'])->load('variationOptions.values')), 'Product created', 201);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), ['option_groups' => [$e->getMessage()]], 422);
        } catch (\Exception $e) {
            return $this->serverError($e);
        }
    }

    public function show(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;

        $product = Product::where('vendor_id', $vendor->id)
            ->with(['category', 'vendorCategory:id,name', 'variants', 'addons', 'inventory'])
            ->with(['variationOptions' => fn ($q) => $q->orderBy('sort_order')->with('values')])
            ->find($id);

        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        return $this->success(PlatformMarkupService::exposeVendorPricing($product));
    }

    public function update(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;

        $product = Product::where('vendor_id', $vendor->id)->find($id);
        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'category_id' => 'sometimes|exists:categories,id',
            'vendor_category_id' => 'sometimes|nullable|integer',
            'vendor_price' => 'sometimes|numeric|min:0|max:1000000',
            'price' => 'sometimes|numeric|min:0|max:1000000',
            'compare_at_price' => 'sometimes|nullable|numeric|min:0',
            'description' => 'sometimes|nullable|string|max:5000',
            'image' => 'sometimes|nullable|string|max:500',
            'is_veg' => 'sometimes|boolean',
            'is_featured' => 'sometimes|boolean',
            // false = excluded from coupon discounts ("Not eligible for coupons").
            'coupon_eligible' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
            'is_available' => 'sometimes|boolean',
            'unit_type' => ['sometimes', 'nullable', Rule::in(self::UNIT_TYPES)],
            'unit_value' => 'sometimes|nullable|numeric|min:0',
            'unit_label' => 'sometimes|nullable|string|max:30',
            'tax_rate' => 'sometimes|numeric|min:0|max:100',
            'min_order_qty' => 'sometimes|integer|min:1',
            'max_order_qty' => 'sometimes|nullable|integer|min:1',
            'preparation_time_min' => 'sometimes|nullable|integer|min:1',
            // Meals the dish fits on the time-of-day rail; empty = infer from the name.
            'meal_times' => 'sometimes|nullable|array|max:4',
            'meal_times.*' => ['string', 'distinct', Rule::in(MealTimes::PERIODS)],
            'track_inventory' => 'sometimes|boolean',
            'quantity' => 'sometimes|integer|min:0',
            'expected_quantity' => 'sometimes|nullable|integer|min:0',
            'low_stock_threshold' => 'sometimes|integer|min:0',
            'product_type' => 'sometimes|in:simple,variable',
            'option_groups' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();

        if (array_key_exists('vendor_category_id', $data)
            && ! empty($data['vendor_category_id'])
            && ! VendorCategory::forVendor($vendor->id)->whereKey($data['vendor_category_id'])->exists()) {
            return $this->error('Vendor category does not belong to this vendor.', ['vendor_category_id' => ['Invalid vendor category.']], 422);
        }

        if ($product->type === 'grocery') {
            $data['tax_rate'] = 0;
        }

        $data = $this->vendorPriceInput($data, $product);

        $data = $this->normalizeUnitType($data);
        if ($pricingErrors = $this->pricingAndQuantityErrors($data, $product)) {
            return $this->error('Validation failed', $pricingErrors, 422);
        }

        $previousMarkupRate = $product->markup_rate;
        $data = $this->repricedAttributes($data, $product, $vendor);

        $data = $this->mapManualAvailability($data);
        $data = $this->mapCouponEligibility($data, $product);
        $data = $this->mapMealTimes($data, (string) $product->type);

        $inventoryInput = array_intersect_key($data, array_flip(['track_inventory', 'quantity', 'expected_quantity', 'low_stock_threshold']));
        unset($data['track_inventory'], $data['quantity'], $data['expected_quantity'], $data['low_stock_threshold']);

        $existingInventory = Inventory::where('product_id', $product->id)->whereNull('product_variant_id')->first();
        $trackInventory = array_key_exists('track_inventory', $inventoryInput)
            ? (bool) $inventoryInput['track_inventory']
            : (bool) ($existingInventory?->track_inventory ?? false);
        $touchesInventory = $inventoryInput !== [] && ($trackInventory || $existingInventory !== null);

        $optionGroups = $data['option_groups'] ?? null;
        $declaredProductType = $data['product_type'] ?? null;
        unset($data['option_groups'], $data['product_type']);

        if ($declaredProductType === 'simple' && ! empty($optionGroups)) {
            return $this->error('Simple products cannot have option groups.', ['option_groups' => ['Switch to Variable product to add option groups.']], 422);
        }

        if ($declaredProductType === 'variable' && $optionGroups === []) {
            return $this->error('A variable product needs at least one option group.', ['option_groups' => ['Add at least one option group.']], 422);
        }

        $optionService = app(ProductOptionService::class);
        $normalizedGroups = null;

        if (is_array($optionGroups) && $optionGroups !== []) {
            try {
                $normalizedGroups = $optionService->validateAndNormalizeGroups($optionGroups);
            } catch (\InvalidArgumentException $e) {
                return $this->error($e->getMessage(), ['option_groups' => [$e->getMessage()]], 422);
            }
        }

        $previousImage = $product->image;
        $previousSwitches = [
            'is_active' => (bool) $product->is_active,
            'manual_available' => (bool) $product->manual_available,
        ];

        // Product fields, option groups and stock commit together: a stock
        // rejection (below reserved / stale form) rolls the whole save back.
        try {
            DB::transaction(function () use ($product, $data, $normalizedGroups, $declaredProductType, $optionService, $touchesInventory, $inventoryInput, $trackInventory, $request, $previousMarkupRate) {
                $product->update($data);

                if ($normalizedGroups !== null) {
                    $optionService->syncOptionGroups($product, $normalizedGroups);
                }

                if ($declaredProductType === 'simple') {
                    $optionService->syncOptionGroups($product, []);
                }

                // A product that just moved onto (or between) markup rates
                // re-prices the option values it already had.
                if ($normalizedGroups === null && $declaredProductType !== 'simple'
                    && (string) $previousMarkupRate !== (string) $product->markup_rate) {
                    app(PlatformMarkupService::class)->repriceOptionValues($product);
                }

                if ($touchesInventory) {
                    app(InventoryService::class)->setStock(
                        $product,
                        isset($inventoryInput['quantity']) ? (int) $inventoryInput['quantity'] : null,
                        isset($inventoryInput['low_stock_threshold']) ? (int) $inventoryInput['low_stock_threshold'] : null,
                        $trackInventory,
                        $request->user()->id,
                        null,
                        isset($inventoryInput['expected_quantity']) ? (int) $inventoryInput['expected_quantity'] : null,
                    );
                }
            });
        } catch (StaleInventoryException $e) {
            return $this->staleInventoryError($e);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), ['quantity' => [$e->getMessage()]], 422);
        }

        if (array_key_exists('image', $data) && ($data['image'] ?? null) !== $previousImage) {
            $this->deleteStoredImage($previousImage, $product->id);
        }

        // The edit form carries the same catalogue switches as the list
        // toggle (is_available -> manual_available, is_active); a flip made
        // here is attributed exactly like the toggle endpoint.
        $flipped = [];
        foreach ($previousSwitches as $field => $before) {
            if (array_key_exists($field, $data) && (bool) $data[$field] !== $before) {
                $flipped[$field] = $before;
            }
        }

        if ($flipped !== []) {
            app(AuditService::class)->log(
                action: 'catalog.product.toggled',
                entityType: Product::class,
                entityId: $product->id,
                oldValues: $flipped,
                newValues: array_map(fn (bool $before) => ! $before, $flipped),
                description: "Product [{$product->name}] ".implode(', ', array_keys($flipped)).' switched by vendor',
                meta: ['vendor_id' => $vendor->id, 'via' => 'product_update'],
            );
        }

        return $this->success(PlatformMarkupService::exposeVendorPricing($product->fresh(['category', 'inventory'])->load('variationOptions.values')), 'Product updated');
    }

    public function destroy(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;

        $product = Product::where('vendor_id', $vendor->id)->find($id);
        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $this->deleteStoredImage($product->image, $product->id);
        $product->delete();

        return $this->success(null, 'Product deleted');
    }

    public function toggleAvailability(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;

        $product = Product::where('vendor_id', $vendor->id)->find($id);
        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'available' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        // Set (or, for older clients, flip) the vendor's own switch; stock-
        // driven availability is re-applied on top of it by the Product
        // saving hook. An explicit target keeps a double tap or a stale
        // screen from inverting the vendor's intent.
        $manualAvailable = $request->has('available')
            ? $request->boolean('available')
            : ! $product->manual_available;

        $wasAvailable = (bool) $product->manual_available;
        $product->update(['manual_available' => $manualAvailable]);

        if ($wasAvailable !== $manualAvailable) {
            app(AuditService::class)->log(
                action: 'catalog.product.toggled',
                entityType: Product::class,
                entityId: $product->id,
                oldValues: ['manual_available' => $wasAvailable],
                newValues: ['manual_available' => $manualAvailable],
                description: "Product [{$product->name}] ".($manualAvailable ? 'enabled' : 'disabled').' by vendor',
                meta: ['vendor_id' => $vendor->id],
            );
        }

        return $this->success(PlatformMarkupService::exposeVendorPricing($product->fresh()), 'Product availability updated');
    }

    public function updateInventory(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;

        $product = Product::where('vendor_id', $vendor->id)->find($id);
        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'quantity' => 'required|integer|min:0',
            'expected_quantity' => 'sometimes|nullable|integer|min:0',
            'low_stock_threshold' => 'sometimes|integer|min:0',
            'track_inventory' => 'sometimes|boolean',
            'product_variant_id' => 'sometimes|nullable|integer',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $variantId = isset($data['product_variant_id']) ? (int) $data['product_variant_id'] : null;

        // Variant stock rows are scoped to the vendor's own product.
        if ($variantId !== null && ! $product->variants()->whereKey($variantId)->exists()) {
            return $this->error('Variant does not belong to this product.', ['product_variant_id' => ['Invalid variant.']], 422);
        }

        try {
            $inventory = app(InventoryService::class)->setStock(
                $product,
                (int) $data['quantity'],
                isset($data['low_stock_threshold']) ? (int) $data['low_stock_threshold'] : null,
                (bool) ($data['track_inventory'] ?? true),
                $request->user()->id,
                $variantId,
                isset($data['expected_quantity']) ? (int) $data['expected_quantity'] : null,
            );
        } catch (StaleInventoryException $e) {
            return $this->staleInventoryError($e);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), ['quantity' => [$e->getMessage()]], 422);
        }

        return $this->success($inventory, 'Inventory updated');
    }

    /**
     * unit_type is a non-null column: clearing it resets it to the default.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeUnitType(array $data): array
    {
        if (array_key_exists('unit_type', $data) && $data['unit_type'] === null) {
            $data['unit_type'] = 'item';
        }

        return $data;
    }

    /**
     * Cross-field catalogue rules, checked against the values the product
     * will have after the save: a set MRP (above zero) may not be below the selling price
     * and the maximum order quantity may not be below the minimum.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, list<string>>|null
     */
    private function pricingAndQuantityErrors(array $data, ?Product $product = null): ?array
    {
        $errors = [];

        // The vendor's own price may never exceed the MRP; the customer price
        // derived from it is capped at the MRP by PlatformMarkupService.
        $price = array_key_exists('vendor_price', $data) ? $data['vendor_price'] : ($product?->vendor_price ?? $product?->price);
        $mrp = array_key_exists('compare_at_price', $data) ? $data['compare_at_price'] : $product?->compare_at_price;
        $mrpTouched = array_key_exists('compare_at_price', $data) || array_key_exists('vendor_price', $data);
        if ($mrpTouched && $mrp !== null && (float) $mrp > 0 && $price !== null && (float) $mrp < (float) $price) {
            $errors['compare_at_price'] = ['The MRP cannot be lower than the selling price.'];
        }

        $min = array_key_exists('min_order_qty', $data) ? $data['min_order_qty'] : ($product?->min_order_qty ?? 1);
        $max = array_key_exists('max_order_qty', $data) ? $data['max_order_qty'] : $product?->max_order_qty;
        $qtyTouched = array_key_exists('min_order_qty', $data) || array_key_exists('max_order_qty', $data);
        if ($qtyTouched && $max !== null && (int) $max < (int) $min) {
            $errors['max_order_qty'] = ['The maximum order quantity cannot be lower than the minimum.'];
        }

        return $errors === [] ? null : $errors;
    }

    /**
     * Read the vendor's price from the request. `vendor_price` is
     * authoritative; the older `price` field is read as the vendor price,
     * except when an older client echoes back the product's current customer
     * price unchanged, which must not mark it up a second time.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function vendorPriceInput(array $data, Product $product): array
    {
        if (! array_key_exists('vendor_price', $data) && array_key_exists('price', $data)) {
            $echoesCustomerPrice = $product->markup_rate !== null
                && Money::fromMajor($data['price'])->compareTo(Money::fromMajor($product->price ?? 0)) === 0;

            if (! $echoesCustomerPrice) {
                $data['vendor_price'] = $data['price'];
            }
        }

        unset($data['price']);

        return $data;
    }

    /**
     * Customer-price attributes for an update. The product is always priced
     * with the CURRENT markup configuration from its vendor price (the new
     * one when it changed, else the stored one), so a product still on the
     * old pricing or on an old rate is brought onto the platform markup
     * automatically the next time it is saved. Nothing is written when the
     * derived prices are unchanged.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function repricedAttributes(array $data, Product $product, $vendor): array
    {
        $markup = app(PlatformMarkupService::class);
        $service = $product->type === 'grocery' ? 'grocery' : 'food';
        $currentVendor = Money::fromMajor($product->vendor_price ?? $product->price ?? 0);
        $mrp = array_key_exists('compare_at_price', $data) ? $data['compare_at_price'] : $product->compare_at_price;

        $vendorPrice = array_key_exists('vendor_price', $data) ? $data['vendor_price'] : $currentVendor->major();
        unset($data['vendor_price']);

        $attributes = $markup->productAttributes($vendor, $service, $vendorPrice, $mrp);

        $unchanged = Money::fromMajor($attributes['vendor_price'])->compareTo($currentVendor) === 0
            && Money::fromMajor($attributes['price'])->compareTo(Money::fromMajor($product->price ?? 0)) === 0
            && ($product->markup_rate === null ? null : PlatformMarkupService::normaliseRate($product->markup_rate)) === $attributes['markup_rate']
            && (bool) $product->markup_capped_at_mrp === $attributes['markup_capped_at_mrp']
            && $product->vendor_price !== null;

        return $unchanged ? $data : array_merge($data, $attributes);
    }

    private function staleInventoryError(StaleInventoryException $e)
    {
        return $this->error($e->getMessage(), ['quantity' => [$e->getMessage()]], 409);
    }

    /**
     * Fold the vendor's "coupon eligible" switch into the product meta, where
     * Product::isCouponEligible() and CouponService read it. Other meta keys
     * are kept.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mapCouponEligibility(array $data, ?Product $product = null): array
    {
        if (! array_key_exists('coupon_eligible', $data)) {
            return $data;
        }

        $meta = is_array($product?->meta) ? $product->meta : [];
        $meta['coupon_eligible'] = (bool) $data['coupon_eligible'];
        $data['meta'] = $meta;
        unset($data['coupon_eligible']);

        return $data;
    }

    /**
     * The vendor form's `is_available` checkbox is the vendor's own switch.
     * Writing it straight to manual_available keeps the choice even when
     * the effective flag is already false because the item is sold out.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    /**
     * Meal tags apply to food dishes only; an empty list is stored as null so
     * the Product saving hook infers the meals from the dish name.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mapMealTimes(array $data, string $type): array
    {
        if (! array_key_exists('meal_times', $data)) {
            return $data;
        }

        if ($type !== 'food') {
            unset($data['meal_times']);

            return $data;
        }

        $tags = MealTimes::normaliseTags($data['meal_times'] ?? []);
        $data['meal_times'] = $tags === [] ? null : $tags;

        return $data;
    }

    private function mapManualAvailability(array $data): array
    {
        if (array_key_exists('is_available', $data)) {
            $data['manual_available'] = (bool) $data['is_available'];
            unset($data['is_available']);
        }

        return $data;
    }

    private function imageUrl(string $path): string
    {
        $url = rtrim(config('app.url'), '/').'/storage/';

        return $url.$path;
    }

    /**
     * Deletes a product photo file from the public disk.
     *
     * The image column is a free URL the vendor sends, so only a file in the
     * product upload folder that no other product still uses is removed:
     * pointing a product at another vendor's photo (or any other public file,
     * like a logo or delivery proof) and then removing it must not delete it.
     */
    private function deleteStoredImage(?string $image, int $productId): void
    {
        if (! $image) {
            return;
        }

        $base = rtrim(config('app.url'), '/').'/storage/';

        if (! Str::startsWith($image, $base)) {
            return;
        }

        $path = Str::after($image, $base);

        if (! Str::startsWith($path, 'products/') || str_contains($path, '..')) {
            return;
        }

        if (Product::withTrashed()->where('image', $image)->whereKeyNot($productId)->exists()) {
            return;
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
