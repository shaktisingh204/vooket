<?php

namespace Tests\Feature;

use App\Models\DeliveryBatch;
use App\Models\DeliveryPartner;
use App\Models\DeliverySlot;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Permission;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminPayoutCategoryTest extends TestCase
{
    use RefreshDatabase;

    private Zone $zone;

    private Vendor $groceryVendor;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zone = $this->makeZone('Bhadrak Central');
        $this->groceryVendor = $this->makeVendor('Daily Needs Mart', 'grocery');
        $this->store = Store::create([
            'vendor_id' => $this->groceryVendor->id,
            'name' => 'Daily Needs Mart',
            'slug' => 'daily-needs-'.Str::lower(Str::random(6)),
            'store_type' => 'supermarket',
            'order_type' => 'both',
            'is_open' => true,
            'is_active' => true,
        ]);
    }

    public function test_each_category_lists_only_its_own_payouts_with_category_details(): void
    {
        $restaurantVendor = $this->makeVendor('Spice Villa', 'restaurant');
        Restaurant::create(['vendor_id' => $restaurantVendor->id, 'name' => 'Spice Villa MG Road', 'slug' => 'spice-villa-'.Str::lower(Str::random(6)), 'is_open' => true]);
        $driver = $this->makeDriver();
        $foodPartner = $this->makePartner('food');
        $slotPartner = $this->makePartner('grocery');
        $this->deliverGroceryOrder($slotPartner, scheduled: true);

        $vendorPayout = $this->payout('vendor', ['vendor_id' => $restaurantVendor->id]);
        $riderPayout = $this->payout('driver', ['driver_id' => $driver->id]);
        $partnerPayout = $this->payout('delivery_partner', ['delivery_partner_id' => $foodPartner->id]);
        $slotPayout = $this->payout('delivery_partner', ['delivery_partner_id' => $slotPartner->id]);
        $this->payout('customer');

        Sanctum::actingAs($this->admin(), ['*']);

        $this->getJson('/api/v1/admin/payouts?category=vendor')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $vendorPayout->id)
            ->assertJsonPath('data.data.0.category', 'vendor')
            ->assertJsonPath('data.data.0.category_details.business_name', 'Spice Villa')
            ->assertJsonPath('data.data.0.category_details.zone', 'Bhadrak Central')
            ->assertJsonPath('data.data.0.category_details.outlets', ['Spice Villa MG Road']);

        $this->getJson('/api/v1/admin/payouts?category=rider')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $riderPayout->id)
            ->assertJsonPath('data.data.0.category', 'rider')
            ->assertJsonPath('data.data.0.category_details.vehicle_type', 'Bike')
            ->assertJsonPath('data.data.0.category_details.vehicle_number', 'OD22AB1234')
            ->assertJsonPath('data.data.0.category_details.zone', 'Bhadrak Central');

        $this->getJson('/api/v1/admin/payouts?category=partner')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $partnerPayout->id)
            ->assertJsonPath('data.data.0.category', 'partner')
            ->assertJsonPath('data.data.0.category_details.vehicle_number', 'OD22XY0001')
            ->assertJsonPath('data.data.0.category_details.zone', 'Bhadrak Central');

        $this->getJson('/api/v1/admin/payouts?category=grocery_schedule_partner')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $slotPayout->id)
            ->assertJsonPath('data.data.0.category', 'grocery_schedule_partner')
            ->assertJsonPath('data.data.0.category_details.scheduled_orders_delivered', 1)
            ->assertJsonPath('data.data.0.category_details.batches_completed', 0);

        // Without a category every payout comes back, each tagged; a customer
        // wallet withdrawal belongs to no category.
        $all = $this->getJson('/api/v1/admin/payouts')->assertOk()->assertJsonCount(5, 'data.data');
        $this->assertSame([null, 'grocery_schedule_partner', 'partner', 'rider', 'vendor'], collect($all->json('data.data'))->pluck('category')->sort()->values()->all());
    }

    public function test_grocery_schedule_partner_rule_reads_slot_deliveries_and_completed_batches_only(): void
    {
        $asapGrocery = $this->makePartner('grocery');
        $this->deliverGroceryOrder($asapGrocery, scheduled: false);

        $cancelledSlot = $this->makePartner('grocery');
        $this->deliverGroceryOrder($cancelledSlot, scheduled: true, status: 'CANCELLED');

        $batchOnly = $this->makePartner('grocery');
        DeliveryBatch::create([
            'delivery_partner_id' => $batchOnly->id,
            'order_type' => 'grocery',
            'status' => DeliveryBatch::STATUS_COMPLETED,
            'batch_number' => 'BAT_'.Str::upper(Str::random(8)),
            'stop_count' => 2,
            'completed_at' => now(),
        ]);

        $asapPayout = $this->payout('delivery_partner', ['delivery_partner_id' => $asapGrocery->id]);
        $cancelledPayout = $this->payout('delivery_partner', ['delivery_partner_id' => $cancelledSlot->id]);
        $batchPayout = $this->payout('delivery_partner', ['delivery_partner_id' => $batchOnly->id]);
        // A partner wallet withdrawal carries no partner id; it is a plain partner payout.
        $walletPayout = $this->payout('delivery_partner');

        Sanctum::actingAs($this->admin(), ['*']);

        $partnerIds = collect($this->getJson('/api/v1/admin/payouts?category=partner')->assertOk()->json('data.data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$asapPayout->id, $cancelledPayout->id, $walletPayout->id])->sort()->values()->all(), $partnerIds);

        $this->getJson('/api/v1/admin/payouts?category=grocery_schedule_partner')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $batchPayout->id)
            ->assertJsonPath('data.data.0.category_details.batches_completed', 1)
            ->assertJsonPath('data.data.0.category_details.scheduled_orders_delivered', 0);
    }

    public function test_category_combines_with_status_and_search_and_reports_counts(): void
    {
        $vendor = $this->makeVendor('Spice Villa', 'restaurant');
        $other = $this->makeVendor('Biryani House', 'restaurant');
        $pending = $this->payout('vendor', ['vendor_id' => $vendor->id]);
        $this->payout('vendor', ['vendor_id' => $vendor->id, 'status' => 'FAILED']);
        $this->payout('vendor', ['vendor_id' => $other->id]);
        $this->payout('driver', ['driver_id' => $this->makeDriver()->id]);

        Sanctum::actingAs($this->admin(), ['*']);

        $this->getJson('/api/v1/admin/payouts?category=vendor&status=PENDING&search=Spice')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $pending->id)
            ->assertJsonPath('meta.category_counts.vendor', 2)
            ->assertJsonPath('meta.category_counts.rider', 1)
            ->assertJsonPath('meta.category_counts.partner', 0)
            ->assertJsonPath('meta.category_counts.grocery_schedule_partner', 0);

        $this->getJson('/api/v1/admin/payouts?category=vendor')
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('meta.category_counts.vendor', 3);
    }

    public function test_invalid_filters_are_rejected(): void
    {
        Sanctum::actingAs($this->admin(), ['*']);

        $this->getJson('/api/v1/admin/payouts?category=customer')->assertStatus(422)->assertJsonValidationErrors('category', 'errors');
        $this->getJson('/api/v1/admin/payouts?category[]=vendor')->assertStatus(422);
        $this->getJson('/api/v1/admin/payouts?status=paid')->assertStatus(422)->assertJsonValidationErrors('status', 'errors');
        $this->getJson('/api/v1/admin/payouts?per_page=5000')->assertStatus(422);
    }

    public function test_payout_list_requires_the_payouts_permission(): void
    {
        $this->getJson('/api/v1/admin/payouts?category=vendor')->assertUnauthorized();

        Sanctum::actingAs($this->limitedAdmin(['vendors.view']), ['*']);
        $this->getJson('/api/v1/admin/payouts?category=vendor')->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['payouts.view']), ['*']);
        $this->getJson('/api/v1/admin/payouts?category=vendor')->assertOk();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function payout(string $partyType, array $attributes = []): Payout
    {
        return Payout::create(array_merge([
            'payout_number' => 'WD_TEST_'.Str::upper(Str::random(8)),
            'party_type' => $partyType,
            'amount' => 250,
            'currency' => 'INR',
            'status' => 'PENDING',
            'mode' => 'bank_transfer',
            'idempotency_key' => 'test-'.Str::random(12),
        ], $attributes));
    }

    private function deliverGroceryOrder(DeliveryPartner $partner, bool $scheduled, string $status = 'DELIVERED'): Order
    {
        $slot = $scheduled ? DeliverySlot::create([
            'vendor_id' => $this->groceryVendor->id,
            'store_id' => $this->store->id,
            'slot_date' => now()->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'slot_timezone' => config('delivery_slots.timezone'),
            'max_orders' => 10,
            'booked_orders' => 0,
            'lead_time_min' => 0,
            'is_active' => true,
        ]) : null;

        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'vendor_id' => $this->groceryVendor->id,
            'store_id' => $this->store->id,
            'delivery_partner_id' => $partner->id,
            'delivery_slot_id' => $slot?->id,
            'order_type' => 'grocery',
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 300,
            'delivery_fee' => 30,
            'total_amount' => 330,
            'delivered_at' => $status === 'DELIVERED' ? now() : null,
        ]);
    }

    private function makeZone(string $name): Zone
    {
        return Zone::create([
            'name' => $name,
            'code' => 'ZONE-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 1,
            'center_latitude' => 21.05,
            'center_longitude' => 86.5,
            'radius_km' => 3,
            'polygon' => [
                ['lat' => 21.02, 'lng' => 86.47],
                ['lat' => 21.02, 'lng' => 86.53],
                ['lat' => 21.08, 'lng' => 86.53],
                ['lat' => 21.08, 'lng' => 86.47],
            ],
            'is_active' => true,
        ]);
    }

    private function makeVendor(string $name, string $type): Vendor
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);

        return Vendor::create([
            'user_id' => $owner->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type,
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 21.05,
            'longitude' => 86.5,
            'zone_id' => $this->zone->id,
        ]);
    }

    private function makeDriver(): Driver
    {
        $user = User::factory()->create(['user_type' => 'driver']);

        return Driver::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'vehicle_type_id' => VehicleType::factory()->create(['name' => 'Bike', 'code' => 'bike'])->id,
            'vehicle_number' => 'OD22AB1234',
            'vehicle_model' => 'Honda Shine',
            'license_number' => 'OD2220180001',
            'license_expiry' => now()->addYears(3),
            'current_zone_id' => $this->zone->id,
            'is_verified' => true,
        ]);
    }

    private function makePartner(string $serviceType): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => $serviceType,
            'vehicle_type' => 'bike',
            'vehicle_number' => 'OD22XY0001',
            'current_zone_id' => $this->zone->id,
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function limitedAdmin(array $slugs): User
    {
        $role = Role::create(['slug' => 'ops_'.Str::lower(Str::random(6)), 'name' => 'Ops '.Str::random(6), 'is_system' => false]);
        $role->permissions()->sync(collect($slugs)->map(
            fn (string $slug) => Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => explode('.', $slug)[0]])->id
        ));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
