<?php

namespace App\Http\Controllers\API\Admin;

use App\Exceptions\StaleInventoryException;
use App\Http\Controllers\API\BaseController;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Vendor;
use App\Services\AuditService;
use App\Services\InventoryService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Admin catalogue and stock management for dark stores.
 *
 * Dark stores are platform-run, so the admin owns their product list,
 * prices and stock (staff only pick and pack). Every product is scoped to
 * the dark store's vendor and its single grocery outlet; stock changes go
 * through {@see InventoryService::setStock()} so reservations, sold-out
 * flags and the inventory ledger behave exactly as for vendor edits.
 *
 * The same stock endpoint is exposed for any grocery product under
 * `/admin/products/{id}/stock` so admins can correct a store's inventory.
 */
class DarkStoreProductController extends BaseController
{
    public function __construct(
        private InventoryService $inventory,
        private AuditService $audit,
    ) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        if (! $vendor) {
            return $this->error('Dark store not found', null, 404);
        }

        $query = Product::query()
            ->where('vendor_id', $vendor->id)
            ->with(['category:id,name,slug', 'inventory']);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('barcode', 'like', "%{$search}%");
            });
        }
        if ($categoryId = $request->query('category_id')) {
            $query->where('category_id', $categoryId);
        }
        if (($request->query('is_active') ?? null) !== null) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOL));
        }
        if ($request->boolean('low_stock')) {
            $query->whereHas('inventory', fn ($q) => $q->where('track_inventory', true)
                ->whereColumn('quantity', '<=', 'low_stock_threshold'));
        }

        $products = $query->latest('id')->paginate(min(max($request->integer('per_page', 20), 1), 100));

        return $this->success($products->items(), 'Products retrieved', 200, [
            'pagination' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ],
        ]);
    }

    public function categories(int $id): JsonResponse
    {
        if (! $this->findDarkStore($id)) {
            return $this->error('Dark store not found', null, 404);
        }

        return $this->success(
            Category::where('type', 'grocery')->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'slug', 'parent_id'])
        );
    }

    public function uploadImage(Request $request, int $id): JsonResponse
    {
        if (! $this->findDarkStore($id)) {
            return $this->error('Dark store not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'image' => 'required|image|mimes:jpeg,png,webp|max:4096',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $path = $request->file('image')->store('products', 'public');

        return $this->success(['image' => rtrim((string) config('app.url'), '/').'/storage/'.$path], 'Image uploaded');
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        if (! $vendor) {
            return $this->error('Dark store not found', null, 404);
        }

        $validator = Validator::make($request->all(), $this->rules(creating: true));
        $this->validatePriceBand($validator);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $outlet = $vendor->stores()->first() ?? $vendor->ensureOutlet();

        $product = DB::transaction(function () use ($data, $vendor, $outlet, $request) {
            $stock = $this->extractStock($data);

            $product = Product::create($this->productAttributes($data) + [
                'vendor_id' => $vendor->id,
                'store_id' => $outlet?->id,
                'restaurant_id' => null,
                'type' => 'grocery',
                'product_type' => 'simple',
                'tax_rate' => 0,
                'slug' => Str::slug($data['name']).'-'.Str::lower(Str::random(5)),
                'is_active' => $data['is_active'] ?? true,
            ]);

            if ($stock['track_inventory']) {
                $this->inventory->setStock(
                    $product,
                    $stock['quantity'] ?? 0,
                    $stock['low_stock_threshold'] ?? 10,
                    true,
                    $request->user()->id,
                );
            }

            $this->audit->log('DARK_STORE_PRODUCT_CREATED', Product::class, $product->id,
                newValues: ['name' => $product->name, 'price' => (string) $product->price, 'vendor_id' => $vendor->id],
                actor: $request->user());

            return $product;
        });

        return $this->success($product->fresh(['category:id,name,slug', 'inventory']), 'Product created', 201);
    }

    public function update(Request $request, int $id, int $productId): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        $product = $vendor ? Product::where('vendor_id', $vendor->id)->find($productId) : null;

        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $validator = Validator::make($request->all(), $this->rules(creating: false));
        $this->validatePriceBand($validator, $product);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $old = $product->only(['name', 'price', 'compare_at_price', 'is_active', 'manual_available']);

        try {
            DB::transaction(function () use ($product, $data, $request) {
                $stock = $this->extractStock($data);
                $attributes = $this->productAttributes($data);

                if (array_key_exists('is_active', $data)) {
                    $attributes['is_active'] = (bool) $data['is_active'];
                }

                $product->update($attributes);

                $existing = Inventory::where('product_id', $product->id)->whereNull('product_variant_id')->first();
                $track = $stock['track_inventory_sent'] ? $stock['track_inventory'] : (bool) ($existing?->track_inventory ?? false);

                if ($stock['touched'] && ($track || $existing)) {
                    $this->inventory->setStock(
                        $product,
                        $stock['quantity'],
                        $stock['low_stock_threshold'],
                        $track,
                        $request->user()->id,
                        null,
                        $stock['expected_quantity'],
                    );
                }
            });
        } catch (StaleInventoryException $e) {
            return $this->error($e->getMessage(), ['quantity' => [$e->getMessage()]], 409);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), ['quantity' => [$e->getMessage()]], 422);
        }

        $this->audit->log('DARK_STORE_PRODUCT_UPDATED', Product::class, $product->id,
            oldValues: $old, newValues: $data, actor: $request->user());

        return $this->success($product->fresh(['category:id,name,slug', 'inventory']), 'Product updated');
    }

    public function destroy(Request $request, int $id, int $productId): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        $product = $vendor ? Product::where('vendor_id', $vendor->id)->find($productId) : null;

        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        $product->delete();

        $this->audit->log('DARK_STORE_PRODUCT_DELETED', Product::class, $product->id,
            oldValues: ['name' => $product->name], level: 'warning', actor: $request->user());

        return $this->success(null, 'Product deleted');
    }

    public function stock(Request $request, int $id, int $productId): JsonResponse
    {
        $vendor = $this->findDarkStore($id);
        $product = $vendor ? Product::where('vendor_id', $vendor->id)->find($productId) : null;

        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        return $this->applyStock($request, $product);
    }

    /**
     * Stock correction for any grocery product (vendor stores and dark stores).
     */
    public function productStock(Request $request, int $productId): JsonResponse
    {
        $product = Product::where('type', 'grocery')->find($productId);

        if (! $product) {
            return $this->error('Product not found', null, 404);
        }

        return $this->applyStock($request, $product);
    }

    private function applyStock(Request $request, Product $product): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'quantity' => 'required|integer|min:0|max:1000000',
            'expected_quantity' => 'sometimes|nullable|integer|min:0',
            'low_stock_threshold' => 'sometimes|integer|min:0|max:100000',
            'track_inventory' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $before = Inventory::where('product_id', $product->id)->whereNull('product_variant_id')->value('quantity');

        try {
            $inventory = $this->inventory->setStock(
                $product,
                (int) $data['quantity'],
                isset($data['low_stock_threshold']) ? (int) $data['low_stock_threshold'] : null,
                (bool) ($data['track_inventory'] ?? true),
                $request->user()->id,
                null,
                isset($data['expected_quantity']) ? (int) $data['expected_quantity'] : null,
            );
        } catch (StaleInventoryException $e) {
            return $this->error($e->getMessage(), ['quantity' => [$e->getMessage()]], 409);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), ['quantity' => [$e->getMessage()]], 422);
        }

        $this->audit->log('PRODUCT_STOCK_SET_BY_ADMIN', Product::class, $product->id,
            oldValues: ['quantity' => $before], newValues: ['quantity' => (int) $data['quantity']], actor: $request->user());

        return $this->success([
            'inventory' => $inventory,
            'product' => $product->fresh(['category:id,name,slug', 'inventory']),
        ], 'Stock updated');
    }

    private function findDarkStore(int $id): ?Vendor
    {
        return Vendor::where('is_dark_store', true)->find($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => "{$required}|string|max:255",
            'category_id' => [$required, 'integer', Rule::exists('categories', 'id')->where('type', 'grocery')],
            'price' => "{$required}|numeric|min:0|max:1000000",
            'compare_at_price' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'cost_price' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'description' => 'sometimes|nullable|string|max:5000',
            'image' => 'sometimes|nullable|string|max:500',
            'sku' => 'sometimes|nullable|string|max:100',
            'barcode' => 'sometimes|nullable|string|max:100',
            // products.unit_type is an ENUM: anything else fails the insert.
            'unit_type' => ['sometimes', 'nullable', Rule::in(Product::UNIT_TYPES)],
            'unit_value' => 'sometimes|nullable|numeric|min:0',
            'unit_label' => 'sometimes|nullable|string|max:30',
            'min_order_qty' => 'sometimes|integer|min:1|max:1000',
            'max_order_qty' => 'sometimes|nullable|integer|min:1|max:1000|gte:min_order_qty',
            'is_active' => 'sometimes|boolean',
            'is_available' => 'sometimes|boolean',
            'is_featured' => 'sometimes|boolean',
            'track_inventory' => 'sometimes|boolean',
            'quantity' => 'sometimes|integer|min:0|max:1000000',
            'expected_quantity' => 'sometimes|nullable|integer|min:0',
            'low_stock_threshold' => 'sometimes|integer|min:0|max:100000',
        ];
    }

    /**
     * The MRP (compare-at price) can never be below the selling price.
     */
    private function validatePriceBand(\Illuminate\Validation\Validator $validator, ?Product $product = null): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator) use ($product) {
            $data = $validator->getData();
            $price = $data['price'] ?? $product?->price;
            $mrp = array_key_exists('compare_at_price', $data) ? $data['compare_at_price'] : $product?->compare_at_price;

            if ($price !== null && $mrp !== null && $mrp !== '' && is_numeric($price) && is_numeric($mrp) && (float) $mrp < (float) $price) {
                $validator->errors()->add('compare_at_price', 'MRP must be at least the selling price.');
            }

            // Customers never see paise: a dark-store price is a whole rupee.
            if (array_key_exists('price', $data) && is_numeric($data['price'])
                && Money::fromMajor($data['price'])->paise() % 100 !== 0) {
                $validator->errors()->add('price', 'The selling price must be a whole rupee amount (no paise).');
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function productAttributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip([
            'name', 'category_id', 'price', 'compare_at_price', 'cost_price', 'description', 'image',
            'sku', 'barcode', 'unit_type', 'unit_value', 'unit_label', 'min_order_qty', 'max_order_qty', 'is_featured',
        ]));

        // unit_type is a non-null column: clearing it resets it to the default.
        if (array_key_exists('unit_type', $attributes) && $attributes['unit_type'] === null) {
            $attributes['unit_type'] = 'item';
        }

        if (array_key_exists('is_available', $data)) {
            $attributes['manual_available'] = (bool) $data['is_available'];
        }

        // Platform-priced: there is no vendor to pay, so the vendor price
        // follows the selling price and a catalogue re-price never moves it.
        if (array_key_exists('price', $attributes)) {
            $attributes['vendor_price'] = $attributes['price'];
            $attributes['markup_rate'] = null;
            $attributes['markup_capped_at_mrp'] = false;
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{touched: bool, track_inventory_sent: bool, track_inventory: bool, quantity: int|null, expected_quantity: int|null, low_stock_threshold: int|null}
     */
    private function extractStock(array $data): array
    {
        $keys = ['track_inventory', 'quantity', 'expected_quantity', 'low_stock_threshold'];

        return [
            'touched' => array_intersect_key($data, array_flip($keys)) !== [],
            'track_inventory_sent' => array_key_exists('track_inventory', $data),
            'track_inventory' => (bool) ($data['track_inventory'] ?? array_key_exists('quantity', $data)),
            'quantity' => isset($data['quantity']) ? (int) $data['quantity'] : null,
            'expected_quantity' => isset($data['expected_quantity']) ? (int) $data['expected_quantity'] : null,
            'low_stock_threshold' => isset($data['low_stock_threshold']) ? (int) $data['low_stock_threshold'] : null,
        ];
    }
}
