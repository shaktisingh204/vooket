<?php

namespace Tests\Feature;

use App\Casts\EncryptedOtp;
use App\Exceptions\RideActionException;
use App\Models\AppSetting;
use App\Models\Driver;
use App\Models\FareRule;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\RideService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Ride lifecycle guards: who may start, complete, accept and cancel a ride,
 * and in which states.
 */
class RideStateIntegrityTest extends TestCase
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
            'ride.cancellation_free_window_seconds' => 120,
            'ride.location_min_interval_seconds' => 3,
            'ride.arrival_radius_meters' => 250,
            'ride.arrival_location_max_age_seconds' => 120,
        ]);
    }

    // ---- (a) driver OTP start guards -------------------------------------

    public function test_assigned_driver_starts_the_trip_with_the_customer_otp_after_arrival(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        $this->toArrived($a, $rideId);

        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => Ride::find($rideId)->otp], $this->headers($a['user']))
            ->assertOk()
            ->assertJsonPath('data.status', Ride::STATUS_IN_PROGRESS);

        $this->assertTrue((bool) Ride::find($rideId)->otp_verified);
    }

    public function test_driver_cannot_revive_a_cancelled_ride_with_the_otp_or_complete_it(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide('wallet');
        Wallet::updateOrCreate(['user_id' => $user->id, 'wallet_type' => 'customer'], ['balance' => 1000, 'total_credited' => 1000]);

        $this->postJson("/api/v1/rides/{$rideId}/cancel", ['reason' => 'Changed plans'], $this->headers($user))->assertOk();

        // Re-point the cancelled ride at the driver, as if the driver kept a stale screen open.
        Ride::whereKey($rideId)->update(['driver_id' => $a['driver']->id]);

        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => Ride::find($rideId)->otp], $this->headers($a['user']))
            ->assertStatus(409);

        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'completed'], $this->headers($a['user']))
            ->assertStatus(409);

        $ride = Ride::find($rideId);
        $this->assertSame(Ride::STATUS_CANCELLED, $ride->status);
        $this->assertFalse((bool) $ride->otp_verified);
        $this->assertSame(1000.0, (float) Wallet::where('user_id', $user->id)->first()->balance);
        $this->assertSame(0, WalletTransaction::where('idempotency_key', "ride:{$rideId}")->count());
    }

    public function test_complete_refuses_a_cancelled_ride_even_if_its_status_was_moved_back_to_in_progress(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide('wallet');
        Wallet::updateOrCreate(['user_id' => $user->id, 'wallet_type' => 'customer'], ['balance' => 1000, 'total_credited' => 1000]);

        Ride::whereKey($rideId)->update([
            'status' => Ride::STATUS_IN_PROGRESS,
            'otp_verified' => true,
            'cancelled_at' => now(),
        ]);

        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'completed'], $this->headers($a['user']))
            ->assertStatus(409);

        $this->assertSame(1000.0, (float) Wallet::where('user_id', $user->id)->first()->balance);
    }

    public function test_complete_refuses_a_driver_who_is_not_assigned_to_the_ride(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        $other = $this->driverNear($this->vehicleType());

        $this->expectException(RideActionException::class);

        app(RideService::class)->completeRide(Ride::find($rideId), $other['driver']);
    }

    public function test_otp_cannot_restart_a_trip_that_is_already_in_progress_or_completed(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        $this->toArrived($a, $rideId);
        $otp = Ride::find($rideId)->otp;

        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => $otp], $this->headers($a['user']))->assertOk();
        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => $otp], $this->headers($a['user']))->assertStatus(409);

        Ride::whereKey($rideId)->update(['status' => Ride::STATUS_COMPLETED]);

        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => $otp], $this->headers($a['user']))->assertStatus(409);
        $this->assertSame(Ride::STATUS_COMPLETED, Ride::find($rideId)->status);
    }

    public function test_another_driver_cannot_verify_the_otp(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        $other = $this->driverNear($this->vehicleType());

        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => Ride::find($rideId)->otp], $this->headers($other['user']))
            ->assertNotFound();

        $this->assertSame(Ride::STATUS_DRIVER_ASSIGNED, Ride::find($rideId)->status);
    }

    public function test_driver_cannot_start_the_trip_with_a_bare_status_change(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        $this->toArrived($a, $rideId);

        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'in_progress'], $this->headers($a['user']))
            ->assertStatus(422);

        $this->assertSame(Ride::STATUS_DRIVER_ARRIVED, Ride::find($rideId)->status);
    }

    // ---- (b) customers cannot self-start ---------------------------------

    public function test_customer_cannot_start_their_own_trip(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();

        $this->postJson("/api/v1/rides/{$rideId}/verify-otp", ['otp' => Ride::find($rideId)->otp], $this->headers($user))
            ->assertNotFound();

        $ride = Ride::find($rideId);
        $this->assertSame(Ride::STATUS_DRIVER_ASSIGNED, $ride->status);
        $this->assertFalse((bool) $ride->otp_verified);
    }

    // ---- (c) accept guards -----------------------------------------------

    public function test_busy_driver_cannot_accept_an_offer(): void
    {
        [$user, $a, $rideId, $offer] = $this->offeredRide();
        $a['driver']->update(['is_busy' => true]);

        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($a['user']))
            ->assertStatus(409);

        $this->assertNull(Ride::find($rideId)->driver_id);
        $this->assertSame(RideRequest::STATUS_PENDING, $offer->fresh()->status);
    }

    public function test_driver_already_on_another_trip_cannot_accept_even_if_not_flagged_busy(): void
    {
        [$user, $a, $rideId, $offer] = $this->offeredRide();

        Ride::create([
            'ride_number' => 'RIDE_OTHER_ACTIVE',
            'user_id' => User::factory()->create()->id,
            'driver_id' => $a['driver']->id,
            'vehicle_type_id' => $a['driver']->vehicle_type_id,
            'status' => Ride::STATUS_IN_PROGRESS,
            'pickup_latitude' => self::PICKUP['lat'],
            'pickup_longitude' => self::PICKUP['lng'],
            'destination_latitude' => self::DESTINATION['lat'],
            'destination_longitude' => self::DESTINATION['lng'],
            'estimated_fare' => 100,
        ]);

        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($a['user']))
            ->assertStatus(409);

        $this->assertNull(Ride::find($rideId)->driver_id);
    }

    public function test_offline_driver_cannot_accept_an_offer(): void
    {
        [$user, $a, $rideId, $offer] = $this->offeredRide();
        Driver::whereKey($a['driver']->id)->update(['is_online' => false]);

        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($a['user']))
            ->assertStatus(409);

        $this->assertNull(Ride::find($rideId)->driver_id);
    }

    public function test_expired_offer_cannot_be_accepted_and_moves_to_the_next_driver(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt, 26.9150, 75.7900);
        $b = $this->driverNear($vt, 26.9200, 75.7950);
        [$user, $rideId] = $this->book($vt);

        $offer = RideRequest::where('ride_id', $rideId)->where('status', 'pending')->firstOrFail();
        $this->assertSame($a['driver']->id, $offer->driver_id);

        $this->travel(46)->seconds();

        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($a['user']))
            ->assertStatus(410);

        $this->assertSame(RideRequest::STATUS_EXPIRED, $offer->fresh()->status);
        $this->assertNull(Ride::find($rideId)->driver_id);
        $this->assertSame(
            RideRequest::STATUS_PENDING,
            RideRequest::where('ride_id', $rideId)->where('driver_id', $b['driver']->id)->value('status')
        );
    }

    public function test_driver_cannot_accept_an_offer_made_to_someone_else(): void
    {
        [$user, $a, $rideId, $offer] = $this->offeredRide();
        $intruder = $this->driverNear($this->vehicleType());

        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($intruder['user']))
            ->assertNotFound();

        $this->assertNull(Ride::find($rideId)->driver_id);
    }

    public function test_only_one_driver_wins_when_two_live_offers_are_accepted(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt, 26.9150, 75.7900);
        $b = $this->driverNear($vt, 26.9200, 75.7950);
        [$user, $rideId] = $this->book($vt);

        // Both drivers hold a live offer (e.g. a promotion raced an accept).
        RideRequest::where('ride_id', $rideId)->update(['status' => RideRequest::STATUS_PENDING, 'expires_at' => now()->addSeconds(45)]);
        $offerA = RideRequest::where('ride_id', $rideId)->where('driver_id', $a['driver']->id)->firstOrFail();
        $offerB = RideRequest::where('ride_id', $rideId)->where('driver_id', $b['driver']->id)->firstOrFail();

        $this->postJson("/api/v1/driver/requests/{$offerA->id}/accept", [], $this->headers($a['user']))->assertOk();
        $this->postJson("/api/v1/driver/requests/{$offerB->id}/accept", [], $this->headers($b['user']))
            ->assertNotFound();

        $this->assertSame($a['driver']->id, Ride::find($rideId)->driver_id);
        $this->assertFalse((bool) $b['driver']->fresh()->is_busy);
        $this->assertSame(1, RideRequest::where('ride_id', $rideId)->where('status', RideRequest::STATUS_ACCEPTED)->count());
    }

    public function test_accept_is_refused_once_the_ride_is_taken_even_if_the_offer_is_still_pending(): void
    {
        [$user, $a, $rideId, $offer] = $this->offeredRide();
        $b = $this->driverNear($this->vehicleType());

        // A competing driver took the ride while A's offer row stayed pending.
        Ride::whereKey($rideId)->update(['driver_id' => $b['driver']->id, 'status' => Ride::STATUS_DRIVER_ASSIGNED]);

        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($a['user']))
            ->assertStatus(409);

        $this->assertSame($b['driver']->id, Ride::find($rideId)->driver_id);
        $this->assertSame(RideRequest::STATUS_EXPIRED, $offer->fresh()->status);
        $this->assertFalse((bool) $a['driver']->fresh()->is_busy);
    }

    // ---- (d) cancellation ------------------------------------------------

    public function test_customer_cannot_cancel_a_trip_in_progress(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        $this->toArrived($a, $rideId);
        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => Ride::find($rideId)->otp], $this->headers($a['user']))->assertOk();

        $this->postJson("/api/v1/rides/{$rideId}/cancel", ['reason' => 'Free ride'], $this->headers($user))
            ->assertStatus(422)
            ->assertJsonPath('message', 'This trip is already in progress and cannot be cancelled. Use SOS or contact support if you need help.');

        $this->assertSame(Ride::STATUS_IN_PROGRESS, Ride::find($rideId)->status);
        $this->assertTrue((bool) $a['driver']->fresh()->is_busy);
    }

    public function test_cancelling_within_the_free_window_after_accept_is_free(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide('wallet');
        Wallet::updateOrCreate(['user_id' => $user->id, 'wallet_type' => 'customer'], ['balance' => 500, 'total_credited' => 500]);

        $this->postJson("/api/v1/rides/{$rideId}/cancel", ['reason' => 'Booked by mistake'], $this->headers($user))->assertOk();

        $ride = Ride::find($rideId);
        $this->assertSame(0.0, (float) $ride->meta['cancellation']['fee']);
        $this->assertFalse($ride->meta['cancellation']['applied']);
        $this->assertSame(500.0, (float) Wallet::where('user_id', $user->id)->first()->balance);
        $this->assertFalse((bool) $a['driver']->fresh()->is_busy);
    }

    public function test_cancelling_after_the_driver_arrived_charges_the_fare_rule_fee(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide('wallet');
        Wallet::updateOrCreate(['user_id' => $user->id, 'wallet_type' => 'customer'], ['balance' => 500, 'total_credited' => 500]);
        $this->toArrived($a, $rideId);

        $this->postJson("/api/v1/rides/{$rideId}/cancel", ['reason' => 'Changed plans'], $this->headers($user))->assertOk();

        $ride = Ride::find($rideId);
        $this->assertSame(25.0, (float) $ride->meta['cancellation']['fee']);
        $this->assertSame('driver_arrived', $ride->meta['cancellation']['phase']);
        $this->assertSame(475.0, (float) Wallet::where('user_id', $user->id)->first()->balance);
    }

    public function test_driver_cannot_mark_arrived_while_far_from_the_pickup(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide('wallet');
        Wallet::updateOrCreate(['user_id' => $user->id, 'wallet_type' => 'customer'], ['balance' => 500, 'total_credited' => 500]);
        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arriving'], $this->headers($a['user']))->assertOk();
        $this->moveDriver($a, 26.9300, 75.8100);

        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arrived'], $this->headers($a['user']))
            ->assertStatus(422);

        $this->assertSame(Ride::STATUS_DRIVER_ARRIVING, Ride::find($rideId)->status);

        $this->postJson("/api/v1/rides/{$rideId}/cancel", ['reason' => 'Driver still far'], $this->headers($user))->assertOk();

        $this->assertFalse(Ride::find($rideId)->meta['cancellation']['applied']);
        $this->assertSame(500.0, (float) Wallet::where('user_id', $user->id)->first()->balance);
    }

    public function test_driver_cannot_mark_arrived_from_a_stale_location_at_the_pickup(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arriving'], $this->headers($a['user']))->assertOk();
        $this->moveDriver($a, self::PICKUP['lat'], self::PICKUP['lng'], now()->subMinutes(5));

        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arrived'], $this->headers($a['user']))
            ->assertStatus(422);

        $this->assertSame(Ride::STATUS_DRIVER_ARRIVING, Ride::find($rideId)->status);
    }

    public function test_an_unverified_arrival_does_not_skip_the_free_cancellation_window(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide('wallet');
        Wallet::updateOrCreate(['user_id' => $user->id, 'wallet_type' => 'customer'], ['balance' => 500, 'total_credited' => 500]);
        Ride::whereKey($rideId)->update(['status' => Ride::STATUS_DRIVER_ARRIVED, 'driver_arrived_at' => now()]);

        $this->postJson("/api/v1/rides/{$rideId}/cancel", ['reason' => 'Changed plans'], $this->headers($user))->assertOk();

        $this->assertFalse(Ride::find($rideId)->meta['cancellation']['applied']);
        $this->assertSame(500.0, (float) Wallet::where('user_id', $user->id)->first()->balance);
    }

    public function test_ride_paid_in_cash_at_arrival_cannot_be_cancelled_by_customer_or_released_by_driver(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        $this->toArrived($a, $rideId);
        $this->postJson("/api/v1/driver/rides/{$rideId}/cash-collect", ['method' => 'cash'], $this->headers($a['user']))->assertOk();

        $this->postJson("/api/v1/rides/{$rideId}/cancel", ['reason' => 'Changed plans'], $this->headers($user))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Payment for this ride has already been collected. Please contact support to cancel it.');

        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'cancelled', 'reason' => 'Leaving'], $this->headers($a['user']))
            ->assertStatus(422);

        $ride = Ride::find($rideId);
        $this->assertSame(Ride::STATUS_DRIVER_ARRIVED, $ride->status);
        $this->assertSame($a['driver']->id, $ride->driver_id);
    }

    public function test_driver_cannot_release_a_ride_once_the_trip_started(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        $this->toArrived($a, $rideId);
        $this->postJson("/api/v1/driver/rides/{$rideId}/verify-customer-otp", ['otp' => Ride::find($rideId)->otp], $this->headers($a['user']))->assertOk();

        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'cancelled', 'reason' => 'Dropping off'], $this->headers($a['user']))
            ->assertStatus(400);

        $this->assertSame($a['driver']->id, Ride::find($rideId)->driver_id);
    }

    public function test_driver_cancel_after_arrival_redispatches_and_clears_pickup_progress(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt, 26.9150, 75.7900);
        $b = $this->driverNear($vt, 26.9200, 75.7950);
        [$user, $rideId] = $this->book($vt);

        $offer = RideRequest::where('ride_id', $rideId)->where('status', 'pending')->firstOrFail();
        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($a['user']))->assertOk();
        $this->toArrived($a, $rideId);

        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'cancelled', 'reason' => 'Flat tyre'], $this->headers($a['user']))
            ->assertOk()
            ->assertJsonPath('data.status', Ride::STATUS_REQUESTING);

        $ride = Ride::find($rideId);
        $this->assertNull($ride->driver_id);
        $this->assertNull($ride->driver_arrived_at);
        $this->assertFalse((bool) $a['driver']->fresh()->is_busy);
        $this->assertSame(
            RideRequest::STATUS_PENDING,
            RideRequest::where('ride_id', $rideId)->where('driver_id', $b['driver']->id)->latest('id')->value('status')
        );
    }

    // ---- (e) availability and location ------------------------------------

    public function test_going_offline_withdraws_pending_and_queued_offers_and_promotes_the_next_driver(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt, 26.9150, 75.7900);
        $b = $this->driverNear($vt, 26.9200, 75.7950);
        [$user, $rideId] = $this->book($vt);

        $this->assertSame(RideRequest::STATUS_PENDING, RideRequest::where('ride_id', $rideId)->where('driver_id', $a['driver']->id)->value('status'));

        $this->postJson('/api/v1/driver/availability', [], $this->headers($a['user']))
            ->assertOk()
            ->assertJsonPath('data.is_online', false);

        $this->assertSame(0, RideRequest::where('driver_id', $a['driver']->id)->whereIn('status', ['pending', 'sent'])->count());
        $this->assertSame(RideRequest::STATUS_PENDING, RideRequest::where('ride_id', $rideId)->where('driver_id', $b['driver']->id)->value('status'));

        $this->getJson('/api/v1/driver/incoming-requests', $this->headers($a['user']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_rejecting_an_offer_immediately_offers_the_ride_to_the_next_driver(): void
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt, 26.9150, 75.7900);
        $b = $this->driverNear($vt, 26.9200, 75.7950);
        [, $rideId] = $this->book($vt);

        $offerId = RideRequest::where('ride_id', $rideId)->where('driver_id', $a['driver']->id)->value('id');

        $this->postJson("/api/v1/driver/requests/{$offerId}/reject", [], $this->headers($a['user']))->assertOk();

        $this->assertSame('rejected', RideRequest::find($offerId)->status);
        $this->assertSame(RideRequest::STATUS_PENDING, RideRequest::where('ride_id', $rideId)->where('driver_id', $b['driver']->id)->value('status'));
    }

    public function test_driver_with_an_active_ride_cannot_go_offline(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();

        $this->postJson('/api/v1/driver/availability', [], $this->headers($a['user']))
            ->assertStatus(409);

        $this->assertTrue((bool) $a['driver']->fresh()->is_online);
        $this->assertSame($a['driver']->id, Ride::find($rideId)->driver_id);
    }

    public function test_location_updates_more_frequent_than_the_minimum_interval_are_ignored(): void
    {
        $a = $this->driverNear($this->vehicleType(), 26.9, 75.7, ['last_location_at' => null]);

        $this->postJson('/api/v1/driver/location', ['latitude' => 26.91, 'longitude' => 75.71], $this->headers($a['user']))
            ->assertOk()
            ->assertJsonPath('data.accepted', true);

        $this->postJson('/api/v1/driver/location', ['latitude' => 26.95, 'longitude' => 75.75], $this->headers($a['user']))
            ->assertOk()
            ->assertJsonPath('data.accepted', false);

        $this->assertSame(26.91, (float) $a['driver']->fresh()->latitude);

        $this->travel(3)->seconds();

        $this->postJson('/api/v1/driver/location', ['latitude' => 26.95, 'longitude' => 75.75], $this->headers($a['user']))
            ->assertOk()
            ->assertJsonPath('data.accepted', true);

        $this->assertSame(26.95, (float) $a['driver']->fresh()->latitude);
    }

    public function test_location_route_is_rate_limited(): void
    {
        config(['tracking.location_updates_per_minute' => 2]);
        $a = $this->driverNear($this->vehicleType());
        $headers = $this->headers($a['user']);

        $this->postJson('/api/v1/driver/location', ['latitude' => 26.91, 'longitude' => 75.71], $headers)->assertOk();
        $this->postJson('/api/v1/driver/location', ['latitude' => 26.91, 'longitude' => 75.71], $headers)->assertOk();
        $this->postJson('/api/v1/driver/location', ['latitude' => 26.91, 'longitude' => 75.71], $headers)->assertStatus(429);
    }

    // ---- (f) OTP encrypted at rest ---------------------------------------

    public function test_ride_otp_is_encrypted_at_rest_and_still_shown_to_the_customer(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();

        $raw = (string) DB::table('rides')->where('id', $rideId)->value('otp');
        $otp = Ride::find($rideId)->otp;

        $this->assertMatchesRegularExpression('/^\d{6}$/', $otp);
        $this->assertNotSame($otp, $raw);
        $this->assertTrue(EncryptedOtp::isEncryptedPayload($raw));

        $this->getJson("/api/v1/rides/{$rideId}", $this->headers($user))
            ->assertOk()
            ->assertJsonPath('data.otp', $otp);
    }

    public function test_migration_encrypts_legacy_plaintext_ride_otps(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        DB::table('rides')->where('id', $rideId)->update(['otp' => '482913']);

        $migration = require database_path('migrations/2026_11_18_071105_encrypt_ride_otps.php');
        $migration->up();

        $raw = (string) DB::table('rides')->where('id', $rideId)->value('otp');
        $this->assertTrue(EncryptedOtp::isEncryptedPayload($raw));
        $this->assertSame('482913', Ride::find($rideId)->otp);
    }

    public function test_migration_rollback_decrypts_ride_otps_and_clears_undecryptable_ones(): void
    {
        [$user, $a, $rideId] = $this->acceptedRide();
        [, , $otherRideId] = $this->acceptedRide();
        $otp = Ride::find($rideId)->otp;
        DB::table('rides')->where('id', $otherRideId)->update(['otp' => base64_encode(json_encode(['iv' => 'x', 'value' => 'y', 'mac' => 'z', 'tag' => '']))]);

        $migration = require database_path('migrations/2026_11_18_071105_encrypt_ride_otps.php');
        $migration->down();

        $this->assertSame($otp, DB::table('rides')->where('id', $rideId)->value('otp'));
        $this->assertNull(DB::table('rides')->where('id', $otherRideId)->value('otp'));
    }

    // ---- helpers ---------------------------------------------------------

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    private function vehicleType(): VehicleType
    {
        $existing = VehicleType::where('code', 'cab_mini')->first();

        if ($existing) {
            return $existing;
        }

        $vt = VehicleType::create([
            'name' => 'Cab Mini',
            'code' => 'cab_mini',
            'icon' => 'vehicle-cab',
            'description' => 'Compact hatchback',
            'capacity' => 4,
            'ac' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        FareRule::create([
            'vehicle_type_id' => $vt->id,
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
    private function driverNear(VehicleType $vt, float $lat = 26.9124, float $lng = 75.7873, array $overrides = []): array
    {
        $user = User::factory()->create(['user_type' => 'driver']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        $driver = Driver::create(array_merge([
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
        ], $overrides));

        return ['user' => $user, 'driver' => $driver];
    }

    /**
     * @return array{0: User, 1: int}
     */
    private function book(VehicleType $vt, string $paymentMethod = 'cash'): array
    {
        $user = User::factory()->create(['user_type' => 'customer']);

        if ($paymentMethod === 'wallet') {
            // A wallet booking needs a balance that covers the quoted fare.
            Wallet::create(['user_id' => $user->id, 'wallet_type' => 'customer', 'balance' => 1000, 'total_credited' => 1000]);
        }

        $res = $this->postJson('/api/v1/rides', [
            'pickup_latitude' => self::PICKUP['lat'],
            'pickup_longitude' => self::PICKUP['lng'],
            'destination_latitude' => self::DESTINATION['lat'],
            'destination_longitude' => self::DESTINATION['lng'],
            'vehicle_type_id' => $vt->id,
            'payment_method' => $paymentMethod,
        ], $this->headers($user));

        $res->assertCreated();

        return [$user, (int) $res->json('data.id')];
    }

    /**
     * @return array{0: User, 1: array{user: User, driver: Driver}, 2: int, 3: RideRequest}
     */
    private function offeredRide(): array
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt, 26.9150, 75.7900);
        [$user, $rideId] = $this->book($vt);

        $offer = RideRequest::where('ride_id', $rideId)->where('status', 'pending')->firstOrFail();

        return [$user, $a, $rideId, $offer];
    }

    /**
     * @return array{0: User, 1: array{user: User, driver: Driver}, 2: int}
     */
    private function acceptedRide(string $paymentMethod = 'cash'): array
    {
        $vt = $this->vehicleType();
        $a = $this->driverNear($vt, 26.9150, 75.7900);
        [$user, $rideId] = $this->book($vt, $paymentMethod);

        $offer = RideRequest::where('ride_id', $rideId)->where('status', 'pending')->firstOrFail();
        $this->postJson("/api/v1/driver/requests/{$offer->id}/accept", [], $this->headers($a['user']))->assertOk();

        return [$user, $a, $rideId];
    }

    /**
     * Drive to the pickup (a fresh fix ~10 m away) and mark arriving, arrived.
     */
    private function toArrived(array $driver, int $rideId): void
    {
        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arriving'], $this->headers($driver['user']))->assertOk();
        $this->moveDriver($driver, self::PICKUP['lat'] + 0.0001, self::PICKUP['lng']);
        $this->postJson("/api/v1/driver/trips/{$rideId}/status", ['status' => 'arrived'], $this->headers($driver['user']))->assertOk();
    }

    private function moveDriver(array $driver, float $lat, float $lng, ?\DateTimeInterface $at = null): void
    {
        $driver['driver']->forceFill(['latitude' => $lat, 'longitude' => $lng, 'last_location_at' => $at ?? now()])->save();
    }
}
