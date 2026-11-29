<?php

namespace Tests\Feature;

use App\Exceptions\ImmutableRecordException;
use App\Models\AuditLog;
use App\Models\DeliveryPartner;
use App\Models\DeliveryPartnerEarning;
use App\Models\Driver;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PartnerPenalty;
use App\Models\PartnerPenaltyReason;
use App\Models\Payout;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Wallet;
use App\Models\Zone;
use App\Services\PartnerPenaltyService;
use App\Services\RideService;
use App\Services\WalletService;
use App\Services\WithdrawalService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Delivery partner / rider penalties: admin-managed reasons, manual charge
 * with recovery from the wallet (carry-forward, payouts in flight), waivers
 * crediting back, the optional automatic trigger, the withdrawable balance,
 * permissions and the partner's own list.
 */
class PartnerPenaltyTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_seeds_the_suggested_reasons_with_automatic_penalties_off(): void
    {
        $codes = PartnerPenaltyReason::orderBy('sort_order')->pluck('code')->all();

        $this->assertSame([
            'late_pickup', 'late_delivery', 'rejected_after_accept', 'offline_with_active_order', 'rude_behaviour',
            'food_damaged', 'fake_delivery', 'cod_not_deposited', 'no_uniform', 'daily_cancel_cap', 'other',
        ], $codes);
        $this->assertTrue(PartnerPenaltyReason::where('code', 'other')->value('requires_note'));
        $this->assertSame(0, PartnerPenaltyReason::where('auto_apply', true)->count());
        $this->assertFalse(app(PartnerPenaltyService::class)->autoPenaltiesEnabled());
    }

    public function test_admin_charges_a_partner_and_it_is_deducted_from_the_wallet_and_payout(): void
    {
        $partner = $this->partner(wallet: 500, earnings: 500);
        $reason = $this->reason('late_delivery'); // ₹30 default

        Sanctum::actingAs($this->admin(), ['*']);

        $response = $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/penalties", [
            'reason_id' => $reason->id,
            'description' => 'Delivered 40 minutes late',
        ])->assertCreated()
            ->assertJsonPath('data.amount', '30.00')
            ->assertJsonPath('data.reason_label', 'Late delivery')
            ->assertJsonPath('data.recovered_amount', '30.00')
            ->assertJsonPath('data.outstanding_amount', '0.00');

        $penalty = PartnerPenalty::findOrFail($response->json('data.id'));
        $this->assertSame(PartnerPenalty::STATUS_APPLIED, $penalty->status);
        $this->assertSame(PartnerPenalty::SOURCE_ADMIN, $penalty->source);
        $this->assertSame('470.00', $this->walletBalance($partner->user, 'delivery_partner'));

        // The penalty never reaches a payout: ₹470 withdrawable, floor ₹200.
        $this->assertSame('470.00', app(WithdrawalService::class)->partnerAvailableBalance($partner->user, 'delivery_partner')->major());
        $this->assertSame('270.00', app(WithdrawalService::class)->partnerMaximumPayout($partner->user, 'delivery_partner')->major());

        $this->assertTrue(Notification::where('user_id', $partner->user_id)->where('data->event', 'partner.penalty_applied')->exists());
        $this->assertTrue(AuditLog::where('action', 'partner_penalty.charged')->where('entity_id', $penalty->id)->exists());
    }

    public function test_an_unpaid_penalty_carries_forward_and_respects_payouts_in_flight(): void
    {
        $partner = $this->partner(wallet: 100, earnings: 100);
        $this->payout($partner, 80); // requested, not paid yet

        $penalty = $this->chargePartner($partner, 'fake_delivery', amount: 200);

        // Only ₹20 is spare once the in-flight ₹80 payout is kept back.
        $this->assertSame('20.00', app(PartnerPenaltyService::class)->recoveredAmount($penalty)->major());
        $this->assertSame('180.00', app(PartnerPenaltyService::class)->outstandingAmount($penalty)->major());
        $this->assertSame('80.00', $this->walletBalance($partner->user, 'delivery_partner'));

        // New earnings arrive: the rest is recovered, never below zero.
        app(WalletService::class)->credit($partner->user, 'delivery_partner', 500, 'EARNING', 'test', 2, 'Later earning', 'pp-test-later:'.$partner->id);
        app(PartnerPenaltyService::class)->recoverOutstanding('delivery_partner', $partner->id);

        $this->assertSame('200.00', app(PartnerPenaltyService::class)->recoveredAmount($penalty)->major());
        $this->assertSame('400.00', $this->walletBalance($partner->user, 'delivery_partner'));
    }

    public function test_waiving_credits_back_what_was_recovered_and_keeps_the_amount(): void
    {
        $partner = $this->partner(wallet: 300, earnings: 300);
        $penalty = $this->chargePartner($partner, 'no_uniform'); // ₹20

        Sanctum::actingAs($this->admin(), ['*']);

        $this->postJson("/api/v1/admin/partner-penalties/{$penalty->id}/waive", ['reason' => 'x'])->assertUnprocessable();

        $this->postJson("/api/v1/admin/partner-penalties/{$penalty->id}/waive", ['reason' => 'Bag was in the vehicle'])
            ->assertOk()
            ->assertJsonPath('data.status', 'waived')
            ->assertJsonPath('data.amount', '20.00')
            ->assertJsonPath('data.outstanding_amount', '0.00');

        $this->assertSame('300.00', $this->walletBalance($partner->user, 'delivery_partner'));
        $this->assertSame('300.00', app(WithdrawalService::class)->partnerAvailableBalance($partner->user, 'delivery_partner')->major());
        $this->assertTrue(Notification::where('user_id', $partner->user_id)->where('data->event', 'partner.penalty_waived')->exists());
        $this->assertTrue(AuditLog::where('action', 'partner_penalty.waived')->where('entity_id', $penalty->id)->exists());

        // Waiving twice is refused.
        $this->postJson("/api/v1/admin/partner-penalties/{$penalty->id}/waive", ['reason' => 'Again please'])->assertUnprocessable();
    }

    public function test_penalty_amount_and_attribution_are_write_once(): void
    {
        $penalty = $this->chargePartner($this->partner(wallet: 0, earnings: 0), 'late_pickup');

        $this->expectException(ImmutableRecordException::class);
        $penalty->update(['amount' => 1]);
    }

    public function test_percent_reason_is_measured_on_the_partners_earning_for_the_linked_order(): void
    {
        $partner = $this->partner(wallet: 500, earnings: 0);
        $order = $this->order($partner);
        DeliveryPartnerEarning::create([
            'delivery_partner_id' => $partner->id,
            'order_id' => $order->id,
            'earning_number' => 'EARN_'.Str::upper(Str::random(8)),
            'amount' => 60,
            'currency' => 'INR',
            'type' => 'delivery',
            'status' => 'earned',
            'idempotency_key' => 'pp-test:'.$order->id,
        ]);
        $reason = $this->reason('late_pickup');
        $reason->update(['charge_type' => 'percent', 'amount' => 50, 'min_amount' => null, 'max_amount' => null]);

        Sanctum::actingAs($this->admin(), ['*']);

        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/penalties", ['reason_id' => $reason->id, 'order_id' => $order->id])
            ->assertCreated()
            ->assertJsonPath('data.amount', '30.00')
            ->assertJsonPath('data.order_number', $order->order_number);

        // Without an order there is nothing to measure: the admin must enter it.
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/penalties", ['reason_id' => $reason->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Link an order or ride, or enter the amount');

        // Someone else's order cannot be linked.
        $other = $this->order($this->partner(wallet: 0, earnings: 0));
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/penalties", ['reason_id' => $reason->id, 'order_id' => $other->id, 'amount' => 50])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The order was not handled by this delivery partner');

        // "Other" needs a description; a partner-only reason cannot be used on a rider.
        $driver = $this->driver(wallet: 0);
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/penalties", ['reason_id' => $this->reason('other')->id, 'amount' => 40])
            ->assertUnprocessable();
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/penalties", ['reason_id' => $this->reason('food_damaged')->id, 'amount' => 40])
            ->assertUnprocessable();
    }

    public function test_admin_manages_reasons_and_the_automatic_switch(): void
    {
        Sanctum::actingAs($this->admin(), ['*']);

        $created = $this->postJson('/api/v1/admin/partner-penalty-reasons', [
            'label' => 'Wrong item handed over',
            'applies_to' => 'delivery_partner',
            'charge_type' => 'percent',
            'amount' => 120,
        ])->assertUnprocessable();

        $created = $this->postJson('/api/v1/admin/partner-penalty-reasons', [
            'label' => 'Wrong item handed over',
            'applies_to' => 'delivery_partner',
            'charge_type' => 'fixed',
            'amount' => 75,
        ])->assertCreated()
            ->assertJsonPath('data.code', 'wrong_item_handed_over')
            ->assertJsonPath('data.is_enabled', true)
            ->assertJsonPath('data.auto_apply', false);

        $id = $created->json('data.id');

        // Custom reasons have no automatic trigger.
        $this->putJson("/api/v1/admin/partner-penalty-reasons/{$id}", ['auto_apply' => true])->assertUnprocessable();

        $this->putJson("/api/v1/admin/partner-penalty-reasons/{$id}", ['amount' => 90, 'is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.amount', '90.00')
            ->assertJsonPath('data.is_enabled', false);

        // A disabled reason cannot be charged.
        $partner = $this->partner(wallet: 0, earnings: 0);
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/penalties", ['reason_id' => $id])->assertUnprocessable();

        $this->putJson('/api/v1/admin/partner-penalty-settings', ['auto_penalties_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.auto_penalties_enabled', true);

        $this->assertTrue(AuditLog::where('action', 'partner_penalty_reason.updated')->where('entity_id', $id)->exists());
        $this->assertTrue(AuditLog::where('action', 'partner_penalty.auto_switch')->exists());
    }

    public function test_rider_releasing_an_accepted_ride_is_charged_only_when_automatic_penalties_are_on(): void
    {
        $driver = $this->driver(wallet: 300);
        $reason = $this->reason('rejected_after_accept'); // ₹50

        // Off by default: nothing is charged.
        app(RideService::class)->releaseAssignment($this->assignedRide($driver), $driver, 'Too far');
        $this->assertSame(0, PartnerPenalty::count());

        // Switch on but the reason is not set to auto-apply: still nothing.
        app(PartnerPenaltyService::class)->setAutoPenaltiesEnabled(true, $this->admin());
        app(RideService::class)->releaseAssignment($this->assignedRide($driver), $driver->fresh(), 'Too far');
        $this->assertSame(0, PartnerPenalty::count());

        $reason->update(['auto_apply' => true]);
        $ride = $this->assignedRide($driver);
        app(RideService::class)->releaseAssignment($ride, $driver->fresh(), 'Too far');

        $penalty = PartnerPenalty::sole();
        $this->assertSame('driver', $penalty->party_type);
        $this->assertSame($driver->id, $penalty->driver_id);
        $this->assertSame($ride->id, $penalty->ride_id);
        $this->assertSame(PartnerPenalty::SOURCE_AUTO, $penalty->source);
        $this->assertSame('50.00', $penalty->amount);
        $this->assertSame('250.00', $this->walletBalance($driver->user, 'driver'));
        $this->assertTrue(Notification::where('user_id', $driver->user_id)->where('data->event', 'driver.penalty_applied')->exists());

        // The same assignment is never charged twice.
        app(PartnerPenaltyService::class)->chargeForRideRelease($ride->fresh(), $driver, $ride->driver_assigned_at?->toIso8601String());
        $this->assertSame(1, PartnerPenalty::count());
    }

    public function test_admin_lists_penalties_filtered_by_zone_partner_reason_and_status(): void
    {
        $zone = Zone::create(['name' => 'Bhilwara Central', 'is_active' => true]);
        $inZone = $this->partner(wallet: 0, earnings: 0, zoneId: $zone->id);
        $elsewhere = $this->partner(wallet: 0, earnings: 0);

        $late = $this->chargePartner($inZone, 'late_delivery');
        $this->chargePartner($inZone, 'no_uniform');
        $this->chargePartner($elsewhere, 'late_delivery');
        app(PartnerPenaltyService::class)->waive($late, $this->admin(), 'Traffic jam');

        Sanctum::actingAs($this->admin(), ['*']);

        $this->getJson("/api/v1/admin/partner-penalties?zone_id={$zone->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.summary.total_count', 1)
            ->assertJsonPath('meta.summary.waived_count', 1);

        $this->getJson("/api/v1/admin/partner-penalties?zone_id={$zone->id}&delivery_partner_id={$inZone->id}&reason=late_delivery&status=waived")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $late->id)
            ->assertJsonPath('data.0.zone_name', 'Bhilwara Central');

        $this->getJson("/api/v1/admin/partner-penalties/parties?party_type=delivery_partner&zone_id={$zone->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $inZone->id);
    }

    public function test_admin_penalty_permissions_are_granular(): void
    {
        $partner = $this->partner(wallet: 0, earnings: 0);
        $penalty = $this->chargePartner($partner, 'late_pickup');
        $charge = ['reason_id' => $this->reason('late_delivery')->id];

        // Managing delivery partners does not grant charging them.
        Sanctum::actingAs($this->limitedAdmin(['delivery_partners.view', 'delivery_partners.update', 'delivery_partners.create']), ['*']);
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/penalties", $charge)->assertForbidden();
        $this->getJson('/api/v1/admin/partner-penalties')->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['partner_penalties.view']), ['*']);
        $this->getJson('/api/v1/admin/partner-penalties')->assertOk();
        $this->getJson('/api/v1/admin/partner-penalty-reasons')->assertOk();
        $this->postJson('/api/v1/admin/partner-penalty-reasons', ['label' => 'Nope'])->assertForbidden();
        $this->putJson('/api/v1/admin/partner-penalty-settings', ['auto_penalties_enabled' => true])->assertForbidden();
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/penalties", $charge)->assertForbidden();
        $this->postJson("/api/v1/admin/partner-penalties/{$penalty->id}/waive", ['reason' => 'Nope nope'])->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['partner_penalties.create', 'partner_penalties.adjust']), ['*']);
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/penalties", $charge)->assertCreated();
        $this->postJson("/api/v1/admin/partner-penalties/{$penalty->id}/waive", ['reason' => 'Fine then'])->assertOk();

        // A partner can never reach the admin endpoints.
        $this->actingAsRole($partner->user, 'delivery_partner');
        $this->getJson('/api/v1/admin/partner-penalties')->assertForbidden();
    }

    public function test_partner_and_rider_see_only_their_own_penalties(): void
    {
        $mine = $this->partner(wallet: 0, earnings: 0);
        $theirs = $this->partner(wallet: 0, earnings: 0);
        $driver = $this->driver(wallet: 0);

        $own = $this->chargePartner($mine, 'late_delivery');
        $waived = $this->chargePartner($mine, 'no_uniform');
        app(PartnerPenaltyService::class)->waive($waived, $this->admin(), 'Bag was there');
        $this->chargePartner($theirs, 'late_delivery');
        $riderPenalty = app(PartnerPenaltyService::class)->chargeManually('driver', $driver, $this->reason('rude_behaviour'), null, 'Rude to rider', null, null, $this->admin());

        $this->actingAsRole($mine->user, 'delivery_partner');
        $this->getJson('/api/v1/delivery-partner/penalties')
            ->assertOk()
            ->assertJsonCount(2, 'data.penalties')
            ->assertJsonPath('data.penalties.0.id', $waived->id)
            ->assertJsonPath('data.penalties.0.status', 'waived')
            ->assertJsonPath('data.penalties.1.id', $own->id)
            ->assertJsonPath('data.penalties.1.reason_label', 'Late delivery')
            ->assertJsonPath('data.summary.applied_count', 1)
            ->assertJsonPath('data.summary.applied_amount', 30)
            ->assertJsonPath('data.summary.waived_count', 1);

        // A partner cannot use the rider endpoint.
        $this->getJson('/api/v1/driver/penalties')->assertForbidden();

        $this->actingAsRole($driver->user, 'driver');
        $this->getJson('/api/v1/driver/penalties')
            ->assertOk()
            ->assertJsonCount(1, 'data.penalties')
            ->assertJsonPath('data.penalties.0.id', $riderPenalty->id);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function reason(string $code): PartnerPenaltyReason
    {
        return PartnerPenaltyReason::where('code', $code)->firstOrFail();
    }

    private function chargePartner(DeliveryPartner $partner, string $code, ?float $amount = null): PartnerPenalty
    {
        return app(PartnerPenaltyService::class)->chargeManually(
            'delivery_partner',
            $partner,
            $this->reason($code),
            $amount !== null ? Money::fromMajor($amount) : null,
            'Test penalty',
            null,
            null,
            $this->admin(),
        );
    }

    private function partner(float $wallet, float $earnings, ?int $zoneId = null): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);

        $partner = DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'current_zone_id' => $zoneId,
        ]);

        if ($earnings > 0) {
            DeliveryPartnerEarning::create([
                'delivery_partner_id' => $partner->id,
                'order_id' => $this->order($partner)->id,
                'earning_number' => 'EARN_'.Str::upper(Str::random(8)),
                'amount' => $earnings,
                'currency' => 'INR',
                'type' => 'delivery',
                'status' => 'earned',
                'idempotency_key' => 'pp-test-earning:'.Str::random(10),
            ]);
        }

        if ($wallet > 0) {
            app(WalletService::class)->credit($user, 'delivery_partner', $wallet, 'EARNING', 'test', $partner->id, 'Opening balance', 'pp-test-wallet:'.$partner->id);
        }

        return $partner->fresh();
    }

    private function driver(float $wallet): Driver
    {
        $driver = Driver::factory()->create();

        if ($wallet > 0) {
            app(WalletService::class)->credit($driver->user, 'driver', $wallet, 'EARNING', 'test', $driver->id, 'Opening balance', 'pp-test-driver-wallet:'.$driver->id);
        }

        return $driver;
    }

    private function order(DeliveryPartner $partner): Order
    {
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor', 'is_active' => true])->id,
            'business_name' => 'Penalty Test Kitchen',
            'owner_name' => 'Owner',
            'phone' => '90000'.random_int(10000, 99999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);

        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer', 'is_active' => true])->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 40,
            'total_amount' => 240,
            'delivery_partner_id' => $partner->id,
        ]);
    }

    private function assignedRide(Driver $driver): Ride
    {
        $driver->update(['is_busy' => true]);

        return Ride::create([
            'ride_number' => 'RID_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer', 'is_active' => true])->id,
            'driver_id' => $driver->id,
            'status' => Ride::STATUS_DRIVER_ASSIGNED,
            'driver_assigned_at' => now()->subMinutes(random_int(1, 500)),
            'pickup_latitude' => 12.9717,
            'pickup_longitude' => 77.5947,
            'destination_latitude' => 12.9617,
            'destination_longitude' => 77.6047,
            'estimated_fare' => 150,
            'payment_method' => 'cash',
            'payment_status' => 'pending',
        ]);
    }

    private function payout(DeliveryPartner $partner, float $amount): Payout
    {
        return Payout::create([
            'payout_number' => 'WD_TEST_'.Str::upper(Str::random(6)),
            'party_type' => 'delivery_partner',
            'delivery_partner_id' => $partner->id,
            'amount' => $amount,
            'currency' => 'INR',
            'status' => 'PENDING',
            'mode' => 'bank_transfer',
            'idempotency_key' => 'pp-test-'.Str::random(10),
        ]);
    }

    private function walletBalance(User $user, string $type): string
    {
        return Money::fromMajor((string) (Wallet::where('user_id', $user->id)->where('wallet_type', $type)->value('balance') ?? 0))->major();
    }

    private function actingAsRole(User $user, string $slug): void
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => Str::headline($slug)]);
        $user->roles()->syncWithoutDetaching([$role->id]);
        Sanctum::actingAs($user, ['*']);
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
