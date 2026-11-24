<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin live map: online partners and drivers at their last location with
 * their status, customers with an active order and active rides' pickup/drop,
 * filterable by zone and type, behind the live_map.view permission.
 */
class AdminLiveMapTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_returns_online_partners_drivers_active_orders_and_rides(): void
    {
        $zone = $this->zone('Central');
        $customer = User::factory()->create(['name' => 'Asha Customer']);

        $busyPartner = $this->partner($zone, ['is_online' => true, 'latitude' => 20.30, 'longitude' => 85.82]);
        $idlePartner = $this->partner($zone, ['is_online' => true, 'latitude' => 20.31, 'longitude' => 85.83]);
        $this->partner($zone, ['is_online' => false, 'latitude' => 20.32, 'longitude' => 85.84]);

        $activeOrder = $this->order($customer, 'OUT_FOR_DELIVERY', $zone, $busyPartner);
        $this->order($customer, 'DELIVERED', $zone, null);
        $pendingOrder = $this->order($customer, 'PREPARING', $zone, null);

        $onRide = Driver::factory()->create(['current_zone_id' => $zone->id, 'latitude' => 20.29, 'longitude' => 85.81]);
        $idleDriver = Driver::factory()->create(['current_zone_id' => $zone->id]);
        Driver::factory()->offline()->create(['current_zone_id' => $zone->id]);
        $ride = $this->ride($customer, $onRide, Ride::STATUS_IN_PROGRESS, $zone);
        $this->ride($customer, $idleDriver, Ride::STATUS_COMPLETED, $zone);

        Sanctum::actingAs($this->admin(['live_map.view']), ['*']);

        $data = $this->getJson('/api/v1/admin/live-map')->assertOk()->json('data');

        $partners = collect($data['partners'])->keyBy('id');
        $this->assertCount(2, $partners);
        $this->assertSame('on_order', $partners[$busyPartner->id]['status']);
        $this->assertSame($activeOrder->order_number, $partners[$busyPartner->id]['orders'][0]['order_number']);
        $this->assertSame('idle', $partners[$idlePartner->id]['status']);
        $this->assertEqualsWithDelta(20.30, $partners[$busyPartner->id]['latitude'], 0.0001);

        $drivers = collect($data['drivers'])->keyBy('id');
        $this->assertCount(2, $drivers);
        $this->assertSame('on_ride', $drivers[$onRide->id]['status']);
        $this->assertSame('idle', $drivers[$idleDriver->id]['status']);

        $orders = collect($data['orders'])->keyBy('id');
        $this->assertEqualsCanonicalizing([$activeOrder->id, $pendingOrder->id], $orders->keys()->all());
        $this->assertSame('Asha Customer', $orders[$activeOrder->id]['customer_name']);
        $this->assertEqualsWithDelta(20.30, $orders[$activeOrder->id]['live_latitude'], 0.0001);
        $this->assertNull($orders[$pendingOrder->id]['live_latitude']);
        $this->assertEqualsWithDelta(20.35, $orders[$pendingOrder->id]['delivery_latitude'], 0.0001);

        $this->assertCount(1, $data['rides']);
        $this->assertSame($ride->id, $data['rides'][0]['id']);
        $this->assertEqualsWithDelta(20.25, $data['rides'][0]['pickup']['latitude'], 0.0001);
        $this->assertEqualsWithDelta(20.40, $data['rides'][0]['drop']['latitude'], 0.0001);

        $this->assertSame(1, $data['counts']['partners_on_order']);
        $this->assertSame(1, $data['counts']['drivers_on_ride']);
    }

    public function test_it_filters_by_zone_and_type(): void
    {
        $central = $this->zone('Central');
        $north = $this->zone('North');
        $customer = User::factory()->create();

        $this->partner($central, ['is_online' => true, 'latitude' => 20.30, 'longitude' => 85.82]);
        $northPartner = $this->partner($north, ['is_online' => true, 'latitude' => 20.50, 'longitude' => 85.82]);
        $this->order($customer, 'PREPARING', $central, null);
        $northOrder = $this->order($customer, 'PREPARING', $north, null);

        Sanctum::actingAs($this->admin(['live_map.view']), ['*']);

        $data = $this->getJson("/api/v1/admin/live-map?zone_id={$north->id}")->assertOk()->json('data');
        $this->assertSame([$northPartner->id], array_column($data['partners'], 'id'));
        $this->assertSame([$northOrder->id], array_column($data['orders'], 'id'));

        $data = $this->getJson('/api/v1/admin/live-map?types[]=orders')->assertOk()->json('data');
        $this->assertSame([], $data['partners']);
        $this->assertCount(2, $data['orders']);

        $this->getJson('/api/v1/admin/live-map?types[]=planets')->assertStatus(422);
    }

    public function test_it_requires_the_live_map_permission(): void
    {
        $this->getJson('/api/v1/admin/live-map')->assertUnauthorized();

        Sanctum::actingAs($this->admin(['orders.view']), ['*']);
        $this->getJson('/api/v1/admin/live-map')->assertForbidden();
    }

    private function zone(string $name): Zone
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
            'center_latitude' => 20.30,
            'center_longitude' => 85.82,
            'radius_km' => 10,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function partner(Zone $zone, array $attributes): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner']);

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'current_zone_id' => $zone->id,
            'last_location_at' => now(),
        ] + $attributes);
    }

    private function order(User $customer, string $status, Zone $zone, ?DeliveryPartner $partner): Order
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Map Kitchen',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 20.30,
            'longitude' => 85.82,
        ]);

        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'idempotency_key' => 'idem-'.uniqid('', true),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 40,
            'total_amount' => 240,
            'drop_zone_id' => $zone->id,
            'delivery_partner_id' => $partner?->id,
            'delivery_address_snapshot' => ['latitude' => 20.35, 'longitude' => 85.85, 'address_line_1' => '1 Main Road', 'city' => 'Bhubaneswar'],
        ]);
    }

    private function ride(User $customer, Driver $driver, string $status, Zone $zone): Ride
    {
        return Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id,
            'status' => $status,
            'pickup_address' => 'Pickup',
            'pickup_latitude' => 20.25,
            'pickup_longitude' => 85.80,
            'destination_address' => 'Drop',
            'destination_latitude' => 20.40,
            'destination_longitude' => 85.90,
            'pickup_zone_id' => $zone->id,
            'distance_km' => 4.5,
            'duration_min' => 18,
            'estimated_fare' => 200,
            'payment_method' => 'wallet',
        ]);
    }

    /**
     * @param  list<string>  $slugs
     */
    private function admin(array $slugs): User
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
