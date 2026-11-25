<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Models\Category;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\VariationOption;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Models\VendorCategory;
use App\Models\Zone;
use App\Services\DriverVehicleService;
use App\Services\InventoryService;
use App\Services\Maps\ZoneService;
use App\Services\Pricing\PlatformMarkupService;
use App\Services\ProductOptionService;
use App\Services\WalletService;
use App\Services\WeeklyOperatingHours;
use App\Support\DemoCategoryImage;
use App\Support\DemoImage;
use App\Support\MealTimes;
use App\Support\MediaUrl;
use App\Support\PhoneNumber;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Loads a demo catalog (restaurants, stores, fleet, banners) into an existing
 * zone using the same models and services the registration / approval flows
 * use.
 *
 * Every account gets a random password (printed once in the credentials
 * table), so the demo-seeding guard for known passwords does not apply; the
 * command still refuses to run in production without --force. Records are
 * keyed by email (users), user (vendor / partner / driver profiles), vendor
 * plus product key (products) and title plus service (banners), so re-running
 * updates in place.
 *
 * Images are copied from --images into the public disk under
 * demo/<zone code>/... and stored as `/storage/demo/...`, which
 * {@see MediaUrl} resolves against APP_URL at read time.
 */
class SeedDemoZoneCommand extends Command
{
    protected $signature = 'demo:seed-zone
        {zone_code : Code of an existing zone, e.g. BLS-ARJUNPUR}
        {--catalog= : Path to the catalog JSON file}
        {--images= : Directory the catalog image paths are relative to (defaults to the catalog directory)}
        {--reset-passwords : Issue new random passwords for demo accounts that already exist}
        {--force : Allow running in production}';

    protected $description = 'Seed realistic demo vendors, catalog, fleet and banners into an existing zone from a catalog JSON file';

    private const FOOD_COMMISSION_RATE = 15;

    private const GROCERY_COMMISSION_RATE = 10;

    private const DEFAULT_LOW_STOCK_THRESHOLD = 10;

    private const IMAGE_EXTENSIONS = ['webp', 'jpg', 'jpeg', 'png'];

    /**
     * Catalog vehicle_type_id → vehicle type code (ZoneSeeder order).
     */
    private const VEHICLE_TYPE_CODES = [1 => 'bike', 2 => 'auto', 3 => 'cab_mini', 4 => 'cab_sedan', 5 => 'cab_suv'];

    private Zone $zone;

    private string $imagesDirectory;

    /** @var array<string, string|null> */
    private array $storedImages = [];

    /** @var array<string, array<string, int>> */
    private array $tableColumns = [];

