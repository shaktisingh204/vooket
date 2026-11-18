<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Refund;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class AdminRefundApprovalGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_processing_a_refund_needs_the_refund_permission_not_create_or_update(): void
    {
        $refund = $this->makeRefund('APPROVED');
        $this->mockGatewayNeverCalled();

        Sanctum::actingAs($this->makeFinanceAdmin(['transactions.view', 'transactions.create', 'transactions.update']), ['*']);

        $this->postJson("/api/v1/admin/refunds/{$refund->id}/process")->assertForbidden();
        $this->assertSame('APPROVED', $refund->fresh()->status);
    }

    public function test_a_requested_refund_cannot_be_processed_before_approval(): void
    {
        $refund = $this->makeRefund('REQUESTED');
        $this->mockGatewayNeverCalled();

        Sanctum::actingAs($this->makeFinanceAdmin(['transactions.refund']), ['*']);

        $this->postJson("/api/v1/admin/refunds/{$refund->id}/process")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only an approved refund can be processed.');
        $this->assertSame('REQUESTED', $refund->fresh()->status);
    }

    private function mockGatewayNeverCalled(): void
    {
        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('refund');
        });
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeFinanceAdmin(array $slugs): User
    {
        $role = Role::updateOrCreate(['slug' => 'finance_admin'], ['name' => 'Finance Admin', 'is_system' => true]);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => explode('.', $slug)[0]],
        )->id));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    private function makeRefund(string $status): Refund
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $order = Order::create([
            'order_number' => 'ORD_GATE_'.$status,
            'user_id' => $customer->id,
            'order_type' => 'food',
            'status' => 'CANCELLED',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 40,
            'total_amount' => 240,
        ]);
        $payment = Payment::create([
            'payment_number' => 'PAY_GATE_'.$status,
            'user_id' => $customer->id,
            'payable_type' => Order::class,
            'payable_id' => $order->id,
            'amount' => 240,
            'amount_paise' => 24000,
            'currency' => 'INR',
            'method' => 'card',
            'gateway' => 'razorpay',
            'provider_payment_id' => 'pay_gate_'.$status,
            'status' => 'SUCCESS',
            'paid_at' => now(),
            'idempotency_key' => 'PG_GATE_'.$status,
        ]);

        return Refund::create([
            'refund_number' => 'RF_GATE_'.$status,
            'payment_id' => $payment->id,
            'user_id' => $customer->id,
            'refundable_type' => Order::class,
            'refundable_id' => $order->id,
            'amount' => 240,
            'currency' => 'INR',
            'reason' => 'Order cancelled',
            'status' => $status,
            'idempotency_key' => 'RF_GATE_'.$status,
            'meta' => ['destination' => 'original_payment'],
        ]);
    }
}
