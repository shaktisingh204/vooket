<?php

namespace Tests\Feature;

use App\Events\Realtime\LocationUpdated;
use App\Infrastructure\Interfaces\RealtimeProviderInterface;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\DeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Simulates a delivery partner driving an order from the restaurant to the
 * customer: a series of GPS pings along the route, each followed by the
 * customer polling the tracking API, with the realtime pushes the customer's
 * app subscribes to recorded. This is the automated counterpart of
 * scripts/simulate-trip.mjs, which drives the same flow against a live API.
 */
class PartnerTripSimulationTest extends TestCase
{
    use RefreshDatabase;

    private const PICKUP = [12.9716, 77.5946];

    private const DROPOFF = [12.9352, 77.6245];

    /** @var object{broadcasts: list<array{channel: string, event: string, payload: array<string, mixed>}>} */
    private object $realtime;

    protected function setUp(): void
    {
        parent::setUp();

        $this->realtime = new class implements RealtimeProviderInterface
        {
            /** @var list<array{channel: string, event: string, payload: array<string, mixed>}> */
            public array $broadcasts = [];

            public function broadcast(string $channel, string $event, array $payload): bool
            {
                $this->broadcasts[] = ['channel' => $channel, 'event' => $event, 'payload' => $payload];

                return true;
            }
        };

        $this->app->instance(RealtimeProviderInterface::class, $this->realtime);
    }

