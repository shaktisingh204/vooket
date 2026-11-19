<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\DeliveryPartner;
use App\Models\DispatchLog;
use App\Models\Driver;
use App\Models\FareRule;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Logging out or switching role in the delivery app must take the partner /
 * driver offline on the server and hand their offers to the next candidate.
 */
class PartnerGoOfflineTest extends TestCase
{
    use RefreshDatabase;

    private const PICKUP = ['lat' => 26.9124, 'lng' => 75.7873];

    private const DESTINATION = ['lat' => 26.949, 'lng' => 75.8017];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        AppSetting::create([
            'group' => 'commission',
            'key' => 'ride_commission',
            'label' => 'Ride Commission %',
            'value' => '15',
            'type' => 'number',
        ]);

        config([
            'integrations.mode' => 'mock',
            'integrations.provider.maps' => 'mock',
            'ride.offer_timeout_seconds' => 45,
            'ride.max_radius_km' => 10,
            'ride.max_candidates' => 8,
            'ride.location_freshness_minutes' => null,
        ]);
    }

    public function test_driver_logout_goes_offline_and_hands_the_offer_to_the_next_driver(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt, 26.9150, 75.7900);
        $b = $this->driverNear($vt, 26.9200, 75.7950);
        $rideId = $this->book($vt);

        $this->assertSame(RideRequest::STATUS_PENDING, RideRequest::where('ride_id', $rideId)->where('driver_id', $a['driver']->id)->value('status'));

        $this->postJson('/api/v1/auth/logout', [], $this->headers($a['user']))->assertOk();

        $this->assertFalse((bool) $a['driver']->fresh()->is_online);
        $this->assertSame(0, RideRequest::where('driver_id', $a['driver']->id)->whereIn('status', ['pending', 'sent'])->count());
        $this->assertSame(RideRequest::STATUS_PENDING, RideRequest::where('ride_id', $rideId)->where('driver_id', $b['driver']->id)->value('status'));
    }

    public function test_driver_logout_during_an_active_ride_keeps_the_driver_online(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt, 26.9150, 75.7900);
        $rideId = $this->book($vt);
        $offer = RideRequest::where('ride_id', $rideId)->where('status', 'pending')->firstOrFail();
        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($a['user']))->assertOk();

        $this->postJson('/api/v1/auth/logout', [], $this->headers($a['user']))->assertOk();

        $this->assertTrue((bool) $a['driver']->fresh()->is_online);
        $this->assertSame($a['driver']->id, Ride::find($rideId)->driver_id);
    }

    public function test_partner_logout_goes_offline_and_promotes_the_queued_partner(): void
    {
        $order = $this->makeOrder();
        $partner = $this->makePartner();
        $next = $this->makePartner();
        $active = $this->makeOffer($order, $partner);
        $queued = $this->makeOffer($order, $next, ['status' => DispatchLog::STATUS_SENT, 'expires_at' => null]);

        $this->postJson('/api/v1/auth/logout', [], $this->headers($partner->user))->assertOk();

        $this->assertFalse((bool) $partner->fresh()->is_online);
        $this->assertSame(DispatchLog::STATUS_EXPIRED, $active->fresh()->status);
        $this->assertSame(DispatchLog::STATUS_PENDING, $queued->fresh()->status);
    }

    public function test_explicit_offline_request_is_idempotent_and_never_toggles_back_online(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt);
        $partner = $this->makePartner();

        foreach ([1, 2] as $attempt) {
            $this->postJson('/api/v1/driver/availability', ['online' => false], $this->headers($a['user']))
                ->assertOk()
                ->assertJsonPath('data.is_online', false);
            $this->postJson('/api/v1/delivery-partner/availability', ['online' => false], $this->headers($partner->user))
                ->assertOk()
                ->assertJsonPath('data.is_online', false);
        }

        $this->assertFalse((bool) $a['driver']->fresh()->is_online);
        $this->assertFalse((bool) $partner->fresh()->is_online);
    }

    public function test_partner_going_offline_withdraws_their_offer(): void
    {
        $order = $this->makeOrder();
        $partner = $this->makePartner();
        $offer = $this->makeOffer($order, $partner);

        $this->postJson('/api/v1/delivery-partner/availability', [], $this->headers($partner->user))
            ->assertOk()
            ->assertJsonPath('data.is_online', false);

        $this->assertSame(DispatchLog::STATUS_EXPIRED, $offer->fresh()->status);
    }

    public function test_partner_cannot_go_offline_mid_delivery(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder();
        $order->update(['status' => 'PICKED_UP', 'delivery_partner_id' => $partner->id]);

        // Both the plain toggle and an explicit {online: false} are refused.
        $this->postJson('/api/v1/delivery-partner/availability', [], $this->headers($partner->user))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Finish your current delivery before going offline.');
        $this->postJson('/api/v1/delivery-partner/availability', ['online' => false], $this->headers($partner->user))
            ->assertStatus(409);
        $this->assertTrue((bool) $partner->fresh()->is_online);

        // Logout keeps them online too, like a driver mid-ride.
        $this->postJson('/api/v1/auth/logout', [], $this->headers($partner->user))->assertOk();
        $this->assertTrue((bool) $partner->fresh()->is_online);

        // Once the order is delivered the switch works again.
        $order->update(['status' => 'DELIVERED']);
        $this->postJson('/api/v1/delivery-partner/availability', ['online' => false], $this->headers($partner->user))
            ->assertOk()
            ->assertJsonPath('data.is_online', false);
    }

    public function test_another_partners_active_delivery_does_not_block_going_offline(): void
    {
        $busy = $this->makePartner();
        $idle = $this->makePartner();
        $this->makeOrder()->update(['status' => 'OUT_FOR_DELIVERY', 'delivery_partner_id' => $busy->id]);

        $this->postJson('/api/v1/delivery-partner/availability', ['online' => false], $this->headers($idle->user))
            ->assertOk()
            ->assertJsonPath('data.is_online', false);
        $this->assertTrue((bool) $busy->fresh()->is_online);
    }

    public function test_offline_partner_with_an_active_delivery_can_go_offline_idempotently(): void
    {
        // Already offline (e.g. an admin assignment): an explicit offline call
        // is a no-op success, never a 409.
        $partner = $this->makePartner();
        $partner->update(['is_online' => false]);
        $this->makeOrder()->update(['status' => 'PARTNER_ASSIGNED', 'delivery_partner_id' => $partner->id]);

        $this->postJson('/api/v1/delivery-partner/availability', ['online' => false], $this->headers($partner->user))
            ->assertOk()
            ->assertJsonPath('data.is_online', false);
    }

    public function test_offline_idle_driver_location_is_refused_and_not_stored(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt);
        $a['driver']->update(['is_online' => false, 'last_location_at' => now()->subHour()]);

        $this->postJson('/api/v1/driver/location', ['latitude' => 26.95, 'longitude' => 75.80], $this->headers($a['user']))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Go online to share your location');

        $this->assertEqualsWithDelta(26.9124, (float) $a['driver']->fresh()->latitude, 0.0001);
    }

    public function test_driver_location_is_accepted_online_and_during_an_active_ride(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt);
        $a['driver']->update(['last_location_at' => now()->subHour()]);

        $this->postJson('/api/v1/driver/location', ['latitude' => 26.9130, 'longitude' => 75.7880], $this->headers($a['user']))
            ->assertOk()
            ->assertJsonPath('data.accepted', true);

        // Offline but still on a trip: the customer must keep seeing them move.
        $rideId = $this->book($vt);
        $offer = RideRequest::where('ride_id', $rideId)->where('status', 'pending')->firstOrFail();
        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($a['user']))->assertOk();
        $a['driver']->fresh()->update(['is_online' => false, 'last_location_at' => now()->subHour()]);

        $this->postJson('/api/v1/driver/location', ['latitude' => 26.9140, 'longitude' => 75.7890], $this->headers($a['user']))
            ->assertOk()
            ->assertJsonPath('data.accepted', true);
    }

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    private function vehicleType(): VehicleType
    {
        $vt = VehicleType::firstOrCreate(['code' => 'cab_mini'], [
            'name' => 'Cab Mini',
            'icon' => 'vehicle-cab',
            'description' => 'Compact hatchback',
            'capacity' => 4,
            'ac' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        FareRule::firstOrCreate(['vehicle_type_id' => $vt->id], [
            'base_fare' => 80,
            'per_km' => 15,
            'per_minute' => 2,
            'minimum_fare' => 80,
            'booking_fee' => 15,
            'platform_fee' => 10,
            'tax_rate' => 5,
            'surge_multiplier_max' => 2.00,
            'waiting_charge_per_min' => 2,
            'cancellation_fee' => 25,
            'driver_earn_percentage' => 75,
            'is_active' => true,
        ]);

        return $vt->fresh();
    }

    /**
     * @return array{user: User, driver: Driver}
     */
    private function driverNear(VehicleType $vt, float $lat = 26.9124, float $lng = 75.7873): array
    {
        $user = User::factory()->create(['user_type' => 'driver']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        $driver = Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => $vt->id,
            'status' => 'approved',
            'vehicle_number' => 'RJ14PD'.random_int(1000, 9999),
            'vehicle_model' => 'Maruti Alto',
            'vehicle_color' => 'White',
            'license_number' => 'RJ1420180'.random_int(1000, 9999),
            'license_expiry' => now()->addYears(3),
            'is_online' => true,
            'is_busy' => false,
            'is_verified' => true,
            'latitude' => $lat,
            'longitude' => $lng,
            'last_location_at' => now()->subMinute(),
            'rating' => 4.5,
        ]);

        return ['user' => $user, 'driver' => $driver];
    }

    private function book(VehicleType $vt): int
    {
        $user = User::factory()->create(['user_type' => 'customer']);

        $res = $this->postJson('/api/v1/rides', [
            'pickup_latitude' => self::PICKUP['lat'],
            'pickup_longitude' => self::PICKUP['lng'],
            'destination_latitude' => self::DESTINATION['lat'],
            'destination_longitude' => self::DESTINATION['lng'],
            'vehicle_type_id' => $vt->id,
            'payment_method' => 'cash',
        ], $this->headers($user));

        $res->assertCreated();

        return (int) $res->json('data.id');
    }

    private function makeOrder(): Order
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Offline Kitchen',
            'owner_name' => 'Owner',
            'phone' => '98989'.random_int(10000, 99999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Offline Kitchen',
            'slug' => 'offline-kitchen-'.Str::lower(Str::random(5)),
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);

        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer', 'is_active' => true])->id,
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'order_type' => 'food',
            'status' => 'READY',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);
    }

    private function makePartner(): DeliveryPartner
    {
        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $partnerUser->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'latitude' => 12.9717,
            'longitude' => 77.5947,
            'last_location_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOffer(Order $order, DeliveryPartner $partner, array $overrides = []): DispatchLog
    {
        return DispatchLog::create(array_merge([
            'dispatch_type' => 'delivery',
            'order_id' => $order->id,
            'candidate_id' => $partner->id,
            'candidate_type' => DispatchLog::CANDIDATE_TYPE_DELIVERY_PARTNER,
            'distance_km' => 0.2,
            'status' => DispatchLog::STATUS_PENDING,
            'expires_at' => now()->addMinute(),
        ], $overrides));
    }
}
