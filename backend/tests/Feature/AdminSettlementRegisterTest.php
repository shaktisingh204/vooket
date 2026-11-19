<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\DeliveryPartner;
use App\Models\DeliveryPartnerEarning;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\Role;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CommissionService;
use App\Services\WalletService;
use App\Support\SettlementCycle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Admin settlement register (list, filters, detail), the configurable
 * settlement cycle and the `settlements:generate` command that closes each
 * period.
 */
class AdminSettlementRegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::whereIn('key', ['vendor_min_wallet_balance', 'partner_min_wallet_balance'])->update(['value' => '0']);
        config(['vendor_payout.min_wallet_balance' => '0', 'partner_payout.min_wallet_balance' => '0']);
    }

    public function test_weekly_periods_start_on_the_settlement_day_and_bad_stored_values_fall_back(): void
    {
        $wednesday = CarbonImmutable::parse('2026-11-18 15:30');

        $daily = SettlementCycle::periodFor($wednesday, SettlementCycle::DAILY);
        $this->assertSame(['daily', '2026-11-18', '2026-11-18'], [$daily['type'], $daily['start']->toDateString(), $daily['end']->toDateString()]);

        $monday = SettlementCycle::periodFor($wednesday, SettlementCycle::WEEKLY, 'monday');
        $this->assertSame(['2026-11-16', '2026-11-22'], [$monday['start']->toDateString(), $monday['end']->toDateString()]);

        $thursday = SettlementCycle::periodFor($wednesday, SettlementCycle::WEEKLY, 'thursday');
        $this->assertSame(['2026-11-12', '2026-11-18'], [$thursday['start']->toDateString(), $thursday['end']->toDateString()]);

        // A weekly cycle closes a period only on its settlement day.
        SettlementCycle::update(SettlementCycle::WEEKLY, 'monday');
        $this->assertNull(SettlementCycle::periodClosedBefore(CarbonImmutable::parse('2026-11-18')));
        $closed = SettlementCycle::periodClosedBefore(CarbonImmutable::parse('2026-11-23'));
        $this->assertSame(['2026-11-16', '2026-11-22'], [$closed['start']->toDateString(), $closed['end']->toDateString()]);

        // Garbage typed into the generic settings screen does not break generation.
        AppSetting::where('key', SettlementCycle::KEY_CYCLE)->update(['value' => 'hourly']);
        AppSetting::where('key', SettlementCycle::KEY_WEEK_DAY)->update(['value' => 'funday']);
        $this->assertSame(SettlementCycle::DAILY, SettlementCycle::cycle());
        $this->assertSame('monday', SettlementCycle::weekDay());
    }

    public function test_vendor_orders_accrue_into_one_settlement_per_configured_period(): void
    {
        SettlementCycle::update(SettlementCycle::WEEKLY, 'monday');
        $vendor = $this->makeVendor();

        $first = $this->deliveredOrder($vendor, 200, '2026-11-17 10:00');
        $second = $this->deliveredOrder($vendor, 100, '2026-11-21 18:00');
        $this->deliveredOrder($vendor, 50, '2026-11-23 09:00');

        $settlements = Settlement::where('vendor_id', $vendor->id)->orderBy('period_start')->get();
        $this->assertCount(2, $settlements);
        $this->assertSame(['weekly', '2026-11-16', '2026-11-22'], [$settlements[0]->period_type, $settlements[0]->period_start->toDateString(), $settlements[0]->period_end->toDateString()]);
        $this->assertSame(2, $settlements[0]->settlementItems()->count());
        $this->assertEqualsWithDelta((float) $first->fresh()->net_vendor_payout + (float) $second->fresh()->net_vendor_payout, (float) $settlements[0]->net_payable, 0.001);
        $this->assertSame('2026-11-23', $settlements[1]->period_start->toDateString());

        // Switching to daily applies to periods opened from now on.
        SettlementCycle::update(SettlementCycle::DAILY);
        $this->deliveredOrder($vendor, 70, '2026-11-24 09:00');
        $latest = Settlement::where('vendor_id', $vendor->id)->orderByDesc('id')->first();
        $this->assertSame(['daily', '2026-11-24', '2026-11-24'], [$latest->period_type, $latest->period_start->toDateString(), $latest->period_end->toDateString()]);
    }

    public function test_generate_command_itemises_closed_period_earnings_once_and_leaves_the_open_period(): void
    {
        $driver = $this->makeDriver();
        $partner = $this->makePartner();

        $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00'));
        $old = $this->driverEarning($driver, 100);
        $this->travelTo(CarbonImmutable::parse('2026-11-18 11:00'));
        $yesterday = $this->driverEarning($driver, 40);
        $partnerEarning = $this->partnerEarning($partner, 25);
        $this->travelTo(CarbonImmutable::parse('2026-11-19 08:00'));
        $today = $this->driverEarning($driver, 70);

        $this->artisan('settlements:generate')->assertSuccessful();

        $statement = Settlement::where('driver_id', $driver->id)->sole();
        $this->assertSame('processing', $statement->status);
        $this->assertSame('daily', $statement->period_type);
        // The never-settled earning from the day before is carried in.
        $this->assertSame(['2026-11-17', '2026-11-18'], [$statement->period_start->toDateString(), $statement->period_end->toDateString()]);
        $this->assertSame('140.00', (string) $statement->net_payable);
        $this->assertSame('0.00', (string) $statement->amount_paid);
        $this->assertEqualsCanonicalizing([$old->id, $yesterday->id], $statement->settlementItems()->pluck('source_id')->map(fn ($id) => (int) $id)->all());
        $this->assertNotContains($today->id, $statement->settlementItems()->pluck('source_id')->all());

        $partnerStatement = Settlement::where('delivery_partner_id', $partner->id)->sole();
        $this->assertSame('25.00', (string) $partnerStatement->net_payable);
        $this->assertSame($partnerEarning->id, (int) $partnerStatement->settlementItems()->value('source_id'));

        // Re-running is a no-op.
        $this->artisan('settlements:generate')->assertSuccessful();
        $this->assertSame(2, Settlement::count());

        // Weekly cycle: nothing is generated except on the settlement day.
        SettlementCycle::update(SettlementCycle::WEEKLY, 'monday');
        $this->artisan('settlements:generate', ['--date' => '2026-11-20'])->assertSuccessful();
        $this->assertSame(2, Settlement::count());
        $this->artisan('settlements:generate', ['--date' => '2026-11-23'])->assertSuccessful();
        $weekly = Settlement::where('driver_id', $driver->id)->where('period_type', 'weekly')->sole();
        $this->assertSame('70.00', (string) $weekly->net_payable);
        $this->assertSame('2026-11-22', $weekly->period_end->toDateString());

        $this->artisan('settlements:generate', ['--date' => 'yesterday; rm'])->assertFailed();
    }

    public function test_a_driver_payout_pays_open_settlements_first_and_books_the_rest_separately(): void
    {
        $admin = $this->makeSuperAdmin();
        $driver = $this->makeDriver();

        $this->travelTo(CarbonImmutable::parse('2026-11-18 11:00'));
        $closed = $this->driverEarning($driver, 100);
        $this->travelTo(CarbonImmutable::parse('2026-11-19 08:00'));
        $this->artisan('settlements:generate')->assertSuccessful();
        $current = $this->driverEarning($driver, 50);
        $statement = Settlement::where('driver_id', $driver->id)->sole();

        app(WalletService::class)->credit($driver->user, 'driver', 150, 'EARNING', 'test', $driver->id, 'Earnings', 'driver-earnings:'.$driver->id);

        // A first payout of 60 part-pays the open settlement only.
        Sanctum::actingAs($driver->user, ['*']);
        $firstId = $this->postJson('/api/v1/driver/withdrawals', ['amount' => 60])->assertCreated()->json('data.id');
        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$firstId}/paid", ['utr' => 'YESB52026111900001'])->assertOk();

        $statement->refresh();
        $this->assertSame('processing', $statement->status);
        $this->assertSame('60.00', (string) $statement->amount_paid);
        $this->assertSame(1, Settlement::where('driver_id', $driver->id)->count());
        $this->assertSame('60.00', $closed->fresh()->meta['paid_amount']);

        // The second payout of 90 closes it (40) and books the current earning (50) on a new paid settlement.
        Sanctum::actingAs($driver->user, ['*']);
        $secondId = $this->postJson('/api/v1/driver/withdrawals', ['amount' => 90])->assertCreated()->json('data.id');
        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$secondId}/paid", ['utr' => 'YESB52026111900002'])->assertOk();

        $statement->refresh();
        $this->assertSame('paid', $statement->status);
        $this->assertSame('100.00', (string) $statement->amount_paid);
        $this->assertSame($secondId, $statement->payout_id);
        $this->assertSame(DriverEarning::STATUS_PAID, $closed->fresh()->status);
        $this->assertSame(DriverEarning::STATUS_PAID, $current->fresh()->status);

        $generated = Settlement::where('driver_id', $driver->id)->where('id', '!=', $statement->id)->sole();
        $this->assertSame('paid', $generated->status);
        $this->assertSame('50.00', (string) $generated->net_payable);
        // Gross covers only the earning booked here, not the one paid through the open settlement.
        $this->assertSame('50.00', (string) $generated->gross_earnings);
        $this->assertSame([$current->id], $generated->settlementItems()->pluck('source_id')->map(fn ($id) => (int) $id)->all());

        // Every rupee of each payout is allocated exactly once.
        $this->assertSame('60.00', number_format((float) DB::table('settlement_payouts')->where('payout_id', $firstId)->sum('amount'), 2, '.', ''));
        $this->assertSame('90.00', number_format((float) DB::table('settlement_payouts')->where('payout_id', $secondId)->sum('amount'), 2, '.', ''));

        // Nothing is left to settle.
        $this->artisan('settlements:generate', ['--date' => '2026-11-20'])->assertSuccessful();
        $this->assertSame(2, Settlement::where('driver_id', $driver->id)->count());
    }

    public function test_admin_lists_every_party_with_unpaid_filters_summary_and_detail(): void
    {
        $admin = $this->makeSuperAdmin();
        $vendor = $this->makeVendor('Masala Junction');
        $driver = $this->makeDriver('Ravi Kumar');
        $partner = $this->makePartner();

        $vendorOpen = $this->vendorSettlement($vendor, 300, '2026-11-10', 'processing');
        $vendorPaid = $this->vendorSettlement($vendor, 80, '2026-11-01', 'paid');

        $this->travelTo(CarbonImmutable::parse('2026-11-18 11:00'));
        $this->driverEarning($driver, 120);
        $this->partnerEarning($partner, 30);
        $this->travelTo(CarbonImmutable::parse('2026-11-19 08:00'));
        $this->artisan('settlements:generate')->assertSuccessful();
        $this->driverEarning($driver, 45);
        $driverStatement = Settlement::where('driver_id', $driver->id)->sole();

        Sanctum::actingAs($admin, ['*']);

        $all = $this->getJson('/api/v1/admin/settlements')->assertOk();
        $this->assertSame(4, $all->json('meta.pagination.total'));
        $this->assertSame('450.00', $all->json('meta.summary.unpaid_outstanding'));
        $this->assertSame(3, $all->json('meta.summary.unpaid_count'));
        $this->assertSame('300.00', $all->json('meta.summary.unpaid_by_party.vendor.outstanding'));
        $this->assertSame('120.00', $all->json('meta.summary.unpaid_by_party.driver.outstanding'));
        $this->assertSame('45.00', $all->json('meta.summary.not_yet_settled.driver.amount'));
        $this->assertSame('daily', $all->json('meta.cycle.cycle'));
        // Unpaid settlements are listed first.
        $this->assertFalse(collect($all->json('data'))->take(3)->contains(fn ($row) => $row['status'] === 'paid'));

        $unpaid = $this->getJson('/api/v1/admin/settlements?status=unpaid')->assertOk();
        $this->assertSame(3, $unpaid->json('meta.pagination.total'));
        $this->assertNotContains($vendorPaid->id, collect($unpaid->json('data'))->pluck('id')->all());

        $this->getJson('/api/v1/admin/settlements?party_type=driver')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $driverStatement->id)
            ->assertJsonPath('data.0.party.name', 'Ravi Kumar')
            ->assertJsonPath('data.0.outstanding', '120.00')
            ->assertJsonPath('data.0.is_unpaid', true);

        $this->getJson('/api/v1/admin/settlements?status=paid&party_type=vendor')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $vendorPaid->id);

        // Period filter: settlements whose period overlaps the range.
        $this->getJson('/api/v1/admin/settlements?from=2026-11-09&to=2026-11-12')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $vendorOpen->id);

        $this->getJson('/api/v1/admin/settlements?search=Masala')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/settlements?search=%25')->assertOk()->assertJsonCount(0, 'data');

        $this->getJson("/api/v1/admin/settlements/{$driverStatement->id}")
            ->assertOk()
            ->assertJsonPath('data.settlement_number', $driverStatement->settlement_number)
            ->assertJsonPath('data.party_type', 'driver')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.source_type', 'driver_earning')
            ->assertJsonPath('data.items.0.amount', '120.00')
            ->assertJsonCount(0, 'data.payouts')
            ->assertJsonPath('data.status_history.0.to', 'processing');

        $this->getJson('/api/v1/admin/settlements/999999')->assertNotFound();
        $this->getJson('/api/v1/admin/settlements/99999999999999999999999')->assertNotFound();
    }

    public function test_admin_updates_the_settlement_cycle_with_validation_and_audit(): void
    {
        $admin = $this->makeSuperAdmin();
        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/v1/admin/settlements/cycle')
            ->assertOk()
            ->assertJsonPath('data.cycle', 'daily')
            ->assertJsonPath('data.week_days.0', 'monday');

        $this->putJson('/api/v1/admin/settlements/cycle', ['cycle' => 'weekly'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('week_day', 'errors');
        $this->putJson('/api/v1/admin/settlements/cycle', ['cycle' => 'hourly'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cycle', 'errors');
        $this->putJson('/api/v1/admin/settlements/cycle', ['cycle' => 'weekly', 'week_day' => 'funday'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('week_day', 'errors');
        $this->assertSame(SettlementCycle::DAILY, SettlementCycle::cycle());

        $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00'));
        $this->putJson('/api/v1/admin/settlements/cycle', ['cycle' => 'weekly', 'week_day' => 'friday'])
            ->assertOk()
            ->assertJsonPath('data.cycle', 'weekly')
            ->assertJsonPath('data.week_day', 'friday')
            ->assertJsonPath('data.current_period.start', '2026-11-13')
            ->assertJsonPath('data.current_period.end', '2026-11-19')
            ->assertJsonPath('data.next_generation_on', '2026-11-20');

        $this->assertSame('weekly', SettlementCycle::cycle());
        $this->assertSame('friday', SettlementCycle::weekDay());
        $this->assertTrue(AuditLog::where('action', 'settlement_cycle.updated')->where('user_id', $admin->id)->exists());
    }

    public function test_register_rejects_malformed_filters(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        foreach ([
            'status=deleted',
            'party_type=customer',
            'from=19-11-2026',
            'from=2026-11-20&to=2026-11-01',
            'per_page=1000',
            'vendor_id=abc',
            'search='.str_repeat('a', 101),
        ] as $query) {
            $this->getJson('/api/v1/admin/settlements?'.$query)->assertStatus(422);
        }
    }

    public function test_only_admins_with_settlement_permissions_reach_the_register(): void
    {
        $vendor = $this->makeVendor();
        $settlement = $this->vendorSettlement($vendor, 100, '2026-11-10', 'processing');

        $this->getJson('/api/v1/admin/settlements')->assertUnauthorized();

        // A vendor cannot read the platform-wide register or change the cycle.
        Sanctum::actingAs($vendor->user, ['*']);
        $this->getJson('/api/v1/admin/settlements')->assertForbidden();
        $this->getJson("/api/v1/admin/settlements/{$settlement->id}")->assertForbidden();
        $this->putJson('/api/v1/admin/settlements/cycle', ['cycle' => 'weekly', 'week_day' => 'monday'])->assertForbidden();

        // An admin without settlements.view is refused.
        Sanctum::actingAs($this->makeAdminWith(['payouts.view']), ['*']);
        $this->getJson('/api/v1/admin/settlements')->assertForbidden();

        // View-only finance admin: reads, but cannot change the cycle.
        Sanctum::actingAs($this->makeAdminWith(['settlements.view']), ['*']);
        $this->getJson('/api/v1/admin/settlements')->assertOk();
        $this->getJson("/api/v1/admin/settlements/{$settlement->id}")->assertOk();
        $this->putJson('/api/v1/admin/settlements/cycle', ['cycle' => 'weekly', 'week_day' => 'monday'])->assertForbidden();
        $this->assertSame(SettlementCycle::DAILY, SettlementCycle::cycle());

        Sanctum::actingAs($this->makeAdminWith(['settlements.view', 'settlements.update']), ['*']);
        $this->putJson('/api/v1/admin/settlements/cycle', ['cycle' => 'weekly', 'week_day' => 'monday'])->assertOk();
    }

    private function makeSuperAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'SUPER_ADMIN'])->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeAdminWith(array $slugs): User
    {
        $slug = 'finance_'.Str::lower(Str::random(6));
        $role = Role::create(['slug' => $slug, 'name' => $slug, 'is_system' => false]);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => Str::before($slug, '.')],
        )->id)->all());

        $user = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    private function makeVendor(string $name = 'Register Kitchen'): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        return Vendor::create([
            'user_id' => $user->id,
            'vendor_type' => 'restaurant',
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '90000'.random_int(10000, 99999),
            'status' => 'approved',
            'is_active' => true,
        ])->load('user');
    }

    private function vendorSettlement(Vendor $vendor, float $net, string $day, string $status): Settlement
    {
        $settlement = Settlement::create([
            'settlement_number' => 'STL_'.strtoupper(Str::random(10)),
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'gross_earnings' => $net,
            'total_commission' => 0,
            'net_payable' => $net,
            'amount_paid' => $status === 'paid' ? $net : 0,
            'status' => $status,
            'period_type' => 'daily',
            'period_start' => $day,
            'period_end' => $day,
        ]);

        $settlement->settlementItems()->create([
            'source_type' => 'order',
            'source_id' => random_int(100000, 999999),
            'amount' => $net,
            'direction' => 'credit',
            'description' => 'Net payout for a test order',
            'meta' => ['gross' => $net, 'commission' => 0, 'net' => $net],
        ]);

        return $settlement;
    }

    private function deliveredOrder(Vendor $vendor, float $subtotal, string $deliveredAt): Order
    {
        $order = Order::create([
            'order_number' => 'ORD_'.strtoupper(Str::random(8)),
            'idempotency_key' => 'register-'.Str::random(10),
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => $subtotal,
            'delivery_fee' => 0,
            'total_amount' => $subtotal,
            'delivered_at' => $deliveredAt,
        ]);

        app(CommissionService::class)->finalizeForOrder($order);

        return $order;
    }

    private function makeDriver(string $name = 'Register Driver'): Driver
    {
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true, 'name' => $name]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        return Driver::create([
            'user_id' => $user->id,
            'license_number' => 'DL-'.strtoupper(Str::random(8)),
            'status' => 'approved',
            'is_online' => true,
            'is_busy' => false,
            'bank_account_name' => 'Test Driver',
            'bank_account_number' => '1234567890',
            'bank_ifsc' => 'HDFC0001234',
        ])->load('user');
    }

    private function driverEarning(Driver $driver, float $amount): DriverEarning
    {
        $ride = Ride::create([
            'ride_number' => 'RID_'.strtoupper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'driver_id' => $driver->id,
            'status' => Ride::STATUS_COMPLETED,
            'pickup_latitude' => 12.9717,
            'pickup_longitude' => 77.5947,
            'destination_latitude' => 12.9617,
            'destination_longitude' => 77.6047,
            'final_fare' => $amount,
            'payment_method' => 'online',
            'payment_status' => Ride::PAYMENT_STATUS_PAID,
        ]);

        return DriverEarning::create([
            'driver_id' => $driver->id,
            'ride_id' => $ride->id,
            'trip_fare' => $amount,
            'driver_percentage' => 100,
            'commission_percentage' => 0,
            'commission_amount' => 0,
            'earning_amount' => $amount,
            'currency' => 'INR',
            'status' => DriverEarning::STATUS_PENDING,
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
            'is_online' => true,
            'is_busy' => false,
            'bank_account_name' => 'Test Partner',
            'bank_account_number' => '1234567890',
            'bank_ifsc' => 'SBIN0001234',
        ])->load('user');
    }

    private function partnerEarning(DeliveryPartner $partner, float $amount): DeliveryPartnerEarning
    {
        $order = Order::create([
            'order_number' => 'ORD_'.strtoupper(Str::random(8)),
            'idempotency_key' => 'register-'.Str::random(10),
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'vendor_id' => $this->makeVendor('Partner Kitchen '.Str::random(4))->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 0,
            'total_amount' => 200,
            'delivery_partner_id' => $partner->id,
        ]);

        return DeliveryPartnerEarning::create([
            'delivery_partner_id' => $partner->id,
            'order_id' => $order->id,
            'earning_number' => 'EARN_'.strtoupper(Str::random(10)),
            'amount' => $amount,
            'currency' => 'INR',
            'type' => 'delivery',
            'status' => 'earned',
            'idempotency_key' => 'register-earning:'.Str::random(10),
        ]);
    }
}