    public function test_a_partner_driving_the_route_moves_the_customer_marker_and_counts_the_eta_down(): void
    {
        [$order, $partner] = $this->assignedOrder();
        Event::fake([LocationUpdated::class]);

        Sanctum::actingAs($partner->user, ['*']);
        foreach (['picked_up', 'out_for_delivery'] as $status) {
            $this->postJson("/api/v1/delivery-partner/orders/{$order->id}/status", ['status' => $status])->assertOk();
        }

        $waypoints = $this->route(steps: 8);
        $etas = [];
        $distances = [];

        foreach ($waypoints as $index => [$lat, $lng]) {
            // ~0.6 km every 40 s (about 55 km/h): above the ping cooldown,
            // the broadcast throttle and the route cache, and well inside the
            // plausible-speed guard.
            $this->travel(40)->seconds();

            Sanctum::actingAs($partner->user, ['*']);
            $this->postJson('/api/v1/delivery-partner/location', [
                'latitude' => $lat,
                'longitude' => $lng,
                'heading' => 140,
                'speed' => 15.2,
                'accuracy' => 8,
            ])->assertOk()->assertJsonPath('data.is_stale', false);

            Sanctum::actingAs($order->user, ['*']);
            $tracking = $this->getJson("/api/v1/orders/{$order->id}/tracking")
                ->assertOk()
                ->assertJsonPath('data.tracking.in_progress', true)
                ->assertJsonPath('data.location.is_stale', false)
                ->json('data');

            $this->assertEqualsWithDelta($lat, $tracking['location']['lat'], 0.00001, "Marker at waypoint {$index}");
            $this->assertEqualsWithDelta($lng, $tracking['location']['lng'], 0.00001, "Marker at waypoint {$index}");
            $this->assertIsInt($tracking['eta']);
            $etas[] = $tracking['eta'];
            $distances[] = $tracking['route']['distance_km'];

            // The customer's channel got this exact position pushed.
            Event::assertDispatched(LocationUpdated::class, fn (LocationUpdated $event) => $event->broadcastOn()->name === 'private-order.'.$order->id
                && abs($event->lat - $lat) < 0.00001 && abs($event->lng - $lng) < 0.00001);
        }

        // ETA and remaining distance count down as the partner approaches.
        for ($i = 1; $i < count($etas); $i++) {
            $this->assertLessThanOrEqual($etas[$i - 1], $etas[$i], 'ETA never goes up while approaching: '.implode(',', $etas));
            $this->assertLessThan($distances[$i - 1], $distances[$i], 'Remaining distance shrinks: '.implode(',', $distances));
        }
        $this->assertGreaterThan(end($etas), $etas[0]);

        Event::assertDispatchedTimes(LocationUpdated::class, count($waypoints));

        // The tracking channel received a full LOCATION_UPDATED snapshot per
        // ping, carrying the backend ETA the customer screen shows.
        $pushes = array_values(array_filter(
            $this->realtime->broadcasts,
            fn (array $push) => $push['event'] === 'LOCATION_UPDATED' && $push['channel'] === 'private-orders.'.$order->id
        ));
        $this->assertCount(count($waypoints), $pushes);
        $this->assertEqualsWithDelta(end($waypoints)[0], end($pushes)['payload']['location']['lat'], 0.00001);
        $this->assertSame(end($etas), end($pushes)['payload']['eta']);

        // Arrival: ETA zero; delivery: tracking switches off.
        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$order->id}/status", ['status' => 'arrived'])->assertOk();
        Sanctum::actingAs($order->user, ['*']);
        $this->getJson("/api/v1/orders/{$order->id}/tracking")->assertOk()->assertJsonPath('data.eta', 0);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$order->id}/status", ['status' => 'delivered'])->assertOk();
        Sanctum::actingAs($order->user, ['*']);
        $this->getJson("/api/v1/orders/{$order->id}/tracking")
            ->assertOk()
            ->assertJsonPath('data.tracking.enabled', false)
            ->assertJsonPath('data.eta', null);
    }

    public function test_a_gps_glitch_mid_trip_is_dropped_and_never_reaches_the_customer(): void
    {
        [$order, $partner] = $this->assignedOrder();
        Event::fake([LocationUpdated::class]);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$order->id}/status", ['status' => 'picked_up'])->assertOk();

        [$first, $second] = $this->route(steps: 8);

        $this->travel(40)->seconds();
        $this->postJson('/api/v1/delivery-partner/location', ['latitude' => $first[0], 'longitude' => $first[1]])->assertOk();

        // A fix 300+ km away 40 s later is a GPS glitch, not movement.
        $this->travel(40)->seconds();
        $this->postJson('/api/v1/delivery-partner/location', ['latitude' => 15.3173, 'longitude' => 75.7139])->assertStatus(422);

        $this->travel(40)->seconds();
        $this->postJson('/api/v1/delivery-partner/location', ['latitude' => $second[0], 'longitude' => $second[1]])->assertOk();

        Sanctum::actingAs($order->user, ['*']);
        $this->getJson("/api/v1/orders/{$order->id}/tracking")
            ->assertOk()
            ->assertJsonPath('data.location.lat', $second[0]);

        Event::assertDispatchedTimes(LocationUpdated::class, 2);
        Event::assertNotDispatched(LocationUpdated::class, fn (LocationUpdated $event) => abs($event->lat - 15.3173) < 0.001);
    }

    /**
     * Evenly spaced points from just past the restaurant to the customer.
     *
     * @return list<array{0: float, 1: float}>
     */
    private function route(int $steps): array
    {
        $points = [];

        for ($i = 1; $i <= $steps; $i++) {
            $t = $i / $steps * 0.95;
            $points[] = [
                round(self::PICKUP[0] + (self::DROPOFF[0] - self::PICKUP[0]) * $t, 6),
                round(self::PICKUP[1] + (self::DROPOFF[1] - self::PICKUP[1]) * $t, 6),
            ];
        }

        return $points;
    }

    /**
     * @return array{0: Order, 1: DeliveryPartner}
     */
    private function assignedOrder(): array
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor'])->id);

        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Route Kitchen',
            'owner_name' => 'Owner',
            'phone' => '9898989898',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::PICKUP[0],
            'longitude' => self::PICKUP[1],
        ]);

        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Route Kitchen',
            'slug' => 'route-kitchen-'.Str::lower(Str::random(5)),
            'latitude' => self::PICKUP[0],
            'longitude' => self::PICKUP[1],
        ]);

        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer', 'is_active' => true])->id,
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'order_type' => 'food',
            'status' => 'READY',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
            'delivery_address_snapshot' => [
                'address_line_1' => 'Koramangala 5th Block',
                'city' => 'Bengaluru',
                'state' => 'Karnataka',
                'postal_code' => '560095',
                'latitude' => self::DROPOFF[0],
                'longitude' => self::DROPOFF[1],
            ],
        ]);

        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner'])->id);

        $partner = DeliveryPartner::create([
            'user_id' => $partnerUser->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'latitude' => self::PICKUP[0],
            'longitude' => self::PICKUP[1],
            'last_location_at' => now(),
            'vehicle_number' => 'KA01AB1234',
        ]);

        app(DeliveryService::class)->claimOrder($order, $partner);
        $order->update(['delivery_otp_verified_at' => now()]);

        return [$order->fresh(), $partner->fresh()->load('user')];
    }
}
