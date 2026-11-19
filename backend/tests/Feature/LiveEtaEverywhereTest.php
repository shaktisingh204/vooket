<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The customer, the admin (live board and detail) and the partner/driver
 * active-job screen all show the same server ETA.
 */
class LiveEtaEverywhereTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_eta_is_identical_for_customer_admin_and_partner(): void
    {
        [$order, $partner] = $this->movingOrder();

        Sanctum::actingAs($order->user, ['*']);
        $customerEta = $this->getJson("/api/v1/orders/{$order->id}/tracking")->assertOk()->json('data.eta');
        $this->assertIsInt($customerEta);
        $this->assertGreaterThan(0, $customerEta);

        Sanctum::actingAs($this->admin(), ['*']);
        $board = collect($this->getJson('/api/v1/admin/dashboard/live')->assertOk()->json('data.orders'))->firstWhere('id', $order->id);
        $detail = $this->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()->json('data.live_eta');

        Sanctum::actingAs($partner->user, ['*']);
        $job = $this->getJson('/api/v1/delivery-partner/active-job')->assertOk()->json('data.live_eta');

        foreach (['admin live board' => $board['live_eta'], 'admin order detail' => $detail, 'partner active job' => $job] as $screen => $eta) {
            $this->assertSame($customerEta, $eta['minutes'], $screen);
            $this->assertSame('to_customer', $eta['stage'], $screen);
            $this->assertNotNull($eta['arrives_at'], $screen);
        }
    }

    public function test_ride_eta_is_identical_for_customer_admin_and_driver(): void
    {
        [$ride, $driver] = $this->movingRide(Ride::STATUS_IN_PROGRESS);

        Sanctum::actingAs($ride->user, ['*']);
        $customerEta = $this->getJson("/api/v1/rides/{$ride->id}/tracking")->assertOk()->json('data.eta');
        $this->assertIsInt($customerEta);
        $this->assertGreaterThan(0, $customerEta);

        Sanctum::actingAs($this->admin(), ['*']);
        $board = collect($this->getJson('/api/v1/admin/dashboard/live')->assertOk()->json('data.rides'))->firstWhere('id', $ride->id);
        $detail = $this->getJson("/api/v1/admin/rides/{$ride->id}")->assertOk()->json('data.live_eta');

        Sanctum::actingAs($driver->user, ['*']);
        $trip = $this->getJson('/api/v1/driver/trips/active')->assertOk();
        $this->assertNull($trip->json('data.driver'), 'The active-trip payload shape is unchanged.');

        foreach (['admin live board' => $board['live_eta'], 'admin ride detail' => $detail, 'driver active trip' => $trip->json('data.live_eta')] as $screen => $eta) {
            $this->assertSame($customerEta, $eta['minutes'], $screen);
            $this->assertSame('to_destination', $eta['stage'], $screen);
        }
    }

    public function test_a_driver_who_has_arrived_shows_zero_minutes_everywhere(): void
    {
        [$ride, $driver] = $this->movingRide(Ride::STATUS_DRIVER_ARRIVED);

        Sanctum::actingAs($ride->user, ['*']);
        $this->getJson("/api/v1/rides/{$ride->id}/tracking")->assertOk()->assertJsonPath('data.eta', 0);

        Sanctum::actingAs($this->admin(), ['*']);
        $this->getJson("/api/v1/admin/rides/{$ride->id}")->assertOk()
            ->assertJsonPath('data.live_eta.minutes', 0)
            ->assertJsonPath('data.live_eta.stage', 'to_pickup');
    }

    public function test_orders_that_are_not_moving_get_no_eta_and_no_route_lookup(): void
    {
        [$order] = $this->movingOrder(status: 'PREPARING');

        Sanctum::actingAs($this->admin(), ['*']);
        $this->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.live_eta.minutes', null)
            ->assertJsonPath('data.live_eta.stage', null);
        $board = collect($this->getJson('/api/v1/admin/dashboard/live')->assertOk()->json('data.orders'))->firstWhere('id', $order->id);
        $this->assertNull($board['live_eta']['minutes']);

        $this->assertFalse(Cache::has("tracking:route:{$order->id}:to_customer"));
        $this->assertFalse(Cache::has("tracking:route:{$order->id}:to_pickup"));
    }

    public function test_a_partner_or_driver_never_sees_someone_elses_job_eta(): void
    {
        $this->movingOrder();
        $this->movingRide(Ride::STATUS_IN_PROGRESS);

        Sanctum::actingAs($this->partner(12.9700, 77.5900)->user, ['*']);
        $this->getJson('/api/v1/delivery-partner/active-job')->assertOk()->assertJsonPath('data', null);

        Sanctum::actingAs($this->driver()->user, ['*']);
        $this->getJson('/api/v1/driver/trips/active')->assertOk()->assertJsonPath('data', null);
    }

    public function test_the_live_board_is_admin_only(): void
    {
        [$order, $partner] = $this->movingOrder();

        Sanctum::actingAs($order->user, ['*']);
        $this->getJson('/api/v1/admin/dashboard/live')->assertForbidden();

        Sanctum::actingAs($partner->user, ['*']);
        $this->getJson('/api/v1/admin/dashboard/live')->assertForbidden();
        $this->getJson("/api/v1/admin/orders/{$order->id}")->assertForbidden();
    }

    /**
     * @return array{0: Order, 1: DeliveryPartner}
     */
    private function movingOrder(string $status = 'OUT_FOR_DELIVERY'): array
    {
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => 'Spice Villa',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Spice Villa',
            'slug' => 'spice-villa-'.Str::lower(Str::random(6)),
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);
        $partner = $this->partner(12.9717, 77.5947);

        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer', 'is_active' => true])->id,
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'delivery_partner_id' => $partner->id,
            'order_type' => 'food',
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
            'delivery_address_snapshot' => [
                'address_line_1' => 'MG Road',
                'city' => 'Bengaluru',
                'latitude' => 12.9958,
                'longitude' => 77.6233,
            ],
        ]);

        return [$order, $partner];
    }

    /**
     * @return array{0: Ride, 1: Driver}
     */
    private function movingRide(string $status): array
    {
        $driver = $this->driver();

        $ride = Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer', 'is_active' => true])->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id,
            'status' => $status,
            'pickup_address' => 'Station Road',
            'pickup_latitude' => 26.9150,
            'pickup_longitude' => 75.7900,
            'destination_address' => 'MI Road',
            'destination_latitude' => 26.9500,
            'destination_longitude' => 75.8200,
            'distance_km' => 5,
            'duration_min' => 15,
            'estimated_fare' => 150,
            'payment_method' => 'cash',
            'payment_status' => 'pending',
        ]);

        return [$ride, $driver];
    }

    private function partner(float $latitude, float $longitude): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => true,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'last_location_at' => now(),
            'vehicle_number' => 'KA01AB1234',
        ]);
    }

    private function driver(): Driver
    {
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        return Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => VehicleType::factory()->create()->id,
            'status' => 'approved',
            'vehicle_number' => 'RJ14PD'.random_int(1000, 9999),
            'license_number' => 'RJ14'.random_int(10000000, 99999999),
            'license_expiry' => now()->addYears(3),
            'is_online' => true,
            'is_busy' => true,
            'is_verified' => true,
            'latitude' => 26.9200,
            'longitude' => 75.7950,
            'last_location_at' => now(),
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }
}
