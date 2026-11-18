<?php

namespace Tests\Feature\Realtime;

use App\Events\Realtime\LocationUpdated;
use App\Events\Realtime\OfferCreated;
use App\Events\Realtime\OrderStatusUpdated;
use App\Events\Realtime\RideStatusUpdated;
use App\Events\Realtime\VendorOrderEvent;
use App\Models\DeliveryPartner;
use App\Models\DispatchLog;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Contract C3: private channel authorisation at /api/v1/broadcasting/auth
 * and the broadcast events published by the realtime observers.
 */
class RealtimeChannelsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Authorise against the real Reverb (pusher-protocol) broadcaster so
        // channel callbacks are evaluated; nothing is sent over the network.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 8080,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);

        $this->app->make(BroadcastManager::class)->purge();
        require base_path('routes/channels.php');
    }

    public function test_customer_can_subscribe_only_to_their_own_order_channel(): void
    {
        $order = $this->makeOrder();
        $stranger = $this->makeUser('customer');

        $this->authorizeChannel($order->user, 'private-order.'.$order->id)
            ->assertOk()
            ->assertJsonStructure(['auth']);

        $this->authorizeChannel($stranger, 'private-order.'.$order->id)->assertForbidden();
    }

    public function test_vendor_owner_and_assigned_partner_can_subscribe_but_other_vendor_cannot(): void
    {
        $order = $this->makeOrder();
        $partner = $this->makePartner();
        $order->update(['delivery_partner_id' => $partner->id]);
        $otherVendor = $this->makeVendor();

        $this->authorizeChannel($order->vendor->user, 'private-vendor.'.$order->vendor_id)->assertOk();
        $this->authorizeChannel($order->vendor->user, 'private-order.'.$order->id)->assertOk();
        $this->authorizeChannel($partner->user, 'private-order.'.$order->id)->assertOk();
        $this->authorizeChannel($partner->user, 'private-partner.'.$partner->id)->assertOk();

        $this->authorizeChannel($otherVendor->user, 'private-vendor.'.$order->vendor_id)->assertForbidden();
        $this->authorizeChannel($otherVendor->user, 'private-order.'.$order->id)->assertForbidden();
        $this->authorizeChannel($order->user, 'private-partner.'.$partner->id)->assertForbidden();
    }

    public function test_ride_channels_are_limited_to_rider_and_assigned_driver(): void
    {
        $ride = $this->makeRide();
        $otherDriver = Driver::factory()->create();

        $this->authorizeChannel($ride->user, 'private-ride.'.$ride->id)->assertOk();
        $this->authorizeChannel($ride->driver->user, 'private-ride.'.$ride->id)->assertOk();
        $this->authorizeChannel($ride->driver->user, 'private-driver.'.$ride->driver_id)->assertOk();

        $this->authorizeChannel($otherDriver->user, 'private-ride.'.$ride->id)->assertForbidden();
        $this->authorizeChannel($otherDriver->user, 'private-driver.'.$ride->driver_id)->assertForbidden();
    }

    public function test_partner_or_driver_with_only_a_pending_offer_cannot_watch_the_order_or_ride(): void
    {
        $order = $this->makeOrder();
        $offered = $this->makePartner();
        DispatchLog::create([
            'dispatch_type' => 'delivery',
            'order_id' => $order->id,
            'candidate_id' => $offered->id,
            'candidate_type' => DispatchLog::CANDIDATE_TYPE_DELIVERY_PARTNER,
            'distance_km' => 1.2,
            'status' => DispatchLog::STATUS_PENDING,
            'expires_at' => now()->addSeconds(30),
        ]);

        $this->authorizeChannel($offered->user, 'private-order.'.$order->id)->assertForbidden();
        $this->authorizeChannel($offered->user, 'private-orders.'.$order->id)->assertForbidden();
        $this->authorizeChannel($offered->user, 'private-partner.'.$offered->id)->assertOk();

        $ride = $this->makeRide();
        $requested = Driver::factory()->create();
        RideRequest::create([
            'ride_id' => $ride->id,
            'driver_id' => $requested->id,
            'distance_km' => 0.8,
            'status' => RideRequest::STATUS_PENDING,
            'sent_at' => now(),
            'expires_at' => now()->addSeconds(30),
            'attempt' => 1,
        ]);

        $this->authorizeChannel($requested->user, 'private-ride.'.$ride->id)->assertForbidden();
    }

    public function test_cancelling_an_unpaid_prepaid_order_does_not_reach_the_vendor_channel(): void
    {
        $order = $this->makeOrder();
        $order->forceFill(['payment_method' => 'online', 'payment_status' => 'pending', 'status' => 'PENDING'])->saveQuietly();
        Event::fake([VendorOrderEvent::class, OrderStatusUpdated::class]);

        $order->refresh()->update(['status' => 'CANCELLED']);

        Event::assertNotDispatched(VendorOrderEvent::class);
        Event::assertDispatched(OrderStatusUpdated::class, function (OrderStatusUpdated $e) use ($order) {
            $channels = array_map(fn ($c) => $c->name, $e->broadcastOn());

            return in_array('private-order.'.$order->id, $channels, true)
                && ! in_array('private-vendor.'.$order->vendor_id, $channels, true);
        });
    }

    public function test_user_and_admin_channels(): void
    {
        $customer = $this->makeUser('customer');
        $admin = $this->makeUser('super_admin');
        $other = $this->makeUser('customer');

        $this->authorizeChannel($customer, 'private-user.'.$customer->id)->assertOk();
        $this->authorizeChannel($other, 'private-user.'.$customer->id)->assertForbidden();
        $this->authorizeChannel($admin, 'private-admin')->assertOk();
        $this->authorizeChannel($customer, 'private-admin')->assertForbidden();
    }

    public function test_auth_endpoint_requires_a_bearer_token(): void
    {
        $this->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-admin',
        ])->assertUnauthorized();
    }

    public function test_order_lifecycle_publishes_vendor_and_status_events(): void
    {
        Event::fake([VendorOrderEvent::class, OrderStatusUpdated::class]);

        $order = $this->makeOrder();

        Event::assertDispatched(VendorOrderEvent::class, fn (VendorOrderEvent $e) => $e->name === 'order.new'
            && $e->vendorId === (int) $order->vendor_id
            && $e->broadcastOn()->name === 'private-vendor.'.$order->vendor_id
            && ! array_key_exists('delivery_address_snapshot', $e->broadcastWith()));

        $order->update(['status' => 'ACCEPTED']);

        Event::assertDispatched(OrderStatusUpdated::class, function (OrderStatusUpdated $e) use ($order) {
            $channels = array_map(fn ($c) => $c->name, $e->broadcastOn());

            return $e->broadcastAs() === 'order.status'
                && $e->broadcastWith()['order_id'] === $order->id
                && $e->broadcastWith()['status'] === 'ACCEPTED'
                && in_array('private-order.'.$order->id, $channels, true)
                && in_array('private-vendor.'.$order->vendor_id, $channels, true);
        });

        $order->update(['status' => 'CANCELLED']);

        Event::assertDispatched(VendorOrderEvent::class, fn (VendorOrderEvent $e) => $e->broadcastAs() === 'order.cancelled');
    }

    public function test_non_status_order_updates_do_not_broadcast(): void
    {
        $order = $this->makeOrder();
        Event::fake([OrderStatusUpdated::class]);

        $order->update(['delivery_fee' => 45]);

        Event::assertNotDispatched(OrderStatusUpdated::class);
    }

    public function test_ride_status_change_publishes_ride_status(): void
    {
        $ride = $this->makeRide();
        Event::fake([RideStatusUpdated::class]);

        $ride->update(['status' => Ride::STATUS_DRIVER_ARRIVED]);

        Event::assertDispatched(RideStatusUpdated::class, fn (RideStatusUpdated $e) => $e->broadcastAs() === 'ride.status'
            && $e->broadcastWith()['ride_id'] === $ride->id
            && $e->broadcastWith()['status'] === Ride::STATUS_DRIVER_ARRIVED);
    }

    public function test_active_offers_publish_offer_new_to_the_candidate_only(): void
    {
        $order = $this->makeOrder();
        $partner = $this->makePartner();
        $ride = $this->makeRide();
        Event::fake([OfferCreated::class]);

        $queued = DispatchLog::create([
            'dispatch_type' => 'delivery',
            'order_id' => $order->id,
            'candidate_id' => $partner->id,
            'candidate_type' => DispatchLog::CANDIDATE_TYPE_DELIVERY_PARTNER,
            'distance_km' => 1.2,
            'status' => DispatchLog::STATUS_SENT,
        ]);

        Event::assertNotDispatched(OfferCreated::class);

        $queued->update(['status' => DispatchLog::STATUS_PENDING, 'expires_at' => now()->addSeconds(30)]);

        Event::assertDispatched(OfferCreated::class, fn (OfferCreated $e) => $e->broadcastAs() === 'offer.new'
            && $e->broadcastOn()->name === 'private-partner.'.$partner->id
            && $e->broadcastWith()['order_id'] === $order->id);

        RideRequest::create([
            'ride_id' => $ride->id,
            'driver_id' => $ride->driver_id,
            'distance_km' => 0.8,
            'status' => RideRequest::STATUS_PENDING,
            'sent_at' => now(),
            'expires_at' => now()->addSeconds(30),
            'attempt' => 1,
        ]);

        Event::assertDispatched(OfferCreated::class, fn (OfferCreated $e) => $e->broadcastOn()->name === 'private-driver.'.$ride->driver_id
            && $e->broadcastWith()['ride_id'] === $ride->id);
    }

    public function test_partner_location_is_broadcast_to_active_order_and_throttled(): void
    {
        $order = $this->makeOrder();
        $partner = $this->makePartner();
        $order->update(['delivery_partner_id' => $partner->id, 'status' => 'PICKED_UP']);
        Event::fake([LocationUpdated::class]);

        $partner->update(['latitude' => 12.9800, 'longitude' => 77.6000]);
        $partner->update(['latitude' => 12.9810, 'longitude' => 77.6010]);

        Event::assertDispatchedTimes(LocationUpdated::class, 1);
        Event::assertDispatched(LocationUpdated::class, fn (LocationUpdated $e) => $e->broadcastOn()->name === 'private-order.'.$order->id
            && $e->broadcastAs() === 'location'
            && abs($e->broadcastWith()['lat'] - 12.98) < 0.0001);
    }

    public function test_driver_location_endpoint_broadcasts_to_active_ride(): void
    {
        $ride = $this->makeRide();
        $driver = $ride->driver;
        $driver->update(['last_location_at' => null]);
        $driver->user->roles()->syncWithoutDetaching([Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver'])->id]);
        Event::fake([LocationUpdated::class]);

        $this->withHeader('Authorization', 'Bearer '.$driver->user->createToken('test')->plainTextToken)
            ->postJson('/api/v1/driver/location', ['latitude' => 26.9124, 'longitude' => 75.7873])
            ->assertOk()
            ->assertJsonPath('data.accepted', true);

        Event::assertDispatched(LocationUpdated::class, fn (LocationUpdated $e) => $e->broadcastOn()->name === 'private-ride.'.$ride->id
            && $e->broadcastAs() === 'location'
            && abs($e->broadcastWith()['lat'] - 26.9124) < 0.0001);
    }

    public function test_idle_driver_location_is_not_broadcast(): void
    {
        $driver = Driver::factory()->create();
        Event::fake([LocationUpdated::class]);

        $driver->update(['latitude' => 26.9, 'longitude' => 75.8]);

        Event::assertNotDispatched(LocationUpdated::class);
    }

    private function authorizeChannel(User $user, string $channel): TestResponse
    {
        $token = $user->createToken('test')->plainTextToken;

        // Sanctum caches the resolved user per request lifecycle in tests.
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => $channel,
            ]);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create(['user_type' => $role === 'super_admin' ? 'admin' : $role, 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => $role], ['name' => Str::headline($role)])->id);

        return $user;
    }

    private function makeVendor(): Vendor
    {
        return Vendor::create([
            'user_id' => $this->makeUser('vendor')->id,
            'business_name' => 'Spice Villa '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);
    }

    private function makeOrder(): Order
    {
        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $this->makeUser('customer')->id,
            'vendor_id' => $this->makeVendor()->id,
            'order_type' => 'food',
            'status' => 'PLACED',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
            'delivery_address_snapshot' => ['address_line_1' => 'MG Road', 'latitude' => 12.97, 'longitude' => 77.6],
        ]);
    }

    private function makePartner(): DeliveryPartner
    {
        return DeliveryPartner::create([
            'user_id' => $this->makeUser('delivery_partner')->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'latitude' => 12.9717,
            'longitude' => 77.5947,
            'last_location_at' => now(),
            'vehicle_number' => 'KA01AB1234',
        ]);
    }

    private function makeRide(): Ride
    {
        $driver = Driver::factory()->create();

        return Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $this->makeUser('customer')->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id ?? VehicleType::factory()->create()->id,
            'status' => Ride::STATUS_DRIVER_ASSIGNED,
            'pickup_address' => 'Smoke Gate, Jaipur',
            'pickup_latitude' => 26.91,
            'pickup_longitude' => 75.78,
            'destination_address' => 'C-Scheme, Jaipur',
            'destination_latitude' => 26.90,
            'destination_longitude' => 75.80,
            'distance_km' => 4.7,
            'duration_min' => 9,
            'estimated_fare' => 86,
        ]);
    }
}
