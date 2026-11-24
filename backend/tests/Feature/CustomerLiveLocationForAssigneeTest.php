<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Services\Tracking\CustomerLiveLocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The customer's consented live location reaches only the delivery partner /
 * driver assigned to their active order / ride, and only while it is fresh.
 */
class CustomerLiveLocationForAssigneeTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_partner_sees_the_consented_fresh_customer_location(): void
    {
        $partner = $this->makePartner();
        $customer = $this->makeCustomer(consent: true);
        $this->makeOrder($customer, $partner, 'OUT_FOR_DELIVERY');

        Sanctum::actingAs($partner->user, ['*']);
        $response = $this->getJson('/api/v1/delivery-partner/active-job')->assertOk();

        $response->assertJsonPath('data.customer_live_location.latitude', 21.4942)
            ->assertJsonPath('data.customer_live_location.longitude', 86.9317)
            ->assertJsonPath('data.customer_live_location.accuracy', 12.5);
        $this->assertNotNull($response->json('data.customer_live_location.updated_at'));
        $this->assertGreaterThanOrEqual(120, $response->json('data.customer_live_location.age_seconds'));
        // The raw user columns stay hidden.
        $this->assertArrayNotHasKey('live_latitude', $response->json('data.user'));
    }

    public function test_partner_gets_nothing_without_customer_consent(): void
    {
        $partner = $this->makePartner();
        foreach ([false, null] as $consent) {
            $customer = $this->makeCustomer(consent: $consent);
            Order::query()->delete();
            $this->makeOrder($customer, $partner, 'PICKED_UP');

            Sanctum::actingAs($partner->user, ['*']);
            $response = $this->getJson('/api/v1/delivery-partner/active-job')->assertOk();

            $this->assertNull($response->json('data.customer_live_location'));
            $this->assertStringNotContainsString('86.9317', $response->getContent());
        }
    }

    public function test_partner_gets_nothing_when_the_position_is_stale(): void
    {
        $partner = $this->makePartner();
        $customer = $this->makeCustomer(consent: true, at: now()->subMinutes(11));
        $this->makeOrder($customer, $partner, 'OUT_FOR_DELIVERY');

        Sanctum::actingAs($partner->user, ['*']);
        $response = $this->getJson('/api/v1/delivery-partner/active-job')->assertOk();

        $this->assertNotNull($response->json('data.id'));
        $this->assertNull($response->json('data.customer_live_location'));
    }

    public function test_another_partner_never_sees_the_customer_location(): void
    {
        $assigned = $this->makePartner();
        $other = $this->makePartner();
        $customer = $this->makeCustomer(consent: true);
        $this->makeOrder($customer, $assigned, 'OUT_FOR_DELIVERY');

        Sanctum::actingAs($other->user, ['*']);
        $response = $this->getJson('/api/v1/delivery-partner/active-job')->assertOk();

        $this->assertNull($response->json('data'));
        $this->assertStringNotContainsString('86.9317', $response->getContent());
    }

    public function test_partner_gets_nothing_after_delivery(): void
    {
        $partner = $this->makePartner();
        $customer = $this->makeCustomer(consent: true);
        $order = $this->makeOrder($customer, $partner, 'OUT_FOR_DELIVERY');

        Sanctum::actingAs($partner->user, ['*']);
        $this->getJson('/api/v1/delivery-partner/active-job')
            ->assertOk()
            ->assertJsonPath('data.customer_live_location.latitude', 21.4942);

        $order->update(['status' => 'DELIVERED', 'delivered_at' => now()]);

        $response = $this->getJson('/api/v1/delivery-partner/active-job')->assertOk();
        $this->assertNull($response->json('data'));
        $this->assertStringNotContainsString('86.9317', $response->getContent());
    }

    public function test_service_refuses_an_order_that_is_not_active_or_not_assigned(): void
    {
        $partner = $this->makePartner();
        $other = $this->makePartner();
        $customer = $this->makeCustomer(consent: true);
        $service = app(CustomerLiveLocationService::class);

        $order = $this->makeOrder($customer, $partner, 'OUT_FOR_DELIVERY');
        $this->assertNotNull($service->forPartner($order, $partner));
        $this->assertNull($service->forPartner($order, $other));

        foreach (['DELIVERED', 'CANCELLED', 'PREPARING'] as $status) {
            $order->status = $status;
            $this->assertNull($service->forPartner($order, $partner), $status);
        }
    }

    public function test_assigned_driver_sees_the_consented_fresh_rider_location(): void
    {
        [$ride, $driver] = $this->makeRide($this->makeCustomer(consent: true), Ride::STATUS_DRIVER_ARRIVING);

        Sanctum::actingAs($driver->user, ['*']);
        $response = $this->getJson('/api/v1/driver/trips/active')->assertOk();

        $response->assertJsonPath('data.id', $ride->id)
            ->assertJsonPath('data.customer_live_location.latitude', 21.4942)
            ->assertJsonPath('data.customer_live_location.longitude', 86.9317);
        $this->assertArrayNotHasKey('live_latitude', $response->json('data.user'));
        $this->assertArrayNotHasKey('live_location_at', $response->json('data.user'));
    }

    public function test_driver_gets_nothing_without_consent_or_when_stale(): void
    {
        [, $driver] = $this->makeRide($this->makeCustomer(consent: false), Ride::STATUS_IN_PROGRESS);
        Sanctum::actingAs($driver->user, ['*']);
        $response = $this->getJson('/api/v1/driver/trips/active')->assertOk();
        $this->assertNotNull($response->json('data.id'));
        $this->assertNull($response->json('data.customer_live_location'));

        [, $driver] = $this->makeRide($this->makeCustomer(consent: true, at: now()->subMinutes(15)), Ride::STATUS_IN_PROGRESS);
        Sanctum::actingAs($driver->user, ['*']);
        $response = $this->getJson('/api/v1/driver/trips/active')->assertOk();
        $this->assertNotNull($response->json('data.id'));
        $this->assertNull($response->json('data.customer_live_location'));
    }

    public function test_another_driver_and_a_finished_ride_get_nothing(): void
    {
        $customer = $this->makeCustomer(consent: true);
        [$ride, $driver] = $this->makeRide($customer, Ride::STATUS_IN_PROGRESS);
        [, $otherDriver] = $this->makeRide($this->makeCustomer(consent: false), Ride::STATUS_COMPLETED);

        Sanctum::actingAs($otherDriver->user, ['*']);
        $response = $this->getJson('/api/v1/driver/trips/active')->assertOk();
        $this->assertNull($response->json('data'));
        $this->assertStringNotContainsString('86.9317', $response->getContent());

        $service = app(CustomerLiveLocationService::class);
        $this->assertNotNull($service->forDriver($ride, $driver));
        $this->assertNull($service->forDriver($ride, $otherDriver));

        $ride->update(['status' => Ride::STATUS_COMPLETED]);
        $this->assertNull($service->forDriver($ride->fresh(), $driver));

        Sanctum::actingAs($driver->user, ['*']);
        $response = $this->getJson('/api/v1/driver/trips/active')->assertOk();
        $this->assertNull($response->json('data'));
        $this->assertStringNotContainsString('86.9317', $response->getContent());
    }

    public function test_switching_the_feature_off_hides_the_location(): void
    {
        config(['tracking.customer_live_location.enabled' => false]);
        $partner = $this->makePartner();
        $this->makeOrder($this->makeCustomer(consent: true), $partner, 'OUT_FOR_DELIVERY');

        Sanctum::actingAs($partner->user, ['*']);
        $this->assertNull($this->getJson('/api/v1/delivery-partner/active-job')->json('data.customer_live_location'));
    }

    private function makeCustomer(?bool $consent, $at = null): User
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $customer->forceFill([
            'live_location_consent' => $consent,
            'live_location_consent_at' => $consent === null ? null : now(),
            'live_latitude' => 21.4942,
            'live_longitude' => 86.9317,
            'live_location_accuracy' => 12.5,
            'live_location_at' => $at ?? now()->subMinutes(2),
        ])->save();

        return $customer;
    }

    private function makeOrder(User $customer, DeliveryPartner $partner, string $status): Order
    {
        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'delivery_partner_id' => $partner->id,
            'partner_assigned_at' => now(),
            'order_type' => 'food',
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);
    }

    private function makePartner(): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'vehicle_type' => 'bike',
            'vehicle_number' => 'OD01AB'.random_int(1000, 9999),
            'is_online' => true,
            'is_busy' => true,
            'latitude' => 21.49,
            'longitude' => 86.93,
            'last_location_at' => now(),
        ]);
    }

    /**
     * @return array{0: Ride, 1: Driver}
     */
    private function makeRide(User $customer, string $status): array
    {
        $vehicleType = VehicleType::factory()->create();
        $driverUser = User::factory()->create(['user_type' => 'driver']);
        $driverUser->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        $driver = Driver::create([
            'user_id' => $driverUser->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => 'approved',
            'vehicle_number' => 'OD01CD'.random_int(1000, 9999),
            'is_online' => true,
            'is_busy' => true,
            'is_verified' => true,
            'latitude' => 21.49,
            'longitude' => 86.93,
            'last_location_at' => now(),
        ]);

        $ride = Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => $status,
            'pickup_address' => 'Balasore Station',
            'pickup_latitude' => 21.4934,
            'pickup_longitude' => 86.9335,
            'destination_address' => 'Chandipur',
            'destination_latitude' => 21.4600,
            'destination_longitude' => 87.0200,
            'estimated_fare' => 150,
            'payment_method' => 'cash',
            'payment_status' => Ride::PAYMENT_STATUS_PENDING,
            'otp' => '482913',
        ]);

        return [$ride, $driver];
    }
}
