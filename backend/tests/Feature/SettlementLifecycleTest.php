<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\DeliveryPartner;
use App\Models\DeliveryPartnerEarning;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Ride;
use App\Models\Role;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CommissionService;
use App\Services\WalletService;
use App\Services\WithdrawalService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Settlement lifecycle: marking a payout paid (with its bank UTR) closes the
 * settlements it pays, the settled/due totals follow, and every party can read
 * its settlement and payout history.
 */
class SettlementLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AppSetting::whereIn('key', ['vendor_min_wallet_balance', 'partner_min_wallet_balance'])->update(['value' => '0']);
        config(['vendor_payout.min_wallet_balance' => '0', 'partner_payout.min_wallet_balance' => '0']);
    }

    public function test_paying_a_vendor_payout_closes_settlements_oldest_first_and_updates_totals(): void
    {
        $admin = $this->makeAdmin();
        $vendor = $this->makeVendor(150);
        $older = $this->openSettlement($vendor, 100, now()->subDays(2));
        $newer = $this->openSettlement($vendor, 50, now()->subDay());

        Sanctum::actingAs($vendor->user, ['*']);
        $payoutId = $this->postJson('/api/v1/vendor/payouts', ['amount' => 120])->assertCreated()->json('data.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$payoutId}/paid", ['utr' => 'hdfc n5202611180001'])
            ->assertOk()
            ->assertJsonPath('data.status', 'SUCCESS')
            ->assertJsonPath('data.utr', 'HDFCN5202611180001')
            ->assertJsonPath('data.paid_by', $admin->id);

        $older->refresh();
        $newer->refresh();
        $this->assertSame('paid', $older->status);
        $this->assertSame($payoutId, $older->payout_id);
        $this->assertNotNull($older->paid_at);
        $this->assertSame('100.00', (string) $older->amount_paid);
        $this->assertSame('processing', $newer->status);
        $this->assertSame('20.00', (string) $newer->amount_paid);
        $this->assertSame(2, DB::table('settlement_payouts')->where('payout_id', $payoutId)->count());

        Sanctum::actingAs($vendor->user, ['*']);
        $this->getJson('/api/v1/vendor/earnings')
            ->assertOk()
            ->assertJsonPath('data.total_settled', 120)
            ->assertJsonPath('data.due_settlement', 30)
            ->assertJsonPath('data.pending_payouts', 0)
            ->assertJsonPath('data.max_withdrawable_amount', 30)
            ->assertJsonPath('data.settlement_summary.last_utr', 'HDFCN5202611180001');

        $rows = collect($this->getJson('/api/v1/vendor/settlements')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('30.00', $rows[$newer->id]['outstanding']);
        $this->assertSame('HDFCN5202611180001', $rows[$older->id]['payouts'][0]['utr']);

        $this->getJson('/api/v1/vendor/payouts')
            ->assertOk()
            ->assertJsonPath('data.0.utr', 'HDFCN5202611180001')
            ->assertJsonCount(2, 'data.0.linked_settlements');

        // The remainder is paid by the next payout and the second settlement closes.
        $secondId = $this->postJson('/api/v1/vendor/payouts', ['amount' => 30])->assertCreated()->json('data.id');
        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$secondId}/paid", ['utr' => 'HDFCN5202611180002'])->assertOk();

        $this->assertSame('paid', $newer->fresh()->status);
        $this->assertSame($secondId, $newer->fresh()->payout_id);

        Sanctum::actingAs($vendor->user, ['*']);
        $this->getJson('/api/v1/vendor/earnings')
            ->assertJsonPath('data.total_settled', 150)
            ->assertJsonPath('data.due_settlement', 0);
    }

    public function test_replaying_mark_paid_does_not_allocate_twice(): void
    {
        $admin = $this->makeAdmin();
        $vendor = $this->makeVendor(100);
        $settlement = $this->openSettlement($vendor, 100, now()->subDay());
        $payout = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(60));

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid", ['utr' => 'SBIN52026111800001'])->assertOk();
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid", ['utr' => 'SBIN52026111800001'])->assertOk()
            ->assertJsonPath('data.utr', 'SBIN52026111800001');

        // A replay carrying a different UTR is refused, not silently ignored.
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid", ['utr' => 'SBIN52026111800099'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->assertSame('SBIN52026111800001', $payout->fresh()->utr);

        $this->assertSame('60.00', (string) $settlement->fresh()->amount_paid);
        $this->assertSame(1, DB::table('settlement_payouts')->where('payout_id', $payout->id)->count());
    }

    public function test_mark_paid_requires_a_well_formed_utr(): void
    {
        $admin = $this->makeAdmin();
        $vendor = $this->makeVendor(100);
        $this->openSettlement($vendor, 100, now()->subDay());
        $payout = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(50));

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid")
            ->assertStatus(422)
            ->assertJsonValidationErrors('utr', 'errors');
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid", ['utr' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('utr', 'errors');
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid", ['utr' => 'UTR<script>12345'])
            ->assertStatus(422);

        $this->assertSame('PENDING', $payout->fresh()->status);
    }

    public function test_one_utr_cannot_be_recorded_on_two_payouts(): void
    {
        $admin = $this->makeAdmin();
        $vendor = $this->makeVendor(200);
        $this->openSettlement($vendor, 200, now()->subDay());
        $first = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(50));
        $second = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(50));

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$first->id}/paid", ['utr' => 'ICIC52026111800001'])->assertOk();
        $this->postJson("/api/v1/admin/payouts/{$second->id}/paid", ['utr' => 'icic-52026111800001'])
            ->assertStatus(422)
            ->assertJsonPath('errors.utr.0', 'This UTR is already recorded on another payout.');

        $this->assertSame('PENDING', $second->fresh()->status);

        // The service enforces it too, for callers that bypass the endpoint.
        $this->expectException(\RuntimeException::class);
        app(WithdrawalService::class)->markPayoutSuccess($second->fresh(), null, $admin, 'ICIC52026111800001');
    }

    public function test_a_payout_paid_before_utrs_can_have_its_utr_added_once(): void
    {
        $admin = $this->makeAdmin();
        $vendor = $this->makeVendor(100);
        $this->openSettlement($vendor, 100, now()->subDay());
        $payout = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(40));
        app(WithdrawalService::class)->markPayoutSuccess($payout, null, $admin);

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid", ['utr' => 'AXIS52026111800001'])
            ->assertOk()
            ->assertJsonPath('data.utr', 'AXIS52026111800001');
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid", ['utr' => 'AXIS52026111800002'])
            ->assertStatus(422);
        $this->assertSame('AXIS52026111800001', $payout->fresh()->utr);

        $this->assertSame(1, AuditLog::where('action', 'payout.utr_recorded')->where('entity_id', $payout->id)->count());
    }

    public function test_status_changes_are_audited_and_the_admin_detail_shows_linkage(): void
    {
        $admin = $this->makeAdmin();
        $vendor = $this->makeVendor(100);
        $settlement = $this->openSettlement($vendor, 100, now()->subDay());
        $payout = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(70));
        $failing = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(30));

        Sanctum::actingAs($admin, ['*']);

        $this->getJson("/api/v1/admin/payouts/{$payout->id}")
            ->assertOk()
            ->assertJsonPath('data.settlement_preview.0.id', $settlement->id)
            ->assertJsonPath('data.settlement_preview.0.would_apply', '70.00');

        $this->postJson("/api/v1/admin/payouts/{$payout->id}/processing")->assertOk();
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid", ['utr' => 'KKBK52026111800001'])->assertOk();
        $this->postJson("/api/v1/admin/payouts/{$failing->id}/failed", ['reason' => 'Account closed'])->assertOk();

        $processing = AuditLog::where('action', 'payout.processing')->where('entity_id', $payout->id)->firstOrFail();
        $this->assertSame($admin->id, $processing->user_id);
        $this->assertSame('PENDING', $processing->old_values['status']);

        $failed = AuditLog::where('action', 'payout.failed')->where('entity_id', $failing->id)->firstOrFail();
        $this->assertSame($admin->id, $failed->user_id);
        $this->assertSame('Account closed', $failed->new_values['failure_reason']);

        $paid = AuditLog::where('action', 'payout.paid')->where('entity_id', $payout->id)->firstOrFail();
        $this->assertSame('KKBK52026111800001', $paid->new_values['utr']);
        $this->assertSame($settlement->id, $paid->meta['settlements'][0]['settlement_id']);

        $detail = $this->getJson("/api/v1/admin/payouts/{$payout->id}")->assertOk();
        $detail->assertJsonPath('data.settlement_allocations.0.id', $settlement->id)
            ->assertJsonPath('data.settlement_allocations.0.applied', '70.00')
            ->assertJsonPath('data.settlement_preview', [])
            ->assertJsonPath('data.paid_by.id', $admin->id)
            ->assertJsonPath('data.status_history.0.to', 'SUCCESS')
            ->assertJsonPath('data.status_history.0.actor.id', $admin->id)
            ->assertJsonPath('data.status_history.1.to', 'PROCESSING');

        $this->getJson('/api/v1/admin/payouts?search=kkbk52026111800001')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $payout->id)
            ->assertJsonPath('data.data.0.linked_settlements_count', 1);

        // The failed payout released its hold: the vendor can withdraw the rest.
        Sanctum::actingAs($vendor->user, ['*']);
        $this->getJson('/api/v1/vendor/earnings')
            ->assertJsonPath('data.due_settlement', 30)
            ->assertJsonPath('data.max_withdrawable_amount', 30);
    }

    public function test_non_admins_cannot_mark_payouts_paid_or_record_a_utr(): void
    {
        $vendor = $this->makeVendor(100);
        $this->openSettlement($vendor, 100, now()->subDay());
        $payout = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(50));

        Sanctum::actingAs($vendor->user, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/paid", ['utr' => 'HDFCN5202611180009'])->assertForbidden();

        $this->assertSame('PENDING', $payout->fresh()->status);
        $this->assertNull($payout->fresh()->utr);
    }

    public function test_paying_a_driver_payout_generates_a_settlement_from_its_earnings(): void
    {
        $admin = $this->makeAdmin();
        $driver = $this->makeDriver();
        $first = $this->driverEarning($driver, 100);
        $second = $this->driverEarning($driver, 60);
        app(WalletService::class)->credit($driver->user, 'driver', 160, 'EARNING', 'test', $driver->id, 'Earnings', 'driver-earnings:'.$driver->id);

        Sanctum::actingAs($driver->user, ['*']);
        $payoutId = $this->postJson('/api/v1/driver/withdrawals', ['amount' => 130])->assertCreated()->json('data.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$payoutId}/paid", ['utr' => 'YESB52026111800001'])->assertOk();

        $this->assertSame(DriverEarning::STATUS_PAID, $first->fresh()->status);
        $this->assertSame($payoutId, $first->fresh()->meta['settled_by_payout_id']);
        $this->assertSame(DriverEarning::STATUS_PENDING, $second->fresh()->status);
        $this->assertSame('30.00', $second->fresh()->meta['paid_amount']);

        $settlement = Settlement::where('driver_id', $driver->id)->firstOrFail();
        $this->assertSame('paid', $settlement->status);
        $this->assertSame('130.00', (string) $settlement->net_payable);
        $this->assertSame($payoutId, $settlement->payout_id);
        $this->assertSame(['100.00', '30.00'], $settlement->settlementItems()->orderBy('id')->pluck('amount')->map(fn ($a) => (string) $a)->all());

        Sanctum::actingAs($driver->user, ['*']);
        $this->getJson('/api/v1/driver/settlements')
            ->assertOk()
            ->assertJsonPath('data.0.id', $settlement->id)
            ->assertJsonPath('data.0.payout.utr', 'YESB52026111800001')
            ->assertJsonPath('meta.summary.total_settled', 130);
        $this->getJson("/api/v1/driver/settlements/{$settlement->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.settlement_items');
        $this->getJson('/api/v1/driver/earnings')
            ->assertOk()
            ->assertJsonPath('data.payout.total_settled', 130)
            ->assertJsonPath('data.payout.last_utr', 'YESB52026111800001');
        $this->getJson('/api/v1/driver/withdrawals')
            ->assertOk()
            ->assertJsonPath('data.data.0.utr', 'YESB52026111800001')
            ->assertJsonPath('data.data.0.linked_settlements.0.id', $settlement->id);

        // The next payout finishes the part-paid earning.
        $nextId = $this->postJson('/api/v1/driver/withdrawals', ['amount' => 30])->assertCreated()->json('data.id');
        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$nextId}/paid", ['utr' => 'YESB52026111800002'])->assertOk();
        $this->assertSame(DriverEarning::STATUS_PAID, $second->fresh()->status);

        // Another driver cannot read this driver's settlement.
        $other = $this->makeDriver();
        Sanctum::actingAs($other->user, ['*']);
        $this->getJson("/api/v1/driver/settlements/{$settlement->id}")->assertNotFound();
        $this->getJson('/api/v1/driver/settlements')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_paying_a_partner_payout_marks_earnings_paid_and_records_a_settlement(): void
    {
        $admin = $this->makeAdmin();
        $partner = $this->makePartner();
        $earning = $this->partnerEarning($partner, 80);
        app(WalletService::class)->credit($partner->user, 'delivery_partner', 80, 'EARNING', 'test', $partner->id, 'Earnings', 'partner-earnings:'.$partner->id);

        Sanctum::actingAs($partner->user, ['*']);
        $payoutId = $this->postJson('/api/v1/delivery-partner/withdrawals', ['amount' => 80])->assertCreated()->json('data.id');

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/admin/payouts/{$payoutId}/paid", ['utr' => 'PUNB52026111800001'])->assertOk();

        $earning->refresh();
        $this->assertSame('paid', $earning->status);
        $this->assertSame($payoutId, $earning->payout_id);
        $this->assertNotNull($earning->paid_at);

        Sanctum::actingAs($partner->user, ['*']);
        $this->getJson('/api/v1/delivery-partner/settlements')
            ->assertOk()
            ->assertJsonPath('data.0.net_payable', '80.00')
            ->assertJsonPath('data.0.payout.utr', 'PUNB52026111800001')
            ->assertJsonPath('meta.summary.total_settled', 80);
        $this->getJson('/api/v1/delivery-partner/earnings')
            ->assertOk()
            ->assertJsonPath('data.payout.total_settled', 80)
            ->assertJsonPath('data.payout.pending_payouts', 0);

        // Still counted as earned money: the withdrawable figure does not grow back.
        $this->assertSame('0.00', app(WithdrawalService::class)->partnerAvailableBalance($partner->user, 'delivery_partner')->major());
    }

    public function test_malformed_bank_details_are_rejected_on_save_and_on_payout_request(): void
    {
        $driver = $this->makeDriver();
        $this->driverEarning($driver, 100);
        app(WalletService::class)->credit($driver->user, 'driver', 100, 'EARNING', 'test', $driver->id, 'Earnings', 'driver-earnings:'.$driver->id);

        Sanctum::actingAs($driver->user, ['*']);
        $this->postJson('/api/v1/driver/bank-details', [
            'bank_account_name' => 'Test Driver',
            'bank_account_number' => '12AB',
            'bank_ifsc' => 'HDFC1234',
        ])->assertStatus(422)->assertJsonValidationErrors(['bank_account_number', 'bank_ifsc'], 'errors');

        $this->postJson('/api/v1/driver/bank-details', [
            'bank_account_name' => 'Test Driver',
            'bank_account_number' => '5020 0012 3456',
            'bank_ifsc' => 'hdfc0001234',
        ])->assertOk();
        $this->assertSame('HDFC0001234', $driver->fresh()->bank_ifsc);
        $this->assertSame('502000123456', $driver->fresh()->bank_account_number);

        // Details stored before validation was tightened cannot receive a payout.
        $driver->update(['bank_ifsc' => 'BADIFSC']);
        $this->postJson('/api/v1/driver/withdrawals', ['amount' => 50])
            ->assertStatus(422)
            ->assertJsonValidationErrors('bank_details', 'errors');
        $this->assertSame(0, Payout::where('driver_id', $driver->id)->count());

        $this->expectException(\RuntimeException::class);
        app(WithdrawalService::class)->requestDriverWithdrawal($driver->user, Money::fromMajor(50));
    }

    public function test_link_command_links_payouts_paid_before_the_lifecycle(): void
    {
        $vendor = $this->makeVendor(100);
        $settlement = $this->openSettlement($vendor, 100, now()->subDay());
        $legacy = Payout::create([
            'payout_number' => 'WD_LEGACY_1',
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'amount' => 100,
            'currency' => 'INR',
            'status' => 'SUCCESS',
            'mode' => 'bank_transfer',
            'processed_at' => now()->subHour(),
            'idempotency_key' => 'legacy-'.Str::random(8),
        ]);

        // Unlinked legacy money still counts as settled.
        Sanctum::actingAs($vendor->user, ['*']);
        $this->getJson('/api/v1/vendor/earnings')
            ->assertJsonPath('data.total_settled', 100)
            ->assertJsonPath('data.due_settlement', 0);

        $this->artisan('settlements:link-payouts')->assertSuccessful();
        $this->artisan('settlements:link-payouts')->assertSuccessful();

        $this->assertSame('paid', $settlement->fresh()->status);
        $this->assertSame($legacy->id, $settlement->fresh()->payout_id);
        $this->assertSame(1, DB::table('settlement_payouts')->where('payout_id', $legacy->id)->count());
        $this->getJson('/api/v1/vendor/earnings')->assertJsonPath('data.due_settlement', 0);
    }

    public function test_refinalizing_an_order_from_a_paid_settlement_does_not_credit_it_again(): void
    {
        $vendor = $this->makeVendor(0);
        $order = Order::create([
            'order_number' => 'ORD_'.strtoupper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 1000,
            'total_amount' => 1000,
            'delivered_at' => now(),
        ]);

        app(CommissionService::class)->finalizeForOrder($order);
        $settlement = Settlement::where('vendor_id', $vendor->id)->firstOrFail();
        $net = Money::fromMajor((string) $settlement->net_payable);
        $this->assertTrue($net->isPositive());

        $payout = app(WithdrawalService::class)->requestVendorPayout($vendor->user, $net);
        app(WithdrawalService::class)->markPayoutSuccess($payout, null, $this->makeAdmin(), 'HDFCN5202611189999');
        $this->assertSame('paid', $settlement->fresh()->status);

        app(CommissionService::class)->finalizeForOrder($order->fresh());

        $this->assertSame(1, Settlement::where('vendor_id', $vendor->id)->count());
        $this->assertSame('0.00', app(WithdrawalService::class)->vendorAvailableBalance($vendor->fresh())->major());
    }

    public function test_a_refund_on_an_already_paid_settlement_is_recovered_from_the_next_payout(): void
    {
        $admin = $this->makeAdmin();
        $vendor = $this->makeVendor(200);
        $paid = $this->openSettlement($vendor, 100, now()->subDays(2));
        $payout = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(100));
        app(WithdrawalService::class)->markPayoutSuccess($payout, null, $admin, 'HDFCN5202611181111');
        $this->assertSame('paid', $paid->fresh()->status);

        // A 40 refund reverses part of the paid settlement (as RefundService
        // does): a debit line, with the totals recomputed from the items.
        $paid->settlementItems()->create([
            'source_type' => 'refund',
            'source_id' => 1,
            'amount' => 40,
            'direction' => 'debit',
            'description' => 'Refund reversal',
            'meta' => ['order_id' => 1],
        ]);
        $paid->fresh()->recalculateTotals();
        $this->assertSame('60.00', (string) $paid->fresh()->net_payable);
        $this->assertSame('40.00', (string) $paid->fresh()->total_refunds);
        $this->openSettlement($vendor, 100, now()->subDay());

        // The 40 already overpaid comes off the new settlement's 100.
        $this->assertSame('60.00', app(WithdrawalService::class)->vendorAvailableBalance($vendor->fresh())->major());

        Sanctum::actingAs($vendor->user, ['*']);
        $this->getJson('/api/v1/vendor/earnings')->assertOk()->assertJsonPath('data.due_settlement', 60);
        $this->postJson('/api/v1/vendor/payouts', ['amount' => 100])->assertStatus(422);
    }

    public function test_settlement_history_rejects_malformed_filters(): void
    {
        $driver = $this->makeDriver();

        Sanctum::actingAs($driver->user, ['*']);
        $this->getJson('/api/v1/driver/settlements?from=not-a-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors('from', 'errors');
        $this->getJson('/api/v1/driver/settlements?per_page=500')->assertStatus(422);
        $this->getJson('/api/v1/driver/settlements?from=2026-01-01&per_page=10')->assertOk();
    }

    public function test_admin_detail_warns_when_a_payout_has_no_bank_details(): void
    {
        $admin = $this->makeAdmin();
        $vendor = $this->makeVendor(100);
        $this->openSettlement($vendor, 100, now()->subDay());
        $payout = app(WithdrawalService::class)->requestVendorPayout($vendor->user, Money::fromMajor(50));
        $payout->update(['bank_account_number' => null, 'bank_ifsc' => null]);

        Sanctum::actingAs($admin, ['*']);
        $this->assertNotNull($this->getJson("/api/v1/admin/payouts/{$payout->id}")->assertOk()->json('data.bank_details_issue'));
    }

    private function makeAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'SUPER_ADMIN'])->id]);

        return $admin;
    }

    private function makeVendor(float $walletBalance): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create([
            'user_id' => $user->id,
            'vendor_type' => 'restaurant',
            'business_name' => 'Settlement Kitchen '.Str::random(4),
            'owner_name' => 'Owner',
            'phone' => '90000'.random_int(10000, 99999),
            'status' => 'approved',
            'is_active' => true,
            'bank_account_name' => 'Owner',
            'bank_account_number' => '50200012345678',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
        ]);

        if ($walletBalance > 0) {
            app(WalletService::class)->credit($user, 'vendor', $walletBalance, 'SETTLEMENT', 'test', $vendor->id, 'Net earnings', 'vendor-net:'.$vendor->id);
        }

        return $vendor->fresh();
    }

    private function openSettlement(Vendor $vendor, float $net, \DateTimeInterface $day): Settlement
    {
        $settlement = Settlement::create([
            'settlement_number' => 'STL_'.strtoupper(Str::random(10)),
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'gross_earnings' => $net,
            'total_commission' => 0,
            'net_payable' => $net,
            'status' => 'processing',
            'period_type' => 'daily',
            'period_start' => $day->format('Y-m-d'),
            'period_end' => $day->format('Y-m-d'),
        ]);

        // Settlement totals are derived from their items (as CommissionService
        // books them), so the fixture carries the matching order line.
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

    private function makeDriver(): Driver
    {
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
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
        $vendor = Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor'])->id,
            'business_name' => 'Partner Test Kitchen',
            'owner_name' => 'Owner',
            'phone' => '90000'.random_int(10000, 99999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);

        $order = Order::create([
            'order_number' => 'ORD_'.strtoupper(Str::random(8)),
            'idempotency_key' => 'settle-'.Str::random(10),
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'vendor_id' => $vendor->id,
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
            'idempotency_key' => 'settle-earning:'.Str::random(10),
        ]);
    }
}
