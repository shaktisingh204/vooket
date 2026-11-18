<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class RefundGatewayFailureMessageTest extends TestCase
{
    use RefreshDatabase;

    private const RAW_GATEWAY_ERROR = 'cURL error 7: Failed to connect to api.razorpay.com; rzp_live_SecretKey rejected by 10.0.0.12';

    public function test_admin_refund_processing_hides_raw_gateway_errors_but_reports_them(): void
    {
        Exceptions::fake();

        $customer = User::factory()->create(['user_type' => 'customer']);
        $order = Order::create([
            'order_number' => 'ORD_REFUNDFAIL',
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
            'payment_number' => 'PAY_REFUNDFAIL',
            'user_id' => $customer->id,
            'payable_type' => Order::class,
            'payable_id' => $order->id,
            'amount' => 240,
            'amount_paise' => 24000,
            'currency' => 'INR',
            'method' => 'card',
            'gateway' => 'razorpay',
            'provider_payment_id' => 'pay_test_123',
            'status' => 'SUCCESS',
            'paid_at' => now(),
            'idempotency_key' => 'PG_REFUNDFAIL',
        ]);
        $refund = Refund::create([
            'refund_number' => 'RF_REFUNDFAIL',
            'payment_id' => $payment->id,
            'user_id' => $customer->id,
            'refundable_type' => Order::class,
            'refundable_id' => $order->id,
            'amount' => 240,
            'currency' => 'INR',
            'reason' => 'Order cancelled',
            'status' => 'APPROVED',
            'idempotency_key' => 'RF_REFUNDFAIL',
            'meta' => ['destination' => 'original_payment'],
        ]);

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('refund')->andThrow(new RuntimeException(self::RAW_GATEWAY_ERROR));
        });

        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id]);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson("/api/v1/admin/refunds/{$refund->id}/process");

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Refund processing failed at the payment gateway.');
        $this->assertStringNotContainsString('rzp_live_SecretKey', $response->getContent());
        $this->assertStringNotContainsString('cURL error', $response->getContent());
        $this->assertStringNotContainsString('10.0.0.12', $response->getContent());

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === self::RAW_GATEWAY_ERROR);
        $this->assertNotSame('COMPLETED', $refund->fresh()->status);
    }
}
