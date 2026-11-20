<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\FleetReferral;
use App\Models\FleetReferralRule;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\Zone;
use App\Services\FleetReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Partner / rider referral programme: an approved delivery partner or rider
 * refers new partners and riders at sign-up; the referral is approved with
 * the new partner, completed after the qualifying deliveries / rides with an
 * exactly-once wallet credit, expires otherwise, and is tracked in Admin.
 */
class FleetReferralTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']);
        Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']);
        $this->travelTo(Carbon::parse('2026-11-20 12:00'));
    }

    public function test_a_partner_registering_with_a_partners_code_records_a_pending_referral_with_the_rule(): void
    {
        $referrer = $this->makePartner('RIDE01');

        $this->postJson('/api/v1/auth/partner/register', $this->registration('delivery_partner', ['referral_code' => ' ride01 ']))
            ->assertCreated();

        $profile = DeliveryPartner::whereHas('user', fn ($q) => $q->where('email', 'new.partner@example.com'))->sole();
        $referral = FleetReferral::sole();

        $this->assertSame($referrer->user_id, $referral->referrer_user_id);
        $this->assertSame(FleetReferralRule::TYPE_DELIVERY_PARTNER, $referral->referrer_type);
        $this->assertSame(FleetReferralRule::TYPE_DELIVERY_PARTNER, $referral->referred_type);
        $this->assertSame($profile->id, $referral->referred_profile_id);
        $this->assertSame(FleetReferral::STATUS_PENDING, $referral->status);
        $this->assertSame('300.00', $referral->incentive_amount);
        $this->assertSame(20, $referral->required_jobs);
        $this->assertTrue(AuditLog::where('action', 'fleet_referral.recorded')->exists());
    }

    public function test_invalid_ineligible_disabled_and_self_referral_codes_are_rejected_before_an_account_is_created(): void
    {
        $this->postJson('/api/v1/auth/partner/register', $this->registration('delivery_partner', ['referral_code' => 'NOPE99']))
            ->assertStatus(422)
            ->assertJsonPath('errors.referral_code.0', 'This referral code is not valid.');

        $this->makePartner('PEND01', 'pending');
        $this->postJson('/api/v1/auth/partner/register', $this->registration('delivery_partner', ['referral_code' => 'PEND01']))
            ->assertStatus(422)
            ->assertJsonPath('errors.referral_code.0', 'This referral code cannot be used to refer a delivery partner or rider.');

        $referrer = $this->makePartner('SELF01');
        $referrer->forceFill(['aadhar_number' => '111122223333'])->save();
        $this->postJson('/api/v1/auth/partner/register', $this->registration('delivery_partner', ['referral_code' => 'SELF01']))
            ->assertStatus(422)
            ->assertJsonPath('errors.referral_code.0', 'You cannot use your own referral code.');

        $this->makePartner('OPEN01');
        FleetReferralRule::where('referred_type', 'driver')->update(['is_enabled' => false]);
        $this->postJson('/api/v1/auth/partner/register', $this->registration('driver', ['referral_code' => 'OPEN01', 'aadhar_number' => '999988887777']))
            ->assertStatus(422)
            ->assertJsonPath('errors.referral_code.0', 'Referrals for this role are not open right now.');

        $this->assertFalse(User::where('email', 'new.partner@example.com')->exists());
        $this->assertSame(0, FleetReferral::count());
    }

    public function test_a_referred_partner_completing_the_deliveries_credits_the_referrer_exactly_once(): void
    {
        $referrer = $this->makePartner('RIDE02');
        $newcomer = $this->makePartner(null, 'pending');
        app(FleetReferralService::class)->record($newcomer, 'RIDE02', FleetReferral::SOURCE_REGISTRATION);
        FleetReferral::query()->update(['required_jobs' => 2]);

        $newcomer->update(['status' => 'approved']);
        $referral = FleetReferral::sole();
        $this->assertSame(FleetReferral::STATUS_APPROVED, $referral->status);
        $this->assertSame('2026-12-20', $referral->expires_at->toDateString());

        // An order the referrer placed themselves does not count.
        $this->deliver($newcomer, User::find($referrer->user_id));
        $this->assertSame(0, $referral->fresh()->qualifying_jobs);

        $this->deliver($newcomer);
        $this->assertSame(FleetReferral::STATUS_APPROVED, $referral->fresh()->status);
        $this->deliver($newcomer);

        $referral->refresh();
        $this->assertSame(FleetReferral::STATUS_COMPLETED, $referral->status);
        $wallet = Wallet::where('user_id', $referrer->user_id)->where('wallet_type', 'delivery_partner')->sole();
        $this->assertSame('300.00', number_format((float) $wallet->balance, 2, '.', ''));
        $this->assertSame(1, WalletTransaction::where('reference_type', FleetReferral::class)->where('reference_id', $referral->id)->count());

        // More deliveries and a manual complete never pay twice.
        $this->deliver($newcomer);
        app(FleetReferralService::class)->complete($referral->fresh(), $this->admin());
        $this->assertSame(1, WalletTransaction::where('reference_type', FleetReferral::class)->count());
    }

    public function test_a_referred_rider_qualifies_on_completed_rides_and_expires_when_short(): void
    {
        $referrer = $this->makeDriver('DRV001');
        $rider = $this->makeDriver(null, 'pending');
        app(FleetReferralService::class)->record($rider, 'DRV001', FleetReferral::SOURCE_ADMIN);
        FleetReferral::query()->update(['required_jobs' => 2]);
        $rider->update(['status' => 'approved']);

        $this->completeRide($rider);
        $this->assertSame(1, FleetReferral::sole()->qualifying_jobs);

        $this->travel(31)->days();
        $this->artisan('referrals:expire-fleet')->assertSuccessful();

        $this->assertSame(FleetReferral::STATUS_EXPIRED, FleetReferral::sole()->status);
        $this->assertSame(0, WalletTransaction::where('reference_type', FleetReferral::class)->count());
        $this->assertSame(FleetReferralRule::TYPE_DRIVER, FleetReferral::sole()->referrer_type);
        $this->assertSame($referrer->user_id, FleetReferral::sole()->referrer_user_id);
    }

    public function test_a_profile_can_be_referred_only_once(): void
    {
        $this->makePartner('ONCE01');
        $this->makePartner('ONCE02');
        $newcomer = $this->makePartner(null, 'pending');
        $service = app(FleetReferralService::class);

        $service->record($newcomer, 'ONCE01', FleetReferral::SOURCE_REGISTRATION);

        $this->expectException(ValidationException::class);
        $service->record($newcomer, 'ONCE02', FleetReferral::SOURCE_ADMIN);
    }

    public function test_admin_tracks_referrals_commission_rules_and_reviews(): void
    {
        $referrer = $this->makePartner('ADM001');
        $newcomer = $this->makePartner(null, 'pending');
        Sanctum::actingAs($this->admin());

        $id = $this->postJson('/api/v1/admin/referrals/fleet', ['referred_type' => 'delivery_partner', 'profile_id' => $newcomer->id, 'referral_code' => 'ADM001'])
            ->assertCreated()
            ->assertJsonPath('data.referrer.id', $referrer->user_id)
            ->assertJsonPath('data.referred.type', 'delivery_partner')
            ->json('data.id');

        $this->postJson('/api/v1/admin/referrals/fleet', ['referred_type' => 'delivery_partner', 'profile_id' => 999999, 'referral_code' => 'ADM001'])->assertStatus(422);

        $this->getJson('/api/v1/admin/referrals/fleet')
            ->assertOk()
            ->assertJsonPath('meta.summary.pending', 1)
            ->assertJsonPath('data.0.id', $id);

        $this->postJson("/api/v1/admin/referrals/fleet/{$id}/review", ['action' => 'reject'])->assertStatus(422);
        $this->postJson("/api/v1/admin/referrals/fleet/{$id}/review", ['action' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson("/api/v1/admin/referrals/fleet/{$id}/review", ['action' => 'complete'])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->postJson("/api/v1/admin/referrals/fleet/{$id}/review", ['action' => 'reject', 'reason' => 'Fraud'])->assertStatus(422);
        $this->postJson('/api/v1/admin/referrals/fleet/999999/review', ['action' => 'approve'])->assertNotFound();

        $this->getJson('/api/v1/admin/referrals/fleet/referrers')
            ->assertOk()
            ->assertJsonPath('data.0.referrer.id', $referrer->user_id)
            ->assertJsonPath('data.0.completed_referrals', 1)
            ->assertJsonPath('data.0.total_earned', '300.00');

        $this->putJson('/api/v1/admin/referrals/fleet/rules', ['rules' => [
            ['referred_type' => 'driver', 'is_enabled' => true, 'incentive_amount' => 500, 'min_completed_jobs' => 30, 'window_days' => 45],
        ]])->assertOk()->assertJsonPath('data.1.incentive_amount', '500.00');
        $this->putJson('/api/v1/admin/referrals/fleet/rules', ['rules' => [
            ['referred_type' => 'customer', 'is_enabled' => true, 'incentive_amount' => -1, 'min_completed_jobs' => 0, 'window_days' => 0],
        ]])->assertStatus(422);
        $this->assertTrue(AuditLog::where('action', 'fleet_referral_rule.updated')->exists());
    }

    public function test_admin_endpoints_need_the_referrals_permission(): void
    {
        Sanctum::actingAs(User::find($this->makePartner('PERM01')->user_id));
        $this->getJson('/api/v1/admin/referrals/fleet')->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['referrals.view']));
        $this->getJson('/api/v1/admin/referrals/fleet')->assertOk();
        $this->getJson('/api/v1/admin/referrals/fleet/rules')->assertOk();
        $this->putJson('/api/v1/admin/referrals/fleet/rules', ['rules' => [
            ['referred_type' => 'driver', 'is_enabled' => false, 'incentive_amount' => 0, 'min_completed_jobs' => 1, 'window_days' => 1],
        ]])->assertForbidden();
    }

    public function test_the_referrer_sees_their_code_terms_and_referrals_in_the_app(): void
    {
        $referrer = $this->makePartner(null);
        $newcomer = $this->makePartner(null, 'pending');
        Sanctum::actingAs(User::find($referrer->user_id));

        $code = $this->getJson('/api/v1/partner-referrals')
            ->assertOk()
            ->assertJsonPath('data.can_refer', true)
            ->assertJsonPath('data.referrer_type', 'delivery_partner')
            ->assertJsonPath('data.programs.0.referred_type', 'delivery_partner')
            ->assertJsonPath('data.programs.1.min_completed_jobs', 20)
            ->json('data.referral_code');
        $this->assertNotEmpty($code);

        app(FleetReferralService::class)->record($newcomer, $code, FleetReferral::SOURCE_ADMIN);

        $this->getJson('/api/v1/partner-referrals')
            ->assertOk()
            ->assertJsonPath('data.summary.pending', 1)
            ->assertJsonPath('data.referrals.0.status', 'pending');

        // A pending partner cannot refer yet.
        Sanctum::actingAs(User::find($newcomer->user_id));
        $this->getJson('/api/v1/partner-referrals')
            ->assertOk()
            ->assertJsonPath('data.can_refer', false)
            ->assertJsonPath('data.referral_code', null);
    }

    private function makePartner(?string $code, string $status = 'approved'): DeliveryPartner
    {
        $user = User::factory()->create([
            'user_type' => 'delivery_partner',
            'is_active' => true,
            'referral_code' => $code,
            'phone' => '96'.random_int(10000000, 99999999),
        ]);

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => $status,
            'service_type' => 'food',
            'is_online' => false,
            'vehicle_number' => 'OD01'.Str::upper(Str::random(6)),
        ]);
    }

    private function makeDriver(?string $code, string $status = 'approved'): Driver
    {
        $user = User::factory()->create([
            'user_type' => 'driver',
            'is_active' => true,
            'referral_code' => $code,
            'phone' => '95'.random_int(10000000, 99999999),
        ]);

        return Driver::factory()->create(['user_id' => $user->id, 'status' => $status]);
    }

    private function deliver(DeliveryPartner $partner, ?User $customer = null): Order
    {
        $customer ??= User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'delivery_partner_id' => $partner->id,
            'order_type' => 'food',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
            'status' => 'OUT_FOR_DELIVERY',
        ]);
        $order->update(['status' => 'DELIVERED', 'delivered_at' => now()]);

        return $order;
    }

    private function completeRide(Driver $driver): Ride
    {
        $ride = Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer', 'is_active' => true])->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id ?? VehicleType::create(['name' => 'Bike', 'code' => 'bk_'.Str::lower(Str::random(4))])->id,
            'status' => Ride::STATUS_IN_PROGRESS,
            'pickup_address' => 'Station Road, Balasore',
            'pickup_latitude' => 21.49,
            'pickup_longitude' => 86.93,
            'destination_address' => 'Chandipur',
            'destination_latitude' => 21.45,
            'destination_longitude' => 87.02,
            'distance_km' => 12,
            'duration_min' => 25,
            'estimated_fare' => 150,
        ]);
        $ride->update(['status' => Ride::STATUS_COMPLETED, 'trip_completed_at' => now()]);

        return $ride;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function registration(string $role, array $overrides = []): array
    {
        $payload = [
            'role' => $role,
            'name' => 'New Partner',
            'email' => 'new.partner@example.com',
            'phone' => '9090909090',
            'password' => 'secret123',
            'vehicle_number' => 'OD-02-ZZ-0001',
            'license_number' => 'DL-99999999',
            'license_expiry' => now()->addYear()->toDateString(),
            'aadhar_number' => '111122223333',
        ];

        if ($role === 'driver') {
            $payload['vehicle_type_id'] = (VehicleType::first() ?? VehicleType::create(['name' => 'Bike', 'code' => 'bike_'.Str::lower(Str::random(4))]))->id;
        } else {
            $payload['vehicle_type'] = 'bike';
            $payload['service_type'] = 'food';
            $payload['zone_id'] = Zone::firstOrCreate(['code' => 'FLEET-ZONE'], [
                'name' => 'Fleet Zone', 'type' => 'multi', 'country' => 'IN', 'food_enabled' => true, 'grocery_enabled' => true,
                'ride_enabled' => true, 'priority' => 10, 'center_latitude' => 21.49, 'center_longitude' => 86.93, 'radius_km' => 10, 'is_active' => true,
            ])->id;
        }

        return $overrides + $payload;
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
