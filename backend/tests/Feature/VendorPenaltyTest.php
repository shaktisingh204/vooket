<?php

namespace Tests\Feature;

use App\Exceptions\ImmutableRecordException;
use App\Models\AuditLog;
use App\Models\JournalLine;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Permission;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Settlement;
use App\Models\SettlementItem;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorPenalty;
use App\Models\VendorPenaltyRule;
use App\Models\Wallet;
use App\Services\CommissionService;
use App\Services\DeliveryService;
use App\Services\SettlementService;
use App\Services\VendorPenaltyService;
use App\Services\WalletService;
use App\Services\WithdrawalService;
use App\Support\Money;
use App\Support\SettlementCycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Vendor penalty charges: rule evaluation (fixed, percent with min/max,
 * monthly grace), the automatic triggers (vendor reject/cancel, acceptance
 * timeout, grocery out-of-stock adjustment), the no-penalty cases,
 * settlement deduction with carry-forward, waivers with reversing entries,
 * admin and vendor endpoints with their authorization, and reports.
 */
class VendorPenaltyTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();

        // Midday local time: inside the default 09:00-22:00 test hours.
        $this->travelTo(Carbon::parse('2026-11-19 12:00', self::TZ));
    }

    // -----------------------------------------------------------------
    // Automatic triggers
    // -----------------------------------------------------------------

    public function test_vendor_rejecting_an_order_as_out_of_stock_is_charged_and_it_comes_off_the_settlement(): void
    {
        [$owner, $vendor, $restaurant] = $this->makeVendor();
        $settlement = $this->fund($vendor, 500);
        $order = $this->makeOrder($vendor, $restaurant, 'PENDING');

        Sanctum::actingAs($owner, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => 'cancelled',
            'reason' => 'Out of stock: Paneer Tikka',
            'reason_code' => 'out_of_stock',
        ])->assertOk()->assertJsonPath('data.status', 'CANCELLED');

        $penalty = VendorPenalty::sole();
        $this->assertSame('out_of_stock', $penalty->reason);
        $this->assertSame('50.00', $penalty->amount);
        $this->assertSame(VendorPenalty::SOURCE_AUTO, $penalty->source);
        $this->assertSame(VendorPenalty::STATUS_APPLIED, $penalty->status);
        $this->assertSame($order->id, $penalty->order_id);
        $this->assertSame($settlement->id, $penalty->settlement_id);

        $line = SettlementItem::where('source_type', Settlement::ITEM_VENDOR_PENALTY)->sole();
        $this->assertSame('debit', $line->direction);
        $this->assertSame('50.00', $line->amount);

        $settlement->refresh();
        $this->assertSame('450.00', $settlement->net_payable);
        // A penalty is not a refund.
        $this->assertSame('0.00', $settlement->total_refunds);
        $this->assertSame('450.00', $this->walletBalance($vendor));
        $this->assertSame('450.00', app(SettlementService::class)->vendorDue($vendor->id)->major());

        // The penalty is booked as platform income in the journal.
        $this->assertTrue(JournalLine::where('account', 'platform_revenue')->where('direction', 'credit')->where('amount', '50.00')->exists());

        $this->assertTrue(Notification::where('user_id', $owner->id)->where('data->event', 'vendor.penalty_applied')->exists());
        $this->assertTrue(AuditLog::where('action', 'vendor_penalty.charged')->where('entity_id', $penalty->id)->exists());
    }

    public function test_store_closed_percent_rule_is_clamped_to_its_minimum_and_maximum(): void
    {
        [$owner, $vendor, $restaurant] = $this->makeVendor();
        Sanctum::actingAs($owner, ['*']);

        foreach (['300.00' => '50.00', '1000.00' => '100.00', '5000.00' => '200.00'] as $subtotal => $expected) {
            $order = $this->makeOrder($vendor, $restaurant, 'PENDING', (float) $subtotal);

            $this->putJson("/api/v1/vendor/orders/{$order->id}/status", [
                'status' => 'cancelled',
                'reason' => 'Store closed',
                'reason_code' => 'store_closed',
            ])->assertOk();

            $this->assertSame($expected, VendorPenalty::where('order_id', $order->id)->sole()->amount, "subtotal {$subtotal}");
        }
    }

    public function test_free_text_reasons_from_older_clients_still_drive_the_trigger(): void
    {
        [$owner, $vendor, $restaurant] = $this->makeVendor();
        Sanctum::actingAs($owner, ['*']);

        $outOfStock = $this->makeOrder($vendor, $restaurant, 'PENDING');
        $this->putJson("/api/v1/vendor/orders/{$outOfStock->id}/status", ['status' => 'cancelled', 'reason' => 'Item unavailable today'])->assertOk();
        $this->assertSame('out_of_stock', VendorPenalty::where('order_id', $outOfStock->id)->sole()->reason);

        // No reason at all is an "other" issue, charged with the default ₹50 rule.
        $plain = $this->makeOrder($vendor, $restaurant, 'PENDING');
        $this->putJson("/api/v1/vendor/orders/{$plain->id}/status", ['status' => 'cancelled'])->assertOk();
        $other = VendorPenalty::where('order_id', $plain->id)->sole();
        $this->assertSame('other', $other->reason);
        $this->assertSame('50.00', $other->amount);

        // Set to ₹0 by an admin, the amount is left to the admin: nothing automatic.
        VendorPenaltyRule::where('reason', 'other')->update(['amount' => 0]);
        $zero = $this->makeOrder($vendor, $restaurant, 'PENDING');
        $this->putJson("/api/v1/vendor/orders/{$zero->id}/status", ['status' => 'cancelled', 'reason_code' => 'other', 'reason' => 'Packaging ran out'])->assertOk();
        $this->assertFalse(VendorPenalty::where('order_id', $zero->id)->exists());

        $fresh = $this->makeOrder($vendor, $restaurant, 'PENDING');
        $this->putJson("/api/v1/vendor/orders/{$fresh->id}/status", ['status' => 'cancelled', 'reason_code' => 'made_up'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason_code', 'errors');
        $this->assertSame('PENDING', $fresh->fresh()->status);
    }

    public function test_store_closed_rejection_of_an_order_placed_outside_operating_hours_is_not_charged(): void
    {
        [$owner, $vendor, $restaurant] = $this->makeVendor(open: '18:00', close: '23:00');
        $order = $this->makeOrder($vendor, $restaurant, 'PENDING');

        Sanctum::actingAs($owner, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => 'cancelled',
            'reason' => 'Store closed',
            'reason_code' => 'store_closed',
        ])->assertOk();

        $this->assertSame(0, VendorPenalty::count());
    }

    public function test_orders_cancelled_by_the_customer_or_an_admin_are_never_charged(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $byCustomer = $this->makeOrder($vendor, $restaurant, 'PENDING');
        $byAdmin = $this->makeOrder($vendor, $restaurant, 'ACCEPTED');

        app(DeliveryService::class)->cancelOrder($byCustomer, $byCustomer->user, 'Out of stock elsewhere');
        app(DeliveryService::class)->cancelOrder($byAdmin, $this->admin(), 'Out of stock');

        $this->assertSame(0, VendorPenalty::count());
    }

    public function test_an_order_is_charged_at_most_once(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $order = $this->makeOrder($vendor, $restaurant, 'CANCELLED');
        $service = app(VendorPenaltyService::class);

        $first = $service->chargeForVendorCancellation($order, 'out_of_stock', 'Out of stock');
        $this->assertNotNull($first);
        $this->assertNull($service->chargeForVendorCancellation($order, 'store_closed', 'Closed'));
        $this->assertNull($service->chargeForAcceptanceTimeout($order));

        // Even after a waiver the triggers never charge the order again.
        $service->waive($first, $this->admin(), 'Supplier failed');
        $this->assertNull($service->chargeForVendorCancellation($order, 'out_of_stock', 'Out of stock'));

        $this->assertSame(1, VendorPenalty::where('order_id', $order->id)->count());
    }

    public function test_dark_stores_are_never_charged_automatically(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $vendor->update(['is_dark_store' => true]);
        $order = $this->makeOrder($vendor, $restaurant, 'CANCELLED');

        $this->assertNull(app(VendorPenaltyService::class)->chargeForVendorCancellation($order, 'out_of_stock', 'Out of stock'));
    }

    public function test_monthly_grace_records_a_free_warning_before_charging(): void
    {
        VendorPenaltyRule::where('reason', 'out_of_stock')->update(['free_per_month' => 1]);
        [$owner, $vendor, $restaurant] = $this->makeVendor();
        $this->fund($vendor, 500);
        $service = app(VendorPenaltyService::class);

        $free = $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);
        $charged = $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);

        $this->assertTrue($free->is_grace);
        $this->assertSame('0.00', $free->amount);
        $this->assertFalse($charged->is_grace);
        $this->assertSame('50.00', $charged->amount);
        $this->assertSame('450.00', $this->walletBalance($vendor));
        $this->assertTrue(Notification::where('user_id', $owner->id)->where('data->event', 'vendor.penalty_warning')->exists());

        // A new month starts a new allowance.
        $this->travelTo(Carbon::parse('2026-12-02 12:00', self::TZ));
        $this->assertTrue($service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null)->is_grace);
    }

    public function test_rules_that_are_off_or_scoped_to_another_service_charge_nothing(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $service = app(VendorPenaltyService::class);

        VendorPenaltyRule::where('reason', 'out_of_stock')->update(['applies_to' => 'grocery']);
        $this->assertNull($service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null));

        VendorPenaltyRule::where('reason', 'out_of_stock')->update(['applies_to' => 'all', 'is_enabled' => false]);
        $this->assertNull($service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null));

        $this->assertSame(0, VendorPenalty::count());
    }

    public function test_grocery_item_adjustment_charges_out_of_stock_only(): void
    {
        [, $vendor] = $this->makeVendor(type: 'grocery');
        $admin = $this->admin();
        $service = app(VendorPenaltyService::class);

        $damaged = $this->makeOrder($vendor, null, 'DELIVERED', type: 'grocery');
        $this->assertNull($service->chargeForItemAdjustment($damaged, 'damaged', 'Packet torn', $admin));

        $missing = $this->makeOrder($vendor, null, 'DELIVERED', type: 'grocery');
        $penalty = $service->chargeForItemAdjustment($missing, 'out_of_stock', 'Atta not in stock', $admin);

        $this->assertSame('out_of_stock', $penalty->reason);
        $this->assertSame(VendorPenaltyService::TRIGGER_ITEM_ADJUSTMENT, $penalty->trigger);
        $this->assertSame('grocery', $penalty->service);
    }

    // -----------------------------------------------------------------
    // Acceptance timeout
    // -----------------------------------------------------------------

    public function test_unaccepted_order_expires_and_the_open_store_is_charged(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $stale = $this->makeOrder($vendor, $restaurant, 'PENDING', placedMinutesAgo: 15);
        $recent = $this->makeOrder($vendor, $restaurant, 'PENDING', placedMinutesAgo: 3);
        $accepted = $this->makeOrder($vendor, $restaurant, 'ACCEPTED', placedMinutesAgo: 30);

        $this->artisan('orders:expire-unaccepted', ['--minutes' => 10])->assertSuccessful();

        $this->assertSame('CANCELLED', $stale->fresh()->status);
        $this->assertSame('system', $stale->fresh()->cancelled_by_type);
        $this->assertSame('PENDING', $recent->fresh()->status);
        $this->assertSame('ACCEPTED', $accepted->fresh()->status);

        $penalty = VendorPenalty::sole();
        $this->assertSame($stale->id, $penalty->order_id);
        $this->assertSame('store_closed', $penalty->reason);
        $this->assertSame(VendorPenaltyService::TRIGGER_ACCEPTANCE_TIMEOUT, $penalty->trigger);

        // Re-running is a no-op.
        $this->artisan('orders:expire-unaccepted', ['--minutes' => 10])->assertSuccessful();
        $this->assertSame(1, VendorPenalty::count());
    }

    public function test_expired_order_of_a_store_marked_closed_or_outside_hours_is_not_charged(): void
    {
        [, $closedVendor, $closedRestaurant] = $this->makeVendor();
        $closedRestaurant->update(['is_open' => false]);
        [, $eveningVendor, $eveningRestaurant] = $this->makeVendor(open: '18:00', close: '23:00');

        $a = $this->makeOrder($closedVendor, $closedRestaurant, 'PENDING', placedMinutesAgo: 15);
        $b = $this->makeOrder($eveningVendor, $eveningRestaurant, 'PENDING', placedMinutesAgo: 15);

        $this->artisan('orders:expire-unaccepted', ['--minutes' => 10])->assertSuccessful();

        $this->assertSame('CANCELLED', $a->fresh()->status);
        $this->assertSame('CANCELLED', $b->fresh()->status);
        $this->assertSame(0, VendorPenalty::count());
    }

    public function test_the_timeout_clock_starts_when_a_scheduled_order_reaches_the_store(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $order = $this->makeOrder($vendor, $restaurant, 'PENDING', placedMinutesAgo: 120);
        $order->update(['scheduled_release_at' => now()->subMinutes(4)]);

        $this->artisan('orders:expire-unaccepted', ['--minutes' => 10])->assertSuccessful();

        $this->assertSame('PENDING', $order->fresh()->status);
    }

    // -----------------------------------------------------------------
    // Settlement deduction, carry-forward and waivers
    // -----------------------------------------------------------------

    public function test_insufficient_balance_carries_the_remainder_forward_without_going_negative(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $first = $this->fund($vendor, 30);

        $penalty = app(VendorPenaltyService::class)->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);

        $this->assertSame('0.00', $first->fresh()->net_payable);
        $this->assertSame('0.00', $this->walletBalance($vendor));
        $this->assertSame('20.00', app(VendorPenaltyService::class)->outstandingAmount($penalty)->major());
        $this->assertSame('0.00', app(WithdrawalService::class)->vendorMaximumPayout($vendor)->major());

        // Next period's earnings, then the settlement run recovers the rest.
        $this->travelTo(Carbon::parse('2026-11-20 12:00', self::TZ));
        $next = $this->fund($vendor, 100);
        $this->artisan('settlements:generate')->assertSuccessful();

        $this->assertSame('80.00', $next->fresh()->net_payable);
        $this->assertSame('80.00', $this->walletBalance($vendor));
        $this->assertSame('0.00', app(VendorPenaltyService::class)->outstandingAmount($penalty)->major());
        $this->assertSame('50.00', Money::fromMajor((string) SettlementItem::where('source_type', Settlement::ITEM_VENDOR_PENALTY)->sum('amount'))->major());
    }

    public function test_recovery_leaves_room_for_a_payout_already_requested(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $this->fund($vendor, 100);
        $this->payout($vendor, 80);

        $penalty = app(VendorPenaltyService::class)->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);

        $this->assertSame('20.00', app(VendorPenaltyService::class)->recoveredAmount($penalty)->major());
        $this->assertSame('30.00', app(VendorPenaltyService::class)->outstandingAmount($penalty)->major());
    }

    public function test_waiving_a_penalty_on_an_open_settlement_credits_it_back_and_keeps_the_amount(): void
    {
        [$owner, $vendor, $restaurant] = $this->makeVendor();
        $settlement = $this->fund($vendor, 500);
        $penalty = app(VendorPenaltyService::class)->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);

        Sanctum::actingAs($this->admin(), ['*']);

        $this->postJson("/api/v1/admin/vendor-penalties/{$penalty->id}/waive", ['reason' => 'Supplier strike'])
            ->assertOk()
            ->assertJsonPath('data.status', 'waived')
            ->assertJsonPath('data.amount', '50.00');

        $this->assertSame('500.00', $settlement->fresh()->net_payable);
        $this->assertSame('500.00', $this->walletBalance($vendor));
        $this->assertSame(1, SettlementItem::where('source_type', Settlement::ITEM_VENDOR_PENALTY_REVERSAL)->where('settlement_id', $settlement->id)->count());
        $this->assertTrue(Notification::where('user_id', $owner->id)->where('data->event', 'vendor.penalty_waived')->exists());
        $this->assertTrue(AuditLog::where('action', 'vendor_penalty.waived')->where('entity_id', $penalty->id)->exists());

        // A second waiver is refused and books nothing.
        $this->postJson("/api/v1/admin/vendor-penalties/{$penalty->id}/waive", ['reason' => 'Again'])->assertStatus(422);
        $this->assertSame(1, SettlementItem::where('source_type', Settlement::ITEM_VENDOR_PENALTY_REVERSAL)->count());
    }

    public function test_waiving_after_the_settlement_was_paid_credits_the_next_settlement(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $paidSettlement = $this->fund($vendor, 500);
        $penalty = app(VendorPenaltyService::class)->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);

        $payout = $this->payout($vendor, 450);
        app(WithdrawalService::class)->markPayoutSuccess($payout, actor: $this->admin(), utr: 'HDFCN5202611190001');
        $this->assertSame('paid', $paidSettlement->fresh()->status);
        $this->assertSame('0.00', $this->walletBalance($vendor));

        $this->travelTo(Carbon::parse('2026-11-21 12:00', self::TZ));
        app(VendorPenaltyService::class)->waive($penalty, $this->admin(), 'Goodwill');

        $credit = SettlementItem::where('source_type', Settlement::ITEM_VENDOR_PENALTY_REVERSAL)->sole();
        $this->assertNotSame($paidSettlement->id, $credit->settlement_id);
        $this->assertSame('processing', $credit->settlement->status);
        $this->assertSame('50.00', $credit->settlement->net_payable);
        $this->assertSame('paid', $paidSettlement->fresh()->status);
        $this->assertSame('50.00', app(SettlementService::class)->vendorDue($vendor->id)->major());
        $this->assertSame('50.00', $this->walletBalance($vendor));
        $this->assertSame('50.00', $penalty->fresh()->amount);
    }

    public function test_penalty_amount_and_attribution_are_write_once(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $penalty = app(VendorPenaltyService::class)->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);

        try {
            $penalty->update(['amount' => 1]);
            $this->fail('The amount must be write-once.');
        } catch (ImmutableRecordException) {
        }

        try {
            $penalty->update(['status' => 'applied', 'waived_reason' => 'sneaky']);
            $this->fail('A waiver needs the status change.');
        } catch (ImmutableRecordException) {
        }

        $this->expectException(ImmutableRecordException::class);
        $penalty->fresh()->delete();
    }

    // -----------------------------------------------------------------
    // Admin endpoints and permissions
    // -----------------------------------------------------------------

    public function test_admin_charges_a_penalty_by_hand_with_validation(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        [, $otherVendor, $otherRestaurant] = $this->makeVendor('Other Kitchen');
        $this->fund($vendor, 500);
        $order = $this->makeOrder($vendor, $restaurant, 'DELIVERED');
        $foreignOrder = $this->makeOrder($otherVendor, $otherRestaurant, 'DELIVERED');

        Sanctum::actingAs($admin = $this->admin(), ['*']);
        $url = "/api/v1/admin/vendors/{$vendor->id}/penalties";

        $this->postJson($url, ['reason' => 'other', 'amount' => 0, 'description' => 'Rude to rider'])->assertStatus(422);
        $this->postJson($url, ['reason' => 'fraud', 'amount' => 100, 'description' => 'Rude to rider'])->assertStatus(422);
        $this->postJson($url, ['reason' => 'other', 'amount' => 100, 'description' => 'Wrong order', 'order_id' => $foreignOrder->id])->assertStatus(422);
        $this->postJson('/api/v1/admin/vendors/999999/penalties', ['reason' => 'other', 'amount' => 100, 'description' => 'Rude'])->assertNotFound();

        $this->postJson($url, ['reason' => 'other', 'amount' => 120, 'description' => 'Packed the wrong order', 'order_id' => $order->id])
            ->assertCreated()
            ->assertJsonPath('data.source', 'admin')
            ->assertJsonPath('data.amount', '120.00')
            ->assertJsonPath('data.created_by', $admin->id)
            ->assertJsonPath('data.recovered_amount', '120.00');

        // One applied penalty per order.
        $this->postJson($url, ['reason' => 'other', 'amount' => 10, 'description' => 'Again', 'order_id' => $order->id])->assertStatus(422);

        $this->assertSame('380.00', $this->walletBalance($vendor));
        $this->assertTrue(AuditLog::where('action', 'vendor_penalty.charged')->where('user_id', $admin->id)->exists());
    }

    public function test_admin_lists_penalties_with_filters_and_a_summary_by_reason(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        [, $otherVendor, $otherRestaurant] = $this->makeVendor('Other Kitchen');
        $service = app(VendorPenaltyService::class);

        $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);
        $waived = $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED', 1000), 'store_closed', null);
        $service->waive($waived, $this->admin(), 'First time');
        $service->chargeForVendorCancellation($this->makeOrder($otherVendor, $otherRestaurant, 'CANCELLED'), 'out_of_stock', null);

        Sanctum::actingAs($this->admin(), ['*']);

        $response = $this->getJson("/api/v1/admin/vendor-penalties?vendor_id={$vendor->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.summary.total_count', 1)
            ->assertJsonPath('meta.summary.total_amount', 50)
            ->assertJsonPath('meta.summary.waived_count', 1)
            ->assertJsonPath('meta.summary.waived_amount', 100);

        $this->assertSame(['out_of_stock', 'store_closed', 'other'], array_column($response->json('meta.summary.by_reason'), 'reason'));

        $this->getJson('/api/v1/admin/vendor-penalties?reason=out_of_stock')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/vendor-penalties?status=waived')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/vendor-penalties?from=2026-11-20')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/vendor-penalties?reason=bogus')->assertStatus(422);
    }

    public function test_admin_updates_rules_with_validation_and_new_charges_follow_them(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        Sanctum::actingAs($this->admin(), ['*']);

        $this->getJson('/api/v1/admin/vendor-penalty-rules')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.1.reason', 'store_closed')
            ->assertJsonPath('data.1.charge_type', 'percent')
            ->assertJsonPath('data.1.min_amount', '50.00')
            ->assertJsonPath('data.1.max_amount', '200.00');

        $rule = ['reason' => 'out_of_stock', 'is_enabled' => true, 'charge_type' => 'percent', 'amount' => 150, 'free_per_month' => 0, 'applies_to' => 'all'];
        $this->putJson('/api/v1/admin/vendor-penalty-rules', ['rules' => [$rule]])->assertStatus(422);
        $this->putJson('/api/v1/admin/vendor-penalty-rules', ['rules' => [['amount' => 10, 'min_amount' => 100, 'max_amount' => 50] + $rule]])->assertStatus(422);

        $this->putJson('/api/v1/admin/vendor-penalty-rules', ['rules' => [['charge_type' => 'fixed', 'amount' => 75] + $rule]])
            ->assertOk()
            ->assertJsonPath('data.0.amount', '75.00');

        $this->assertTrue(AuditLog::where('action', 'vendor_penalty_rule.updated')->exists());
        $this->assertSame('75.00', app(VendorPenaltyService::class)->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null)->amount);
    }

    public function test_admin_penalty_permissions_are_granular(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $penalty = app(VendorPenaltyService::class)->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);
        $charge = ['reason' => 'other', 'amount' => 50, 'description' => 'Late again'];

        // A vendor manager cannot charge penalties through vendors.update.
        Sanctum::actingAs($this->limitedAdmin(['vendors.view', 'vendors.update']), ['*']);
        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/penalties", $charge)->assertForbidden();
        $this->getJson('/api/v1/admin/vendor-penalties')->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['vendor_penalties.view']), ['*']);
        $this->getJson('/api/v1/admin/vendor-penalties')->assertOk();
        $this->getJson('/api/v1/admin/vendor-penalty-rules')->assertOk();
        $this->putJson('/api/v1/admin/vendor-penalty-rules', ['rules' => []])->assertForbidden();
        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/penalties", $charge)->assertForbidden();
        $this->postJson("/api/v1/admin/vendor-penalties/{$penalty->id}/waive", ['reason' => 'Nope'])->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['vendor_penalties.create', 'vendor_penalties.adjust']), ['*']);
        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/penalties", $charge)->assertCreated();
        $this->postJson("/api/v1/admin/vendor-penalties/{$penalty->id}/waive", ['reason' => 'Fine'])->assertOk();

        // A vendor can never reach the admin endpoints.
        Sanctum::actingAs($vendor->user, ['*']);
        $this->getJson('/api/v1/admin/vendor-penalties')->assertForbidden();
    }

    // -----------------------------------------------------------------
    // Vendor endpoint
    // -----------------------------------------------------------------

    public function test_vendor_sees_only_their_own_penalties_summary_and_policy(): void
    {
        [$owner, $vendor, $restaurant] = $this->makeVendor();
        [, $otherVendor, $otherRestaurant] = $this->makeVendor('Other Kitchen');
        $service = app(VendorPenaltyService::class);

        $own = $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);
        $foreign = $service->chargeForVendorCancellation($this->makeOrder($otherVendor, $otherRestaurant, 'CANCELLED'), 'out_of_stock', null);

        Sanctum::actingAs($owner, ['*']);

        $response = $this->getJson('/api/v1/vendor/penalties')
            ->assertOk()
            ->assertJsonCount(1, 'data.penalties')
            ->assertJsonPath('data.penalties.0.id', $own->id)
            ->assertJsonPath('data.summary.month', '2026-11')
            ->assertJsonPath('data.summary.count', 1)
            ->assertJsonPath('data.summary.total_amount', 50)
            ->assertJsonCount(3, 'data.rules')
            ->assertJsonPath('meta.pagination.total', 1);

        $this->assertStringContainsString('₹50 per order', $response->json('data.policy.0'));
        $this->assertStringContainsString('10% of the order value (min ₹50, max ₹200)', $response->json('data.policy.1'));
        $this->assertNotContains($foreign->id, array_column($response->json('data.penalties'), 'id'));
    }

    public function test_store_staff_cannot_see_penalties(): void
    {
        [, $vendor] = $this->makeVendor();
        $staff = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $staff->roles()->attach(Role::firstOrCreate(['slug' => 'dark_store_staff'], ['name' => 'Dark Store Staff'])->id);
        $vendor->staff()->attach($staff->id, ['role' => 'staff']);

        Sanctum::actingAs($staff, ['*']);

        $this->getJson('/api/v1/vendor/penalties')->assertForbidden();
    }

    // -----------------------------------------------------------------
    // Reports
    // -----------------------------------------------------------------

    public function test_reports_show_penalty_totals_by_reason_and_export_them(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $service = app(VendorPenaltyService::class);
        $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);
        $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);
        $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED', 1000), 'store_closed', null);

        Sanctum::actingAs($this->admin(), ['*']);

        $this->getJson('/api/v1/admin/reports?from=2026-11-01&to=2026-11-19')
            ->assertOk()
            ->assertJsonPath('data.penalties.total_count', 3)
            ->assertJsonPath('data.penalties.total_amount', 200)
            ->assertJsonPath('data.penalties.by_reason.0.count', 2)
            ->assertJsonPath('data.penalties.by_reason.0.amount', 100)
            ->assertJsonPath('data.penalties.by_reason.1.amount', 100);

        $this->getJson('/api/v1/admin/reports?from=2026-11-01&to=2026-11-19&service=ride')
            ->assertJsonPath('data.penalties.total_count', 0);

        $csv = $this->get('/api/v1/admin/reports/export?from=2026-11-01&to=2026-11-19&type=penalties')->assertOk()->streamedContent();
        $rows = array_map(str_getcsv(...), array_filter(explode("\n", trim(ltrim($csv, "\xEF\xBB\xBF")))));

        $this->assertSame('Penalty', $rows[0][0]);
        $this->assertSame(['TOTAL', '3', '200.00', '0', '0.00'], end($rows));
    }

    // -----------------------------------------------------------------
    // Abuse and robustness
    // -----------------------------------------------------------------

    public function test_free_text_only_counts_as_out_of_stock_when_it_is_about_stock(): void
    {
        $this->assertSame('out_of_stock', VendorPenaltyService::classifyReason(null, 'Item(s) out of stock'));
        $this->assertSame('out_of_stock', VendorPenaltyService::classifyReason(null, 'Item unavailable today'));
        $this->assertSame('store_closed', VendorPenaltyService::classifyReason(null, 'Closing soon'));
        $this->assertSame('other', VendorPenaltyService::classifyReason(null, 'Delivery partner unavailable'));
        $this->assertSame('other', VendorPenaltyService::classifyReason(null, 'Cannot deliver to this address'));
    }

    public function test_the_store_triggers_ignore_orders_cancelled_by_someone_else(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $service = app(VendorPenaltyService::class);

        $byCustomer = $this->makeOrder($vendor, $restaurant, 'CANCELLED');
        $byCustomer->forceFill(['cancelled_by_type' => 'customer'])->save();
        $byStore = $this->makeOrder($vendor, $restaurant, 'CANCELLED');
        $byStore->forceFill(['cancelled_by_type' => 'vendor'])->save();
        $stillPending = $this->makeOrder($vendor, $restaurant, 'PENDING');

        $this->assertNull($service->chargeForVendorCancellation($byCustomer->fresh(), 'out_of_stock', null));
        $this->assertNull($service->chargeForAcceptanceTimeout($byStore->fresh()));
        $this->assertNull($service->chargeForAcceptanceTimeout($stillPending));
        $this->assertSame(0, VendorPenalty::count());
    }

    public function test_an_admin_impersonating_the_store_is_not_charged_for_cancelling(): void
    {
        [$owner, $vendor, $restaurant] = $this->makeVendor();
        $order = $this->makeOrder($vendor, $restaurant, 'PENDING');
        $token = $owner->createToken('impersonation:1', ['impersonate'])->plainTextToken;

        $this->withToken($token)->putJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => 'cancelled',
            'reason' => 'Out of stock',
            'reason_code' => 'out_of_stock',
        ])->assertOk();

        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertSame(0, VendorPenalty::count());
    }

    public function test_a_failing_penalty_never_undoes_the_store_cancellation(): void
    {
        [$owner, $vendor, $restaurant] = $this->makeVendor();
        $order = $this->makeOrder($vendor, $restaurant, 'PENDING');

        $this->mock(VendorPenaltyService::class, fn ($mock) => $mock
            ->shouldReceive('chargeForVendorCancellation')->once()->andThrow(new \RuntimeException('penalty store down')));

        Sanctum::actingAs($owner, ['*']);

        $this->putJson("/api/v1/vendor/orders/{$order->id}/status", [
            'status' => 'cancelled',
            'reason' => 'Out of stock',
            'reason_code' => 'out_of_stock',
        ])->assertOk()->assertJsonPath('data.status', 'CANCELLED');

        $this->assertSame('CANCELLED', $order->fresh()->status);
    }

    public function test_a_waived_free_case_still_uses_the_monthly_allowance(): void
    {
        VendorPenaltyRule::where('reason', 'out_of_stock')->update(['free_per_month' => 1]);
        [, $vendor, $restaurant] = $this->makeVendor();
        $service = app(VendorPenaltyService::class);

        $free = $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);
        $service->waive($free, $this->admin(), 'Warning withdrawn');

        $next = $service->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);

        $this->assertFalse($next->is_grace);
        $this->assertSame('50.00', $next->amount);
    }

    public function test_new_delivery_earnings_recover_a_carried_forward_penalty_after_the_delivery_commits(): void
    {
        [, $vendor, $restaurant] = $this->makeVendor();
        $penalty = app(VendorPenaltyService::class)->chargeForVendorCancellation($this->makeOrder($vendor, $restaurant, 'CANCELLED'), 'out_of_stock', null);
        $this->assertSame('50.00', app(VendorPenaltyService::class)->outstandingAmount($penalty)->major());

        $delivered = $this->makeOrder($vendor, $restaurant, 'DELIVERED', 500);
        DB::transaction(fn () => app(CommissionService::class)->finalizeForOrder($delivered));

        $this->assertSame('0.00', app(VendorPenaltyService::class)->outstandingAmount($penalty)->major());
        $this->assertNotNull($penalty->fresh()->settlement_id);
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    /**
     * @return array{0: User, 1: Vendor, 2: Restaurant|null}
     */
    private function makeVendor(string $name = 'Spice Villa', string $type = 'restaurant', string $open = '09:00', string $close = '22:00'): array
    {
        $role = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $owner->roles()->attach($role->id);

        $vendor = Vendor::create([
            'user_id' => $owner->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type,
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
            'bank_account_name' => 'Owner',
            'bank_account_number' => '123456789012',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC',
        ]);

        $restaurant = $type === 'restaurant' ? Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'is_open' => true,
            'opening_hours' => array_map(fn (int $day) => ['day' => $day, 'open' => $open, 'close' => $close, 'closed' => false], range(0, 6)),
        ]) : null;

        return [$owner, $vendor, $restaurant];
    }

    private function makeOrder(Vendor $vendor, ?Restaurant $restaurant, string $status, float $subtotal = 200, string $type = 'food', int $placedMinutesAgo = 1): Order
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant?->id,
            'order_type' => $type,
            'status' => $status,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => $subtotal,
            'delivery_fee' => 30,
            'total_amount' => $subtotal + 30,
        ]);

        $order->forceFill(['created_at' => now()->subMinutes($placedMinutesAgo)])->save();

        return $order->fresh();
    }

    /**
     * Earnings the vendor is owed: an open settlement for the current period
     * with one order line, and the matching vendor wallet credit (what
     * CommissionService books when an order is delivered).
     */
    private function fund(Vendor $vendor, float $amount): Settlement
    {
        $period = SettlementCycle::periodFor(now());
        $source = random_int(100000, 999999);

        $settlement = Settlement::create([
            'settlement_number' => 'STL_TEST_'.Str::upper(Str::random(8)),
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'status' => 'processing',
            'period_type' => $period['type'],
            'period_start' => $period['start']->toDateString(),
            'period_end' => $period['end']->toDateString(),
            'gross_earnings' => 0,
            'total_commission' => 0,
            'net_payable' => 0,
        ]);

        SettlementItem::create([
            'settlement_id' => $settlement->id,
            'source_type' => 'order',
            'source_id' => $source,
            'amount' => $amount,
            'direction' => 'credit',
            'description' => 'Net payout for test order',
            'meta' => ['gross' => $amount, 'commission' => 0, 'net' => $amount],
        ]);

        $settlement->recalculateTotals();

        app(WalletService::class)->credit($vendor->user, 'vendor', $amount, 'SETTLEMENT', 'order', $source, 'Test earnings', 'test-earning:'.$source);

        return $settlement->fresh();
    }

    private function payout(Vendor $vendor, float $amount): Payout
    {
        return Payout::create([
            'payout_number' => 'WD_TEST_'.Str::upper(Str::random(6)),
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'amount' => $amount,
            'currency' => 'INR',
            'status' => 'PENDING',
            'mode' => 'bank_transfer',
            'idempotency_key' => 'test-'.Str::random(10),
        ]);
    }

    private function walletBalance(Vendor $vendor): string
    {
        return Money::fromMajor((string) (Wallet::where('user_id', $vendor->user_id)->where('wallet_type', 'vendor')->value('balance') ?? 0))->major();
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
