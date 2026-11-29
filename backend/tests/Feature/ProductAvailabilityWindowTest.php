<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAvailabilityWindow;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Food\ProductAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Scheduled availability windows (R4-5): a product can be restricted to a
 * weekday, a date range or a one-off opening. A product with no windows
 * stays available as before.
 */
class ProductAvailabilityWindowTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $vendor;

    private User $vendorUser;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $role = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $this->vendorUser->roles()->attach($role);

        $this->vendor = Vendor::create([
            'user_id' => $this->vendorUser->id,
            'business_name' => 'Spice Villa',
            'owner_name' => 'Owner',
            'phone' => '9123456789',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
        Restaurant::create(['vendor_id' => $this->vendor->id, 'name' => 'Spice Villa', 'slug' => 'villa-'.uniqid()]);

        $category = Category::factory()->create(['type' => 'food']);

        $this->product = Product::create([
            'vendor_id' => $this->vendor->id,
            'category_id' => $category->id,
            'name' => 'Sunday Thali',
            'slug' => 'sunday-thali-'.uniqid(),
            'price' => 299,
            'is_active' => true,
            'is_available' => true,
            'in_stock' => true,
            'manual_available' => true,
        ]);
    }

    public function test_product_with_no_windows_stays_available(): void
    {
        $this->assertTrue(app(ProductAvailabilityService::class)->isAvailable($this->product));
    }

    public function test_weekly_window_blocks_other_weekdays(): void
    {
        ProductAvailabilityWindow::factory()->for($this->product)->sundaysOnly()->create();

        $service = app(ProductAvailabilityService::class);

        // 2026-11-29 is a Sunday.
        $this->assertTrue($service->isAvailable($this->product, Carbon::parse('2026-11-29 12:00')));

        // 2026-11-30 is a Monday.
        $this->assertFalse($service->isAvailable($this->product, Carbon::parse('2026-11-30 12:00')));
    }

    public function test_evaluate_returns_next_available_at(): void
    {
        ProductAvailabilityWindow::factory()->for($this->product)->sundaysOnly()->create();

        $result = app(ProductAvailabilityService::class)->evaluate(
            $this->product,
            Carbon::parse('2026-11-30 12:00') // Monday
        );

        $this->assertFalse($result['available']);
        $this->assertNotNull($result['next_available_at']);
        $this->assertStringStartsWith('2026-12-06', $result['next_available_at']);
    }

    public function test_date_range_window_closes_outside_dates(): void
    {
        ProductAvailabilityWindow::factory()->for($this->product)->dateRange('2026-12-10', '2026-12-20')->create();

        $service = app(ProductAvailabilityService::class);

        $this->assertFalse($service->isAvailable($this->product, Carbon::parse('2026-12-05 12:00')));
        $this->assertTrue($service->isAvailable($this->product, Carbon::parse('2026-12-15 12:00')));
        $this->assertFalse($service->isAvailable($this->product, Carbon::parse('2026-12-25 12:00')));
    }

    public function test_time_of_day_within_window_is_honoured(): void
    {
        ProductAvailabilityWindow::factory()->for($this->product)->create([
            'type' => ProductAvailabilityWindow::TYPE_WEEKLY,
            'days_of_week' => [0, 1, 2, 3, 4, 5, 6],
            'starts_at' => '11:00:00',
            'ends_at' => '14:00:00',
        ]);

        $service = app(ProductAvailabilityService::class);

        $this->assertFalse($service->isAvailable($this->product, Carbon::parse('2026-11-30 10:00')));
        $this->assertTrue($service->isAvailable($this->product, Carbon::parse('2026-11-30 12:00')));
        $this->assertFalse($service->isAvailable($this->product, Carbon::parse('2026-11-30 15:00')));
    }

    public function test_vendor_crud_endpoints_round_trip(): void
    {
        Sanctum::actingAs($this->vendorUser);

        $productId = $this->product->id;

        $create = $this->postJson("/api/v1/vendor/products/{$productId}/availability-windows", [
            'type' => 'weekly',
            'days_of_week' => [0],
            'note' => 'Only on Sundays',
        ])->assertCreated()->json('data');

        $this->assertSame('weekly', $create['type']);

        $this->getJson("/api/v1/vendor/products/{$productId}/availability-windows")
            ->assertOk()
            ->assertJsonPath('data.windows.0.id', $create['id']);

        $this->putJson("/api/v1/vendor/products/{$productId}/availability-windows/{$create['id']}", [
            'type' => 'weekly',
            'days_of_week' => [0, 6],
            'note' => 'Weekends',
        ])->assertOk()->assertJsonPath('data.note', 'Weekends');

        $this->deleteJson("/api/v1/vendor/products/{$productId}/availability-windows/{$create['id']}")->assertOk();
        $this->assertDatabaseMissing('product_availability_windows', ['id' => $create['id']]);
    }
}
