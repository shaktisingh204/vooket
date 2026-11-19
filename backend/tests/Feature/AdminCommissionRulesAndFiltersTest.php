<?php

namespace Tests\Feature;

use App\Models\CommissionRule;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminCommissionRulesAndFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $this->admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true, 'name' => 'Asha Admin']);
        $this->admin->roles()->attach($role->id);
        Sanctum::actingAs($this->admin, ['*']);
    }

    private function vendor(string $type): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor']);

        return Vendor::create([
            'user_id' => $user->id, 'business_name' => 'V '.Str::random(4), 'owner_name' => 'O',
            'phone' => '98'.random_int(10000000, 99999999), 'vendor_type' => $type, 'status' => 'approved', 'is_active' => true,
        ]);
    }

    private function order(Vendor $vendor, string $type = 'food', float $subtotal = 1000): Order
    {
        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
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

    public function test_admin_creates_a_vendor_scoped_rule_that_the_commission_engine_applies(): void
    {
        $vendor = $this->vendor('restaurant');

        $this->postJson('/api/v1/admin/commission-rules', [
            'name' => 'Launch offer',
            'service' => 'food',
            'type' => 'percentage',
            'percentage_rate' => 5,
            'max_amount' => 30,
            'vendor_id' => $vendor->id,
            'priority' => 10,
        ])->assertCreated()
            ->assertJsonPath('data.vendor.id', $vendor->id)
            ->assertJsonPath('data.is_live', true);

        $result = app(CommissionService::class)->calculateForOrder($this->order($vendor));

        $this->assertSame('rule', $result['source']);
        $this->assertSame(30.0, $result['commission_amount']);
    }

    public function test_rule_validation_refuses_incomplete_or_mismatched_rules(): void
    {
        $grocer = $this->vendor('grocery');

        $this->postJson('/api/v1/admin/commission-rules', ['name' => 'X', 'service' => 'food', 'type' => 'percentage'])
            ->assertStatus(422)->assertJsonValidationErrors('percentage_rate', 'errors');

        $this->postJson('/api/v1/admin/commission-rules', [
            'name' => 'X', 'service' => 'food', 'type' => 'fixed', 'fixed_amount' => 10, 'vendor_id' => $grocer->id,
        ])->assertStatus(422)->assertJsonValidationErrors('vendor_id', 'errors');

        $this->postJson('/api/v1/admin/commission-rules', [
            'name' => 'X', 'service' => 'grocery', 'type' => 'percentage', 'percentage_rate' => 150,
        ])->assertStatus(422)->assertJsonValidationErrors('percentage_rate', 'errors');

        $this->postJson('/api/v1/admin/commission-rules', [
            'name' => 'X', 'service' => 'grocery', 'type' => 'percentage', 'percentage_rate' => 5,
            'effective_from' => '2026-12-10', 'effective_to' => '2026-12-01',
        ])->assertStatus(422)->assertJsonValidationErrors('effective_to', 'errors');

        $this->assertSame(0, CommissionRule::count());
    }

    public function test_admin_updates_disables_and_deletes_a_rule(): void
    {
        $id = $this->postJson('/api/v1/admin/commission-rules', [
            'name' => 'Grocery flat', 'service' => 'grocery', 'type' => 'percentage', 'percentage_rate' => 8,
        ])->assertCreated()->json('data.id');

        $this->putJson("/api/v1/admin/commission-rules/{$id}", ['type' => 'fixed', 'fixed_amount' => 15, 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.type', 'fixed')
            ->assertJsonPath('data.percentage_rate', null)
            ->assertJsonPath('data.is_live', false);

        $this->getJson('/api/v1/admin/commission-rules?service=grocery')->assertOk()->assertJsonCount(1, 'data');

        $this->deleteJson("/api/v1/admin/commission-rules/{$id}")->assertOk();
        $this->assertDatabaseMissing('commission_rules', ['id' => $id]);
    }

    public function test_commission_rules_need_the_commissions_permission(): void
    {
        $role = Role::updateOrCreate(['slug' => 'support_admin'], ['name' => 'Support Admin', 'is_system' => true]);
        $role->permissions()->sync([Permission::firstOrCreate(['slug' => 'orders.view'], ['name' => 'orders.view', 'module' => 'orders'])->id]);
        $support = User::factory()->create(['user_type' => 'admin']);
        $support->roles()->sync([$role->id]);
        Sanctum::actingAs($support, ['*']);

        $this->postJson('/api/v1/admin/commission-rules', [
            'name' => 'Sneaky 0%', 'service' => 'food', 'type' => 'percentage', 'percentage_rate' => 0,
        ])->assertForbidden();

        $role->permissions()->attach(Permission::firstOrCreate(['slug' => 'commissions.create'], ['name' => 'commissions.create', 'module' => 'commissions'])->id);

        $this->postJson('/api/v1/admin/commission-rules', [
            'name' => 'Allowed', 'service' => 'food', 'type' => 'percentage', 'percentage_rate' => 4,
        ])->assertCreated();
    }

    public function test_order_detail_includes_a_chronological_status_timeline(): void
    {
        $order = $this->order($this->vendor('restaurant'));
        OrderStatusHistory::create(['order_id' => $order->id, 'status' => 'DELIVERED', 'old_status' => 'OUT_FOR_DELIVERY', 'new_status' => 'DELIVERED', 'changed_at' => now(), 'changed_by_type' => 'delivery_partner']);
        OrderStatusHistory::create(['order_id' => $order->id, 'status' => 'PLACED', 'new_status' => 'PLACED', 'changed_at' => now()->subHour(), 'changed_by_type' => 'customer']);
        OrderStatusHistory::create(['order_id' => $order->id, 'status' => 'ACCEPTED', 'old_status' => 'PLACED', 'new_status' => 'ACCEPTED', 'changed_at' => now()->subMinutes(50), 'changed_by' => $this->admin->id, 'changed_by_type' => 'admin', 'notes' => 'Forced']);

        $timeline = $this->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()->json('data.status_history');

        $this->assertSame(['PLACED', 'ACCEPTED', 'DELIVERED'], array_column($timeline, 'status'));
        $this->assertSame('Asha Admin', $timeline[1]['changed_by_name']);
        $this->assertSame('Forced', $timeline[1]['notes']);
    }

    public function test_orders_filter_by_date_range(): void
    {
        $vendor = $this->vendor('restaurant');
        $old = $this->order($vendor);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();
        $recent = $this->order($vendor);

        $ids = array_column($this->getJson('/api/v1/admin/orders?from='.now()->subDay()->toDateString().'&to='.now()->toDateString())->assertOk()->json('data'), 'id');

        $this->assertSame([$recent->id], $ids);
    }

    public function test_payments_filter_by_service_method_and_date(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $food = $this->order($this->vendor('restaurant'));
        $grocery = $this->order($this->vendor('grocery'), 'grocery');
        $make = fn (string $type, int $id, string $method = 'upi') => Payment::create([
            'payment_number' => 'PAY_'.Str::upper(Str::random(10)), 'user_id' => $customer->id,
            'payable_type' => $type, 'payable_id' => $id, 'amount' => 100, 'currency' => 'INR',
            'method' => $method, 'gateway' => 'razorpay', 'status' => 'SUCCESS',
        ]);

        $foodPayment = $make(Order::class, $food->id);
        $groceryPayment = $make(Order::class, $grocery->id, 'card');
        $ridePayment = $make(Ride::class, 999);
        $oldPayment = $make(Order::class, $food->id);
        $oldPayment->forceFill(['created_at' => now()->subDays(30)])->save();

        $foodRows = $this->getJson('/api/v1/admin/payments?service=food&from='.now()->subDay()->toDateString())->assertOk()->json('data');
        $this->assertSame([$foodPayment->payment_number], array_column($foodRows, 'payment_number'));
        $this->assertSame('food', $foodRows[0]['service']);

        $this->assertSame([$groceryPayment->payment_number], array_column($this->getJson('/api/v1/admin/payments?method=card')->json('data'), 'payment_number'));
        $this->assertSame([$ridePayment->payment_number], array_column($this->getJson('/api/v1/admin/payments?service=ride')->json('data'), 'payment_number'));

        // An unknown service is ignored rather than leaking an error or an empty ledger.
        $this->assertCount(4, $this->getJson('/api/v1/admin/payments?service=bogus')->json('data'));
    }
}
