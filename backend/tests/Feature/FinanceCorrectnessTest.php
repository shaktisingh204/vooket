<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\CommissionRule;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Order;
use App\Models\Role;
use App\Models\Settlement;
use App\Models\SettlementItem;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Services\CommissionService;
use App\Services\JournalService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class FinanceCorrectnessTest extends TestCase
{
    use RefreshDatabase;

    public function test_commission_cap_limits_the_commission_and_the_vendor_keeps_the_rest(): void
    {
        CommissionRule::create([
            'name' => 'Food 10% capped at 50',
            'service' => 'food',
            'applicable_to' => 'vendor',
            'type' => 'percentage',
            'percentage_rate' => 10,
            'max_amount' => 50,
            'is_active' => true,
            'priority' => 1,
        ]);

        $order = $this->makeOrder($this->makeVendor('restaurant'), subtotal: 1000);

        $result = app(CommissionService::class)->calculateForOrder($order);

        $this->assertSame(50.0, $result['commission_amount']);
        $this->assertSame(1000.0, $result['gross_amount']);
        $this->assertSame(950.0, $result['net_amount']);
    }

    public function test_uncapped_commission_is_unchanged_below_the_cap(): void
    {
        CommissionRule::create([
            'name' => 'Food 10% capped at 500',
            'service' => 'food',
            'applicable_to' => 'vendor',
            'type' => 'percentage',
            'percentage_rate' => 10,
            'max_amount' => 500,
            'is_active' => true,
            'priority' => 1,
        ]);

        $result = app(CommissionService::class)->calculateForOrder($this->makeOrder($this->makeVendor('restaurant'), subtotal: 1000));

        $this->assertSame(100.0, $result['commission_amount']);
        $this->assertSame(900.0, $result['net_amount']);
    }

    public function test_settlement_recompute_keeps_refund_debits(): void
    {
        $this->setCommission('food', 10);
        $vendor = $this->makeVendor('restaurant', commissionRate: null);
        $service = app(CommissionService::class);

        $first = $this->makeOrder($vendor, subtotal: 1000);
        $service->finalizeForOrder($first);

        $settlement = Settlement::where('vendor_id', $vendor->id)->firstOrFail();
        $this->assertSame(900.0, (float) $settlement->net_payable);

        SettlementItem::create([
            'settlement_id' => $settlement->id,
            'source_type' => 'refund',
            'source_id' => $first->id,
            'amount' => 300,
            'direction' => 'debit',
            'description' => 'Refund reversal',
            'meta' => ['order_id' => $first->id],
        ]);

        $second = $this->makeOrder($vendor, subtotal: 500);
        $service->finalizeForOrder($second);

        $settlement->refresh();
        $this->assertSame(900.0 + 450.0 - 300.0, (float) $settlement->net_payable);
        $this->assertSame(300.0, (float) $settlement->total_refunds);
        $this->assertSame(150.0, (float) $settlement->total_commission);
    }

    public function test_grocery_vendor_approved_without_a_rate_uses_the_configured_default(): void
    {
        $this->setCommission('grocery', 7);
        $vendor = $this->makeVendor('grocery', commissionRate: null, status: 'pending');
        $this->seedKyc($vendor);

        $this->actingAsAdmin();
        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", ['action' => 'approve'])->assertOk();

        $this->assertNull($vendor->fresh()->commission_rate);

        $order = $this->makeOrder($vendor->fresh(), subtotal: 1000, type: 'grocery');
        $result = app(CommissionService::class)->calculateForOrder($order);

        $this->assertSame('app_settings', $result['source']);
        $this->assertSame(70.0, $result['commission_amount']);

        // The default is read when the order settles, not frozen at approval.
        $this->setCommission('grocery', 9);
        $this->assertSame(90.0, app(CommissionService::class)->calculateForOrder($order)['commission_amount']);
    }

    public function test_restaurant_approval_still_requires_a_commission_rate(): void
    {
        $vendor = $this->makeVendor('restaurant', commissionRate: null, status: 'pending');
        $this->seedKyc($vendor);

        $this->actingAsAdmin();
        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", ['action' => 'approve'])->assertStatus(422);

        $this->assertSame('pending', $vendor->fresh()->status);
    }

    public function test_journal_idempotency_key_is_unique_at_the_database_level(): void
    {
        $entry = $this->postEntry('dup-key');

        $this->assertSame($entry->id, $this->postEntry('dup-key')->id);

        $this->expectException(UniqueConstraintViolationException::class);
        JournalEntry::create([
            'entry_number' => 'JE_'.Str::uuid(),
            'source_type' => 'Test',
            'source_id' => 1,
            'entry_type' => 'test',
            'total_debit' => 1,
            'total_credit' => 1,
            'idempotency_key' => 'dup-key',
            'posted_at' => now(),
        ]);
    }

    public function test_journal_entries_and_lines_are_immutable(): void
    {
        $entry = $this->postEntry('immutable');
        $line = $entry->lines->first();

        $this->assertThrows(fn () => $entry->update(['description' => 'edited']), LogicException::class);
        $this->assertThrows(fn () => $entry->delete(), LogicException::class);
        $this->assertThrows(fn () => $line->update(['amount' => 1]), LogicException::class);
        $this->assertThrows(fn () => $line->delete(), LogicException::class);

        $this->assertSame('10.00', (string) JournalLine::find($line->id)->amount);
        $this->assertNotNull(JournalEntry::find($entry->id));
    }

    public function test_journal_corrections_are_reversing_entries_posted_once(): void
    {
        $journal = app(JournalService::class);
        $entry = $this->postEntry('to-reverse');

        $reversal = $journal->reverseEntry($entry, 'Posted in error');
        $again = $journal->reverseEntry($entry->fresh());

        $this->assertSame($reversal->id, $again->id);
        $this->assertSame('test_entry_reversal', $reversal->entry_type);
        $this->assertSame('credit', $reversal->lines->firstWhere('account', 'payment_clearing')->direction);
        $this->assertTrue($journal->balance('payment_clearing')->isZero());
    }

    public function test_cancelling_an_order_releases_its_coupon_usage_once(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $coupon = Coupon::create([
            'code' => 'ONCE50',
            'name' => 'Once',
            'type' => 'fixed',
            'value' => 50,
            'usage_limit' => 1,
            'per_user_limit' => 1,
            'is_active' => true,
            'total_uses' => 1,
        ]);
        $order = $this->makeOrder($this->makeVendor('restaurant'), subtotal: 500, userId: $customer->id);
        $usage = CouponUsage::create([
            'coupon_id' => $coupon->id,
            'user_id' => $customer->id,
            'order_id' => $order->id,
            'discount_amount' => 50,
            'status' => 'applied',
        ]);

        $order->update(['status' => 'CANCELLED']);
        $order->update(['payment_status' => 'REFUNDED']);

        $this->assertSame('reversed', $usage->fresh()->status);
        $this->assertSame(0, (int) $coupon->fresh()->total_uses);
    }

    public function test_full_refund_releases_coupon_but_status_edits_do_not(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $coupon = Coupon::create([
            'code' => 'KEEP50',
            'name' => 'Keep',
            'type' => 'fixed',
            'value' => 50,
            'is_active' => true,
            'total_uses' => 1,
        ]);
        $order = $this->makeOrder($this->makeVendor('restaurant'), subtotal: 500, userId: $customer->id);
        $usage = CouponUsage::create([
            'coupon_id' => $coupon->id,
            'user_id' => $customer->id,
            'order_id' => $order->id,
            'discount_amount' => 50,
            'status' => 'applied',
        ]);

        $order->update(['status' => 'PREPARING', 'payment_status' => 'PARTIALLY_REFUNDED']);
        $this->assertSame('applied', $usage->fresh()->status);
        $this->assertSame(1, (int) $coupon->fresh()->total_uses);

        $order->update(['payment_status' => 'REFUNDED']);
        $this->assertSame('reversed', $usage->fresh()->status);
        $this->assertSame(0, (int) $coupon->fresh()->total_uses);
    }

    private function postEntry(string $key): JournalEntry
    {
        return app(JournalService::class)->post(
            sourceType: 'Test',
            sourceId: 1,
            entryType: 'test_entry',
            lines: [
                ['account' => 'payment_clearing', 'direction' => 'debit', 'amount' => '10.00'],
                ['account' => 'order_revenue_clearing', 'direction' => 'credit', 'amount' => '10.00'],
            ],
            idempotencyKey: $key,
        );
    }

    private function setCommission(string $service, float $rate): void
    {
        AppSetting::updateOrCreate(
            ['group' => 'commission', 'key' => $service.'_commission'],
            ['value' => (string) $rate, 'label' => ucfirst($service).' commission', 'type' => 'number']
        );
    }

    private function actingAsAdmin(): void
    {
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id]);
        Sanctum::actingAs($admin, ['*']);
    }

    private function makeVendor(string $type, ?float $commissionRate = null, string $status = 'approved'): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);

        return Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Vendor '.Str::random(5),
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type,
            'status' => $status,
            'is_active' => $status === 'approved',
            'commission_rate' => $commissionRate,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);
    }

    private function seedKyc(Vendor $vendor): void
    {
        $types = $vendor->vendor_type === 'restaurant' ? ['pan_card', 'fssai_license'] : ['pan_card'];
        foreach ($types as $type) {
            VendorDocument::create([
                'vendor_id' => $vendor->id,
                'type' => $type,
                'file_path' => "vendor-documents/{$vendor->id}/{$type}.pdf",
                'filename' => "{$type}.pdf",
                'status' => 'pending',
            ]);
        }
    }

    private function makeOrder(Vendor $vendor, float $subtotal, string $type = 'food', ?int $userId = null): Order
    {
        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $userId ?? User::factory()->create(['user_type' => 'customer'])->id,
            'vendor_id' => $vendor->id,
            'order_type' => $type,
            'status' => 'DELIVERED',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => $subtotal,
            'total_amount' => $subtotal,
            'delivered_at' => now(),
        ]);
    }
}
