<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorCategory;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Menu & catalogue management used by the vendor mobile app: full product
 * edit (MRP, unit, quantity limits, veg, availability, menu section),
 * delete, image removal, menu sections and option groups, for restaurant
 * owners, grocery owners and dark store staff.
 */
class VendorCatalogueManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_restaurant_owner_can_fully_edit_and_clear_product_fields(): void
    {
        [$owner, $vendor, $category] = $this->restaurantTenant();
        $section = $this->section($vendor, 'Starters');
        $product = $this->product($vendor, $category, ['description' => 'Old copy', 'compare_at_price' => 260, 'max_order_qty' => 5]);
        Sanctum::actingAs($owner);

        $this->putJson("/api/v1/vendor/products/{$product->id}", [
            'name' => 'Paneer Tikka',
            'description' => 'Smoky cottage cheese',
            'price' => 220,
            'compare_at_price' => 250,
            'unit_type' => 'piece',
            'unit_value' => 6,
            'unit_label' => '6 pcs',
            'min_order_qty' => 1,
            'max_order_qty' => 4,
            'is_veg' => true,
            'is_available' => false,
            'preparation_time_min' => 15,
            'vendor_category_id' => $section->id,
        ])->assertOk()
            ->assertJsonPath('data.name', 'Paneer Tikka')
            ->assertJsonPath('data.compare_at_price', '250.00')
            ->assertJsonPath('data.unit_type', 'piece')
            ->assertJsonPath('data.unit_label', '6 pcs')
            ->assertJsonPath('data.max_order_qty', 4)
            ->assertJsonPath('data.manual_available', false);

        $this->getJson("/api/v1/vendor/products/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.vendor_category.id', $section->id)
            ->assertJsonPath('data.vendor_category.name', 'Starters');

        // Optional fields can be cleared again from the app.
        $this->putJson("/api/v1/vendor/products/{$product->id}", [
            'description' => null,
            'compare_at_price' => null,
            'unit_type' => null,
            'unit_value' => null,
            'unit_label' => null,
            'max_order_qty' => null,
            'preparation_time_min' => null,
            'vendor_category_id' => null,
        ])->assertOk();

        $product->refresh();
        $this->assertNull($product->description);
        $this->assertNull($product->compare_at_price);
        $this->assertSame('item', $product->unit_type);
        $this->assertNull($product->unit_label);
        $this->assertNull($product->max_order_qty);
        $this->assertNull($product->vendor_category_id);
    }

    public function test_mrp_below_price_and_inverted_quantity_limits_are_rejected(): void
    {
        [$owner, $vendor, $category] = $this->restaurantTenant();
        $product = $this->product($vendor, $category, ['compare_at_price' => 320]);
        Sanctum::actingAs($owner);

        $this->putJson("/api/v1/vendor/products/{$product->id}", ['compare_at_price' => 100])
            ->assertStatus(422)->assertJsonValidationErrors('compare_at_price');

        // Raising the price above the stored MRP is rejected too.
        $this->putJson("/api/v1/vendor/products/{$product->id}", ['price' => 400])
            ->assertStatus(422)->assertJsonValidationErrors('compare_at_price');

        $this->putJson("/api/v1/vendor/products/{$product->id}", ['min_order_qty' => 5, 'max_order_qty' => 2])
            ->assertStatus(422)->assertJsonValidationErrors('max_order_qty');

        $this->putJson("/api/v1/vendor/products/{$product->id}", ['unit_type' => 'serving'])
            ->assertStatus(422)->assertJsonValidationErrors('unit_type');

        $this->postJson('/api/v1/vendor/products', [
            'name' => 'Cheap MRP', 'category_id' => $category->id, 'price' => 100, 'compare_at_price' => 50,
        ])->assertStatus(422)->assertJsonValidationErrors('compare_at_price');

        $this->assertSame('300.00', $product->fresh()->price);
        $this->assertSame('320.00', $product->fresh()->compare_at_price);
    }

    public function test_restaurant_owner_creates_edits_and_removes_size_and_add_on_groups(): void
    {
        [$owner, $vendor, $category] = $this->restaurantTenant();
        Sanctum::actingAs($owner);

        $id = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Margherita',
            'category_id' => $category->id,
            'price' => 299,
            'product_type' => 'variable',
            'option_groups' => [
                ['name' => 'Size', 'selection_type' => 'SINGLE', 'is_required' => true, 'options' => [
                    ['name' => 'Regular', 'price' => 299], ['name' => 'Large', 'price' => 449],
                ]],
                ['name' => 'Add-ons', 'selection_type' => 'MULTIPLE', 'min_select' => 0, 'max_select' => 3, 'options' => [
                    ['name' => 'Extra cheese', 'price' => 40], ['name' => 'Olives', 'price' => 25],
                ]],
            ],
        ])->assertCreated()->json('data.id');

        $groups = $this->getJson("/api/v1/vendor/products/{$id}")->assertOk()->json('data.variation_options');
        $this->assertCount(2, $groups);
        $size = collect($groups)->firstWhere('name', 'Size');
        $regular = collect($size['values'])->firstWhere('name', 'Regular');

        // Edit: rename a size, drop the add-on group entirely.
        $this->putJson("/api/v1/vendor/products/{$id}", [
            'product_type' => 'variable',
            'option_groups' => [
                ['id' => $size['id'], 'name' => 'Size', 'selection_type' => 'SINGLE', 'is_required' => true, 'options' => [
                    ['id' => $regular['id'], 'name' => 'Medium', 'price' => 329],
                ]],
            ],
        ])->assertOk();

        $after = $this->getJson("/api/v1/vendor/products/{$id}")->json('data.variation_options');
        $this->assertCount(1, $after);
        $this->assertSame($size['id'], $after[0]['id']);
        $this->assertSame('Medium', $after[0]['values'][0]['name']);
        $this->assertSame($regular['id'], $after[0]['values'][0]['id']);

        // Abuse: an empty option name is refused and nothing changes.
        $this->putJson("/api/v1/vendor/products/{$id}", [
            'product_type' => 'variable',
            'option_groups' => [['name' => 'Size', 'selection_type' => 'SINGLE', 'options' => [['name' => '', 'price' => 10]]]],
        ])->assertStatus(422);
        $this->assertCount(1, $this->getJson("/api/v1/vendor/products/{$id}")->json('data.variation_options'));

        // Back to a simple product removes every group.
        $this->putJson("/api/v1/vendor/products/{$id}", ['product_type' => 'simple'])->assertOk();
        $this->assertSame([], $this->getJson("/api/v1/vendor/products/{$id}")->json('data.variation_options'));
        $this->assertSame('simple', Product::find($id)->product_type);
    }

    public function test_owner_removes_image_and_deletes_product_but_not_another_vendors(): void
    {
        [$owner, $vendor, $category] = $this->restaurantTenant();
        [, $otherVendor, $otherCategory] = $this->restaurantTenant();
        $product = $this->product($vendor, $category, ['image' => 'https://cdn.example.com/p.jpg']);
        $foreign = $this->product($otherVendor, $otherCategory, ['image' => 'https://cdn.example.com/f.jpg']);
        Sanctum::actingAs($owner);

        $this->deleteJson("/api/v1/vendor/products/{$product->id}/image")->assertOk()->assertJsonPath('data.image', null);
        $this->assertNull($product->fresh()->image);

        $this->deleteJson("/api/v1/vendor/products/{$foreign->id}/image")->assertNotFound();
        $this->deleteJson("/api/v1/vendor/products/{$foreign->id}")->assertNotFound();
        $this->assertNotNull($foreign->fresh()->image);
        $this->assertNotSoftDeleted($foreign);

        $this->deleteJson("/api/v1/vendor/products/{$product->id}")->assertOk();
        $this->assertSoftDeleted($product);
        $this->getJson("/api/v1/vendor/products/{$product->id}")->assertNotFound();
    }

    public function test_removing_a_photo_never_deletes_a_file_another_product_or_area_uses(): void
    {
        Storage::fake('public');
        $base = rtrim(config('app.url'), '/').'/storage/';
        Storage::disk('public')->put('products/theirs.jpg', 'x');
        Storage::disk('public')->put('branding/logo.png', 'x');
        Storage::disk('public')->put('products/mine.jpg', 'x');

        [$owner, $vendor, $category] = $this->restaurantTenant();
        [, $otherVendor, $otherCategory] = $this->restaurantTenant();
        $this->product($otherVendor, $otherCategory, ['image' => $base.'products/theirs.jpg']);
        $product = $this->product($vendor, $category, ['image' => $base.'products/mine.jpg']);
        Sanctum::actingAs($owner);

        // Abuse: point the product at another vendor's photo, then remove it.
        $this->putJson("/api/v1/vendor/products/{$product->id}", ['image' => $base.'products/theirs.jpg'])->assertOk();
        $this->deleteJson("/api/v1/vendor/products/{$product->id}/image")->assertOk();
        Storage::disk('public')->assertExists('products/theirs.jpg');

        // Abuse: a public file outside the product folder (platform logo).
        $this->putJson("/api/v1/vendor/products/{$product->id}", ['image' => $base.'branding/logo.png'])->assertOk();
        $this->deleteJson("/api/v1/vendor/products/{$product->id}")->assertOk();
        Storage::disk('public')->assertExists('branding/logo.png');

        // The vendor's own, unshared photo is still cleaned up when replaced.
        Storage::disk('public')->assertMissing('products/mine.jpg');
    }

    public function test_customer_menu_follows_the_restaurants_own_menu_sections(): void
    {
        [, $vendor, $category] = $this->restaurantTenant();
        $restaurantId = $vendor->restaurants()->value('id');
        $plain = $this->product($vendor, $category, ['name' => 'Plain Dosa']);

        // No sections in use: grouped by platform category as before.
        $this->getJson("/api/v1/food/restaurants/{$restaurantId}/menu")
            ->assertOk()
            ->assertJsonPath('data.0.id', $category->id)
            ->assertJsonPath('data.0.products.0.id', $plain->id);

        $mains = $this->section($vendor, 'Mains');
        $starters = $this->section($vendor, 'Starters');
        $mains->update(['sort_order' => 2]);
        $starters->update(['sort_order' => 1]);
        $hidden = $this->section($vendor, 'Seasonal');
        $hidden->update(['is_active' => false]);
        $soup = $this->product($vendor, $category, ['name' => 'Tomato Soup', 'vendor_category_id' => $starters->id]);
        $curry = $this->product($vendor, $category, ['name' => 'Paneer Curry', 'vendor_category_id' => $mains->id]);
        $mango = $this->product($vendor, $category, ['name' => 'Mango Lassi', 'vendor_category_id' => $hidden->id]);
        $this->product($vendor, $category, ['name' => 'Off Item', 'vendor_category_id' => $starters->id, 'is_available' => false]);

        $menu = $this->getJson("/api/v1/food/restaurants/{$restaurantId}/menu")->assertOk()->json('data');

        $this->assertSame(['Starters', 'Mains', 'More items'], array_column($menu, 'name'));
        $this->assertSame([$soup->id], array_column($menu[0]['products'], 'id'));
        $this->assertSame([$curry->id], array_column($menu[1]['products'], 'id'));
        $this->assertEqualsCanonicalizing([$plain->id, $mango->id], array_column($menu[2]['products'], 'id'));
    }

    public function test_dark_store_staff_manage_the_store_catalogue_and_menu_sections(): void
    {
        $darkStore = $this->groceryVendor(['is_dark_store' => true]);
        $staff = $this->staffFor($darkStore);
        $category = Category::factory()->create(['type' => 'grocery']);
        [, $otherVendor] = $this->restaurantTenant();
        $foreignSection = $this->section($otherVendor, 'Not yours');
        Sanctum::actingAs($staff);

        $dairy = $this->postJson('/api/v1/vendor/categories', ['name' => 'Dairy'])->assertCreated()->json('data.id');
        $bakery = $this->postJson('/api/v1/vendor/categories', ['name' => 'Bakery'])->assertCreated()->json('data.id');
        $this->putJson("/api/v1/vendor/categories/{$dairy}", ['name' => 'Dairy & Eggs'])->assertOk()->assertJsonPath('data.name', 'Dairy & Eggs');
        $this->postJson('/api/v1/vendor/categories/reorder', ['items' => [
            ['id' => $bakery, 'sort_order' => 0], ['id' => $dairy, 'sort_order' => 1],
        ]])->assertOk();
        $this->assertSame([$bakery, $dairy], collect($this->getJson('/api/v1/vendor/categories?all=1')->assertOk()->json('data'))->pluck('id')->all());

        $productId = $this->postJson('/api/v1/vendor/products', [
            'name' => 'Toned Milk',
            'category_id' => $category->id,
            'vendor_category_id' => $dairy,
            'price' => 30,
            'compare_at_price' => 32,
            'unit_type' => 'ml',
            'unit_value' => 500,
            'unit_label' => '500 ml',
            'min_order_qty' => 1,
            'max_order_qty' => 6,
            'track_inventory' => true,
            'quantity' => 40,
        ])->assertCreated()->json('data.id');
        $this->assertSame($darkStore->id, Product::find($productId)->vendor_id);

        $this->putJson("/api/v1/vendor/products/{$productId}", ['price' => 29, 'compare_at_price' => 32])->assertOk();

        // Abuse: another vendor's section cannot be assigned or reordered.
        $this->putJson("/api/v1/vendor/products/{$productId}", ['vendor_category_id' => $foreignSection->id])
            ->assertStatus(422)->assertJsonValidationErrors('vendor_category_id');
        $this->postJson('/api/v1/vendor/categories/reorder', ['items' => [['id' => $foreignSection->id, 'sort_order' => 0]]])
            ->assertStatus(422);
        $this->deleteJson("/api/v1/vendor/categories/{$foreignSection->id}")->assertNotFound();
        $this->assertNotSoftDeleted($foreignSection);

        // A section with products needs force; products then fall back to no section.
        $this->deleteJson("/api/v1/vendor/categories/{$dairy}")->assertStatus(409);
        $this->deleteJson("/api/v1/vendor/categories/{$dairy}?force=1")->assertOk();
        $this->assertNull(Product::find($productId)->vendor_category_id);

        $this->deleteJson("/api/v1/vendor/products/{$productId}")->assertOk();
        $this->assertSoftDeleted('products', ['id' => $productId]);
    }

    public function test_user_without_vendor_category_permission_cannot_manage_sections(): void
    {
        [$owner, $vendor] = $this->restaurantTenant();
        $owner->roles()->detach();
        $owner->roles()->attach(Role::firstOrCreate(['slug' => 'vendor_no_perms'], ['name' => 'Limited']));
        Sanctum::actingAs($owner);

        $this->postJson('/api/v1/vendor/categories', ['name' => 'Sneaky'])->assertForbidden();
        $this->assertSame(0, VendorCategory::where('vendor_id', $vendor->id)->count());
    }

    /**
     * @return array{0: User, 1: Vendor, 2: Category}
     */
    private function restaurantTenant(): array
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $owner->roles()->attach(Role::where('slug', 'vendor')->firstOrFail());

        $vendor = Vendor::create([
            'user_id' => $owner->id,
            'business_name' => 'Kitchen '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
        Restaurant::create(['vendor_id' => $vendor->id, 'name' => $vendor->business_name, 'slug' => 'kitchen-'.Str::lower(Str::random(6))]);

        return [$owner, $vendor, Category::factory()->create(['type' => 'food'])];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function groceryVendor(array $overrides = []): Vendor
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendor = Vendor::create(array_merge([
            'user_id' => $owner->id,
            'business_name' => 'Mart '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '97'.random_int(10000000, 99999999),
            'vendor_type' => 'grocery',
            'status' => 'approved',
            'is_active' => true,
        ], $overrides));
        $vendor->stores()->create(['name' => $vendor->business_name, 'slug' => 'mart-'.Str::lower(Str::random(6))]);

        return $vendor;
    }

    private function staffFor(Vendor $vendor): User
    {
        $staff = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $staff->roles()->attach(Role::where('slug', 'dark_store_staff')->firstOrFail());
        $vendor->staff()->attach($staff->id, ['role' => 'staff']);

        return $staff;
    }

    private function section(Vendor $vendor, string $name): VendorCategory
    {
        return VendorCategory::create([
            'vendor_id' => $vendor->id,
            'name' => $name,
            'slug' => VendorCategory::uniqueSlug($vendor->id, $name),
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function product(Vendor $vendor, Category $category, array $overrides = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $vendor->restaurants()->value('id'),
            'category_id' => $category->id,
            'name' => 'Dish '.Str::random(5),
            'slug' => 'dish-'.Str::lower(Str::random(8)),
            'price' => 300,
            'type' => 'food',
            'is_active' => true,
            'is_available' => true,
        ], $overrides));
    }
}
