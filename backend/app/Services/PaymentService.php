<?php

namespace App\Services;

use App\Exceptions\OnlinePaymentUnavailableException;
use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Infrastructure\Providers\Payments\MockPaymentProvider;
use App\Jobs\BroadcastOrderTracking;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Ride;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\WebhookEvent;
use App\Services\Integration\WebhookNotifier;
use App\Services\Ride\RidePaymentService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class PaymentService
{
    public const PAYMENT_METHODS = ['upi', 'card', 'net_banking', 'wallet'];

    public const TERMINAL_SUCCESS = ['SUCCESS', 'REFUNDED', 'PARTIALLY_REFUNDED'];

    private const CURRENCY = 'INR';

    /** An INITIATED checkout younger than this is reused for the same amount. */
    public const OPEN_CHECKOUT_REUSE_MINUTES = 30;

    /** Statuses of a checkout that the gateway may still capture. */
    public const OPEN_STATUSES = ['INITIATED', 'PENDING'];

    /** failure_reason of a checkout closed by `payments:expire-stale`. */
    public const STALE_CHECKOUT_REASON = 'Checkout expired without a completed payment';

    /** A webhook event stuck in `processing` this long is re-claimable. */
    private const WEBHOOK_STALE_SECONDS = 300;

    public function __construct(
        private WalletService $walletService,
        private WebhookNotifier $webhookNotifier,
        private JournalService $journalService,
    ) {}

    /**
     * Create a payment intent for an Order/Ride payable. The amount is
     * always computed server-side and the client amount is ignored.
     */
    public function initiatePayable(User $user, Model $payable, string $method, ?string $idempotencyKey = null): Payment
    {
        $this->validateMethod($method);
        $this->assertGatewayUsable();

        if (! ($payable instanceof Order) && ! ($payable instanceof Ride)) {
            throw new RuntimeException('Unsupported payable type');
        }

        // Only the customer who owns the order/ride may pay for it.
        if ((int) $payable->user_id !== (int) $user->id) {
            throw new RuntimeException('Payable does not belong to this account');
        }

        [$payment, $isNew] = DB::transaction(function () use ($user, $payable, $method, $idempotencyKey) {
            // Lock the payable so concurrent initiations see one consistent
            // paid/remaining amount and status.
            $locked = $payable->newQuery()->whereKey($payable->getKey())->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Payable not found');
            }

            if ($idempotencyKey) {
                $existing = Payment::whereIn('idempotency_key', [$idempotencyKey, $this->scopedIdempotencyKey($user, $idempotencyKey)])
                    ->where('user_id', $user->id)
                    ->first();

                if ($existing) {
                    if ($existing->payable_type === get_class($locked)
                        && (int) $existing->payable_id === (int) $locked->getKey()) {
                        return [$existing, false];
                    }

                    throw new RuntimeException('Idempotency key already used with a different payload');
                }
            }

            $this->assertPayableAcceptsPayment($locked);

            if ($locked instanceof Order) {
                // The order was priced authoritatively when it was placed and froze
                // the delivery decision in meta.delivery_pricing. Payment must never
                // charge a delivery amount that no longer matches that snapshot.
                $this->assertOrderDeliveryPricingMatches($locked);
            }

            $totalPaise = Money::fromMajor($locked->total_amount ?? ($locked->final_fare ?? $locked->estimated_fare ?? null))->paise();

            if ($totalPaise <= 0) {
                throw new RuntimeException('Payable amount must be greater than zero');
            }

            $paidPaise = $this->paidAmountForPayable($locked)->paise();
            $remainingPaise = $totalPaise - $paidPaise;

            if ($remainingPaise <= 0) {
                throw new RuntimeException('Payable is already fully paid');
            }

            if ($locked instanceof Order && $locked->delivery_payment_collected_at) {
                throw new RuntimeException('This order was already paid in cash to the delivery partner');
            }

            // Re-use a still-open checkout for the same amount instead of
            // opening a second gateway order that could be captured twice.
            if (! $idempotencyKey) {
                $open = Payment::where('payable_type', get_class($locked))
                    ->where('payable_id', $locked->getKey())
                    ->where('user_id', $user->id)
                    ->where('status', 'INITIATED')
                    ->where('method', $method)
                    ->where('amount_paise', $remainingPaise)
                    ->whereNotNull('provider_order_id')
                    ->where('created_at', '>=', now()->subMinutes(self::OPEN_CHECKOUT_REUSE_MINUTES))
                    ->latest('id')
                    ->first();

                if ($open) {
                    return [$open, false];
                }
            }

            return [$this->createPaymentRow(
                $user,
                get_class($locked),
                (int) $locked->getKey(),
                $remainingPaise,
                $method,
                $idempotencyKey
            ), true];
        });

        if (! $isNew) {
            return $payment->fresh();
        }

        return $this->attachProviderOrder(
            $payment,
            $user,
            'Payment for '.Str::snake(class_basename($payable)).' #'.$payable->getKey()
        );
    }

    /**
     * Reject payment for orders/rides that can no longer be paid: cancelled,
     * rejected, expired or failed ones, and ones already settled.
     */
    public function assertPayableAcceptsPayment(Model $payable): void
    {
        $status = strtoupper((string) $payable->status);

        if (str_contains($status, 'CANCEL') || in_array($status, ['REJECTED', 'EXPIRED', 'FAILED', 'REFUNDED'], true)) {
            throw new RuntimeException('This '.Str::snake(class_basename($payable)).' can no longer be paid');
        }

        $paymentStatus = strtolower((string) $payable->payment_status);

        if (in_array($paymentStatus, ['paid', 'refunded', 'partially_refunded'], true)) {
            throw new RuntimeException('Payable is already fully paid');
        }
    }

    /**
     * Create a wallet top-up intent. No wallet credit ever happens here —
     * funds are credited only after server-side verification.
     */
    public function initiateWalletTopup(User $user, Money $amount, string $method, ?string $idempotencyKey = null, string $walletType = 'customer'): Payment
    {
        $this->validateMethod($method);

        if (! in_array($walletType, ['customer', 'driver', 'delivery_partner'], true)) {
            throw new RuntimeException('Unsupported wallet type for top-up');
        }
        $this->assertGatewayUsable();

        $min = Money::fromMajor(config('integrations.wallet.topup.min_amount', 10));
        $max = Money::fromMajor(config('integrations.wallet.topup.max_amount', 50000));

        if ($amount->compareTo($min) < 0 || $amount->compareTo($max) > 0) {
            throw new RuntimeException('Top-up amount is outside the allowed range');
        }

        if ($idempotencyKey) {
            $existing = Payment::whereIn('idempotency_key', [$idempotencyKey, $this->scopedIdempotencyKey($user, $idempotencyKey)])
                ->where('user_id', $user->id)
                ->first();

            if ($existing) {
                if ($existing->payable_type === Wallet::class
                    && (int) $existing->amount_paise === $amount->paise()
                    && $this->topupWalletFor($existing)?->wallet_type === $walletType) {
                    return $existing;
                }

                throw new RuntimeException('Idempotency key already used with a different payload');
            }
        }

        // The top-up targets the wallet of the endpoint that started it (a
        // dual-role partner keeps separate driver / delivery-partner /
        // customer wallets), recorded as the payable so the capture credits
        // exactly that wallet.
        $wallet = $this->walletService->ensureWallet($user, $walletType);

        return $this->createProviderOrder(
            $user,
            Wallet::class,
            (int) $wallet->id,
            $amount->paise(),
            $method,
            $idempotencyKey,
            'Wallet top-up via '.$method,
            ['wallet_type' => $walletType]
        );
    }

    /**
     * Verify a payment server-side and apply its outcome exactly once.
     */
    public function verifyPayment(User $user, string $paymentNumber, ?string $providerOrderId, ?string $providerPaymentId, ?string $signature, ?string $ip = null, ?string $agent = null): array
    {
        $payment = Payment::where('payment_number', $paymentNumber)
            ->where('user_id', $user->id)
            ->first();

        if (! $payment) {
            throw new RuntimeException('Payment not found');
        }

        if ($payment->amount_paise === null) {
            $payment->update(['amount_paise' => Money::fromMajor($payment->amount)->paise()]);
        }

        // A replay of the capture we already applied is a no-op. A different
        // provider payment for the same checkout falls through so it can be
        // detected as a double capture and refunded.
        if (in_array($payment->status, self::TERMINAL_SUCCESS, true)
            && (! $providerPaymentId || ! $payment->provider_payment_id || hash_equals((string) $payment->provider_payment_id, (string) $providerPaymentId))) {
            return ['payment' => $payment->fresh(), 'status' => $payment->status, 'already_processed' => true];
        }

        $this->assertGatewayUsable();

        if (! $providerPaymentId) {
            throw new RuntimeException('Provider payment id is required');
        }

        // Bind the verification to the gateway order created for THIS payment:
        // a signature for another checkout (e.g. a cheaper order) must never
        // settle this one.
        $boundOrderId = $payment->provider_order_id ?: $providerOrderId;

        if (! $boundOrderId) {
            throw new RuntimeException('Payment checkout is not initialised');
        }

        if ($providerOrderId !== null && ! hash_equals((string) $boundOrderId, (string) $providerOrderId)) {
            throw new RuntimeException('Payment does not match this checkout');
        }

        $gateway = $this->gateway();

        if (! $this->isMock($gateway) && ! $gateway->verifyPaymentSignature(
            ['provider_order_id' => $boundOrderId, 'provider_payment_id' => $providerPaymentId],
            (string) $signature
        )) {
            throw new RuntimeException('Invalid payment signature');
        }

        $status = $gateway->verifyPayment($providerPaymentId);

        $reportedOrderId = $status['order_id'] ?? null;

        if ($reportedOrderId && ! hash_equals((string) $boundOrderId, (string) $reportedOrderId)) {
            throw new RuntimeException('Payment does not match this checkout');
        }

        if (! $reportedOrderId && ($status['status'] ?? null) === 'captured') {
            $status['order_id'] = $boundOrderId;
        }

        return $this->applyProviderStatus($payment, $status, $ip, $agent);
    }

    /**
     * Apply a provider-reported status (from direct verification or webhook)
     * to a payment, reconciling amount + currency and guarding every
     * state transition.
     */
    public function applyProviderStatus(Payment $payment, array $status, ?string $ip = null, ?string $agent = null): array
    {
        $providerStatus = $status['status'] ?? 'unknown';

        if ($providerStatus === 'captured' || $providerStatus === 'authorized') {
            $amountPaise = $status['amount'] ?? null;

            if (! is_int($amountPaise) || $amountPaise <= 0) {
                throw new RuntimeException('Provider did not report a valid amount');
            }

            if ($providerStatus === 'captured') {
                return [
                    'payment' => $this->capturePayment($payment, $amountPaise, $status, $ip, $agent),
                    'status' => 'SUCCESS',
                    'already_processed' => false,
                ];
            }
        }

        if ($providerStatus === 'failed' || $providerStatus === 'cancelled') {
            if (! in_array($payment->status, self::TERMINAL_SUCCESS, true)) {
                $this->markFailed($payment, 'Provider reported the payment as '.$providerStatus, $ip, $agent);
            }

            return ['payment' => $payment->fresh(), 'status' => 'FAILED', 'already_processed' => false];
        }

        if ($providerStatus === 'pending' || $providerStatus === 'attempted') {
            return ['payment' => $payment->fresh(), 'status' => $payment->status, 'already_processed' => true, 'pending' => true];
        }

        throw new RuntimeException('Provider returned an unrecognized payment status: '.$providerStatus);
    }

    /**
     * Transition a payment to SUCCESS exactly once (row-locked), with a
     * single, idempotent side effect. Cancelled/FAILED payments may retry;
     * SUCCESS is terminal.
     */
    public function capturePayment(Payment $payment, int $amountPaise, array $status, ?string $ip = null, ?string $agent = null): Payment
    {
        $providerPaymentId = $status['payment_id'] ?? null;
        $providerOrderId = $status['order_id'] ?? null;
        $providerCurrency = $status['currency'] ?? null;

        if ($providerCurrency !== null && strtoupper($providerCurrency) !== self::CURRENCY) {
            throw new RuntimeException('Provider currency mismatch');
        }

        $result = DB::transaction(function () use ($payment, $amountPaise, $providerPaymentId, $providerOrderId, $status, $ip, $agent) {
            // Lock order: payable row first, then the payment row (same order
            // as RefundService) so concurrent verify + webhook serialise.
            $payable = $this->lockPayableFor($payment);

            $locked = Payment::whereKey($payment->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Payment not found');
            }

            if (in_array($locked->status, self::TERMINAL_SUCCESS, true)) {
                if ($providerPaymentId && $locked->provider_payment_id
                    && ! hash_equals((string) $locked->provider_payment_id, (string) $providerPaymentId)) {
                    // The same checkout was captured a second time with a
                    // different provider payment: book it and refund it.
                    $extra = $this->recordExtraCapture($locked, $amountPaise, $status, $ip, $agent);

                    return ['payment' => $locked->fresh(), 'refund_id' => $extra?->id, 'restore' => true];
                }

                return ['payment' => $locked, 'refund_id' => null, 'restore' => false];
            }

            if (! in_array($locked->status, ['INITIATED', 'PENDING', 'FAILED'], true)) {
                throw new RuntimeException('Payment state does not allow capture');
            }

            $expected = (int) $locked->amount_paise;

            if ($amountPaise !== $expected) {
                throw new RuntimeException('Amount mismatch: expected '.$expected.' paise, provider reported '.$amountPaise);
            }

            // Money already arrived. Decide whether it is still wanted: a
            // payable that another payment already covered (double capture)
            // or that was cancelled meanwhile gets this payment refunded.
            $duplicateOf = null;
            $refundReason = null;

            if ($payable) {
                $totalPaise = Money::fromMajor($payable->total_amount ?? ($payable->final_fare ?? $payable->estimated_fare ?? null))->paise();
                $paidPaise = $this->paidAmountForPayable($payable)->paise();
                $alreadyCovered = $totalPaise > 0 && $paidPaise >= $totalPaise;

                // A cash-on-delivery order whose total moved (a tip change)
                // can hold two "Pay now" checkouts priced at different totals.
                // When one of them was already captured, a second capture
                // that would push the order above its total is refunded in
                // full like a double capture; the rest stays due in cash.
                $overpaysCashOrder = ! $alreadyCovered
                    && $payable instanceof Order
                    && strtolower((string) $payable->payment_method) === 'cash_on_delivery'
                    && $paidPaise > 0
                    && $paidPaise + $amountPaise > $totalPaise;

                $earlierCapture = ($alreadyCovered || $overpaysCashOrder)
                    ? Payment::where('payable_type', $locked->payable_type)
                        ->where('payable_id', $locked->payable_id)
                        ->where('id', '!=', $locked->id)
                        ->whereIn('status', self::TERMINAL_SUCCESS)
                        ->whereNull('duplicate_of_payment_id')
                        ->orderBy('id')
                        ->value('id')
                    : null;

                if ($alreadyCovered || ($overpaysCashOrder && $earlierCapture)) {
                    $duplicateOf = $earlierCapture;
                    $refundReason = 'duplicate';
                } else {
                    try {
                        $this->assertPayableAcceptsPayment($payable);
                    } catch (RuntimeException) {
                        $refundReason = 'closed';
                    }
                }
            }

            $locked->transitionStatus('SUCCESS', [
                'provider_payment_id' => $providerPaymentId,
                'provider_order_id' => $providerOrderId ?: $locked->provider_order_id,
                'provider_reference' => $providerPaymentId,
                'gateway_response' => $status['raw'] ?? $status,
                'paid_at' => now(),
                'verified_at' => now(),
                'duplicate_of_payment_id' => $duplicateOf,
            ]);

            $this->recordTransition($locked, 'SUCCESS', $status, $ip, $agent);

            if ($refundReason === null) {
                $this->applySideEffect($locked);
            } else {
                $this->recordTransition($locked, 'AUTO_REFUND_PENDING', ['reason' => $refundReason], $ip, $agent);
            }

            $this->postCaptureJournal($locked);

            $this->webhookNotifier?->paymentCaptured($locked->fresh());

            return [
                'payment' => $locked->fresh(),
                'refund_id' => $refundReason ? $locked->id : null,
                'restore' => $refundReason === 'duplicate',
            ];
        });

        if ($result['refund_id']) {
            $this->autoRefund((int) $result['refund_id'], $result['restore']);
        }

        return $result['payment']->fresh() ?? $result['payment'];
    }

    /**
     * Book a second provider capture against an already-settled checkout as
     * its own payment row (so it can be refunded). Idempotent per provider
     * payment id.
     */
    private function recordExtraCapture(Payment $original, int $amountPaise, array $status, ?string $ip, ?string $agent): ?Payment
    {
        $providerPaymentId = (string) ($status['payment_id'] ?? '');

        if ($providerPaymentId === '' || Payment::where('provider_payment_id', $providerPaymentId)->exists()) {
            return null;
        }

        $extra = Payment::create([
            'payment_number' => 'PAY_'.date('YmdHis').'_'.strtoupper(Str::random(6)),
            'user_id' => $original->user_id,
            'payable_type' => $original->payable_type,
            'payable_id' => $original->payable_id,
            'amount' => Money::fromPaise($amountPaise)->major(),
            'amount_paise' => $amountPaise,
            'currency' => $original->currency ?: self::CURRENCY,
            'method' => $original->method,
            'gateway' => $original->gateway,
            // provider_order_id is unique and stays on the original checkout row.
            'provider_order_id' => null,
            'provider_payment_id' => $providerPaymentId,
            'provider_reference' => $providerPaymentId,
            'status' => 'SUCCESS',
            'gateway_response' => $status['raw'] ?? $status,
            'idempotency_key' => 'DUP_'.$providerPaymentId,
            'duplicate_of_payment_id' => $original->id,
            'paid_at' => now(),
            'verified_at' => now(),
        ]);

        $this->recordTransition($extra, 'SUCCESS', $status, $ip, $agent);
        $this->recordTransition($extra, 'AUTO_REFUND_PENDING', ['reason' => 'duplicate', 'duplicate_of' => $original->payment_number], $ip, $agent);
        $this->postCaptureJournal($extra);

        return $extra;
    }

    /**
     * Refund an unwanted capture (double capture, or payment for a payable
     * that was cancelled meanwhile) through RefundService. Runs after the
     * capture transaction committed so the gateway call is never rolled back.
     * A failure leaves the refund queued (REQUESTED/FAILED) for admins.
     */
    private function autoRefund(int $paymentId, bool $restorePayable): void
    {
        $payment = Payment::find($paymentId);

        if (! $payment || ! $payment->user) {
            return;
        }

        $payableClass = $payment->payable_type;

        // A duplicate capture never changes the payable's own state when it
        // is refunded: RefundService recognises the payment as a duplicate
        // (duplicate_of_payment_id / AUTO_REFUND_PENDING reason) and leaves
        // the order/ride alone, whichever path later completes the refund.
        try {
            $refunds = app(RefundService::class);
            $refund = $refunds->request(
                $payment->user,
                $payment,
                Money::fromPaise((int) $payment->amount_paise),
                $restorePayable ? 'Automatic refund: duplicate payment' : 'Automatic refund: payment received for a closed '.Str::snake(class_basename((string) $payableClass)),
                'payment:'.$payment->payment_number,
                'auto-refund:'.$payment->payment_number,
                RefundService::DESTINATION_ORIGINAL
            );
            $refunds->process($refund);
        } catch (\Throwable $e) {
            Log::error('Automatic refund of unwanted capture failed', [
                'payment_number' => $payment->payment_number,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Lock and return the Order/Ride a payment is for (null for top-ups).
     */
    private function lockPayableFor(Payment $payment): ?Model
    {
        if (! in_array($payment->payable_type, [Order::class, Ride::class], true)) {
            return null;
        }

        return ($payment->payable_type)::whereKey($payment->payable_id)->lockForUpdate()->first();
    }

    public function markFailed(Payment $payment, string $reason, ?string $ip = null, ?string $agent = null): Payment
    {
        if (in_array($payment->status, self::TERMINAL_SUCCESS, true)) {
            throw new RuntimeException('Cannot fail an already successful payment');
        }

        return DB::transaction(function () use ($payment, $reason, $ip, $agent) {
            $locked = Payment::whereKey($payment->id)
                ->whereIn('status', ['INITIATED', 'PENDING'])
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                return $payment->fresh() ?? $payment;
            }

            $locked->transitionStatus('FAILED', [
                'failure_reason' => $reason,
                'failed_at' => now(),
            ]);

            $this->recordTransition($locked, 'FAILED', ['reason' => $reason], $ip, $agent);
            $this->webhookNotifier?->paymentFailed($locked->fresh());

            return $locked->fresh();
        });
    }

    /**
     * Process an inbound provider webhook event idempotently.
     */
    public function processWebhookEvent(PaymentGatewayInterface $gateway, string $provider, array $payload, ?string $ip = null, ?string $agent = null): WebhookEvent
    {
        $this->assertGatewayUsable();

        $eventType = (string) ($payload['event'] ?? '');
        $entity = $payload['payload'] ?? [];
        $paymentEntity = $entity['payment']['entity'] ?? ($entity['payment'] ?? []);
        $orderId = ($entity['order']['entity']['id'] ?? $paymentEntity['order_id'] ?? null)
            ?? (is_array($entity['order'] ?? null) ? ($entity['order']['id'] ?? null) : null);

        if (! is_array($paymentEntity)) {
            $paymentEntity = is_array($entity['payment'] ?? null) ? $entity['payment'] : [];
        }

        $providerPaymentId = $paymentEntity['id'] ?? null;
        $eventId = md5(json_encode([
            'provider' => $provider,
            'event' => $eventType,
            'payment' => $providerPaymentId,
            'created_at' => $payload['created_at'] ?? null,
            'raw' => $payload,
        ]));

        $webhookEvent = DB::transaction(function () use ($provider, $eventId, $eventType, $payload) {
            try {
                return WebhookEvent::create([
                    'provider' => $provider,
                    'event_id' => $eventId,
                    'event_type' => $eventType,
                    'payload' => $payload,
                    'status' => 'processing',
                ]);
            } catch (QueryException $e) {
                if ((string) $e->getCode() !== '23000' && ! str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                    throw $e;
                }

                $existing = WebhookEvent::where('provider', $provider)
                    ->where('event_id', $eventId)
                    ->first();

                if ($existing) {
                    if (in_array($existing->status, ['processed', 'ignored'], true)) {
                        $existing->touch();

                        return $existing;
                    }

                    // A provider retry of an event whose processing failed
                    // (or whose worker died mid-way) must be processed again,
                    // otherwise a capture seen only by webhook is lost. The
                    // conditional update lets exactly one retry re-claim it.
                    $reclaimed = WebhookEvent::whereKey($existing->id)
                        ->where(function ($query) {
                            $query->where('status', 'failed')
                                ->orWhere(function ($stale) {
                                    $stale->whereIn('status', ['processing', 'received'])
                                        ->where('updated_at', '<', now()->subSeconds(self::WEBHOOK_STALE_SECONDS));
                                });
                        })
                        ->update(['status' => 'processing', 'error' => null, 'updated_at' => now()]);

                    if ($reclaimed === 1) {
                        return $existing->fresh();
                    }

                    throw new RuntimeException('Webhook event is still being processed');
                }

                throw $e;
            }
        });

        $execute = $this->resolveWebhookExecution($webhookEvent, $eventType);

        if ($execute === null) {
            $webhookEvent->update([
                'status' => 'ignored',
                'processed_at' => now(),
            ]);

            return $webhookEvent->fresh();
        }

        try {
            [$amountPaise, $currency, $localStatus] = $execute;
            $payment = $this->findPaymentForWebhook($webhookEvent, $providerPaymentId, $orderId);

            if (! $payment) {
                $webhookEvent->update([
                    'status' => 'ignored',
                    'processed_at' => now(),
                    'error' => 'No matching local payment found',
                ]);

                return $webhookEvent->fresh();
            }

            $remoteStatus = $localStatus;
            $internalStatus = $remoteStatus === 'captured' ? 'captured' : 'failed';

            if ($internalStatus === 'captured' && (int) $amountPaise !== (int) $payment->amount_paise) {
                throw new RuntimeException('Amount mismatch on webhook');
            }

            $status = $this->applyProviderStatus(
                $payment,
                [
                    'status' => $internalStatus,
                    'amount' => $internalStatus === 'captured' ? (int) $amountPaise : null,
                    'payment_id' => $providerPaymentId,
                    'order_id' => $orderId,
                    'currency' => $currency,
                    'raw' => $payload,
                ],
                $ip,
                $agent
            );

            $webhookEvent->update([
                'status' => 'processed',
                'processed_at' => now(),
            ]);

            return $webhookEvent->fresh();
        } catch (\Throwable $e) {
            $webhookEvent->update([
                'status' => 'failed',
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function findPaymentForWebhook(WebhookEvent $webhookEvent, ?string $providerPaymentId, ?string $orderId): ?Payment
    {
        // Prefer the exact provider payment; fall back to the checkout
        // (provider order) row, never to a refunded duplicate of it.
        if ($providerPaymentId) {
            $exact = Payment::where(function ($q) use ($providerPaymentId) {
                $q->where('provider_payment_id', $providerPaymentId)
                    ->orWhere('provider_reference', $providerPaymentId);
            })->latest('id')->first();

            if ($exact) {
                return $exact;
            }
        }

        if (! $orderId) {
            return null;
        }

        return Payment::where('provider_order_id', $orderId)
            ->whereNull('duplicate_of_payment_id')
            ->latest('id')
            ->first();
    }

    public function paidForPayable(Model $payable): Money
    {
        return $this->paidAmountForPayable($payable);
    }

    /**
     * Total amount actually paid for a payable (successful online payments +
     * completed wallet debits referencing it).
     */
    public function paidAmountForPayable(Model $payable): Money
    {
        $type = get_class($payable);
        $id = (int) $payable->getKey();
        $paid = 0;

        $payments = Payment::where('payable_type', $type)
            ->where('payable_id', $id)
            ->whereIn('status', ['SUCCESS', 'PARTIALLY_REFUNDED', 'REFUNDED'])
            ->whereNull('duplicate_of_payment_id')
            ->get();

        foreach ($payments as $payment) {
            $paid += (int) ($payment->amount_paise ?? Money::fromMajor($payment->amount)->paise());
        }

        $debits = WalletTransaction::where('reference_type', $type)
            ->where('reference_id', $id)
            ->where('direction', 'debit')
            ->where('status', 'completed')
            ->whereIn('type', ['PURCHASE', 'WITHDRAWAL', 'CASH_COLLECTION', 'DEBIT'])
            ->get();

        foreach ($debits as $debit) {
            $paid += Money::fromMajor($debit->amount)->paise();
        }

        return Money::fromPaise($paid);
    }

    public function gateway(): PaymentGatewayInterface
    {
        return app(PaymentGatewayInterface::class);
    }

    /**
     * @param  array<string, string>  $context  Extra notes sent to the gateway and kept on the INITIATED transition.
     */
    private function createProviderOrder(User $user, string $payableType, int $payableId, int $amountPaise, string $method, ?string $idempotencyKey, string $description, array $context = []): Payment
    {
        $payment = $this->createPaymentRow($user, $payableType, $payableId, $amountPaise, $method, $idempotencyKey);

        return $this->attachProviderOrder($payment, $user, $description, $context);
    }

    private function createPaymentRow(User $user, string $payableType, int $payableId, int $amountPaise, string $method, ?string $idempotencyKey): Payment
    {
        return Payment::create([
            'payment_number' => 'PAY_'.date('YmdHis').'_'.strtoupper(Str::random(6)),
            'user_id' => $user->id,
            'payable_type' => $payableType,
            'payable_id' => $payableId,
            'amount' => Money::fromPaise($amountPaise)->major(),
            'amount_paise' => $amountPaise,
            'currency' => self::CURRENCY,
            'method' => $method,
            'gateway' => $this->gatewayName(),
            'status' => 'INITIATED',
            'idempotency_key' => $idempotencyKey ? $this->scopedIdempotencyKey($user, $idempotencyKey) : 'PAY_IDEM_'.Str::uuid()->toString(),
        ]);
    }

    /**
     * Client idempotency keys are unique per user, but the column is unique
     * globally, so the stored key is prefixed with the payer's id.
     */
    private function scopedIdempotencyKey(User $user, string $idempotencyKey): string
    {
        return 'u'.$user->id.':'.$idempotencyKey;
    }

    /**
     * @param  array<string, string>  $context
     */
    private function attachProviderOrder(Payment $payment, User $user, string $description, array $context = []): Payment
    {
        $amountPaise = (int) $payment->amount_paise;
        $payableType = $payment->payable_type;
        $payableId = (int) $payment->payable_id;

        $gateway = $this->gateway();
        $providerOrder = $gateway->createOrder([
            'amount_paise' => $amountPaise,
            'currency' => self::CURRENCY,
            'receipt' => $payment->payment_number,
            'notes' => array_merge([
                'payment_number' => $payment->payment_number,
                'user_id' => $user->id,
                'payable_type' => $payableType,
                'payable_id' => $payableId,
            ], $context),
        ]);

        $orderId = $providerOrder['id'] ?? null;

        if ($orderId) {
            $payment->update([
                'provider_order_id' => $orderId,
                'provider_reference' => $orderId,
                'gateway_response' => $providerOrder,
            ]);
        }

        $this->recordTransition($payment->fresh(), 'INITIATED', $context === [] ? $providerOrder : array_merge($providerOrder, ['context' => $context]), null, null);

        return $payment->fresh();
    }

    /**
     * Book a captured payment: money arrives in the gateway clearing account
     * and the matching revenue is recognised in the service's clearing
     * account. Wallet top-ups are skipped because their own wallet credit
     * already posts Dr payment_clearing / Cr wallet.
     */
    private function postCaptureJournal(Payment $payment): void
    {
        if ($payment->payable_type === Wallet::class) {
            return;
        }

        $revenueAccount = $payment->payable_type === Ride::class
            ? 'ride_revenue_clearing'
            : 'order_revenue_clearing';

        $this->journalService->post(
            sourceType: Payment::class,
            sourceId: $payment->id,
            entryType: 'payment_captured',
            lines: [
                ['account' => 'payment_clearing', 'direction' => 'debit', 'amount' => $payment->amount, 'memo' => 'Payment '.$payment->payment_number],
                ['account' => $revenueAccount, 'direction' => 'credit', 'amount' => $payment->amount],
            ],
            idempotencyKey: 'payment:capture:'.$payment->payment_number,
            description: 'Payment captured for '.($payment->payable_type ? class_basename($payment->payable_type) : 'payable'),
            meta: [
                'method' => $payment->method,
                'gateway' => $payment->gateway,
                'payable' => $payment->payable_type ? class_basename($payment->payable_type) : null,
            ]
        );
    }

    private function applySideEffect(Payment $payment): void
    {
        $user = $payment->user;

        if ($payment->payable_type === Wallet::class) {
            $wallet = $this->topupWalletFor($payment);

            // Legacy top-ups stored the user id as payable_id: those fall
            // back to the wallet implied by the payer's role.
            $walletType = $wallet?->wallet_type ?? match ($user->user_type) {
                'delivery_partner' => 'delivery_partner',
                'driver' => 'driver',
                default => 'customer',
            };

            $this->walletService->credit(
                $user,
                $walletType,
                $payment->amount,
                'TOP_UP',
                Wallet::class,
                (int) ($wallet?->id ?? $payment->payable_id),
                'Wallet top-up for payment '.$payment->payment_number,
                'topup:'.$payment->payment_number,
                ['payment_id' => $payment->id]
            );

            return;
        }

        if ($payment->payable_type === Order::class) {
            $order = Order::find((int) $payment->payable_id);
            if ($order && (int) $order->user_id === (int) $payment->user_id) {
                $this->syncPayableCoverage($order);

                $fresh = $order->fresh();
                if ($fresh && $fresh->payment_status === 'paid' && ! $fresh->delivery_payment_collected_at
                    && strtolower((string) $fresh->payment_method) === 'cash_on_delivery') {
                    // A cash-on-delivery order paid online becomes an online
                    // order so customer and partner UIs show the authoritative
                    // online-paid state (no cash collection expected).
                    $fresh->update(['payment_method' => 'online']);
                }

                if ($fresh && $fresh->payment_status === 'paid') {
                    $this->webhookNotifier?->orderUpdated($fresh);

                    // The order only now becomes visible to the vendor.
                    $orderId = $fresh->id;
                    DB::afterCommit(fn () => BroadcastOrderTracking::dispatch($orderId, [
                        ['type' => 'order_updated'],
                        ['type' => 'vendor_order_updated'],
                    ]));
                }
            }

            return;
        }

        if ($payment->payable_type === Ride::class) {
            $ride = Ride::find((int) $payment->payable_id);
            if ($ride && (int) $ride->user_id === (int) $payment->user_id) {
                $this->syncPayableCoverage($ride);

                // A completed ride paid after the trip: settle its amount due
                // and credit anything paid above the final fare.
                app(RidePaymentService::class)->reconcileCompletedRide($ride->fresh());
            }
        }
    }

    /**
     * The wallet a top-up payment was created for, or null for legacy
     * top-ups whose payable_id held the user id. The wallet type recorded
     * on the INITIATED transition disambiguates a wallet id that happens to
     * equal the user id.
     */
    private function topupWalletFor(Payment $payment): ?Wallet
    {
        if ($payment->payable_type !== Wallet::class) {
            return null;
        }

        $wallet = Wallet::whereKey((int) $payment->payable_id)
            ->where('user_id', $payment->user_id)
            ->first();

        if (! $wallet) {
            return null;
        }

        $marker = PaymentTransaction::where('payment_id', $payment->id)
            ->where('status', 'INITIATED')
            ->orderBy('id')
            ->first();

        return ($marker?->payload['context']['wallet_type'] ?? null) === $wallet->wallet_type ? $wallet : null;
    }

    /**
     * Ensure the delivery amounts being paid are exactly the ones the order was
     * priced with. The order row is authoritative (it was resolved from the
     * destination zone at placement), and the immutable snapshot lets this check
     * catch a partial update or manual tampering without re-pricing against a
     * zone configuration that may have changed since.
     *
     * Legacy orders created before pricing snapshots existed are skipped.
     */
    private function assertOrderDeliveryPricingMatches(Order $order): void
    {
        $snapshot = $order->meta['delivery_pricing'] ?? null;

        if (! is_array($snapshot) || ! array_key_exists('customer_delivery_fee', $snapshot)) {
            return;
        }

        $expected = [
            'delivery_fee' => (float) $snapshot['customer_delivery_fee'],
            'delivery_gst_percent' => (float) ($snapshot['delivery_gst_percent'] ?? 0),
            'delivery_gst_amount' => (float) ($snapshot['delivery_gst_amount'] ?? 0),
            'packaging_fee' => (float) ($snapshot['packaging_charge'] ?? 0),
            'handling_fee' => (float) ($snapshot['handling_fee'] ?? 0),
            'weather_surcharge' => (float) ($snapshot['weather_surcharge'] ?? 0),
        ];

        if (array_key_exists('extra_distance_fee', $snapshot)) {
            $expected['extra_distance_fee'] = (float) $snapshot['extra_distance_fee'];
        }

        foreach ($expected as $field => $value) {
            if (abs((float) $order->{$field} - $value) > 0.009) {
                throw new RuntimeException('Order delivery pricing is inconsistent. Please place the order again.');
            }
        }
    }

    private function syncPayableCoverage(Model $payable): void
    {
        $totalPaise = Money::fromMajor($payable->total_amount ?? ($payable->final_fare ?? $payable->estimated_fare ?? null))->paise();
        $paidPaise = $this->paidAmountForPayable($payable)->paise();

        if ($totalPaise > 0 && $paidPaise >= $totalPaise) {
            $payable->update(['payment_status' => 'paid']);

            return;
        }

        if ($paidPaise > 0) {
            $payable->update(['payment_status' => 'partial_paid']);
        }
    }

    private function recordTransition(Payment $payment, string $status, array $payload, ?string $ip, ?string $agent): void
    {
        PaymentTransaction::create([
            'payment_id' => $payment->id,
            'status' => $status,
            'event_name' => 'payment_'.strtolower($status),
            'payload' => $payload,
            'ip_address' => $ip,
            'user_agent' => $agent,
        ]);
    }

    private function validateMethod(string $method): void
    {
        if (! in_array($method, self::PAYMENT_METHODS, true)) {
            throw new RuntimeException('Invalid payment method');
        }
    }

    /**
     * Refuse any gateway operation (payment, top-up, verification, webhook,
     * refund) while payments resolve to the mock gateway outside
     * local/testing. Public so RefundService applies the same rule: a mock
     * "refund" would mark the refund COMPLETED without moving any money.
     */
    public function assertGatewayUsable(?string $message = null): void
    {
        if ($this->isMock($this->gateway()) && ! app()->environment(['local', 'testing'])) {
            // Never "pay" through the mock gateway outside local/testing, and
            // never fail quietly either: every refused attempt is logged.
            Log::critical('Online payment refused: no payment gateway is configured (mock gateway outside local/testing).', [
                'environment' => app()->environment(),
            ]);

            throw $message === null ? new OnlinePaymentUnavailableException : new OnlinePaymentUnavailableException($message);
        }
    }

    private function isMock(PaymentGatewayInterface $gateway): bool
    {
        return $gateway instanceof MockPaymentProvider;
    }

    private function gatewayName(): string
    {
        return $this->isMock($this->gateway()) ? 'mock' : 'razorpay';
    }

    private function resolveWebhookExecution(WebhookEvent $webhookEvent, string $eventType): ?array
    {
        $payload = $webhookEvent->payload ?? [];
        $entity = $payload['payload'] ?? [];
        $paymentEntity = $entity['payment']['entity'] ?? ($entity['payment'] ?? []);

        if (! is_array($paymentEntity)) {
            $paymentEntity = is_array($entity['payment'] ?? null) ? $entity['payment'] : [];
        }

        $amount = (int) ($paymentEntity['amount'] ?? $paymentEntity['amount_paise'] ?? 0);
        $currency = (string) ($paymentEntity['currency'] ?? 'INR');

        return match ($eventType) {
            'payment.captured', 'order.paid' => [$amount, $currency, 'captured'],
            'payment.failed', 'payment.pending', 'payment.cancelled' => [$amount, $currency, 'failed'],
            default => null,
        };
    }
}
