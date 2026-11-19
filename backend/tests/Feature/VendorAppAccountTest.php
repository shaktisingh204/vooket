<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Product;
use App\Models\Role;
use App\Models\Settlement;
use App\Models\SettlementItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Vendor mobile app account area: payout bank details, settlement drill-down,
 * low-stock reporting and the dashboard's preparation-stage counts.
 */
class VendorAppAccountTest extends TestCase
{
    use RefreshDatabase;

    // -----------------------------------------------------------------
    // PUT /vendor/profile/bank
    // -----------------------------------------------------------------

    public function test_owner_saves_bank_details_normalised(): void
    {
        $vendor = $this->vendor();
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile/bank', [
            'bank_account_name' => ' Test Owner ',
            'bank_account_number' => '1234 5678 9012',
            'bank_account_number_confirmation' => '123456789012',
            'bank_ifsc' => 'hdfc0001234',
            'bank_name' => 'HDFC Bank',
        ])
            ->assertOk()
            ->assertJsonPath('data.bank_account_number', '123456789012')
            ->assertJsonPath('data.bank_ifsc', 'HDFC0001234')
            ->assertJsonPath('data.bank_account_name', 'Test Owner');

        $vendor->refresh();
        $this->assertSame('123456789012', $vendor->bank_account_number);
        $this->assertSame('HDFC0001234', $vendor->bank_ifsc);
    }

    public function test_bank_details_reject_bad_ifsc_and_mismatched_account_numbers(): void
    {
        $vendor = $this->vendor(['bank_account_number' => '111122223333', 'bank_ifsc' => 'SBIN0001111']);
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile/bank', [
            'bank_account_name' => 'Test Owner',
            'bank_account_number' => '123456789012',
            'bank_account_number_confirmation' => '123456789099',
            'bank_ifsc' => 'HDFC123',
            'bank_name' => 'HDFC Bank',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['bank_ifsc', 'bank_account_number']);

        $this->putJson('/api/v1/vendor/profile/bank', [
            'bank_account_name' => 'Test Owner',
            'bank_account_number' => '12AB',
            'bank_account_number_confirmation' => '12AB',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
        ])->assertUnprocessable()->assertJsonValidationErrors(['bank_account_number']);

        $vendor->refresh();
        $this->assertSame('111122223333', $vendor->bank_account_number);
        $this->assertSame('SBIN0001111', $vendor->bank_ifsc);
    }

    public function test_store_staff_cannot_change_bank_details_or_read_settlements(): void
    {
        $vendor = $this->vendor(['bank_account_number' => '111122223333']);
        $settlement = $this->settlement($vendor);
        $staff = $this->staffFor($vendor);
        Sanctum::actingAs($staff, ['*']);

        $this->putJson('/api/v1/vendor/profile/bank', [
            'bank_account_name' => 'Staff',
            'bank_account_number' => '999988887777',
            'bank_account_number_confirmation' => '999988887777',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
        ])->assertForbidden();

        $this->getJson("/api/v1/vendor/settlements/{$settlement->id}")->assertForbidden();
        $this->assertSame('111122223333', $vendor->fresh()->bank_account_number);
    }

    // -----------------------------------------------------------------
    // GET /vendor/settlements/{id}
    // -----------------------------------------------------------------

    public function test_owner_sees_settlement_items_and_paying_payout(): void
    {
        $vendor = $this->vendor();
        $payout = Payout::create([
            'payout_number' => 'PO_'.Str::upper(Str::random(8)),
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'amount' => 450,
            'currency' => 'INR',
            'status' => 'paid',
            'provider_reference' => 'UTR123456',
        ]);
        $settlement = $this->settlement($vendor, ['status' => 'paid', 'payout_id' => $payout->id, 'paid_at' => now()]);
        SettlementItem::create([
            'settlement_id' => $settlement->id,
            'source_type' => 'order',
            'source_id' => 1,
            'amount' => 450,
            'direction' => 'credit',
            'description' => 'Order #ORD1',
        ]);
        Sanctum::actingAs($vendor->user, ['*']);

        $this->getJson("/api/v1/vendor/settlements/{$settlement->id}")
            ->assertOk()
            ->assertJsonPath('data.settlement_number', $settlement->settlement_number)
            ->assertJsonPath('data.settlement_items_count', 1)
            ->assertJsonPath('data.settlement_items.0.description', 'Order #ORD1')
            ->assertJsonPath('data.payout.provider_reference', 'UTR123456');
    }

    public function test_vendor_cannot_open_another_vendors_settlement(): void
    {
        $vendor = $this->vendor();
        $other = $this->vendor();
        $foreign = $this->settlement($other);
        Sanctum::actingAs($vendor->user, ['*']);

        $this->getJson("/api/v1/vendor/settlements/{$foreign->id}")->assertNotFound();
    }

    // -----------------------------------------------------------------
    // Low stock + dashboard counts
    // -----------------------------------------------------------------

    public function test_low_stock_filter_and_dashboard_count(): void
    {
        $vendor = $this->vendor(['vendor_type' => 'grocery']);
        $low = $this->product($vendor, 'Low Milk', quantity: 4, threshold: 5);
        $this->product($vendor, 'Plenty Rice', quantity: 50, threshold: 5);
        $this->product($vendor, 'Reserved Eggs', quantity: 10, threshold: 5, reserved: 6);
        $this->product($vendor, 'Untracked Bread', quantity: 1, threshold: 5, tracked: false);
        $sold = $this->product($vendor, 'Gone Butter', quantity: 0, threshold: 5);
        $sold->update(['in_stock' => false]);
        Sanctum::actingAs($vendor->user, ['*']);

        $names = collect($this->getJson('/api/v1/vendor/products?stock=low')->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['Low Milk', 'Reserved Eggs'], $names);

        $this->getJson('/api/v1/vendor/products?stock=out')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Gone Butter');

        $this->getJson('/api/v1/vendor/dashboard?days=1')
            ->assertOk()
            ->assertJsonPath('data.counts.low_stock', 2)
            ->assertJsonPath('data.counts.out_of_stock', 1);

        $this->assertNotNull($low->inventory);
    }

    public function test_dashboard_counts_picking_and_packing_including_partner_held_orders(): void
    {
        $vendor = $this->vendor(['vendor_type' => 'grocery']);
        $this->order($vendor, 'ACCEPTED');
        $this->order($vendor, 'PICKING');
        $this->order($vendor, 'PACKING');
        $this->order($vendor, 'PACKED');
        $this->order($vendor, 'READY');
        // Partner already assigned: the stage comes from the step timestamps.
        $this->order($vendor, 'PARTNER_ASSIGNED', ['picking_at' => now()]);
        $this->order($vendor, 'PARTNER_ASSIGNED', ['picking_at' => now(), 'packing_at' => now()]);
        $this->order($vendor, 'PARTNER_ASSIGNED', ['picking_at' => now(), 'packed_at' => now(), 'ready_at' => now()]);
        $this->order($vendor, 'OUT_FOR_DELIVERY');
        $this->order($vendor, 'PLACED');
        $this->order($vendor, 'DELIVERED');
        Sanctum::actingAs($vendor->user, ['*']);

        $this->getJson('/api/v1/vendor/dashboard?days=1')
            ->assertOk()
            ->assertJsonPath('data.counts.pending_orders', 1)
            ->assertJsonPath('data.counts.to_start_orders', 1)
            ->assertJsonPath('data.counts.picking_orders', 2)
            ->assertJsonPath('data.counts.packing_orders', 3)
            ->assertJsonPath('data.counts.in_preparation', 6)
            ->assertJsonPath('data.counts.ready_orders', 2)
            ->assertJsonPath('data.counts.active_orders', 9);
    }

    public function test_dashboard_withholds_revenue_from_store_staff(): void
    {
        $vendor = $this->vendor(['vendor_type' => 'grocery', 'is_dark_store' => true, 'commission_rate' => 12]);
        $this->order($vendor, 'DELIVERED');
        $this->order($vendor, 'PICKING');

        Sanctum::actingAs($vendor->user, ['*']);
        $owner = $this->getJson('/api/v1/vendor/dashboard?days=1')->assertOk();
        $owner->assertJsonPath('data.counts.can_view_earnings', true);
        $this->assertGreaterThan(0, $owner->json('data.counts.total_revenue'));

        Sanctum::actingAs($this->staffFor($vendor), ['*']);
        $this->getJson('/api/v1/vendor/dashboard?days=1')
            ->assertOk()
            ->assertJsonPath('data.counts.can_view_earnings', false)
            ->assertJsonPath('data.counts.today_revenue', null)
            ->assertJsonPath('data.counts.total_revenue', null)
            ->assertJsonPath('data.counts.vendor.commission_rate', null)
            ->assertJsonPath('data.revenue_series.0.revenue', null)
            ->assertJsonPath('data.recent_orders.0.net_vendor_payout', null)
            // Operational counts stay visible to staff.
            ->assertJsonPath('data.counts.picking_orders', 1);
    }

    // -----------------------------------------------------------------
    // PUT /vendor/profile (store location from the app's map picker)
    // -----------------------------------------------------------------

    public function test_store_address_and_pin_are_copied_to_the_outlet(): void
    {
        $vendor = $this->vendor(['address' => 'Old street']);
        $outlet = $vendor->ensureOutlet();
        Sanctum::actingAs($vendor->user, ['*']);

        $this->putJson('/api/v1/vendor/profile', [
            'address' => 'Shop 4, MG Road, Bengaluru',
            'latitude' => 12.9756,
            'longitude' => 77.6066,
        ])->assertOk()->assertJsonPath('data.address', 'Shop 4, MG Road, Bengaluru');

        $outlet->refresh();
        $this->assertSame('Shop 4, MG Road, Bengaluru', $outlet->address);
        $this->assertEqualsWithDelta(12.9756, (float) $outlet->latitude, 0.00001);
        $this->assertEqualsWithDelta(77.6066, (float) $outlet->longitude, 0.00001);
    }

    public function test_store_staff_cannot_move_the_store(): void
    {
        $vendor = $this->vendor(['address' => 'Old street', 'vendor_type' => 'grocery', 'is_dark_store' => true]);
        $outlet = $vendor->ensureOutlet();
        Sanctum::actingAs($this->staffFor($vendor), ['*']);

        $this->putJson('/api/v1/vendor/profile', ['address' => 'Elsewhere', 'latitude' => 1, 'longitude' => 1])->assertForbidden();

        $this->assertSame('Old street', $vendor->fresh()->address);
        $this->assertSame('Old street', $outlet->fresh()->address);
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function vendor(array $overrides = []): Vendor
    {
        $role = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach($role->id);

        return Vendor::create(array_merge([
            'user_id' => $user->id,
            'vendor_type' => 'restaurant',
            'business_name' => 'Test Kitchen '.Str::random(4),
            'owner_name' => 'Test Owner',
            'phone' => '90000'.random_int(10000, 99999),
            'status' => 'approved',
            'is_active' => true,
        ], $overrides));
    }

    private function staffFor(Vendor $vendor): User
    {
        $role = Role::firstOrCreate(['slug' => 'dark_store_staff'], ['name' => 'Dark Store Staff']);
        $staff = User::factory()->create(['user_type' => 'dark_store_staff', 'is_active' => true]);
        $staff->roles()->attach($role->id);
        $staff->staffVendors()->attach($vendor->id, ['role' => 'staff']);

        return $staff;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function settlement(Vendor $vendor, array $overrides = []): Settlement
    {
        return Settlement::create(array_merge([
            'settlement_number' => 'STL_'.Str::upper(Str::random(8)),
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'gross_earnings' => 500,
            'total_commission' => 50,
            'net_payable' => 450,
            'status' => 'processing',
            'period_start' => now()->startOfDay(),
            'period_end' => now()->endOfDay(),
            'period_type' => 'daily',
        ], $overrides));
    }

    private function product(Vendor $vendor, string $name, int $quantity, int $threshold, int $reserved = 0, bool $tracked = true): Product
    {
        $category = Category::factory()->create(['type' => 'grocery']);
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'category_id' => $category->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.uniqid(),
            'sku' => 'SKU_'.uniqid(),
            'price' => 100,
            'type' => 'grocery',
            'is_active' => true,
            'is_available' => true,
        ]);
        Inventory::create([
            'vendor_id' => $vendor->id,
            'product_id' => $product->id,
            'quantity' => $quantity,
            'reserved_quantity' => $reserved,
            'low_stock_threshold' => $threshold,
            'track_inventory' => $tracked,
        ]);

        return $product;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(Vendor $vendor, string $status, array $overrides = []): Order
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        return Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'grocery',
            'status' => $status,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ], $overrides));
    }
}
