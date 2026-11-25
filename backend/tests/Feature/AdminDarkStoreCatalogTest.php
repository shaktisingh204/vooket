<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\WeeklyOperatingHours;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDarkStoreCatalogTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $darkStore;

    private Category $grocery;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->attach($role->id);
        Sanctum::actingAs($admin, ['*']);

        $id = $this->postJson('/api/v1/admin/dark-stores', [
            'name' => 'Malviya Nagar Hub',
            'phone' => '9811100000',
            'address' => 'Malviya Nagar, Jaipur',
            'latitude' => 26.85,
            'longitude' => 75.81,
        ])->assertCreated()->json('data.id');

        $this->darkStore = Vendor::findOrFail($id);
        $this->grocery = Category::factory()->create(['type' => 'grocery']);
    }

    private function createProduct(array $overrides = []): Product
    {
        $id = $this->postJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products", array_merge([
            'name' => 'Amul Milk 500ml',
            'category_id' => $this->grocery->id,
            'price' => 28,
            'compare_at_price' => 30,
            'unit_value' => 500,
            'unit_label' => 'ml',
            'track_inventory' => true,
            'quantity' => 40,
            'low_stock_threshold' => 5,
        ], $overrides))->assertCreated()->json('data.id');

        return Product::findOrFail($id);
    }

    public function test_admin_adds_a_dark_store_product_with_stock(): void
    {
        $product = $this->createProduct();

        $this->assertSame($this->darkStore->id, $product->vendor_id);
        $this->assertSame($this->darkStore->stores()->value('id'), $product->store_id);
        $this->assertSame('grocery', $product->type);
        $this->assertSame(40, (int) Inventory::where('product_id', $product->id)->value('quantity'));

        $this->getJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products?search=amul")
            ->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.inventory.quantity', 40);
    }

    public function test_unit_type_is_limited_to_the_values_the_column_accepts(): void
    {
        $this->postJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products", [
            'name' => 'Loose Rice',
            'category_id' => $this->grocery->id,
            'price' => 60,
            'unit_type' => 'bag',
        ])->assertStatus(422)->assertJsonValidationErrors('unit_type', 'errors');

        $product = $this->createProduct(['unit_type' => 'ml']);
        $this->assertSame('ml', $product->unit_type);

        $this->putJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products/{$product->id}", ['unit_type' => null])
            ->assertOk();
        $this->assertSame('item', $product->fresh()->unit_type);
    }

    public function test_admin_updates_price_and_stock_and_rejects_mrp_below_price(): void
    {
        $product = $this->createProduct();

        $this->putJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products/{$product->id}", ['price' => 35])
            ->assertStatus(422)
            ->assertJsonValidationErrors('compare_at_price', 'errors');

        $this->putJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products/{$product->id}", ['price' => 29, 'quantity' => 12])
            ->assertOk()
            ->assertJsonPath('data.inventory.quantity', 12);

        $this->putJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products/{$product->id}/stock", ['quantity' => 0])
            ->assertOk();
        $this->assertFalse((bool) $product->fresh()->in_stock);
        $this->assertSame('29.00', (string) $product->fresh()->price);
    }

    public function test_food_categories_and_other_vendors_products_are_refused(): void
    {
        $food = Category::factory()->create(['type' => 'food']);

        $this->postJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products", [
            'name' => 'Paneer Tikka', 'category_id' => $food->id, 'price' => 200,
        ])->assertStatus(422)->assertJsonValidationErrors('category_id', 'errors');

        $owner = User::factory()->create(['user_type' => 'vendor']);
        $otherVendor = Vendor::create(['user_id' => $owner->id, 'business_name' => 'Corner Mart', 'vendor_type' => 'grocery', 'owner_name' => 'O', 'phone' => '9000000002', 'status' => 'approved']);
        $foreign = Product::create(['vendor_id' => $otherVendor->id, 'category_id' => $this->grocery->id, 'type' => 'grocery', 'name' => 'Bread', 'slug' => 'bread-x', 'price' => 40]);

        $this->putJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products/{$foreign->id}", ['price' => 1])->assertNotFound();
        $this->deleteJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products/{$foreign->id}")->assertNotFound();
        $this->getJson("/api/v1/admin/dark-stores/{$otherVendor->id}/products")->assertNotFound();
        $this->assertSame('40.00', (string) $foreign->fresh()->price);
    }

    public function test_admin_deletes_a_dark_store_product(): void
    {
        $product = $this->createProduct();

        $this->deleteJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products/{$product->id}")->assertOk();

        $this->assertSoftDeleted($product);
    }

    public function test_dark_store_staff_cannot_use_the_admin_catalogue(): void
    {
        $staffRole = Role::firstOrCreate(['slug' => 'dark_store_staff'], ['name' => 'Dark Store Staff']);
        $staff = User::factory()->create(['user_type' => 'vendor']);
        $staff->roles()->attach($staffRole->id);
        Sanctum::actingAs($staff, ['*']);

        $this->postJson("/api/v1/admin/dark-stores/{$this->darkStore->id}/products", [
            'name' => 'Sneaky', 'category_id' => $this->grocery->id, 'price' => 1,
        ])->assertForbidden();
    }

    public function test_admin_sets_a_weekly_schedule_and_the_legacy_window_follows(): void
    {
        $hours = [];
        for ($day = 0; $day <= 6; $day++) {
            $hours[] = $day === 0
                ? ['day' => 0, 'closed' => true, 'open' => null, 'close' => null]
                : ['day' => $day, 'closed' => false, 'open' => '06:30', 'close' => '23:00'];
        }

        $this->putJson("/api/v1/admin/dark-stores/{$this->darkStore->id}", ['hours' => $hours])
            ->assertOk()
            ->assertJsonPath('data.store.hours.0.closed', true)
            ->assertJsonPath('data.store.hours.1.open', '06:30');

        $store = $this->darkStore->stores()->first();
        $this->assertSame('06:30', substr((string) $store->opens_at, 0, 5));
        $this->assertTrue(WeeklyOperatingHours::normalizeList(WeeklyOperatingHours::extract($store->opening_hours))[0]['closed']);
    }

    public function test_weekly_schedule_rejects_duplicate_days_and_missing_times(): void
    {
        $this->putJson("/api/v1/admin/dark-stores/{$this->darkStore->id}", ['hours' => [
            ['day' => 1, 'open' => '07:00', 'close' => '22:00'],
            ['day' => 1, 'open' => '08:00', 'close' => '21:00'],
        ]])->assertStatus(422)->assertJsonValidationErrors('hours.0.day', 'errors');

        $this->putJson("/api/v1/admin/dark-stores/{$this->darkStore->id}", ['hours' => [
            ['day' => 2, 'closed' => false, 'open' => '07:00'],
        ]])->assertStatus(422)->assertJsonValidationErrors('hours.0.close', 'errors');
    }

    public function test_admin_corrects_stock_of_any_grocery_product(): void
    {
        $product = $this->createProduct();

        $this->putJson("/api/v1/admin/products/{$product->id}/stock", ['quantity' => 7, 'low_stock_threshold' => 2])
            ->assertOk()
            ->assertJsonPath('data.product.inventory.quantity', 7);

        $this->putJson("/api/v1/admin/products/{$product->id}/stock", ['quantity' => -1])
            ->assertStatus(422);
    }
}
