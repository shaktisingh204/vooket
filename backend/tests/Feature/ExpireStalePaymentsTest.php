<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * `payments:expire-stale`: abandoned INITIATED checkouts are failed only when
 * nothing can have been paid on them, and a late capture still settles.
 */
class ExpireStalePaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_old_initiated_checkouts_the_gateway_has_no_payment_for_are_failed(): void
    {
        $user = User::factory()->create(['user_type' => 'customer']);

        $neverSent = $this->checkout($user, null);
        $noAttempt = $this->checkout($user, 'order_no_attempt');
        $gatewayFailed = $this->checkout($user, 'order_failed');
        $attempted = $this->checkout($user, 'order_attempted');
        $captured = $this->checkout($user, 'order_captured');
        $pending = $this->checkout($user, 'order_pending_status', 'PENDING');

        $this->travel(61)->minutes();
        $young = $this->checkout($user, null);

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('fetchOrderStatus')->andReturnUsing(fn (string $orderId) => match ($orderId) {
                'order_no_attempt' => ['status' => 'pending', 'payment_id' => null, 'order_id' => $orderId],
                'order_failed' => ['status' => 'failed', 'payment_id' => 'pay_x1', 'order_id' => $orderId],
                'order_attempted' => ['status' => 'attempted', 'payment_id' => 'pay_x2', 'order_id' => $orderId],
                'order_captured' => ['status' => 'captured', 'payment_id' => 'pay_x3', 'order_id' => $orderId, 'amount' => 25000],
            });
        });

        $this->artisan('payments:expire-stale')->assertSuccessful();

        $this->assertSame('FAILED', $neverSent->fresh()->status);
        $this->assertSame(PaymentService::STALE_CHECKOUT_REASON, $neverSent->fresh()->failure_reason);
        $this->assertSame('FAILED', $noAttempt->fresh()->status);
        $this->assertSame(PaymentService::STALE_CHECKOUT_REASON, $noAttempt->fresh()->failure_reason);
        $this->assertSame('FAILED', $gatewayFailed->fresh()->status);
        $this->assertSame('Provider reported the payment as failed', $gatewayFailed->fresh()->failure_reason);

        // Anything that may still capture is left for the webhook / verify flow.
        $this->assertSame('INITIATED', $attempted->fresh()->status);
        $this->assertSame('INITIATED', $captured->fresh()->status);
        $this->assertSame('PENDING', $pending->fresh()->status);
        $this->assertSame('INITIATED', $young->fresh()->status);
    }

    public function test_the_window_is_configurable_but_never_below_the_checkout_reuse_window(): void
    {
        $user = User::factory()->create(['user_type' => 'customer']);
        $payment = $this->checkout($user, null);

        config(['payments.stale_checkout_minutes' => 5]);
        $this->travel(20)->minutes();
        $this->artisan('payments:expire-stale')->assertSuccessful();
        $this->assertSame('INITIATED', $payment->fresh()->status);

        $this->travel(11)->minutes();
        $this->artisan('payments:expire-stale')->assertSuccessful();
        $this->assertSame('FAILED', $payment->fresh()->status);
    }

    public function test_a_late_capture_of_an_expired_checkout_still_settles(): void
    {
        $user = User::factory()->create(['user_type' => 'customer']);
        $payment = $this->checkout($user, 'order_late_capture');

        $this->travel(61)->minutes();
        $this->artisan('payments:expire-stale')->assertSuccessful();
        $this->assertSame('FAILED', $payment->fresh()->status);

        $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => 'sig_test',
        ], json_encode([
            'event' => 'payment.captured',
            'created_at' => now()->timestamp,
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_after_expiry',
                'order_id' => 'order_late_capture',
                'amount' => 25000,
                'currency' => 'INR',
                'status' => 'captured',
            ]]],
        ]))->assertOk();

        $this->assertSame('SUCCESS', $payment->fresh()->status);
        $this->assertSame('pay_after_expiry', $payment->fresh()->provider_payment_id);
    }

    public function test_it_runs_every_fifteen_minutes_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => str_contains((string) $event->command, 'payments:expire-stale'));

        $this->assertNotNull($event);
        $this->assertSame('*/15 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    private function checkout(User $user, ?string $providerOrderId, string $status = 'INITIATED'): Payment
    {
        return Payment::create([
            'payment_number' => 'PAY_'.Str::upper(Str::random(10)),
            'user_id' => $user->id,
            'payable_type' => Order::class,
            'payable_id' => 999999,
            'amount' => 250,
            'amount_paise' => 25000,
            'currency' => 'INR',
            'method' => 'upi',
            'gateway' => 'mock',
            'provider_order_id' => $providerOrderId,
            'status' => $status,
        ]);
    }
}