    /** @var array<string, int> */
    private array $roleIds = [];

    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: string}> */
    private array $credentials = [];

    /** @var array<string, int> */
    private array $stats = ['restaurants' => 0, 'stores' => 0, 'products' => 0, 'partners' => 0, 'drivers' => 0, 'banners' => 0, 'images' => 0, 'warnings' => 0, 'failures' => 0];

    private ZoneService $zones;

    private WalletService $wallets;

    private InventoryService $inventory;

    private ProductOptionService $productOptions;

    private DriverVehicleService $driverVehicles;

    /**
     * Dependencies are injected into handle(), not the constructor: every
     * artisan command is instantiated when the console kernel boots, and the
     * WalletService chain touches the database, which would break
     * package:discover, key:generate and Docker builds that run without a DB.
     */
    public function handle(
        ZoneService $zones,
        WalletService $wallets,
        InventoryService $inventory,
        ProductOptionService $productOptions,
        DriverVehicleService $driverVehicles,
    ): int {
        $this->zones = $zones;
        $this->wallets = $wallets;
        $this->inventory = $inventory;
        $this->productOptions = $productOptions;
        $this->driverVehicles = $driverVehicles;

        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('Refusing to seed demo data in production without --force.');

            return self::FAILURE;
        }

        $catalog = $this->loadCatalog();
        if ($catalog === null) {
            return self::FAILURE;
        }

        $zone = Zone::where('code', $this->argument('zone_code'))->first();
        if (! $zone) {
            $this->error("Zone {$this->argument('zone_code')} not found. Create it first; this command never creates zones.");

            return self::FAILURE;
        }
        $this->zone = $zone;

        if (isset($catalog['zone_code']) && $catalog['zone_code'] !== $zone->code) {
            $this->warnLine("Catalog is for zone {$catalog['zone_code']} but seeding into {$zone->code}.");
        }

        if (! $this->resolveRoles()) {
            return self::FAILURE;
        }

        $this->imagesDirectory = rtrim((string) ($this->option('images') ?: dirname((string) $this->option('catalog'))), '/');
        if (! is_dir($this->imagesDirectory)) {
            $this->warnLine("Images directory {$this->imagesDirectory} does not exist; records are seeded without images.");
        }

        $this->info("Seeding demo data into {$zone->name} ({$zone->code})...");

        foreach ($catalog['food_categories'] ?? [] as $foodCategory) {
            $this->attempt('food category', $foodCategory['name'] ?? '?', fn () => $this->seedFoodCategoryImage($foodCategory));
        }

        foreach ($catalog['restaurants'] ?? [] as $restaurant) {
            $this->attempt('restaurant', $restaurant['key'] ?? '?', fn () => $this->seedRestaurant($restaurant));
        }

        foreach ($catalog['stores'] ?? [] as $store) {
            $this->attempt('store', $store['key'] ?? '?', fn () => $this->seedStore($store));
        }

        foreach ($catalog['partners'] ?? [] as $partner) {
            $this->attempt('partner', $partner['email'] ?? '?', fn () => $this->seedPartner($partner));
        }

        foreach ($catalog['drivers'] ?? [] as $driver) {
            $this->attempt('driver', $driver['email'] ?? '?', fn () => $this->seedDriver($driver));
        }

        foreach (array_values($catalog['banners'] ?? []) as $index => $banner) {
            $this->attempt('banner', $banner['title'] ?? '?', fn () => $this->seedBanner($banner, $index));
        }

        $this->printSummary();

        return $this->stats['failures'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadCatalog(): ?array
    {
        $path = (string) $this->option('catalog');

        if ($path === '' || ! is_file($path)) {
            $this->error('Pass --catalog=<path> pointing at the catalog JSON file.');

            return null;
        }

        try {
            $catalog = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->error("Catalog is not valid JSON: {$e->getMessage()}");

            return null;
        }

        if (! is_array($catalog)) {
            $this->error('Catalog must be a JSON object.');

            return null;
        }

        return $catalog;
    }

    private function resolveRoles(): bool
    {
        foreach (['vendor', 'delivery_partner', 'driver'] as $slug) {
            $id = Role::where('slug', $slug)->value('id');

            if ($id === null) {
                $this->error("Role {$slug} is missing; run RolePermissionSeeder first.");

                return false;
            }

            $this->roleIds[$slug] = (int) $id;
        }

        return true;
    }

    /**
     * Seed one catalog entry in its own transaction so a bad entry is
     * reported without discarding the rest.
     */
    private function attempt(string $kind, string $label, callable $seed): void
    {
        try {
            DB::transaction($seed);
        } catch (Throwable $e) {
            $this->stats['failures']++;
            $this->error("Failed to seed {$kind} {$label}: {$e->getMessage()}");
        }
    }

    // ============ RESTAURANTS & STORES ============

    /**
     * @param  array<string, mixed>  $data
     */
    private function seedRestaurant(array $data): void
    {
        $key = (string) $data['key'];
        [$lat, $lng] = $this->coordinates($data, "restaurant {$key}");
        $logo = $this->storeImage($data['logo'] ?? null);
        $cover = $this->storeImage($data['cover'] ?? null);

        $user = $this->upsertUser('vendor', (string) $data['owner_name'], (string) $data['email'], (string) $data['phone'], (string) $data['name']);
        $vendor = $this->upsertVendor($user, $data, 'restaurant', self::FOOD_COMMISSION_RATE, false, $lat, $lng, $logo, $cover);

        /** @var Restaurant $restaurant */
        $restaurant = $vendor->ensureOutlet();
        $prepTime = (int) ($data['avg_prep_time_min'] ?? 20);

        $restaurant->fill($this->onlyColumns('restaurants', [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'cuisine_type' => implode(', ', (array) ($data['cuisines'] ?? [])) ?: null,
            'address' => $data['address'],
            'latitude' => $lat,
            'longitude' => $lng,
            'phone' => $vendor->phone,
            'is_open' => true,
            'is_featured' => (bool) ($data['is_featured'] ?? true),
            'is_veg' => (bool) ($data['is_pure_veg'] ?? false),
            'avg_prep_time_min' => $prepTime,
            'avg_delivery_time_min' => $prepTime + 15,
            'rating' => $data['rating'] ?? null,
            'rating_count' => $this->demoCount($key, 60, 400),
            'cost_for_two' => $data['cost_for_two'] ?? null,
            'min_order_amount' => 100,
            'delivery_fee' => 30,
            'free_delivery_above' => 499,
            'order_type' => 'both',
        ] + $this->hours($data, "restaurant {$key}") + $this->images($logo, $cover, $restaurant)));
        $restaurant->meta = $this->outletMeta($restaurant->meta, $data, ['cost_for_two' => $data['cost_for_two'] ?? null]);
        $restaurant->save();

        foreach (array_values($data['categories'] ?? []) as $categoryIndex => $categoryData) {
            $category = $this->globalCategory((string) $categoryData['name'], 'food', $this->storeImage($categoryData['image'] ?? null));
            $vendorCategory = $this->vendorCategory($vendor, $restaurant, (string) $categoryData['name'], $categoryIndex, null);

            foreach ($categoryData['items'] ?? [] as $item) {
                $this->seedDish($vendor, $restaurant, $category, $vendorCategory, $item, $prepTime);
            }
        }

        $this->stats['restaurants']++;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function seedStore(array $data): void
    {
        $key = (string) $data['key'];
        [$lat, $lng] = $this->coordinates($data, "store {$key}");
        $isDarkStore = (bool) ($data['is_dark_store'] ?? false);
        $logo = $this->storeImage($data['logo'] ?? null);
        $cover = $this->storeImage($data['cover'] ?? null);

        $user = $this->upsertUser('vendor', (string) $data['owner_name'], (string) $data['email'], (string) $data['phone'], (string) $data['name']);
        $vendor = $this->upsertVendor($user, $data, 'grocery', self::GROCERY_COMMISSION_RATE, $isDarkStore, $lat, $lng, $logo, $cover);

        /** @var Store $store */
        $store = $vendor->ensureOutlet();

        $store->fill($this->onlyColumns('stores', [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'address' => $data['address'],
            'latitude' => $lat,
            'longitude' => $lng,
            'phone' => $vendor->phone,
            'is_open' => true,
            'is_featured' => (bool) ($data['is_featured'] ?? true),
            'is_dark_store' => $isDarkStore,
            'rating' => $data['rating'] ?? null,
            'rating_count' => $this->demoCount($key, 40, 300),
            'min_order_amount' => 200,
            'delivery_fee' => 40,
            'order_type' => 'both',
            'supports_instant_delivery' => true,
            'supports_scheduled_delivery' => true,
        ] + $this->hours($data, "store {$key}") + $this->images($logo, $cover, $store)));
        $store->meta = $this->outletMeta($store->meta, $data, []);
        $store->save();

        foreach (array_values($data['categories'] ?? []) as $categoryIndex => $categoryData) {
            $image = $this->storeImage($categoryData['image'] ?? null);
            $category = $this->globalCategory((string) $categoryData['name'], 'grocery', $image);
            $vendorCategory = $this->vendorCategory($vendor, $store, (string) $categoryData['name'], $categoryIndex, $image);

            foreach ($categoryData['products'] ?? [] as $productData) {
                $this->seedGroceryProduct($vendor, $store, $category, $vendorCategory, $productData);
            }
        }

        $this->stats['stores']++;
    }

    /**
     * Mirror registration (owner account + vendor profile) followed by admin
     * approval (approved, active, commission set).
     *
     * @param  array<string, mixed>  $data
     */
    private function upsertVendor(
        User $user,
        array $data,
        string $vendorType,
        float $commissionRate,
        bool $isDarkStore,
        float $lat,
        float $lng,
        ?string $logo,
        ?string $cover,
    ): Vendor {
        $vendor = Vendor::firstOrNew(['user_id' => $user->id]);

        $vendor->fill([
            'business_name' => $data['name'],
            'vendor_type' => $vendorType,
            'owner_name' => $data['owner_name'],
            'email' => $user->email,
            'phone' => $user->phone,
            'address' => $this->fullAddress($data),
            'latitude' => $lat,
            'longitude' => $lng,
            'zone_id' => $this->zone->id,
            'status' => 'approved',
            'rejection_reason' => null,
            'approved_at' => $vendor->approved_at ?? now(),
            'commission_rate' => $commissionRate,
            'is_active' => true,
            'is_dark_store' => $isDarkStore,
        ] + $this->images($logo, $cover, $vendor));
        $vendor->save();

        return $vendor;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function seedDish(Vendor $vendor, Restaurant $restaurant, Category $category, VendorCategory $vendorCategory, array $item, int $prepTime): void
    {
        $product = Product::firstOrNew(['vendor_id' => $vendor->id, 'slug' => (string) $item['key']]);
        $image = $this->storeImage($item['image'] ?? null);

        $product->fill([
            'restaurant_id' => $restaurant->id,
            'store_id' => null,
            'category_id' => $category->id,
            'vendor_category_id' => $vendorCategory->id,
            'type' => 'food',
            'name' => $item['name'],
            'description' => $item['description'] ?? null,
            'is_veg' => (bool) ($item['is_veg'] ?? true),
            'is_featured' => (bool) ($item['is_bestseller'] ?? false),
            'is_active' => true,
            'is_available' => true,
            'unit_type' => 'item',
            'tax_rate' => 5,
            'preparation_time_min' => $prepTime,
            'meta' => array_merge((array) $product->meta, ['is_bestseller' => (bool) ($item['is_bestseller'] ?? false)]),
        ] + $this->images($image, null, $product, 'image') + $this->mealTimes($item));
        // Catalog prices are the restaurant's own (vendor) prices: customers
        // see them with the platform markup, as for any vendor-entered price.
        $product->forceFill(app(PlatformMarkupService::class)->productAttributes($vendor, 'food', $item['price']));
        $product->save();

        $this->productOptions->syncOptionGroups($product, $this->optionGroups($product, (array) ($item['addons'] ?? [])));

        $this->stats['products']++;
    }

    /**
     * The catalog's meal tags for a dish, stored as chosen (not inferred).
     * A dish without them is tagged from its name by the Product model.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function mealTimes(array $item): array
    {
        $tags = MealTimes::normaliseTags($item['meal_times'] ?? null);

        return $tags === [] ? [] : ['meal_times' => $tags, 'meal_times_inferred' => false];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function seedGroceryProduct(Vendor $vendor, Store $store, Category $category, VendorCategory $vendorCategory, array $data): void
    {
        $product = Product::firstOrNew(['vendor_id' => $vendor->id, 'slug' => (string) $data['key']]);
        $image = $this->storeImage($data['image'] ?? null);
        $mrp = (float) ($data['mrp'] ?? 0);
        $price = (float) $data['price'];
        $unit = (string) ($data['unit'] ?? '1 pc');

        $product->fill([
            'restaurant_id' => null,
            'store_id' => $store->id,
            'category_id' => $category->id,
            'vendor_category_id' => $vendorCategory->id,
            'type' => 'grocery',
            'name' => $data['name'],
            'description' => $data['description'] ?? ($data['name'].' ('.$unit.')'),
            'compare_at_price' => $mrp > $price ? $mrp : null,
            'is_veg' => (bool) ($data['is_veg'] ?? true),
            'is_active' => true,
            'is_available' => true,
            'tax_rate' => 0,
            'min_order_qty' => 1,
        ] + $this->unitAttributes($unit) + $this->images($image, null, $product, 'image'));
        // The store's own price, marked up (capped at MRP); a dark store's
        // price is the customer price, only rounded to a whole rupee.
        $product->forceFill(app(PlatformMarkupService::class)->productAttributes($vendor, 'grocery', $price, $mrp > $price ? $mrp : null));
        $product->save();

        $this->productOptions->syncOptionGroups($product, []);

        $existing = $product->inventory()->first();
        $stock = max((int) ($data['stock'] ?? 0), (int) ($existing?->reserved_quantity ?? 0));
        $this->inventory->setStock($product, $stock, (int) ($data['low_stock_threshold'] ?? self::DEFAULT_LOW_STOCK_THRESHOLD), true);

        $this->stats['products']++;
    }

    /**
     * Catalog add-on groups → normalized option groups. Catalog option prices
     * are add-ons on top of the dish price; under the option pricing model a
     * priced SINGLE group would replace the base price instead, so any group
     * with a priced option is stored as MULTIPLE (max still honoured).
     * Existing groups / options are matched by name to keep their ids.
     *
     * @param  array<int, array<string, mixed>>  $addons
     * @return array<int, array<string, mixed>>
     */
    private function optionGroups(Product $product, array $addons): array
    {
        if ($addons === []) {
            return [];
        }

        $existing = $product->exists
            ? VariationOption::where('product_id', $product->id)->with('values')->get()->keyBy(fn ($group) => mb_strtolower($group->name))
            : collect();

        $groups = [];

        foreach (array_values($addons) as $index => $addon) {
            $options = array_values((array) ($addon['options'] ?? []));
            $hasPricedOption = collect($options)->contains(fn ($option) => (float) ($option['price'] ?? 0) > 0);
            $max = max(1, (int) ($addon['max'] ?? 1));
            $required = (bool) ($addon['required'] ?? false);
            $existingGroup = $existing->get(mb_strtolower((string) $addon['group']));
            $existingValues = $existingGroup?->values->keyBy(fn ($value) => mb_strtolower($value->name)) ?? collect();

            $groups[] = [
                'id' => $existingGroup?->id,
                'name' => $addon['group'],
                'selection_type' => ($max === 1 && ! $hasPricedOption) ? ProductOptionService::SELECTION_TYPE_SINGLE : ProductOptionService::SELECTION_TYPE_MULTIPLE,
                'is_required' => $required,
                'min_select' => $required ? 1 : 0,
                'max_select' => $max,
                'sort_order' => $index + 1,
                'options' => array_map(fn (array $option, int $optionIndex) => [
                    'id' => $existingValues->get(mb_strtolower((string) $option['name']))?->id,
                    'name' => $option['name'],
                    'price' => $option['price'] ?? 0,
                    'sort_order' => $optionIndex + 1,
                ], $options, array_keys($options)),
            ];
        }

        return $this->productOptions->validateAndNormalizeGroups($groups);
    }

    /**
     * The platform category a catalog section maps to (customer menus group by
     * it): an existing one of the same type by name or slug, else a new one.
     */
    private function globalCategory(string $name, string $type, ?string $image): Category
    {
        $slug = Str::slug($name);

        $category = Category::where('type', $type)
            ->where(fn ($query) => $query->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->orWhereIn('slug', [$slug, $type.'-'.$slug]))
            ->orderByRaw('parent_id IS NULL DESC')
            ->first();

        if (! $category) {
            $category = Category::create([
                'name' => $name,
                'slug' => Category::uniqueSlug($name),
                'type' => $type,
                'is_active' => true,
                'sort_order' => 100,
                'meta' => ['created_by' => 'demo:seed-zone'],
            ]);
        }

        if ($image !== null && empty($category->getRawOriginal('image'))) {
            $category->update(['image' => $image]);
        }

        return $category;
    }

    /**
     * Attach the catalog's licensed image to a platform Food category (the
     * cut-out tiles of the customer Food category strip). An image an admin
     * already uploaded is never replaced; only an empty, placeholder or
     * earlier demo image is. A category the platform does not have yet is created.
     *
     * @param  array<string, mixed>  $data
     */
    private function seedFoodCategoryImage(array $data): void
    {
        $name = trim((string) ($data['name'] ?? ''));
        $slug = trim((string) ($data['slug'] ?? '')) ?: Str::slug($name);

        if ($name === '') {
            $this->warnLine('Food category without a name skipped.');

            return;
        }

        $image = $this->storeImage($data['image'] ?? null);

        $category = Category::where('type', 'food')
            ->where(fn ($query) => $query->where('slug', $slug)->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)]))
            ->orderByRaw('parent_id IS NULL DESC')
            ->orderByRaw('slug = ? DESC', [$slug])
            ->first()
            ?? $this->globalCategory($name, 'food', null);

        $current = $category->getRawOriginal('image');

        // An earlier demo image (e.g. the photo a cut-out replaces) is
        // upgraded too; an admin upload never is.
        if ($image !== null && $current !== $image && DemoCategoryImage::isReplaceable($current)) {
            $category->update(['image' => $image]);
        }
    }

    private function vendorCategory(Vendor $vendor, Restaurant|Store $outlet, string $name, int $sortOrder, ?string $image): VendorCategory
    {
        $category = VendorCategory::withTrashed()->firstOrNew([
            'vendor_id' => $vendor->id,
            'slug' => Str::slug($name) ?: 'category',
        ]);

        $category->fill([
            'restaurant_id' => $outlet instanceof Restaurant ? $outlet->id : null,
            'store_id' => $outlet instanceof Store ? $outlet->id : null,
            'name' => $name,
            'sort_order' => $sortOrder + 1,
            'is_active' => true,
        ] + ($image !== null ? ['image' => $image] : []));
        $category->deleted_at = null;
        $category->save();

        return $category;
    }

    // ============ FLEET ============

    /**
     * @param  array<string, mixed>  $data
     */
    private function seedPartner(array $data): void
    {
        $email = (string) $data['email'];
        [$lat, $lng] = $this->coordinates($data, "partner {$email}");
        $services = array_values(array_intersect((array) ($data['service_types'] ?? ['food']), DeliveryPartner::SERVICES)) ?: ['food'];

        $user = $this->upsertUser('delivery_partner', (string) $data['name'], $email, (string) $data['phone']);

        $partner = DeliveryPartner::firstOrNew(['user_id' => $user->id]);
        $partner->fill([
            'status' => 'approved',
            'rejection_reason' => null,
            'reviewed_at' => $partner->reviewed_at ?? now(),
            'service_type' => $services[0],
            'service_types' => $services,
            'vehicle_type' => $data['vehicle_type'] ?? 'bike',
            'vehicle_number' => $data['vehicle_number'] ?? $this->demoRegistration($email),
            'vehicle_model' => $data['vehicle_model'] ?? null,
            'license_number' => $partner->license_number ?? $this->demoLicence($email),
            'license_expiry' => $partner->license_expiry ?? now()->addYears(3),
            'latitude' => $lat,
            'longitude' => $lng,
            'current_zone_id' => $this->currentZoneId($lat, $lng, $services[0]),
            'last_location_at' => now(),
            'is_online' => true,
            'is_busy' => false,
            'rating' => $partner->rating ?? $this->demoRating($email),
        ]);
        $partner->save();

        $this->stats['partners']++;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function seedDriver(array $data): void
    {
        $email = (string) $data['email'];
        [$lat, $lng] = $this->coordinates($data, "driver {$email}");
        $vehicleType = $this->vehicleType((int) ($data['vehicle_type_id'] ?? 0));

        $user = $this->upsertUser('driver', (string) $data['name'], $email, (string) $data['phone']);

        $driver = Driver::firstOrNew(['user_id' => $user->id]);
        $driver->fill([
            'vehicle_type_id' => $vehicleType->id,
            'status' => 'approved',
            'rejection_reason' => null,
            'reviewed_at' => $driver->reviewed_at ?? now(),
            'is_verified' => true,
            'verified_at' => $driver->verified_at ?? now(),
            'vehicle_number' => $data['vehicle_number'] ?? $this->demoRegistration($email),
            'vehicle_model' => $data['vehicle_model'] ?? null,
            'vehicle_color' => $data['vehicle_color'] ?? 'White',
            'license_number' => $driver->license_number ?? $this->demoLicence($email),
            'license_expiry' => $driver->license_expiry ?? now()->addYears(3),
            'latitude' => $lat,
            'longitude' => $lng,
            'current_zone_id' => $this->currentZoneId($lat, $lng, ZoneService::SERVICE_RIDE),
            'last_location_at' => now(),
            'is_online' => true,
            'is_busy' => false,
            'rating' => $driver->rating ?? $this->demoRating($email),
        ]);
        $driver->save();

        $vehicle = $this->driverVehicles->syncFromDriver($driver);

        if ($vehicle === null || DriverVehicleService::normalizeRegistration($driver->vehicle_number) !== $vehicle->registration_number) {
            $this->warnLine("Driver {$email}: vehicle {$driver->vehicle_number} is registered to another driver; no vehicle linked.");
        } elseif ($vehicle->status !== 'approved' || ! $vehicle->is_active) {
            $vehicle->update(['status' => 'approved', 'is_active' => true]);
        }

        $this->stats['drivers']++;
    }

    private function vehicleType(int $catalogId): VehicleType
    {
        $code = self::VEHICLE_TYPE_CODES[$catalogId] ?? null;

        $vehicleType = ($code !== null ? VehicleType::where('code', $code)->first() : null)
            ?? VehicleType::find($catalogId);

        if (! $vehicleType) {
            throw new \RuntimeException("vehicle type {$catalogId} does not exist");
        }

        return $vehicleType;
    }

    /**
     * The zone dispatch will match this position against: the resolved zone
     * for the service, else this zone when the point lies inside it.
     */
    private function currentZoneId(float $lat, float $lng, string $service): ?int
    {
        return $this->zones->resolve($lat, $lng, $service)?->id
            ?? ($this->zones->contains($this->zone, $lat, $lng) ? $this->zone->id : null);
    }

    // ============ BANNERS ============

    /**
     * @param  array<string, mixed>  $data
     */
    private function seedBanner(array $data, int $index): void
    {
        $service = match ($data['target'] ?? 'food') {
            'grocery' => 'grocery',
            'ride', 'rides' => 'rides',
            default => 'food',
        };

        $banner = Banner::firstOrNew(['title' => (string) $data['title'], 'service' => $service]);
        $image = $this->storeImage($data['image'] ?? null);

        if ($image === null && ! $banner->exists) {
            $this->warnLine("Banner \"{$data['title']}\" skipped: it has no image.");

            return;
        }

        $banner->fill([
            'subtitle' => $data['subtitle'] ?? null,
            'media_type' => 'image',
            'position' => $service,
            'placement' => $service.'_home_hero',
            'is_active' => true,
            'sort_order' => $index + 1,
        ] + $this->images($image, null, $banner, 'image'));
        $banner->save();

        $this->stats['banners']++;
    }

    // ============ USERS ============

    /**
     * Create (random password) or update a demo account the way registration
     * does: role, wallets, verified contact details.
     */
    private function upsertUser(string $role, string $name, string $email, string $phone, ?string $label = null): User
    {
        $phone = PhoneNumber::national($phone, '+91');
        $user = User::where('email', $email)->first();

        $phoneOwner = User::where('phone', $phone)->when($user, fn ($query) => $query->whereKeyNot($user->id))->first();
        if ($phoneOwner) {
            throw new \RuntimeException("phone {$phone} already belongs to another account ({$phoneOwner->email})");
        }

        $password = null;

        if (! $user) {
            $password = Str::password(16, symbols: false);
            $user = new User([
                'email' => $email,
                'referral_code' => $this->referralCode(),
            ]);
        } elseif ($this->option('reset-passwords')) {
            $password = Str::password(16, symbols: false);
        }

        $user->fill([
            'name' => $name,
            'phone' => $phone,
            'country_code' => '+91',
            'user_type' => $role,
            'is_active' => true,
            'is_verified' => true,
            'banned_at' => null,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'phone_verified_at' => $user->phone_verified_at ?? now(),
        ] + ($password !== null ? ['password' => $password] : []));
        $user->save();

        $user->roles()->syncWithoutDetaching([$this->roleIds[$role]]);
        $this->wallets->ensureWallet($user, $role);
        $this->wallets->ensureWallet($user, 'platform');

        $this->credentials[] = [
            str_replace('_', ' ', $role),
            $label ?? $name,
            $email,
            $phone,
            $password ?? '(unchanged; use --reset-passwords)',
        ];

        return $user;
    }

    private function referralCode(): string
    {
        do {
            $code = strtoupper(Str::random(6));
        } while (User::where('referral_code', $code)->exists());

        return $code;
    }

    // ============ IMAGES ============

    /**
     * Copy a catalog image into the public disk and return the stored path
     * (`/storage/demo/<zone>/<path>`). A missing source keeps an image copied
     * by an earlier run, else warns and returns null so the caller leaves the
     * column untouched.
     */
    private function storeImage(?string $relativePath): ?string
    {
        $relativePath = ltrim(str_replace('\\', '/', trim((string) $relativePath)), '/');

        if ($relativePath === '') {
            return null;
        }

        if (array_key_exists($relativePath, $this->storedImages)) {
            return $this->storedImages[$relativePath];
        }

        if (str_contains($relativePath, '..') || ! in_array(strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)) {
            $this->warnLine("Image {$relativePath} ignored: only relative image paths are allowed.");

            return $this->storedImages[$relativePath] = null;
        }

        $zoneDirectory = preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->zone->code);
        $target = 'demo/'.$zoneDirectory.'/'.preg_replace('#^images/#', '', $relativePath);
        $source = $this->imagesDirectory.'/'.$relativePath;
        $disk = Storage::disk('public');

        if (is_file($source)) {
            $contents = (string) file_get_contents($source);

            if (! $disk->exists($target) || md5((string) $disk->get($target)) !== md5($contents)) {
                if (! $disk->put($target, $contents)) {
                    $this->warnLine("Image {$relativePath} could not be written to the public disk.");

                    return $this->storedImages[$relativePath] = null;
                }
            }

            $this->stats['images']++;

            return $this->storedImages[$relativePath] = '/storage/'.$target;
        }

        if ($disk->exists($target)) {
            return $this->storedImages[$relativePath] = '/storage/'.$target;
        }

        $this->warnLine("Image missing: {$source}");

        return $this->storedImages[$relativePath] = null;
    }

    /**
     * The stored demo images to write onto $record: only where the catalog
     * has one and the record still shows a demo-managed image
     * ({@see DemoImage::isReplaceable()}), so a re-run never overwrites a
     * logo, cover, photo or banner a vendor or an admin uploaded.
     *
     * @return array<string, string>
     */
    private function images(?string $logo, ?string $cover, Model $record, string $logoColumn = 'logo'): array
    {
        return array_filter(
            [$logoColumn => $logo, 'cover_image' => $cover],
            fn (?string $value, string $column) => $value !== null && DemoImage::isReplaceable($record->getRawOriginal($column)),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    // ============ HELPERS ============

    /**
     * Catalog coordinates, warning when they fall outside the zone.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: float, 1: float}
     */
    private function coordinates(array $data, string $label): array
    {
        if (! is_numeric($data['latitude'] ?? null) || ! is_numeric($data['longitude'] ?? null)) {
            throw new \RuntimeException('latitude/longitude are required');
        }

        $lat = (float) $data['latitude'];
        $lng = (float) $data['longitude'];

        if (! $this->zones->contains($this->zone, $lat, $lng)) {
            $this->warnLine("{$label} at {$lat},{$lng} is outside zone {$this->zone->code}.");
        }

        return [$lat, $lng];
    }

    /**
     * Legacy window plus a 7-day weekly schedule (what ordering enforces).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function hours(array $data, string $label): array
    {
        $opensAt = (string) ($data['opens_at'] ?? '');
        $closesAt = (string) ($data['closes_at'] ?? '');

        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $opensAt) || ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $closesAt) || $opensAt === $closesAt) {
            $this->warnLine("{$label}: invalid opens_at/closes_at, using 09:00-22:00.");
            [$opensAt, $closesAt] = ['09:00', '22:00'];
        }

        return [
            'opens_at' => $opensAt,
            'closes_at' => $closesAt,
            'opening_hours' => WeeklyOperatingHours::normalizeList(array_map(
                fn (int $day) => ['day' => $day, 'open' => $opensAt, 'close' => $closesAt, 'closed' => false],
                range(0, 6),
            )),
        ];
    }

    /**
     * Keep only attributes the table has, so optional catalog fields
     * (cost_for_two, ...) are skipped on schemas without them.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function onlyColumns(string $table, array $attributes): array
    {
        $this->tableColumns[$table] ??= array_flip(Schema::getColumnListing($table));

        return array_intersect_key($attributes, $this->tableColumns[$table]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function outletMeta(mixed $meta, array $data, array $extra): array
    {
        return array_merge(is_array($meta) ? $meta : [], array_filter([
            'locality' => $data['locality'] ?? null,
            'pincode' => $data['pincode'] ?? null,
            'demo_zone' => $this->zone->code,
            'demo_key' => $data['key'],
        ] + $extra, fn ($value) => $value !== null));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fullAddress(array $data): string
    {
        $address = (string) $data['address'];

        foreach (['locality', 'pincode'] as $part) {
            $value = trim((string) ($data[$part] ?? ''));
            if ($value !== '' && ! str_contains($address, $value)) {
                $address .= ', '.$value;
            }
        }

        return $address;
    }

    /**
     * @return array{unit_type: string, unit_value: float, unit_label: string}
     */
    private function unitAttributes(string $unit): array
    {
        if (! preg_match('/^\s*([\d.]+)\s*([a-zA-Z]+)/', $unit, $matches)) {
            return ['unit_type' => 'item', 'unit_value' => 1, 'unit_label' => $unit];
        }

        $value = (float) $matches[1];
        [$type, $value] = match (strtolower($matches[2])) {
            'kg', 'kgs' => ['kg', $value],
            'g', 'gm', 'gms', 'gram', 'grams' => ['kg', round($value / 1000, 3)],
            'l', 'ltr', 'litre', 'liter', 'litres', 'liters' => ['l', $value],
            'ml' => ['l', round($value / 1000, 3)],
            'pc', 'pcs', 'piece', 'pieces', 'pack', 'packs', 'nos' => ['pack', $value],
            default => ['item', $value],
        };

        return ['unit_type' => $type, 'unit_value' => $value, 'unit_label' => $unit];
    }

    private function demoCount(string $seed, int $min, int $max): int
    {
        return $min + (crc32($seed) % ($max - $min + 1));
    }

    private function demoRating(string $seed): float
    {
        return round(4.2 + (crc32($seed) % 7) / 10, 1);
    }

    private function demoRegistration(string $seed): string
    {
        $hash = strtoupper(md5($seed));
        $letters = chr(65 + hexdec($hash[0]) % 26).chr(65 + hexdec($hash[1]) % 26);

        return 'OD01'.$letters.str_pad((string) (crc32($seed) % 10000), 4, '0', STR_PAD_LEFT);
    }

    private function demoLicence(string $seed): string
    {
        return 'OD01'.strtoupper(substr(md5('licence'.$seed), 0, 11));
    }

    private function warnLine(string $message): void
    {
        $this->stats['warnings']++;
        $this->warn($message);
    }

    private function printSummary(): void
    {
        $this->newLine();
        $this->info(sprintf(
            'Seeded %d restaurant(s), %d store(s), %d product(s), %d partner(s), %d driver(s), %d banner(s); %d image(s) stored under storage/app/public/demo/%s; %d warning(s), %d failure(s).',
            $this->stats['restaurants'], $this->stats['stores'], $this->stats['products'], $this->stats['partners'],
            $this->stats['drivers'], $this->stats['banners'], $this->stats['images'], $this->zone->code,
            $this->stats['warnings'], $this->stats['failures'],
        ));

        if ($this->credentials !== []) {
            $this->newLine();
            $this->warn('Demo credentials (shown once; store them securely):');
            $this->table(['Role', 'Account', 'Email', 'Phone', 'Password'], $this->credentials);
        }
    }
}
