<?php

namespace Tests\Feature;

use App\Events\Realtime\OfferCreated;
use App\Events\Realtime\OrderStatusUpdated;
use App\Events\Realtime\RideStatusUpdated;
use App\Events\Realtime\VendorOrderEvent;
use App\Models\Address;
use App\Models\AppSetting;
use App\Models\DeliveryPartner;
use App\Models\DispatchLog;
use App\Models\Driver;
use App\Models\FareRule;
use App\Models\Inventory;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\RideStatusHistory;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\Pricing\ZoneDeliveryConfigService;
use App\Services\WalletService;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Proposal §8.4 cross-application consistency: "the same order must appear
 * correctly and simultaneously to the customer, vendor, delivery partner and
 * admin".
 *
 * Each test drives one job end to end through the real HTTP API, switching
 * between the four actors exactly as the four apps do, and after every step
 * reads the job back through each actor's own endpoint. Every actor must
 * report the same status and amount at every step, and the persisted status
 * history, the inbox notifications and the realtime broadcasts must describe
 * the same sequence of states.
 */
class CrossAppConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private const STORE_LAT = 12.9716;

    private const STORE_LNG = 77.5946;

    private const HOME_LAT = 12.9800;

    private const HOME_LNG = 77.6000;

    private Zone $zone;

    private User $admin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(ConfigurationSeeder::class);

        config([
            'integrations.mode' => 'mock',
            'ride.offer_timeout_seconds' => 45,
            'ride.max_radius_km' => 10,
            'ride.location_freshness_minutes' => null,
        ]);

        Event::fake([
            OrderStatusUpdated::class,
            VendorOrderEvent::class,
            OfferCreated::class,
            RideStatusUpdated::class,
        ]);

        $this->zone = $this->makeZone();
        $this->admin = $this->makeAdmin();
        $this->customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    public function test_food_order_is_consistent_across_customer_vendor_partner_and_admin(): void
    {
        [$vendorUser, $product] = $this->makeFoodVendor();
        $partner = $this->makePartner();
        $address = $this->makeAddress();

        // Customer app: cart -> checkout with cash on delivery.
        $this->actAs($this->customer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 2, 'cart_type' => 'food'])->assertOk();
        $orderId = $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->assertCreated()->json('data.id');

        $order = Order::findOrFail($orderId);
        $placed = $order->status;
        $this->assertContains($placed, ['PENDING', 'PLACED']);
        $this->assertEveryActorSees($order, $placed, $vendorUser);

        // Vendor app: accept -> preparing -> ready.
        $this->actAs($vendorUser);
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'accepted'])->assertOk();
        $this->assertEveryActorSees($order, 'ACCEPTED', $vendorUser);

        $this->actAs($vendorUser);
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'preparing'])->assertOk();
        $this->assertEveryActorSees($order, 'PREPARING', $vendorUser);

        $this->actAs($vendorUser);
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'ready'])->assertOk();
        $this->assertEveryActorSees($order, 'READY', $vendorUser);

        // Delivery app: the READY order arrives as an offer; accept it.
        $this->acceptOfferAsPartner($partner, $orderId);
        $this->assertEveryActorSees($order, 'PARTNER_ASSIGNED', $vendorUser, $partner);

        $this->driveDeliveryToTheDoor($order, $partner, $vendorUser);

        $this->assertSame(
            ['PENDING', 'ACCEPTED', 'PREPARING', 'READY', 'PARTNER_ASSIGNED', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED', 'DELIVERED'],
            $this->storedHistory($orderId)
        );
        $this->assertHistoryNotificationsAndBroadcastsAgree($order->fresh(), $vendorUser, $partner, [
            'order.placed', 'order.accepted', 'order.preparing', 'order.ready',
            'order.partner_assigned', 'order.out_for_delivery', 'order.delivered',
        ]);
    }

    public function test_grocery_order_with_picking_and_packing_is_consistent_across_all_four_actors(): void
    {
        [$vendorUser, $product] = $this->makeGroceryVendor();
        $partner = $this->makePartner();
        $address = $this->makeAddress();

        $this->actAs($this->customer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 3, 'cart_type' => 'grocery'])->assertOk();
        $orderId = $this->postJson('/api/v1/orders', [
            'order_type' => 'grocery',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->assertCreated()->json('data.id');

        $order = Order::findOrFail($orderId);
        $this->assertSame('grocery', $order->order_type);
        $this->assertEveryActorSees($order, $order->status, $vendorUser);

        // Vendor app: accepting an ASAP grocery order dispatches it at once.
        $this->actAs($vendorUser);
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'accepted'])->assertOk();
        $this->assertEveryActorSees($order, 'ACCEPTED', $vendorUser);

        $this->actAs($vendorUser);
        $this->postJson("/api/v1/vendor/orders/{$orderId}/picking")->assertOk();
        $this->assertEveryActorSees($order, 'PICKING', $vendorUser);

        // The partner accepts while the store is still picking; the order
        // then stays PARTNER_ASSIGNED for everyone while the vendor packs.
        $this->acceptOfferAsPartner($partner, $orderId);
        $this->assertEveryActorSees($order, 'PARTNER_ASSIGNED', $vendorUser, $partner);

        $this->actAs($vendorUser);
        $this->postJson("/api/v1/vendor/orders/{$orderId}/packing")->assertOk();
        $this->assertEveryActorSees($order, 'PARTNER_ASSIGNED', $vendorUser, $partner);

        $this->actAs($vendorUser);
        $this->postJson("/api/v1/vendor/orders/{$orderId}/packed")->assertOk();
        $this->assertEveryActorSees($order, 'PARTNER_ASSIGNED', $vendorUser, $partner);
        $this->assertNotNull($order->fresh()->packed_at, 'The packed step is stamped while the partner holds the order');

        $this->actAs($vendorUser);
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'ready'])->assertOk();
        $this->assertEveryActorSees($order, 'PARTNER_ASSIGNED', $vendorUser, $partner);

        $this->driveDeliveryToTheDoor($order, $partner, $vendorUser);

        $this->assertSame(
            ['PENDING', 'ACCEPTED', 'PICKING', 'PARTNER_ASSIGNED', 'PACKING', 'PACKED', 'READY', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED', 'DELIVERED'],
            $this->storedHistory($orderId)
        );
        $this->assertHistoryNotificationsAndBroadcastsAgree($order->fresh(), $vendorUser, $partner, [
            'order.placed', 'order.accepted', 'order.partner_assigned', 'order.out_for_delivery', 'order.delivered',
        ], partnerHeldStages: ['PACKING', 'PACKED', 'READY']);
    }

    public function test_ride_is_consistent_across_customer_driver_and_admin(): void
    {
        $vehicleType = $this->makeVehicleType();
        [$driverUser, $driver] = $this->makeDriver($vehicleType);
        app(WalletService::class)->credit($driverUser, 'driver', 1000, 'CREDIT', null, null, 'Float for cash rides');

        $this->actAs($this->customer);
        $rideId = $this->postJson('/api/v1/rides', [
            'pickup_latitude' => self::STORE_LAT,
            'pickup_longitude' => self::STORE_LNG,
            'destination_latitude' => self::HOME_LAT,
            'destination_longitude' => self::HOME_LNG,
            'pickup_address' => 'MG Road',
            'destination_address' => 'Indiranagar',
            'vehicle_type_id' => $vehicleType->id,
            'payment_method' => 'cash',
        ])->assertCreated()->json('data.id');

        $ride = Ride::findOrFail($rideId);
        $this->assertEveryRideActorSees($ride, Ride::STATUS_REQUESTING, $driverUser, driverAssigned: false);

        // Driver app: the offer is visible in incoming requests; accept it.
        $this->actAs($driverUser);
        $request = RideRequest::where('ride_id', $rideId)->where('driver_id', $driver->id)->firstOrFail();
        $incoming = collect($this->getJson('/api/v1/driver/incoming-requests')->assertOk()->json('data'));
        $this->assertTrue($incoming->contains(fn ($r) => (int) ($r['id'] ?? 0) === $request->id), 'The driver app lists the offer');
        $this->postJson("/api/v1/driver/requests/{$request->id}/accept")->assertOk();
        $this->assertEveryRideActorSees($ride, Ride::STATUS_DRIVER_ASSIGNED, $driverUser);

        $this->actAs($driverUser);
        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arriving'])->assertOk();
        $this->assertEveryRideActorSees($ride, Ride::STATUS_DRIVER_ARRIVING, $driverUser);

        $this->travel(2)->minutes();
        $this->actAs($driverUser);
        $this->postJson('/api/v1/driver/location', ['latitude' => self::STORE_LAT, 'longitude' => self::STORE_LNG])->assertOk();
        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arrived'])->assertOk();
        $this->assertEveryRideActorSees($ride, Ride::STATUS_DRIVER_ARRIVED, $driverUser);

        // The customer reads the start OTP in their app; a wrong code is refused.
        $this->actAs($this->customer);
        $otp = (string) $this->getJson("/api/v1/rides/{$rideId}")->assertOk()->json('data.otp');
        $this->assertMatchesRegularExpression('/^\d{4,6}$/', $otp);

        $this->actAs($driverUser);
        $wrongOtp = str_pad((string) (((int) $otp + 1) % (10 ** strlen($otp))), strlen($otp), '0', STR_PAD_LEFT);
        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => $wrongOtp])->assertStatus(400);
        $this->assertEveryRideActorSees($ride, Ride::STATUS_DRIVER_ARRIVED, $driverUser);

        $this->actAs($driverUser);
        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => $otp])->assertOk();
        $this->assertEveryRideActorSees($ride, Ride::STATUS_IN_PROGRESS, $driverUser);

        $this->actAs($driverUser);
        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-collect", ['method' => 'cash'])->assertOk();
        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-settle")->assertOk();
        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'completed'])->assertOk();
        $this->assertEveryRideActorSees($ride, Ride::STATUS_COMPLETED, $driverUser, driverAssigned: false);

        $fresh = $ride->fresh();
        $history = RideStatusHistory::where('ride_id', $rideId)->orderBy('id')->pluck('status')->all();
        $this->assertSame(
            [Ride::STATUS_DRIVER_ASSIGNED, Ride::STATUS_DRIVER_ARRIVING, Ride::STATUS_DRIVER_ARRIVED, Ride::STATUS_IN_PROGRESS, Ride::STATUS_COMPLETED],
            array_values(array_intersect($history, [Ride::STATUS_DRIVER_ASSIGNED, Ride::STATUS_DRIVER_ARRIVING, Ride::STATUS_DRIVER_ARRIVED, Ride::STATUS_IN_PROGRESS, Ride::STATUS_COMPLETED])),
            'The ride history records every step once and in order'
        );

        // The admin sees the same history the driver produced.
        $this->actAs($this->admin);
        $adminHistory = array_column($this->getJson("/api/v1/admin/rides/{$rideId}")->assertOk()->json('data.status_history'), 'status');
        $this->assertSame($history, $adminHistory);

        // Broadcasts: every transition reached the ride channel in the same order.
        $broadcast = [];
        Event::assertDispatched(RideStatusUpdated::class, function (RideStatusUpdated $event) use ($rideId, &$broadcast) {
            $payload = $event->broadcastWith();
            if ((int) ($payload['ride_id'] ?? 0) === $rideId) {
                $broadcast[] = strtoupper((string) $payload['status']);
            }

            return true;
        });
        // The booking itself (REQUESTING) is answered synchronously; every
        // later transition is pushed once, in the order it was recorded.
        $this->assertSame(Ride::STATUS_REQUESTING, $history[0]);
        $this->assertSame(
            array_slice(array_map('strtoupper', $history), 1),
            $broadcast,
            'Realtime ride updates follow the persisted history'
        );

        // Notifications: the rider was told about each driver step.
        foreach (['ride.accepted', 'ride.driver_arriving', 'ride.driver_arrived', 'ride.started', 'ride.completed'] as $event) {
            $this->assertInboxHas($this->customer, $event, 'ride', $rideId);
        }

        $this->assertSame('PAID', strtoupper((string) $fresh->payment_status));
        $this->assertFalse((bool) $driver->fresh()->is_busy, 'The driver is free for the next trip');
    }

    public function test_an_actor_cannot_read_or_move_a_job_that_is_not_theirs(): void
    {
        [$vendorUser, $product] = $this->makeFoodVendor();
        [$otherVendorUser] = $this->makeFoodVendor();
        $partner = $this->makePartner();
        $otherPartner = $this->makePartner(online: false);
        $address = $this->makeAddress();
        $stranger = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $this->actAs($this->customer);
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1, 'cart_type' => 'food'])->assertOk();
        $orderId = $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->assertCreated()->json('data.id');

        // Another customer, another vendor and a customer token on the admin
        // API all fail to read the order.
        $this->actAs($stranger);
        $this->getJson("/api/v1/orders/{$orderId}")->assertNotFound();

        $this->actAs($otherVendorUser);
        $this->getJson("/api/v1/vendor/orders/{$orderId}")->assertNotFound();
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'accepted'])->assertNotFound();

        $this->actAs($this->customer);
        $this->getJson("/api/v1/admin/orders/{$orderId}")->assertForbidden();

        // A partner cannot skip ahead: the order must be READY and offered first.
        $this->actAs($vendorUser);
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'accepted'])->assertOk();
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'ready'])->assertOk();

        $this->actAs($partner->user);
        $offer = DispatchLog::where('order_id', $orderId)->where('candidate_id', $partner->id)->firstOrFail();

        // Another partner cannot claim the offer meant for this one.
        $this->actAs($otherPartner->user);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertStatus(404);
        $this->postJson("/api/v1/delivery-partner/orders/{$orderId}/status", ['status' => 'picked_up'])->assertNotFound();

        $this->acceptOfferAsPartner($partner, $orderId);

        // The vendor cannot jump the order to DELIVERED behind the partner's back.
        $this->actAs($vendorUser);
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'delivered'])->assertStatus(422);

        // Every actor still agrees on one state.
        $this->assertEveryActorSees(Order::findOrFail($orderId), 'PARTNER_ASSIGNED', $vendorUser, $partner);
    }

    // ------------------------------------------------------------------
    // Flow steps shared by food and grocery
    // ------------------------------------------------------------------

    private function acceptOfferAsPartner(DeliveryPartner $partner, int $orderId): void
    {
        $this->actAs($partner->user);

        $offer = DispatchLog::where('order_id', $orderId)
            ->where('candidate_id', $partner->id)
            ->where('status', DispatchLog::STATUS_PENDING)
            ->firstOrFail();

        $incoming = collect($this->getJson('/api/v1/delivery-partner/incoming-orders')->assertOk()->json('data'));
        $this->assertTrue(
            $incoming->contains(fn ($row) => (int) ($row['id'] ?? 0) === $offer->id || (int) ($row['order_id'] ?? 0) === $orderId),
            'The delivery app lists the pending offer'
        );

        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")
            ->assertOk()
            ->assertJsonPath('data.order.id', $orderId)
            ->assertJsonPath('data.order.status', 'PARTNER_ASSIGNED');
    }

    private function driveDeliveryToTheDoor(Order $order, DeliveryPartner $partner, User $vendorUser): void
    {
        $orderId = $order->id;

        $this->actAs($partner->user);
        $this->postJson('/api/v1/delivery-partner/location', ['latitude' => self::STORE_LAT, 'longitude' => self::STORE_LNG])->assertOk();
        $this->postJson("/api/v1/delivery-partner/orders/{$orderId}/status", ['status' => 'picked_up'])->assertOk();
        $this->assertEveryActorSees($order, 'PICKED_UP', $vendorUser, $partner);

        $this->actAs($partner->user);
        $this->postJson("/api/v1/delivery-partner/orders/{$orderId}/status", ['status' => 'out_for_delivery'])->assertOk();
        $this->assertEveryActorSees($order, 'OUT_FOR_DELIVERY', $vendorUser, $partner);

        // The ride to the customer takes real time; the location plausibility
        // guard rejects a 1 km jump within a second.
        $this->travel(5)->minutes();
        $this->actAs($partner->user);
        $this->postJson('/api/v1/delivery-partner/location', ['latitude' => self::HOME_LAT, 'longitude' => self::HOME_LNG])->assertOk();
        $this->postJson("/api/v1/delivery-partner/orders/{$orderId}/status", ['status' => 'arrived'])->assertOk();
        $this->assertEveryActorSees($order, 'ARRIVED', $vendorUser, $partner);

        // The customer reads the handover OTP in their app and gives it to
        // the partner. A wrong code is refused and changes nothing.
        $this->actAs($this->customer);
        $otp = (string) $this->getJson("/api/v1/orders/{$orderId}/delivery-otp")->assertOk()->json('data.otp');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $otp);

        $this->actAs($partner->user);
        $this->postJson("/api/v1/delivery-partner/orders/{$orderId}/verify-delivery-otp", ['otp' => $otp === '000000' ? '111111' : '000000'])
            ->assertStatus(400);
        $this->assertNull($order->fresh()->delivery_otp_verified_at);

        $this->postJson("/api/v1/delivery-partner/orders/{$orderId}/confirm-payment", ['method' => 'cash'])->assertOk();
        $this->postJson("/api/v1/delivery-partner/orders/{$orderId}/verify-delivery-otp", ['otp' => $otp])->assertOk();

        if ($order->fresh()->status !== 'DELIVERED') {
            $this->postJson("/api/v1/delivery-partner/orders/{$orderId}/status", ['status' => 'delivered'])->assertOk();
        }

        $this->assertEveryActorSees($order, 'DELIVERED', $vendorUser, $partner, partnerHoldsJob: false);
        $this->assertFalse((bool) $partner->fresh()->is_busy, 'The partner is released for the next job');
    }

    // ------------------------------------------------------------------
    // Cross-actor assertions
    // ------------------------------------------------------------------

    /**
     * Read the order through each actor's own endpoint and require every one
     * of them to report the same status and the same payable amount.
     */
    private function assertEveryActorSees(
        Order $order,
        string $status,
        User $vendorUser,
        ?DeliveryPartner $partner = null,
        bool $partnerHoldsJob = true,
    ): void {
        $orderId = $order->id;
        $expectedTotal = round((float) $order->fresh()->total_amount, 2);

        $this->assertSame($status, Order::findOrFail($orderId)->status, 'Database');

        $this->actAs($this->customer);
        $customerView = $this->getJson("/api/v1/orders/{$orderId}")->assertOk();
        $this->assertSame($status, $customerView->json('data.status'), "Customer app detail at {$status}");
        $this->assertEqualsWithDelta($expectedTotal, (float) $customerView->json('data.total_amount'), 0.001, 'Customer total');
        $this->assertSame($status, $this->customerListStatus($orderId), "Customer app order list at {$status}");
        $this->assertSame($status, strtoupper((string) $this->getJson("/api/v1/orders/{$orderId}/tracking")->assertOk()->json('data.order.status')), "Customer tracking at {$status}");

        $this->actAs($vendorUser);
        $vendorView = $this->getJson("/api/v1/vendor/orders/{$orderId}")->assertOk();
        $this->assertSame($status, $vendorView->json('data.status'), "Vendor app at {$status}");
        $this->assertEqualsWithDelta($expectedTotal, (float) $vendorView->json('data.total_amount'), 0.001, 'Vendor total');

        if ($partner !== null) {
            $this->actAs($partner->user);
            $activeJob = $this->getJson('/api/v1/delivery-partner/active-job')->assertOk();

            if ($partnerHoldsJob) {
                $this->assertSame($orderId, (int) $activeJob->json('data.id'), "Delivery app active job at {$status}");
                $this->assertSame($status, $activeJob->json('data.status'), "Delivery app at {$status}");
            } else {
                $this->assertNotSame($orderId, (int) $activeJob->json('data.id'), 'A finished job leaves the active slot');
            }
        }

        $this->actAs($this->admin);
        $adminView = $this->getJson("/api/v1/admin/orders/{$orderId}")->assertOk();
        $this->assertSame($status, strtoupper((string) $adminView->json('data.status')), "Admin panel at {$status}");
        $adminRow = collect($this->getJson('/api/v1/admin/orders?per_page=50')->assertOk()->json('data'))
            ->first(fn ($row) => (int) ($row['id'] ?? 0) === $orderId);
        $this->assertNotNull($adminRow, 'The order is on the admin board');
        $this->assertSame($status, strtoupper((string) $adminRow['status']), "Admin order list at {$status}");
    }

    private function assertEveryRideActorSees(Ride $ride, string $status, User $driverUser, bool $driverAssigned = true): void
    {
        $rideId = $ride->id;
        $this->assertSame($status, Ride::findOrFail($rideId)->status, 'Database');

        $this->actAs($this->customer);
        $this->assertSame($status, $this->getJson("/api/v1/rides/{$rideId}")->assertOk()->json('data.status'), "Customer app at {$status}");
        $this->assertSame($status, $this->getJson("/api/v1/rides/{$rideId}/tracking")->assertOk()->json('data.ride.status'), "Customer tracking at {$status}");

        $this->actAs($driverUser);
        $active = $this->getJson('/api/v1/driver/trips/active')->assertOk();
        if ($driverAssigned) {
            $this->assertSame($rideId, (int) $active->json('data.id'), "Driver active trip at {$status}");
            $this->assertSame($status, $active->json('data.status'), "Driver app at {$status}");
        } else {
            $this->assertNotSame($rideId, (int) $active->json('data.id'));
        }

        $this->actAs($this->admin);
        $this->assertSame($status, $this->getJson("/api/v1/admin/rides/{$rideId}")->assertOk()->json('data.status'), "Admin panel at {$status}");
    }

    /**
     * The status history, the customer inbox, the vendor / partner inboxes and
     * the realtime broadcasts must all describe the same journey.
     *
     * @param  list<string>  $customerEvents
     * @param  list<string>  $partnerHeldStages  vendor steps recorded after the partner was assigned
     */
    private function assertHistoryNotificationsAndBroadcastsAgree(
        Order $order,
        User $vendorUser,
        DeliveryPartner $partner,
        array $customerEvents,
        array $partnerHeldStages = [],
    ): void {
        $orderId = $order->id;

        // History as persisted, and as each app reads it back.
        $history = $this->storedHistory($orderId);
        $this->assertSame('DELIVERED', end($history), 'History ends at the delivered state');
        $this->assertSame(count($history), count(array_unique($history)), 'No state is recorded twice: '.implode(',', $history));

        $this->actAs($this->customer);
        $customerHistory = $this->historyStatuses($this->getJson("/api/v1/orders/{$orderId}")->assertOk());
        $this->actAs($vendorUser);
        $vendorHistory = $this->historyStatuses($this->getJson("/api/v1/vendor/orders/{$orderId}")->assertOk());
        $this->assertSame($history, $customerHistory, 'Customer timeline matches the stored history');
        $this->assertSame($history, $vendorHistory, 'Vendor timeline matches the stored history');

        // Realtime: every status change was broadcast once, in order, and the
        // previous_status chain is unbroken.
        $broadcasts = [];
        Event::assertDispatched(OrderStatusUpdated::class, function (OrderStatusUpdated $event) use ($orderId, &$broadcasts) {
            if ($event->orderId === $orderId) {
                $broadcasts[] = $event;
            }

            return true;
        });
        $this->assertNotEmpty($broadcasts);
        for ($i = 1; $i < count($broadcasts); $i++) {
            $this->assertSame($broadcasts[$i - 1]->status, $broadcasts[$i]->previousStatus, 'Broadcast chain is unbroken');
        }
        $broadcastStatuses = array_map(fn (OrderStatusUpdated $e) => strtoupper($e->status), $broadcasts);
        // Placement is answered synchronously (and announced as order.new).
        // A preparation step recorded while the partner holds the order is a
        // history row only: the order's status stays PARTNER_ASSIGNED, so no
        // status broadcast is expected for it. Everything else is pushed once,
        // in the recorded order.
        $expectedBroadcasts = array_values(array_diff(array_slice($history, 1), $partnerHeldStages));
        $this->assertSame($expectedBroadcasts, $broadcastStatuses, 'Broadcasts follow the persisted history');

        $last = end($broadcasts);
        $channels = array_map(fn ($channel) => $channel->name, $last->broadcastOn());
        $this->assertContains('private-order.'.$orderId, $channels, 'Customer channel');
        $this->assertContains('private-admin', $channels, 'Admin channel');
        $this->assertContains('private-vendor.'.$order->vendor_id, $channels, 'Vendor channel');
        $this->assertContains('private-partner.'.$partner->id, $channels, 'Partner channel');

        Event::assertDispatched(VendorOrderEvent::class, fn (VendorOrderEvent $e) => $e->broadcastAs() === 'order.new'
            && (int) ($e->broadcastWith()['order_id'] ?? 0) === $orderId);
        Event::assertDispatched(OfferCreated::class, fn (OfferCreated $e) => (int) ($e->broadcastWith()['order_id'] ?? 0) === $orderId);

        // Notifications: each actor's inbox, read through their own app.
        foreach ($customerEvents as $event) {
            $this->assertInboxHas($this->customer, $event, 'order', $orderId);
        }
        $this->assertInboxHas($vendorUser, 'vendor.order_new', 'order', $orderId);
        $this->assertInboxHas($partner->user, 'partner.delivery_assigned', 'order', $orderId);
        $this->assertInboxHas($partner->user, 'partner.delivery_completed', 'order', $orderId);
    }

    private function assertInboxHas(User $user, string $event, string $referenceType, int $referenceId): void
    {
        $this->actAs($user);
        $rows = collect($this->getJson('/api/v1/notifications?per_page=100')->assertOk()->json('data.data'));

        $this->assertTrue(
            $rows->contains(fn ($row) => ($row['data']['event'] ?? null) === $event
                && (int) ($row['reference_id'] ?? 0) === $referenceId
                && ($row['reference_type'] ?? null) === $referenceType),
            "Inbox of user {$user->id} has no {$event} for {$referenceType} #{$referenceId}. Has: "
                .$rows->pluck('data.event')->filter()->implode(', ')
        );

        $this->assertSame(
            1,
            Notification::where('user_id', $user->id)->where('reference_id', $referenceId)->get()
                ->filter(fn ($n) => ($n->data['event'] ?? null) === $event)->count(),
            "{$event} is delivered exactly once"
        );
    }

    /**
     * @return list<string>
     */
    private function storedHistory(int $orderId): array
    {
        return OrderStatusHistory::where('order_id', $orderId)->orderBy('id')->pluck('status')
            ->map(fn ($status) => strtoupper((string) $status))->values()->all();
    }

    /**
     * @return list<string>
     */
    private function historyStatuses(TestResponse $response): array
    {
        $rows = $response->json('data.status_history') ?? [];

        return collect($rows)->sortBy('id')->pluck('status')->map(fn ($s) => strtoupper((string) $s))->values()->all();
    }

    private function customerListStatus(int $orderId): ?string
    {
        $row = collect($this->getJson('/api/v1/orders')->assertOk()->json('data.data'))
            ->first(fn ($row) => (int) $row['id'] === $orderId);

        return $row['status'] ?? null;
    }

    private function actAs(User $user): void
    {
        Sanctum::actingAs($user->fresh(), ['*']);
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function makeZone(): Zone
    {
        $zone = Zone::create([
            'name' => 'Consistency Zone',
            'code' => 'ZONE-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => self::STORE_LAT,
            'center_longitude' => self::STORE_LNG,
            'radius_km' => 5,
            'polygon' => [
                ['lat' => self::STORE_LAT - 0.05, 'lng' => self::STORE_LNG - 0.05],
                ['lat' => self::STORE_LAT - 0.05, 'lng' => self::STORE_LNG + 0.05],
                ['lat' => self::STORE_LAT + 0.05, 'lng' => self::STORE_LNG + 0.05],
                ['lat' => self::STORE_LAT + 0.05, 'lng' => self::STORE_LNG - 0.05],
            ],
            'is_active' => true,
        ]);

        $configs = app(ZoneDeliveryConfigService::class);
        $base = [
            'delivery_fee_per_km' => 10,
            'delivery_fee_paid_by_admin_per_km' => 2,
            'free_delivery_above' => null,
            'free_delivery_km' => 0,
            'delivery_gst_percent' => 18,
            'partner_free_distance_earning' => 10,
        ];
        $configs->upsert($zone, 'food', 'standard', $base + ['packaging_charge' => 5, 'handling_fee' => 2]);
        $configs->upsert($zone, 'grocery', 'instant', $base);

        return $zone;
    }

    private function makeAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id]);

        return $admin;
    }

    private function makeAddress(): Address
    {
        return Address::create([
            'user_id' => $this->customer->id,
            'label' => 'Home',
            'contact_name' => 'Customer',
            'contact_phone' => '9'.random_int(100000000, 999999999),
            'address_line_1' => '12, Main Road',
            'city' => 'Bengaluru',
            'state' => 'Karnataka',
            'postal_code' => '560001',
            'country' => 'IN',
            'latitude' => self::HOME_LAT,
            'longitude' => self::HOME_LNG,
            'type' => 'home',
            'is_default' => true,
        ]);
    }

    private function makeVendorUser(): User
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        return $user;
    }

    /**
     * @return array{0: User, 1: Product}
     */
    private function makeFoodVendor(): array
    {
        $vendorUser = $this->makeVendorUser();
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Kitchen '.Str::random(5),
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::STORE_LAT,
            'longitude' => self::STORE_LNG,
            'zone_id' => $this->zone->id,
        ]);
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => $vendor->business_name,
            'slug' => 'kitchen-'.Str::lower(Str::random(8)),
            'latitude' => self::STORE_LAT,
            'longitude' => self::STORE_LNG,
        ]);

        $product = Product::create([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'name' => 'Masala Dosa '.Str::random(4),
            'slug' => 'dosa-'.Str::lower(Str::random(8)),
            'sku' => 'SKU_'.Str::upper(Str::random(8)),
            'price' => 120,
            'type' => 'food',
            'tax_rate' => 0,
            'is_active' => true,
            'is_available' => true,
        ]);

        return [$vendorUser, $product];
    }

    /**
     * @return array{0: User, 1: Product}
     */
    private function makeGroceryVendor(): array
    {
        $vendorUser = $this->makeVendorUser();
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Mart '.Str::random(5),
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'grocery',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::STORE_LAT,
            'longitude' => self::STORE_LNG,
            'zone_id' => $this->zone->id,
        ]);
        $store = Store::create([
            'vendor_id' => $vendor->id,
            'name' => $vendor->business_name,
            'slug' => 'mart-'.Str::lower(Str::random(8)),
            'store_type' => 'supermarket',
            'latitude' => self::STORE_LAT,
            'longitude' => self::STORE_LNG,
            'is_open' => true,
            'is_featured' => false,
            'order_type' => 'both',
        ]);
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'store_id' => $store->id,
            'name' => 'Basmati Rice '.Str::random(4),
            'slug' => 'rice-'.Str::lower(Str::random(8)),
            'sku' => 'SKU_'.Str::upper(Str::random(8)),
            'price' => 90,
            'type' => 'grocery',
            'tax_rate' => 0,
            'is_active' => true,
            'is_available' => true,
        ]);
        Inventory::create([
            'vendor_id' => $vendor->id,
            'product_id' => $product->id,
            'quantity' => 50,
            'reserved_quantity' => 0,
            'track_inventory' => true,
        ]);

        return [$vendorUser, $product];
    }

    private function makePartner(bool $online = true): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'service_types' => ['food', 'grocery'],
            'is_online' => $online,
            'is_busy' => false,
            'latitude' => self::STORE_LAT + 0.0005,
            'longitude' => self::STORE_LNG + 0.0005,
            'last_location_at' => now(),
        ]);
    }

    private function makeVehicleType(): VehicleType
    {
        $vehicleType = VehicleType::create([
            'name' => 'Cab Mini',
            'code' => 'cab_mini_'.Str::lower(Str::random(4)),
            'icon' => 'vehicle-cab',
            'description' => 'Compact hatchback',
            'capacity' => 4,
            'ac' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        FareRule::create([
            'vehicle_type_id' => $vehicleType->id,
            'base_fare' => 50,
            'per_km' => 12,
            'per_minute' => 1,
            'minimum_fare' => 60,
            'booking_fee' => 5,
            'platform_fee' => 5,
            'tax_rate' => 5,
            'surge_multiplier_max' => 1.5,
            'waiting_charge_per_min' => 1,
            'cancellation_fee' => 20,
            'driver_earn_percentage' => 80,
            'is_active' => true,
        ]);

        AppSetting::updateOrCreate(
            ['key' => 'ride_commission'],
            ['group' => 'commission', 'label' => 'Ride Commission %', 'value' => '15', 'type' => 'number']
        );

        return $vehicleType->fresh();
    }

    /**
     * @return array{0: User, 1: Driver}
     */
    private function makeDriver(VehicleType $vehicleType): array
    {
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        $driver = Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => 'approved',
            'vehicle_number' => 'KA01AB1234',
            'vehicle_model' => 'Maruti Alto',
            'vehicle_color' => 'White',
            'license_number' => 'KA0120180001',
            'license_expiry' => now()->addYears(3),
            'is_online' => true,
            'is_busy' => false,
            'is_verified' => true,
            'latitude' => self::STORE_LAT + 0.002,
            'longitude' => self::STORE_LNG + 0.002,
            'last_location_at' => now(),
            'rating' => 4.7,
            'current_zone_id' => $this->zone->id,
        ]);

        return [$user, $driver];
    }
}
