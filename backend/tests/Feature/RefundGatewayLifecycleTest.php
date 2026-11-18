<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class RefundGatewayLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_gateway_refund_runs_outside_any_transaction_and_completes_once(): void
    {
        $refund = $this->makeRefund();
        $baseLevel = DB::transactionLevel();
        $levels = [];

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) use (&$levels) {
            $mock->shouldReceive('refund')->once()->andReturnUsing(function (array $data) use (&$levels) {
                $levels[] = DB::transactionLevel();

                return ['id' => 'rfnd_once', 'status' => 'processed', 'amount' => $data['amount_paise']];
            });
        });

        $service = app(RefundService::class);
        $processed = $service->process($refund);
        $replayed = $service->process($refund->fresh());

        $this->assertSame([$baseLevel], $levels);
        $this->assertSame('COMPLETED', $processed->status);
        $this->assertSame('COMPLETED', $replayed->status);
        $this->assertSame('rfnd_once', $processed->provider_reference);
        $this->assertSame('REFUNDED', $refund->payment->fresh()->status);
        $this->assertSame(1, JournalEntry::where('idempotency_key', 'refund:gateway:'.$refund->id)->count());
    }

    public function test_gateway_failure_is_persisted_and_a_retry_refunds_exactly_once(): void
    {
        $refund = $this->makeRefund();
        $calls = 0;

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) use (&$calls) {
            $mock->shouldReceive('refund')->twice()->andReturnUsing(function () use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    throw new RuntimeException('gateway timeout');
                }

                return ['id' => 'rfnd_retry', 'status' => 'processed'];
            });
            // The retry first confirms the provider holds no refund from
            // the timed-out attempt before sending a new one.
            $mock->shouldReceive('fetchRefunds')->once()->andReturn([]);
        });

        $service = app(RefundService::class);

        try {
            $service->process($refund);
            $this->fail('Expected the gateway failure to surface.');
        } catch (RuntimeException $e) {
            $this->assertSame('Refund processing failed at the payment gateway.', $e->getMessage());
        }

        // A timeout has an unknown outcome: the refund stays PROCESSING.
        $this->assertSame('PROCESSING', $refund->fresh()->status);
        $this->assertSame('unknown', $refund->fresh()->meta['gateway_outcome']);
        $this->assertSame('SUCCESS', $refund->payment->fresh()->status);

        $retried = $service->process($refund->fresh());

        $this->assertSame('COMPLETED', $retried->status);
        $this->assertSame('rfnd_retry', $retried->provider_reference);
        $this->assertSame(2, $calls);
        $this->assertSame(1, JournalEntry::where('idempotency_key', 'refund:gateway:'.$refund->id.':2')->count());
    }

    public function test_refund_processed_webhook_completes_a_pending_refund_idempotently(): void
    {
        $refund = $this->makeRefund(['status' => 'PROCESSING', 'provider_reference' => 'rfnd_hook']);
        $this->mockWebhookGateway();

        $payload = $this->refundWebhook('refund.processed', 'rfnd_hook', $refund);

        $this->postRazorpayWebhook($payload)->assertOk();
        $this->postRazorpayWebhook($payload)->assertOk();

        $this->assertSame('COMPLETED', $refund->fresh()->status);
        $this->assertSame('REFUNDED', $refund->payment->fresh()->status);
        $this->assertSame(1, JournalEntry::where('idempotency_key', 'refund:gateway:'.$refund->id)->count());
    }

    public function test_refund_failed_webhook_fails_the_refund_and_reverses_its_booking(): void
    {
        $refund = $this->makeRefund(['status' => 'PROCESSING', 'provider_reference' => 'rfnd_fail']);
        $this->mockWebhookGateway();

        $this->postRazorpayWebhook($this->refundWebhook('refund.processed', 'rfnd_fail', $refund))->assertOk();
        $this->postRazorpayWebhook($this->refundWebhook('refund.failed', 'rfnd_fail', $refund, 2))->assertOk();

        $this->assertSame('FAILED', $refund->fresh()->status);
        $this->assertSame('SUCCESS', $refund->payment->fresh()->status);
        $this->assertSame('paid', Order::find($refund->refundable_id)->payment_status);
        $this->assertSame(1, JournalEntry::where('idempotency_key', 'journal:'.JournalEntry::where('idempotency_key', 'refund:gateway:'.$refund->id)->value('id').':reversal')->count());
    }

    public function test_refund_webhook_for_another_gateway_payment_is_ignored(): void
    {
        $refund = $this->makeRefund(['status' => 'PROCESSING', 'provider_reference' => 'rfnd_other']);
        $this->mockWebhookGateway();

        $payload = $this->refundWebhook('refund.processed', 'rfnd_other', $refund);
        $payload['payload']['refund']['entity']['payment_id'] = 'pay_someone_else';

        $this->postRazorpayWebhook($payload)->assertOk();

        $this->assertSame('PROCESSING', $refund->fresh()->status);
        $this->assertSame(0, JournalEntry::where('idempotency_key', 'refund:gateway:'.$refund->id)->count());
    }

    private function mockWebhookGateway(): void
    {
        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('verifyWebhookSignature')->andReturn(true);
            $mock->shouldNotReceive('refund');
        });
    }

    private function postRazorpayWebhook(array $payload)
    {
        return $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'HTTP_X_RAZORPAY_SIGNATURE' => 'signed',
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($payload));
    }

    /**
     * @return array<string, mixed>
     */
    private function refundWebhook(string $event, string $providerRefundId, Refund $refund, int $createdAt = 1): array
    {
        return [
            'event' => $event,
            'created_at' => $createdAt,
            'payload' => [
                'refund' => [
                    'entity' => [
                        'id' => $providerRefundId,
                        'payment_id' => $refund->payment->provider_payment_id,
                        'amount' => 24000,
                        'status' => $event === 'refund.processed' ? 'processed' : 'failed',
                        'notes' => ['refund_id' => (string) $refund->id],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeRefund(array $overrides = []): Refund
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $suffix = Str::upper(Str::random(6));

        $order = Order::create([
            'order_number' => 'ORD_'.$suffix,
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
            'payment_number' => 'PAY_'.$suffix,
            'user_id' => $customer->id,
            'payable_type' => Order::class,
            'payable_id' => $order->id,
            'amount' => 240,
            'amount_paise' => 24000,
            'currency' => 'INR',
            'method' => 'card',
            'gateway' => 'razorpay',
            'provider_payment_id' => 'pay_'.$suffix,
            'status' => 'SUCCESS',
            'paid_at' => now(),
            'idempotency_key' => 'PG_'.$suffix,
        ]);

        return Refund::create(array_merge([
            'refund_number' => 'RF_'.$suffix,
            'payment_id' => $payment->id,
            'user_id' => $customer->id,
            'refundable_type' => Order::class,
            'refundable_id' => $order->id,
            'amount' => 240,
            'currency' => 'INR',
            'reason' => 'Order cancelled',
            'status' => 'APPROVED',
            'idempotency_key' => 'RF_'.$suffix,
            'meta' => ['destination' => 'original_payment'],
        ], $overrides));
    }
}
