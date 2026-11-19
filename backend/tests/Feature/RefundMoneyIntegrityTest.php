<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Models\Commission;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\JournalService;
use App\Services\PaymentService;
use App\Services\RefundService;
use App\Support\Money;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class RefundMoneyIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_second_process_call_while_the_gateway_call_is_in_flight_does_not_refund_again(): void
    {
        $refund = $this->makeRefund(['amount' => 96]);
        $service = app(RefundService::class);
        $inner = null;

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) use (&$inner, $service, $refund) {
            $mock->shouldReceive('refund')->once()->andReturnUsing(function () use (&$inner, $service, $refund) {
                // A concurrent admin click arrives while the first call waits on the provider.
                $inner = $service->process($refund->fresh());

                return ['id' => 'rfnd_inflight', 'status' => 'processed'];
            });
            $mock->shouldNotReceive('fetchRefunds');
        });

        $processed = $service->process($refund);

        $this->assertSame('PROCESSING', $inner->status);
        $this->assertSame('COMPLETED', $processed->status);
        $this->assertSame(1, (int) $processed->meta['gateway_attempts']);
    }

    public function test_a_timed_out_refund_the_provider_created_is_adopted_instead_of_resent(): void
    {
        $refund = $this->makeRefund(['amount' => 96]);
        $service = app(RefundService::class);

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) use ($refund) {
            $mock->shouldReceive('refund')->once()->andThrow(new RuntimeException('cURL error 28: timed out'));
            $mock->shouldReceive('fetchRefunds')->once()->with($refund->payment->provider_payment_id)->andReturn([
                ['id' => 'rfnd_other', 'status' => 'processed', 'notes' => ['refund_id' => '999999']],
                ['id' => 'rfnd_created', 'status' => 'processed', 'notes' => ['refund_id' => (string) $refund->id]],
            ]);
        });

        try {
            $service->process($refund);
            $this->fail('Expected the gateway failure to surface.');
        } catch (RuntimeException $e) {
            $this->assertSame('Refund processing failed at the payment gateway.', $e->getMessage());
        }

        $this->assertSame('PROCESSING', $refund->fresh()->status);

        $retried = $service->process($refund->fresh());

        $this->assertSame('COMPLETED', $retried->status);
        $this->assertSame('rfnd_created', $retried->provider_reference);
        $this->assertSame('PARTIALLY_REFUNDED', $refund->payment->fresh()->status);
    }

    public function test_a_provider_4xx_rejection_fails_the_refund_and_a_retry_sends_a_new_one(): void
    {
        $refund = $this->makeRefund();
        $calls = 0;

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) use (&$calls) {
            $mock->shouldReceive('refund')->twice()->andReturnUsing(function () use (&$calls) {
                $calls++;
                if ($calls === 1) {
                    throw new RequestException(new Response(new Psr7Response(400, [], '{"error":{"code":"BAD_REQUEST_ERROR"}}')));
                }

                return ['id' => 'rfnd_after_reject', 'status' => 'processed'];
            });
            $mock->shouldNotReceive('fetchRefunds');
        });

        $service = app(RefundService::class);

        try {
            $service->process($refund);
            $this->fail('Expected the rejection to surface.');
        } catch (RuntimeException) {
        }

        $this->assertSame('FAILED', $refund->fresh()->status);
        $this->assertSame('gateway_rejected', $refund->fresh()->meta['error']);

        $this->assertSame('COMPLETED', $service->process($refund->fresh())->status);
        $this->assertSame(2, $calls);
    }

    public function test_retrying_a_refund_the_gateway_declined_sends_a_new_provider_refund(): void
    {
        $refund = $this->makeRefund();
        $calls = 0;

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) use (&$calls) {
            $mock->shouldReceive('refund')->twice()->andReturnUsing(function () use (&$calls) {
                $calls++;

                return $calls === 1
                    ? ['id' => 'rfnd_declined', 'status' => 'failed']
                    : ['id' => 'rfnd_second', 'status' => 'processed'];
            });
        });

        $service = app(RefundService::class);

        $declined = $service->process($refund);
        $this->assertSame('FAILED', $declined->status);
        $this->assertSame('rfnd_declined', $declined->provider_reference);
        $this->assertSame(0, JournalEntry::where('source_type', Refund::class)->where('source_id', $refund->id)->count());

        $retried = $service->process($declined);

        $this->assertSame(2, $calls);
        $this->assertSame('COMPLETED', $retried->status);
        $this->assertSame('rfnd_second', $retried->provider_reference);
        $this->assertSame(['rfnd_declined'], $retried->meta['failed_provider_refs']);
        $this->assertSame(1, JournalEntry::where('idempotency_key', 'refund:gateway:'.$refund->id.':2')->count());

        // A late webhook for the declined attempt must not touch the new one.
        app(RefundService::class)->applyGatewayRefundEvent('refund.failed', [
            'id' => 'rfnd_declined',
            'payment_id' => $refund->payment->provider_payment_id,
            'notes' => ['refund_id' => (string) $refund->id],
        ]);
        $this->assertSame('COMPLETED', $refund->fresh()->status);
    }

    public function test_a_retry_after_a_refund_failed_webhook_books_and_pays_a_new_refund(): void
    {
        $refund = $this->makeRefund();

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('refund')->twice()->andReturn(
                ['id' => 'rfnd_first', 'status' => 'processed'],
                ['id' => 'rfnd_again', 'status' => 'processed'],
            );
        });

        $service = app(RefundService::class);
        $service->process($refund);

        $service->applyGatewayRefundEvent('refund.failed', [
            'id' => 'rfnd_first',
            'payment_id' => $refund->payment->provider_payment_id,
            'notes' => ['refund_id' => (string) $refund->id],
        ]);
        $this->assertSame('FAILED', $refund->fresh()->status);
        $this->assertSame('paid', Order::find($refund->refundable_id)->payment_status);

        $retried = $service->process($refund->fresh());

        $this->assertSame('COMPLETED', $retried->status);
        $this->assertSame('rfnd_again', $retried->provider_reference);
        $this->assertSame(1, JournalEntry::where('idempotency_key', 'refund:gateway:'.$refund->id.':2')->count());
        $this->assertSame('REFUNDED', Order::find($refund->refundable_id)->payment_status);
    }

    public function test_admin_refund_uses_the_captured_payment_not_an_earlier_failed_attempt(): void
    {
        [$order, $customer] = $this->makeOrder(['status' => 'DELIVERED']);
        $this->makePayment($order, $customer, ['status' => 'FAILED', 'provider_payment_id' => null]);
        $captured = $this->makePayment($order, $customer);

        $refund = app(RefundService::class)->refundDeliveredOrder(
            $order,
            $this->makeAdmin(),
            Money::fromMajor(50),
            'Damaged item',
            null,
            RefundService::DESTINATION_WALLET,
            42,
        );

        $this->assertSame($captured->id, (int) $refund->payment_id);
        $this->assertSame('COMPLETED', $refund->status);
    }

    public function test_delivered_refund_over_the_payment_balance_fails_before_reversing_the_vendor(): void
    {
        // 500 order: 200 paid from the wallet, 300 online.
        [$order, $customer] = $this->makeOrder(['status' => 'DELIVERED', 'total_amount' => 500, 'subtotal' => 500, 'wallet_used' => 200]);
        $this->makePayment($order, $customer, ['amount' => 300, 'amount_paise' => 30000]);
        $commission = Commission::create([
            'commission_number' => 'COM_'.Str::upper(Str::random(8)),
            'service' => 'food',
            'party_type' => 'vendor',
            'source_type' => 'order',
            'source_id' => $order->id,
            'gross_amount' => 500,
            'commission_amount' => 50,
            'commission_rate' => 10,
            'commission_type' => 'percentage',
            'net_amount' => 450,
            'status' => 'PENDING',
        ]);

        try {
            app(RefundService::class)->refundDeliveredOrder($order, $this->makeAdmin(), Money::fromMajor(400), 'Bad order', null, RefundService::DESTINATION_WALLET, 7);
            $this->fail('Expected the over-balance refund to be refused.');
        } catch (RuntimeException $e) {
            $this->assertSame('Refund amount exceeds the refundable balance', $e->getMessage());
        }

        $this->assertSame(0, Refund::count());
        $this->assertSame('PENDING', $commission->fresh()->status);
        $this->assertArrayNotHasKey('reversal_keys', $commission->fresh()->meta ?? []);
    }

    public function test_refunding_a_duplicate_capture_never_changes_the_paid_order(): void
    {
        [$order, $customer] = $this->makeOrder(['status' => 'PENDING', 'payment_status' => 'paid']);
        $original = $this->makePayment($order, $customer);
        $duplicate = $this->makePayment($order, $customer, ['duplicate_of_payment_id' => $original->id]);
        $refund = Refund::create([
            'refund_number' => 'RF_'.Str::upper(Str::random(6)),
            'payment_id' => $duplicate->id,
            'user_id' => $customer->id,
            'refundable_type' => Order::class,
            'refundable_id' => $order->id,
            'amount' => 240,
            'currency' => 'INR',
            'reason' => 'Automatic refund: duplicate payment',
            'status' => 'FAILED',
            'idempotency_key' => 'auto-refund:'.$duplicate->payment_number,
            'meta' => ['destination' => 'original_payment', 'error' => 'gateway_rejected'],
        ]);

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('refund')->once()->andReturn(['id' => 'rfnd_dup', 'status' => 'processed']);
        });

        // The admin retries the failed automatic refund later: no snapshot restore runs.
        $this->assertSame('COMPLETED', app(RefundService::class)->process($refund)->status);

        $this->assertSame('REFUNDED', $duplicate->fresh()->status);
        $fresh = $order->fresh();
        $this->assertSame('paid', $fresh->payment_status);
        $this->assertNull($fresh->refunded_at);
        $this->assertSame(0.0, (float) $fresh->refund_amount);
    }

    public function test_a_duplicate_flagged_only_by_its_auto_refund_transition_leaves_the_order_alone(): void
    {
        [$order, $customer] = $this->makeOrder(['status' => 'PENDING', 'payment_status' => 'paid']);
        $duplicate = $this->makePayment($order, $customer);
        PaymentTransaction::create([
            'payment_id' => $duplicate->id,
            'status' => 'AUTO_REFUND_PENDING',
            'event_name' => 'payment_auto_refund_pending',
            'payload' => ['reason' => 'duplicate'],
        ]);
        $refund = app(RefundService::class)->request($customer, $duplicate, Money::fromMajor(240), 'Automatic refund: duplicate payment', null, null, RefundService::DESTINATION_WALLET);

        app(RefundService::class)->process($refund);

        $this->assertSame('REFUNDED', $duplicate->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_wallet_refund_of_an_order_is_booked_against_order_revenue_clearing(): void
    {
        [$order, $customer] = $this->makeOrder();
        $payment = $this->makePayment($order, $customer);
        $refund = app(RefundService::class)->request($customer, $payment, Money::fromMajor(100), 'Late delivery', null, null, RefundService::DESTINATION_WALLET);

        app(RefundService::class)->process($refund);

        $entry = JournalEntry::where('entry_type', 'wallet_credit')->latest('id')->firstOrFail();
        $this->assertDatabaseHas('journal_lines', [
            'journal_entry_id' => $entry->id,
            'account' => 'order_revenue_clearing',
            'direction' => 'debit',
        ]);
        $this->assertDatabaseMissing('journal_lines', [
            'journal_entry_id' => $entry->id,
            'account' => 'payment_clearing',
        ]);
    }

    public function test_refund_wallet_credit_for_a_ride_maps_to_ride_revenue_clearing(): void
    {
        $journal = app(JournalService::class);

        $this->assertSame('ride_revenue_clearing', $journal->walletCounterparty('customer', 'REFUND', 'credit', Refund::class, ['payable' => 'Ride']));
        $this->assertSame('order_revenue_clearing', $journal->walletCounterparty('customer', 'REFUND', 'credit', Refund::class, ['payable' => 'Order']));
        $this->assertSame('payment_clearing', $journal->walletCounterparty('customer', 'REFUND', 'credit', Refund::class, ['payable' => 'Wallet']));
    }

    public function test_topup_credits_the_wallet_of_the_endpoint_that_started_it(): void
    {
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $payments = app(PaymentService::class);

        $payment = $payments->initiateWalletTopup($user, Money::fromMajor(500), 'upi', null, 'delivery_partner');
        $payments->capturePayment($payment, 50000, ['payment_id' => 'pay_topup_dual', 'order_id' => $payment->provider_order_id]);

        $wallets = $user->wallets()->pluck('balance', 'wallet_type');
        $this->assertSame(500.0, (float) $wallets['delivery_partner']);
        $this->assertSame(0.0, (float) ($wallets['driver'] ?? 0));
    }

    public function test_a_webhook_whose_processing_failed_is_reprocessed_on_provider_retry(): void
    {
        [$order, $customer] = $this->makeOrder(['status' => 'PENDING', 'payment_status' => 'pending']);
        $payment = $this->makePayment($order, $customer, [
            'status' => 'INITIATED',
            'provider_payment_id' => null,
            'provider_order_id' => 'order_retry_1',
            // Not yet recorded: the capture cannot reconcile the amount.
            'amount_paise' => null,
        ]);
        $payload = [
            'event' => 'payment.captured',
            'created_at' => 1,
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_retry_1',
                'order_id' => 'order_retry_1',
                'amount' => 24000,
                'currency' => 'INR',
                'status' => 'captured',
            ]]],
        ];
        $gateway = app(PaymentService::class)->gateway();

        try {
            app(PaymentService::class)->processWebhookEvent($gateway, 'razorpay', $payload);
            $this->fail('Expected the first delivery to fail.');
        } catch (RuntimeException) {
        }
        $this->assertSame('failed', WebhookEvent::sole()->status);

        // The transient cause is fixed (the write-once paise amount is filled
        // in once); Razorpay retries the identical body.
        $payment->update(['amount_paise' => 24000]);
        $event = app(PaymentService::class)->processWebhookEvent($gateway, 'razorpay', $payload);

        $this->assertSame('processed', $event->status);
        $this->assertSame('SUCCESS', $payment->fresh()->status);
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{Order, User}
     */
    private function makeOrder(array $overrides = []): array
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        $order = Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'order_type' => 'food',
            'status' => 'CANCELLED',
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 40,
            'total_amount' => 240,
        ], $overrides));

        return [$order, $customer];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePayment(Order $order, User $customer, array $overrides = []): Payment
    {
        $suffix = Str::upper(Str::random(8));

        return Payment::create(array_merge([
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
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeRefund(array $overrides = []): Refund
    {
        [$order, $customer] = $this->makeOrder();
        $payment = $this->makePayment($order, $customer);

        return Refund::create(array_merge([
            'refund_number' => 'RF_'.Str::upper(Str::random(6)),
            'payment_id' => $payment->id,
            'user_id' => $customer->id,
            'refundable_type' => Order::class,
            'refundable_id' => $order->id,
            'amount' => 240,
            'currency' => 'INR',
            'reason' => 'Order cancelled',
            'status' => 'APPROVED',
            'idempotency_key' => 'RF_'.Str::upper(Str::random(8)),
            'meta' => ['destination' => 'original_payment'],
        ], $overrides));
    }

    private function makeAdmin(): User
    {
        return User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
    }
}
