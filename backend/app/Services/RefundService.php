<?php

namespace App\Services;

use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Models\Ride;
use App\Models\Settlement;
use App\Models\SettlementItem;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Single refund orchestration for Food, Grocery and Ride payables.
 *
 * Reimbursement destinations (exactly one path per refund):
 *   - `wallet`           -> credit the customer wallet once; the gateway
 *                           payment is intentionally NOT refunded.
 *   - `original_payment` -> provider refund through the payment gateway,
 *                           exactly once; the wallet is NOT credited.
 *   - `bank`             -> manual bank settlement; the refund stays in
 *                           PROCESSING until an operator confirms it.
 *
 * Stakeholder reversals on delivered orders are proportional to the refunded
 * share of the order and are recorded as debit settlement items (auditable
 * recovery) instead of deleting the original settlement history. Delivery
 * partner earnings are never reversed by ordinary merchandise refunds.
 */
class RefundService
{
    public const DESTINATION_WALLET = 'wallet';

    public const DESTINATION_ORIGINAL = 'original_payment';

    public const DESTINATION_BANK = 'bank';

    /**
     * How long a claimed gateway call is treated as still in flight (the
     * provider HTTP client times out well before this).
     */
    public const GATEWAY_IN_FLIGHT_SECONDS = 120;

    public function __construct(
        private WalletService $walletService,
        private PaymentService $paymentService,
        private JournalService $journalService,
    ) {}

    /**
     * Currently refundable amount: charged amount minus every refund that
     * is still open or completed (failed/rejected refunds free up balance).
     */
    public function refundableAmount(Payment $payment): Money
    {
        $charged = Money::fromPaise((int) ($payment->amount_paise ?? Money::fromMajor($payment->amount)->paise()));
        $open = 0;

        $refunds = Refund::where('payment_id', $payment->id)
            ->whereNotIn('status', ['FAILED', 'REJECTED'])
            ->get();

        foreach ($refunds as $refund) {
            $open += Money::fromMajor($refund->amount)->paise();
        }

        return Money::fromPaise(max(0, $charged->paise() - $open));
    }

    /**
     * Request a refund. Guards:
     *  - the payment must already be settled (SUCCESS / PARTIALLY_REFUNDED);
     *  - the amount cannot exceed the remaining refundable balance;
     *  - the request is idempotent by idempotency_key (unique constraint).
     */
    public function request(
        User $user,
        Payment $payment,
        Money $amount,
        string $reason,
        ?string $notes = null,
        ?string $idempotencyKey = null,
        string $destination = self::DESTINATION_ORIGINAL
    ): Refund {
        if ((int) $payment->user_id !== (int) $user->id) {
            throw new RuntimeException('Payment does not belong to this account');
        }

        if (! in_array($payment->status, ['SUCCESS', 'PARTIALLY_REFUNDED'], true)) {
            throw new RuntimeException('Payment is not refundable');
        }

        if ($amount->isNegative() || $amount->isZero()) {
            throw new RuntimeException('Refund amount must be positive');
        }

        $destination = $this->normalizeDestination($destination);
        $idempotencyKey ??= 'REF_'.strtoupper(Str::uuid()->toString());

        return DB::transaction(function () use ($user, $payment, $amount, $reason, $notes, $idempotencyKey, $destination) {
            $existing = Refund::where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return $existing;
            }

            $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->first() ?? $payment;

            $remaining = $this->refundableAmount($lockedPayment);
            if ($amount->compareTo($remaining) > 0) {
                throw new RuntimeException('Refund amount exceeds the refundable balance');
            }

            try {
                return Refund::create([
                    'refund_number' => 'REF_'.date('YmdHis').'_'.strtoupper(Str::random(5)),
                    'payment_id' => $lockedPayment->id,
                    'user_id' => $user->id,
                    'refundable_type' => $lockedPayment->payable_type,
                    'refundable_id' => $lockedPayment->payable_id,
                    'amount' => $amount->major(),
                    'currency' => $lockedPayment->currency ?: 'INR',
                    'reason' => $reason,
                    'notes' => $notes,
                    'status' => 'REQUESTED',
                    'idempotency_key' => $idempotencyKey,
                    'meta' => [
                        'payment_number' => $lockedPayment->payment_number,
                        'destination' => $destination,
                    ],
                ]);
            } catch (QueryException $e) {
                if ((string) $e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                    $existing = Refund::where('idempotency_key', $idempotencyKey)->first();
                    if ($existing) {
                        return $existing;
                    }
                }

                throw $e;
            }
        });
    }

    public function approve(Refund $refund, User $admin): Refund
    {
        return DB::transaction(function () use ($refund, $admin) {
            $locked = Refund::whereKey($refund->id)->where('status', 'REQUESTED')->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Refund is not in a requestable state');
            }

            $locked->transitionStatus('APPROVED', [
                'approved_by' => $admin->id,
                'approved_at' => now(),
            ], 'Approved by admin', $admin->id);

            return $locked->fresh();
        });
    }

    /**
     * Execute the money movement for a refund through its recorded
     * destination. Exactly one reimbursement path runs per refund:
     *  - wallet: one wallet credit (idempotent by refund id), no gateway call;
     *  - original_payment: one provider refund (idempotent by provider
     *    reference), never a wallet credit.
     *
     * The gateway call never runs inside a database transaction: the refund
     * is claimed (PROCESSING) in one transaction, the provider is called
     * outside it, and the outcome is finalised in a second transaction.
     * A refund that already carries a provider reference is never sent to
     * the gateway again, so retries cannot double-refund. Safe to call
     * repeatedly.
     */
    public function process(Refund $refund): Refund
    {
        // A refund to the original payment method goes through the gateway.
        // Without a real gateway (mock outside local/testing) it would be
        // "refunded" by the mock provider and marked COMPLETED with no money
        // moved, so refuse it before claiming: it stays in the queue and can
        // be retried once Razorpay is configured, or refunded to the wallet.
        if ($this->normalizeDestination((string) ($refund->meta['destination'] ?? self::DESTINATION_ORIGINAL)) === self::DESTINATION_ORIGINAL
            && ! $refund->provider_reference) {
            $this->paymentService->assertGatewayUsable(
                'No payment gateway is configured, so this refund cannot be sent to the original payment method. Configure Razorpay under Integrations, or refund to the customer wallet.'
            );
        }

        $claim = $this->claimForProcessing($refund);

        if (! empty($claim['reconcile'])) {
            // An earlier gateway attempt has an unknown outcome. Ask the
            // provider (outside any transaction) whether it already created
            // this refund before ever sending a second one.
            try {
                $match = $this->findProviderRefund((string) $claim['provider_payment_id'], $claim['refund']);
            } catch (\Throwable $e) {
                report($e);

                throw new RuntimeException('The refund outcome at the payment gateway is still being confirmed. Try again shortly.', 0, $e);
            }

            $claim = $this->claimForProcessing($refund, ['entity' => $match]);
        }

        if (! empty($claim['bank'])) {
            throw new RuntimeException('Bank refunds are settled manually and cannot be auto-processed');
        }

        if (! $claim['call_gateway']) {
            return $claim['refund']->fresh();
        }

        /** @var Refund $claimed */
        $claimed = $claim['refund'];

        // Original payment method: the provider call runs outside any
        // transaction this service opened, so no row lock is held across
        // the network round-trip.
        try {
            $response = $this->paymentService->gateway()->refund($claim['request']);
        } catch (\Throwable $e) {
            // Only a 4xx answer proves the provider did not create the
            // refund. A timeout, connection error or 5xx may come after the
            // provider accepted it, so the refund stays PROCESSING with an
            // unknown outcome and is reconciled (never blindly re-sent).
            $declined = $e instanceof RequestException && $e->response->clientError();

            DB::transaction(function () use ($claimed, $declined) {
                $locked = Refund::whereKey($claimed->id)->lockForUpdate()->first();

                // A webhook may have completed the refund in the meantime.
                if (! $locked || $locked->provider_reference || strtoupper((string) $locked->status) === 'COMPLETED') {
                    return;
                }

                if ($declined) {
                    $meta = $locked->meta ?? [];
                    unset($meta['gateway_outcome']);
                    $meta['error'] = 'gateway_rejected';
                    $locked->transitionStatus('FAILED', ['meta' => $meta]);

                    return;
                }

                $locked->transitionStatus('PROCESSING', [
                    'meta' => array_merge($locked->meta ?? [], [
                        'error' => 'gateway_error',
                        'gateway_outcome' => 'unknown',
                        'gateway_error_at' => now()->toIso8601String(),
                    ]),
                ]);
            });

            // Log the raw gateway/SDK/driver error but never put that text in
            // a client-visible message.
            report($e);

            throw new RuntimeException('Refund processing failed at the payment gateway.', 0, $e);
        }

        return DB::transaction(function () use ($claimed, $response) {
            $locked = Refund::whereKey($claimed->id)->lockForUpdate()->first();
            $payment = Payment::whereKey($locked->payment_id)->lockForUpdate()->first();

            if (strtoupper((string) $locked->status) === 'COMPLETED') {
                return $locked->fresh();
            }

            if (strtolower((string) ($response['status'] ?? '')) === 'failed') {
                $meta = $locked->meta ?? [];
                unset($meta['gateway_outcome']);
                $meta['provider_response'] = $response;
                $meta['error'] = 'gateway_declined';

                $locked->transitionStatus('FAILED', [
                    'provider_reference' => $response['id'] ?? null,
                    'meta' => $meta,
                ]);

                return $locked->fresh();
            }

            $this->completeGatewayRefund($locked, $payment, $response);

            return $locked->fresh();
        });
    }

    /**
     * Claim a refund for processing under its row lock and decide what has
     * to happen next. Only one caller can ever be told to call the gateway
     * for a given attempt:
     *  - a PROCESSING refund whose gateway call is still in flight is
     *    returned unchanged;
     *  - an attempt with an unknown outcome (timeout / 5xx / crash) asks for
     *    a provider lookup first (`reconcile`), and only re-sends once the
     *    lookup proved the provider holds no refund for it;
     *  - a refund the provider declined (FAILED with a provider reference)
     *    archives that reference and sends a NEW provider refund instead of
     *    being finalised locally.
     *
     * @param  array{entity: array<string, mixed>|null}|null  $lookup  Provider lookup result, once reconciled.
     * @return array<string, mixed>
     */
    private function claimForProcessing(Refund $refund, ?array $lookup = null): array
    {
        return DB::transaction(function () use ($refund, $lookup) {
            $locked = Refund::whereKey($refund->id)
                ->whereIn('status', ['REQUESTED', 'APPROVED', 'PROCESSING', 'FAILED'])
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                $fresh = $refund->fresh();
                if ($fresh && strtoupper((string) $fresh->status) === 'COMPLETED') {
                    return ['refund' => $fresh, 'call_gateway' => false];
                }

                throw new RuntimeException('Refund is not in a processable state');
            }

            $payment = Payment::whereKey($locked->payment_id)->lockForUpdate()->first();

            if (! $payment) {
                throw new RuntimeException('Payment not found for refund');
            }

            $destination = $this->normalizeDestination($locked->meta['destination'] ?? self::DESTINATION_ORIGINAL);

            if ($destination === self::DESTINATION_BANK) {
                $locked->transitionStatus('PROCESSING');

                return ['refund' => $locked, 'bank' => true, 'call_gateway' => false];
            }

            $status = strtoupper((string) $locked->status);
            $meta = $locked->meta ?? [];

            if ($status === 'FAILED' && $locked->provider_reference) {
                // The provider declined this refund (synchronously or via
                // refund.failed). Its reference is history, not proof that
                // money moved: archive it so a retry sends a new refund.
                $meta = $this->archiveFailedProviderReference($meta, (string) $locked->provider_reference);
                $locked->update(['provider_reference' => null, 'meta' => $meta]);
            }

            $hasAttempt = (int) ($meta['gateway_attempts'] ?? 0) > 0;
            $awaitingOutcome = $destination === self::DESTINATION_ORIGINAL
                && ! $locked->provider_reference
                && $hasAttempt
                && ($status === 'PROCESSING' || ($status === 'FAILED' && ($meta['error'] ?? null) === 'gateway_error'));

            if ($awaitingOutcome) {
                $requestedAt = isset($meta['gateway_requested_at']) ? Carbon::parse($meta['gateway_requested_at']) : null;
                $inFlight = $status === 'PROCESSING'
                    && ($meta['gateway_outcome'] ?? null) !== 'unknown'
                    && $requestedAt !== null
                    && $requestedAt->gt(now()->subSeconds(self::GATEWAY_IN_FLIGHT_SECONDS));

                if ($inFlight) {
                    // Another caller is talking to the gateway right now.
                    return ['refund' => $locked, 'call_gateway' => false];
                }

                if ($lookup === null) {
                    return [
                        'refund' => $locked,
                        'call_gateway' => false,
                        'reconcile' => true,
                        'provider_payment_id' => $payment->provider_payment_id,
                    ];
                }

                $entity = $lookup['entity'] ?? null;
                if (is_array($entity) && ! empty($entity['id'])) {
                    if (strtolower((string) ($entity['status'] ?? '')) === 'failed') {
                        $meta = $this->archiveFailedProviderReference($meta, (string) $entity['id']);
                        $locked->update(['meta' => $meta]);
                    } else {
                        // The earlier attempt did reach the provider: adopt it.
                        $locked->update(['provider_reference' => (string) $entity['id']]);
                        $this->completeGatewayRefund($locked, $payment, $entity);

                        return ['refund' => $locked, 'call_gateway' => false];
                    }
                }
            }

            if ($locked->provider_reference) {
                // The provider already accepted this refund (a previous run
                // or the refund.processed webhook); only finalise locally.
                $this->completeGatewayRefund($locked, $payment, null);

                return ['refund' => $locked, 'call_gateway' => false];
            }

            // Remaining refundable balance excluding this refund itself
            // (it is already counted while in REQUESTED/APPROVED state).
            $charged = Money::fromPaise((int) ($payment->amount_paise ?? Money::fromMajor($payment->amount)->paise()));
            $otherOpen = 0;
            foreach (Refund::where('payment_id', $payment->id)
                ->where('id', '!=', $locked->id)
                ->whereNotIn('status', ['FAILED', 'REJECTED'])
                ->get() as $other) {
                $otherOpen += Money::fromMajor($other->amount)->paise();
            }
            $remaining = Money::fromPaise(max(0, $charged->paise() - $otherOpen));

            if (Money::fromMajor($locked->amount)->compareTo($remaining) > 0) {
                throw new RuntimeException('Refund amount exceeds the refundable balance');
            }

            if ($destination === self::DESTINATION_WALLET) {
                // Always reimburse the customer who paid, never whoever
                // happened to record or trigger the refund (e.g. an admin).
                $beneficiary = $payment->user ?? $locked->user;

                if (! $beneficiary) {
                    throw new RuntimeException('Refund beneficiary not found');
                }

                $locked->transitionStatus('PROCESSING');

                $this->walletService->credit(
                    $beneficiary,
                    'customer',
                    $locked->amount,
                    'REFUND',
                    Refund::class,
                    $locked->id,
                    'Refund for '.$locked->refund_number,
                    'refund:wallet:'.$locked->id,
                    [
                        'refund_id' => $locked->id,
                        'payment_number' => $payment->payment_number,
                        'destination' => self::DESTINATION_WALLET,
                        // Lets the journal book the refund against the
                        // payable's revenue clearing account.
                        'payable' => $payment->payable_type ? class_basename($payment->payable_type) : null,
                    ]
                );

                $locked->transitionStatus('COMPLETED', [
                    'processed_at' => now(),
                    'meta' => array_merge($locked->meta ?? [], ['gateway_refunded' => false]),
                ]);

                $this->syncPayableAfterRefund($payment, $locked);

                return ['refund' => $locked, 'call_gateway' => false];
            }

            $meta['gateway_attempts'] = (int) ($meta['gateway_attempts'] ?? 0) + 1;
            $meta['gateway_requested_at'] = now()->toIso8601String();
            unset($meta['error'], $meta['gateway_outcome'], $meta['gateway_refunded']);

            $locked->transitionStatus('PROCESSING', ['meta' => $meta]);

            return [
                'refund' => $locked,
                'call_gateway' => true,
                'request' => [
                    'payment_id' => $payment->provider_payment_id,
                    'amount_paise' => Money::fromMajor($locked->amount)->paise(),
                    'currency' => $locked->currency ?: 'INR',
                    'receipt' => $locked->refund_number,
                    'notes' => [
                        'refund_number' => $locked->refund_number,
                        'refund_id' => (string) $locked->id,
                        'attempt' => (string) $meta['gateway_attempts'],
                        'reason' => $locked->reason,
                    ],
                ],
            ];
        });
    }

    /**
     * Look up a provider refund created for this refund by an earlier
     * attempt (matched on notes.refund_id), skipping references already
     * known to have failed.
     *
     * @return array<string, mixed>|null
     */
    private function findProviderRefund(string $providerPaymentId, Refund $refund): ?array
    {
        if ($providerPaymentId === '') {
            return null;
        }

        $failed = (array) ($refund->meta['failed_provider_refs'] ?? []);

        foreach ($this->paymentService->gateway()->fetchRefunds($providerPaymentId) as $entity) {
            if (! is_array($entity) || empty($entity['id']) || in_array($entity['id'], $failed, true)) {
                continue;
            }

            $notes = is_array($entity['notes'] ?? null) ? $entity['notes'] : [];
            if ((string) ($notes['refund_id'] ?? '') === (string) $refund->id) {
                return $entity;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function archiveFailedProviderReference(array $meta, string $reference): array
    {
        $refs = (array) ($meta['failed_provider_refs'] ?? []);
        if (! in_array($reference, $refs, true)) {
            $refs[] = $reference;
        }
        $meta['failed_provider_refs'] = $refs;
        unset($meta['gateway_refunded']);

        return $meta;
    }

    /**
     * Journal idempotency key for the current gateway attempt. The first
     * attempt keeps the historical key; later attempts get their own so a
     * successful retry is booked even after an earlier booking was reversed.
     */
    private function gatewayJournalKey(Refund $refund): string
    {
        $attempt = (int) ($refund->meta['gateway_attempts'] ?? 0);

        return $attempt > 1
            ? 'refund:gateway:'.$refund->id.':'.$attempt
            : 'refund:gateway:'.$refund->id;
    }

    /**
     * Finalise a refund the payment gateway has accepted: mark it completed,
     * sync the payable and book the journal entry. Idempotent: a completed
     * refund is left untouched. Must run inside a transaction holding the
     * refund row lock.
     *
     * @param  array<string, mixed>|null  $response
     */
    private function completeGatewayRefund(Refund $locked, Payment $payment, ?array $response): void
    {
        if (strtoupper((string) $locked->status) === 'COMPLETED') {
            return;
        }

        $meta = $locked->meta ?? [];
        $meta['gateway_refunded'] = true;
        if ($response !== null) {
            $meta['provider_response'] = $response;
        }
        unset($meta['error'], $meta['gateway_outcome']);
        $meta['journal_key'] = $this->gatewayJournalKey($locked);

        $locked->transitionStatus('COMPLETED', [
            'provider_reference' => $locked->provider_reference ?: ($response['id'] ?? null),
            'processed_at' => $locked->processed_at ?? now(),
            'meta' => $meta,
        ]);

        $this->syncPayableAfterRefund($payment, $locked);

        $this->postGatewayRefundJournal($payment, $locked, $meta['journal_key']);
    }

    /**
     * Apply a Razorpay refund webhook (refund.processed / refund.failed).
     * The refund is matched by provider reference, or by the refund id /
     * refund number carried in the gateway notes. Idempotent: replays and
     * out-of-order deliveries never move money twice.
     *
     * @param  array<string, mixed>  $entity  The `payload.refund.entity` object.
     */
    public function applyGatewayRefundEvent(string $event, array $entity): ?Refund
    {
        return DB::transaction(function () use ($event, $entity) {
            $providerId = $entity['id'] ?? null;
            $notes = is_array($entity['notes'] ?? null) ? $entity['notes'] : [];

            $refund = null;
            if ($providerId) {
                $refund = Refund::where('provider_reference', $providerId)->lockForUpdate()->first();
            }
            if (empty($refund) && ! empty($notes['refund_id'])) {
                $refund = Refund::whereKey((int) $notes['refund_id'])->lockForUpdate()->first();
            }
            if (empty($refund) && ! empty($notes['refund_number'])) {
                $refund = Refund::where('refund_number', $notes['refund_number'])->lockForUpdate()->first();
            }

            if (empty($refund)) {
                return null;
            }

            // An event for an earlier, declined attempt (or for a different
            // provider refund than the one this refund now tracks) must not
            // complete or fail the current attempt.
            if ($providerId) {
                $failedRefs = (array) ($refund->meta['failed_provider_refs'] ?? []);
                if (in_array($providerId, $failedRefs, true)
                    || ($refund->provider_reference && $refund->provider_reference !== $providerId)) {
                    return $refund;
                }
            }

            $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->first();
            if (! $payment) {
                return null;
            }

            // Guard against a webhook for a different gateway payment.
            if (! empty($entity['payment_id']) && $payment->provider_payment_id
                && $entity['payment_id'] !== $payment->provider_payment_id) {
                return null;
            }

            if ($event === 'refund.processed') {
                if (! $refund->provider_reference && $providerId) {
                    $refund->update(['provider_reference' => $providerId]);
                }
                $this->completeGatewayRefund($refund, $payment, null);

                return $refund->fresh();
            }

            if ($event === 'refund.failed') {
                $wasCompleted = strtoupper((string) $refund->status) === 'COMPLETED';

                $refund->transitionStatus('FAILED', [
                    'provider_reference' => $refund->provider_reference ?: $providerId,
                    'meta' => array_merge($refund->meta ?? [], [
                        'error' => 'gateway_refund_failed',
                        'gateway_failed_at' => now()->toIso8601String(),
                    ]),
                ]);

                if ($wasCompleted) {
                    // Undo the booking made on completion with a reversing
                    // entry (journal history is immutable).
                    $booked = JournalEntry::where('idempotency_key', $refund->meta['journal_key'] ?? 'refund:gateway:'.$refund->id)->first();
                    if ($booked) {
                        $this->journalService->reverseEntry($booked, 'Gateway refund failed for '.$refund->refund_number);
                    }
                    $this->syncPayableAfterRefund($payment, $refund);
                }

                return $refund->fresh();
            }

            return $refund;
        });
    }

    /**
     * Book a refund paid back through the original payment method:
     * revenue is given back and the gateway clearing asset shrinks.
     * Wallet refunds are already booked by their own wallet credit
     * (Dr revenue clearing, Cr customer wallet). Each gateway attempt is
     * booked under its own key (see gatewayJournalKey()).
     */
    private function postGatewayRefundJournal(Payment $payment, Refund $refund, string $idempotencyKey): void
    {
        $revenueAccount = $payment->payable_type === Ride::class
            ? 'ride_revenue_clearing'
            : 'order_revenue_clearing';

        $this->journalService->post(
            sourceType: Refund::class,
            sourceId: $refund->id,
            entryType: 'refund_issued',
            lines: [
                ['account' => $revenueAccount, 'direction' => 'debit', 'amount' => $refund->amount, 'memo' => 'Refund '.$refund->refund_number],
                ['account' => 'payment_clearing', 'direction' => 'credit', 'amount' => $refund->amount, 'memo' => 'Refund '.$refund->refund_number],
            ],
            idempotencyKey: $idempotencyKey,
            description: 'Gateway refund for '.$refund->refund_number,
            meta: [
                'destination' => self::DESTINATION_ORIGINAL,
                'payment_number' => $payment->payment_number,
                'payable' => $payment->payable_type ? class_basename($payment->payable_type) : null,
            ]
        );
    }

    public function reject(Refund $refund, User $admin, ?string $reason = null): Refund
    {
        return DB::transaction(function () use ($refund, $admin, $reason) {
            $locked = Refund::whereKey($refund->id)
                ->whereIn('status', ['REQUESTED', 'APPROVED'])
                ->lockForUpdate()
                ->first();

            if (! $locked) {
                throw new RuntimeException('Refund is not in a rejectable state');
            }

            $meta = $locked->meta ?? [];
            $meta['rejected_by'] = $admin->id;
            $meta['rejection_reason'] = $reason;

            $locked->transitionStatus('REJECTED', [
                'meta' => $meta,
            ], $reason, $admin->id);

            return $locked->fresh();
        });
    }

    /**
     * Admin-initiated refund for a CANCELLED prepaid/online order. Reverses
     * the order's financial impact and actually moves the money back through
     * the recorded destination (provider refund by default). Idempotent:
     * a refund already opened for the payment (e.g. the automatic
     * cancellation refund) is reused instead of creating a second one.
     */
    public function refundCancelledOrder(
        Order $order,
        User $admin,
        Money $amount,
        string $reason,
        ?string $notes = null,
        string $destination = self::DESTINATION_ORIGINAL
    ): Refund {
        $refund = DB::transaction(function () use ($order, $admin, $amount, $reason, $notes, $destination) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Order not found');
            }

            if (strtoupper((string) $locked->status) !== 'CANCELLED') {
                throw new RuntimeException('Only a cancelled order can be refunded');
            }

            $idempotencyKey = 'ADMIN_ORDER_REFUND_'.$locked->id;
            $payment = $this->paymentForRefund($locked);

            if (! $payment) {
                throw new RuntimeException('No payment found for this order');
            }

            // Idempotency first: a re-click (or an automatic cancellation
            // refund that already ran) must return the existing refund
            // instead of re-validating a payment that is now REFUNDED.
            $existing = Refund::where('idempotency_key', $idempotencyKey)->lockForUpdate()->first()
                ?? Refund::where('payment_id', $payment->id)
                    ->whereNotIn('status', ['FAILED', 'REJECTED'])
                    ->lockForUpdate()
                    ->first();

            if ($existing) {
                if (strtoupper((string) $existing->status) !== 'COMPLETED') {
                    $this->reverseVendorShareForOrder($locked, (float) $existing->amount, 'admin-order-refund:'.$locked->id);
                    $this->markCommissionsReversed($locked, (float) $existing->amount, 'refund:'.$existing->id);
                }

                return $existing;
            }

            if (! in_array(strtoupper((string) $payment->status), ['SUCCESS', 'PAID', 'PARTIALLY_REFUNDED'], true)) {
                throw new RuntimeException('Payment is not refundable');
            }

            $method = strtolower((string) ($payment->payment_method ?? $payment->method ?? ''));
            $destination = $method === 'wallet'
                ? self::DESTINATION_WALLET
                : $this->normalizeDestination($destination);

            $orderTotal = Money::fromMajor((float) $locked->total_amount);
            if ($amount->isNegative() || $amount->isZero() || $amount->compareTo($orderTotal) > 0) {
                throw new RuntimeException('Refund amount must be between 0 and the order total');
            }

            // Validate against what the payment can still return BEFORE any
            // vendor/commission reversal is written.
            if ($amount->compareTo($this->refundableAmount($payment)) > 0) {
                throw new RuntimeException('Refund amount exceeds the refundable balance');
            }

            $refund = Refund::create([
                'refund_number' => 'REF_'.date('YmdHis').'_'.strtoupper(Str::random(5)),
                'payment_id' => $payment->id,
                // The refund belongs to the order's customer; the admin is
                // recorded as the approving actor, never as the beneficiary.
                'user_id' => $locked->user_id ?? $payment->user_id,
                'refundable_type' => $payment->payable_type,
                'refundable_id' => $payment->payable_id,
                'amount' => $amount->major(),
                'currency' => $payment->currency ?: 'INR',
                'reason' => $reason,
                'notes' => $notes,
                'status' => 'APPROVED',
                'approved_by' => $admin->id,
                'approved_at' => now(),
                'idempotency_key' => $idempotencyKey,
                'meta' => [
                    'source' => 'admin_order_refund',
                    'order_id' => $locked->id,
                    'actor_id' => $admin->id,
                    'destination' => $destination,
                    'reversed_revenue' => true,
                ],
            ]);

            $this->reverseVendorShareForOrder(
                $locked,
                (float) $refund->amount,
                'admin-order-refund:'.$locked->id
            );

            $this->markCommissionsReversed($locked, (float) $refund->amount, 'refund:'.$refund->id);

            return $refund;
        });

        return $this->processAfterCommit($refund);
    }

    /**
     * Run the money movement for a refund whose bookkeeping has already been
     * committed, so the gateway call never happens inside that transaction.
     * Bank refunds stay in PROCESSING for manual settlement.
     */
    private function processAfterCommit(Refund $refund): Refund
    {
        $fresh = $refund->fresh() ?? $refund;
        $status = strtoupper((string) $fresh->status);

        if ($status === 'COMPLETED' || $status === 'REJECTED') {
            return $fresh;
        }

        $destination = $this->normalizeDestination($fresh->meta['destination'] ?? self::DESTINATION_ORIGINAL);
        if ($destination === self::DESTINATION_BANK) {
            if ($status !== 'PROCESSING') {
                $fresh->transitionStatus('PROCESSING');
            }

            return $fresh->fresh();
        }

        return $this->process($fresh);
    }

    /**
     * Admin-approved refund for a DELIVERED order raised via a support
     * ticket. Reverses the vendor/platform shares proportionally (never the
     * delivery partner's earning) and reimburses the customer through the
     * chosen destination.
     */
    public function refundDeliveredOrder(
        Order $order,
        User $admin,
        Money $amount,
        string $reason,
        ?string $notes = null,
        string $destination = self::DESTINATION_WALLET,
        ?int $ticketId = null,
        ?string $idempotencyKey = null,
    ): Refund {
        $refund = DB::transaction(function () use ($order, $amount, $reason, $notes, $destination, $ticketId, $idempotencyKey) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Order not found');
            }

            if (! in_array(strtoupper((string) $locked->status), ['DELIVERED', 'CANCELLED'], true)) {
                throw new RuntimeException('Only a delivered or cancelled order can be refunded through this flow');
            }

            $payment = $this->paymentForRefund($locked);

            if (! $payment) {
                throw new RuntimeException('No payment found for this order');
            }

            if (! in_array(strtoupper((string) $payment->status), ['SUCCESS', 'PAID', 'PARTIALLY_REFUNDED'], true)) {
                throw new RuntimeException('Payment is not refundable');
            }

            $orderTotal = Money::fromMajor((float) $locked->total_amount);
            if ($amount->isNegative() || $amount->isZero() || $amount->compareTo($orderTotal) > 0) {
                throw new RuntimeException('Refund amount must be between 0 and the order total');
            }

            $destination = $this->normalizeDestination($destination);

            // Callers that can refund the same order more than once (e.g.
            // successive grocery item adjustments) pass their own key; the
            // per-ticket / per-order key is only the default.
            $idempotencyKey ??= 'SUPPORT_REFUND_'.($ticketId ?: $locked->id);

            $existing = Refund::where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            // Validate against what the payment can still return BEFORE the
            // vendor share and commissions are reversed, so a refund that
            // cannot be paid never debits the vendor.
            if ($amount->compareTo($this->refundableAmount($payment)) > 0) {
                throw new RuntimeException('Refund amount exceeds the refundable balance');
            }

            $refund = Refund::create([
                'refund_number' => 'REF_'.date('YmdHis').'_'.strtoupper(Str::random(5)),
                'payment_id' => $payment->id,
                'user_id' => $locked->user_id,
                'refundable_type' => $payment->payable_type,
                'refundable_id' => $payment->payable_id,
                'amount' => $amount->major(),
                'currency' => $payment->currency ?: 'INR',
                'reason' => $reason,
                'notes' => $notes,
                'status' => 'REQUESTED',
                'idempotency_key' => $idempotencyKey,
                'meta' => [
                    'source' => 'support_ticket',
                    'ticket_id' => $ticketId,
                    'order_id' => $locked->id,
                    'destination' => $destination,
                    'reversed_revenue' => true,
                ],
            ]);

            $reversed = $this->reverseVendorShareForOrder(
                $locked,
                (float) $refund->amount,
                'support-refund:'.$refund->id
            );

            $this->markCommissionsReversed($locked, (float) $refund->amount, 'refund:'.$refund->id);

            $meta = $refund->meta ?? [];
            $meta['reversed_settlement_ids'] = $reversed['settlement_ids'];
            $meta['vendor_debit_total'] = $reversed['wallet_debited'];
            $meta['vendor_receivable_total'] = $reversed['receivable'];
            $refund->update(['meta' => $meta]);

            return $refund;
        });

        return $this->processAfterCommit($refund);
    }

    /**
     * Repair path for a delivered order that was already refunded outside
     * this orchestrator: re-applies any missing vendor/platform reversal,
     * exactly once per order and settlement.
     */
    public function reconcileDeliveredRefund(Order $order, ?User $admin = null): array
    {
        return DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Order not found');
            }

            $completedRefunds = Refund::where('refundable_type', Order::class)
                ->where('refundable_id', $locked->id)
                ->whereIn('status', ['COMPLETED', 'PROCESSING', 'APPROVED', 'REQUESTED'])
                ->get();

            $refundedTotal = 0.0;
            foreach ($completedRefunds as $refund) {
                $refundedTotal += (float) $refund->amount;
            }

            $payment = $this->paymentForRefund($locked);
            if ($payment) {
                $refundedTotal = max($refundedTotal, (float) $payment->amount - (float) $this->refundableAmount($payment)->major());
            }

            if ($refundedTotal <= 0) {
                return [
                    'order_id' => $locked->id,
                    'vendor_debit' => 0.0,
                    'payment_status' => (string) $locked->payment_status,
                ];
            }

            $reversed = $this->reverseVendorShareForOrder($locked, $refundedTotal, 'reconcile:'.$locked->id);
            $this->markCommissionsReversed($locked, $refundedTotal, 'reconcile:'.$locked->id, cumulative: true);

            if ($payment && strtoupper((string) $payment->status) !== 'REFUNDED') {
                $payment->transitionStatus('REFUNDED');
            }
            $locked->update(['payment_status' => 'REFUNDED']);

            return [
                'order_id' => $locked->id,
                'vendor_debit' => $reversed['wallet_debited'],
                'payment_status' => 'REFUNDED',
            ];
        });
    }

    /**
     * Ride refund helper: reimburses a paid (completed or cancelled) ride.
     *
     * A ride paid online is refunded against its captured payment through
     * the chosen destination. A ride paid from the wallet or in cash has no
     * gateway payment, so it is always credited to the customer's wallet.
     * The total refunded for a ride never exceeds its fare: every open or
     * completed refund of the ride counts against it.
     *
     * Driver earnings for a completed ride are not rewritten; a recovery note
     * is recorded on the refund instead.
     *
     * `$idempotencyKey` defaults to one refund per ride (the admin cancel
     * flow); support tickets and repeat admin refunds pass their own key.
     */
    public function refundRide(
        Ride $ride,
        User $admin,
        Money $amount,
        string $reason,
        ?string $notes = null,
        string $destination = self::DESTINATION_ORIGINAL,
        ?string $idempotencyKey = null,
        array $extraMeta = [],
    ): Refund {
        $refund = DB::transaction(function () use ($ride, $admin, $amount, $reason, $notes, $destination, $idempotencyKey, $extraMeta) {
            $locked = Ride::whereKey($ride->id)->lockForUpdate()->first();

            if (! $locked) {
                throw new RuntimeException('Ride not found');
            }

            $idempotencyKey ??= 'RIDE_REFUND_'.$locked->id;

            $existing = Refund::where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            if (! in_array(strtoupper((string) $locked->status), [Ride::STATUS_COMPLETED, Ride::STATUS_CANCELLED], true)) {
                throw new RuntimeException('Only a completed or cancelled ride can be refunded');
            }

            $fare = Money::fromMajor($locked->payableAmount());
            if ($amount->isNegative() || $amount->isZero() || $amount->compareTo($fare) > 0) {
                throw new RuntimeException('Refund amount must be between 0 and the ride fare');
            }

            // Prefer the captured payment: a ride can also carry earlier
            // failed or abandoned attempts.
            $payment = $this->paymentForRefund($locked);
            $captured = $payment && in_array(strtoupper((string) $payment->status), ['SUCCESS', 'PAID', 'PARTIALLY_REFUNDED'], true);

            $method = strtolower((string) $locked->payment_method);
            $settledOffline = in_array($method, ['wallet', 'cash'], true)
                && in_array(strtoupper((string) $locked->payment_status), [Ride::PAYMENT_STATUS_PAID, 'PARTIALLY_REFUNDED'], true);

            if (! $captured && ! $settledOffline) {
                throw new RuntimeException($payment
                    ? 'Payment is not refundable'
                    : 'This ride has no settled payment to refund');
            }

            if ($amount->compareTo($this->rideRefundableAmount($locked)) > 0) {
                throw new RuntimeException('Refund amount exceeds the refundable balance');
            }

            if ($captured && $amount->compareTo($this->refundableAmount($payment)) > 0) {
                throw new RuntimeException('Refund amount exceeds the refundable balance');
            }

            $meta = array_merge($extraMeta, [
                'source' => $extraMeta['source'] ?? 'ride_refund',
                'ride_id' => $locked->id,
                'ride_number' => $locked->ride_number,
                'destination' => $captured ? $this->normalizeDestination($destination) : self::DESTINATION_WALLET,
                'initiated_by' => $admin->id,
            ]);
            if (strtoupper((string) $locked->status) === Ride::STATUS_COMPLETED && $locked->earning) {
                $meta['driver_recovery_note'] = 'Driver earning for ride '.$locked->ride_number.' is retained; recovery must be settled out of band.';
            }

            if ($captured) {
                return Refund::create([
                    'refund_number' => 'REF_'.date('YmdHis').'_'.strtoupper(Str::random(5)),
                    'payment_id' => $payment->id,
                    'user_id' => $locked->user_id,
                    'refundable_type' => $payment->payable_type,
                    'refundable_id' => $payment->payable_id,
                    'amount' => $amount->major(),
                    'currency' => $payment->currency ?: 'INR',
                    'reason' => Str::limit($reason, 30, ''),
                    'notes' => $notes,
                    'status' => 'REQUESTED',
                    'idempotency_key' => $idempotencyKey,
                    'meta' => $meta,
                ]);
            }

            // Wallet- or cash-paid ride: no gateway payment exists, so the
            // customer is reimbursed to the wallet inside this transaction.
            $beneficiary = $locked->user;
            if (! $beneficiary) {
                throw new RuntimeException('Refund beneficiary not found');
            }

            $meta['paid_via'] = $method;

            $refund = Refund::create([
                'refund_number' => 'REF_'.date('YmdHis').'_'.strtoupper(Str::random(5)),
                'payment_id' => null,
                'user_id' => $locked->user_id,
                'refundable_type' => Ride::class,
                'refundable_id' => $locked->id,
                'amount' => $amount->major(),
                'currency' => 'INR',
                'reason' => Str::limit($reason, 30, ''),
                'notes' => $notes,
                'status' => 'REQUESTED',
                'idempotency_key' => $idempotencyKey,
                'meta' => $meta,
            ]);

            $refund->transitionStatus('PROCESSING');

            $this->walletService->credit(
                $beneficiary,
                'customer',
                $refund->amount,
                'REFUND',
                Refund::class,
                $refund->id,
                'Refund for '.$refund->refund_number,
                'refund:wallet:'.$refund->id,
                [
                    'refund_id' => $refund->id,
                    'ride_id' => $locked->id,
                    'destination' => self::DESTINATION_WALLET,
                    'payable' => 'Ride',
                ]
            );

            $refund->transitionStatus('COMPLETED', [
                'processed_at' => now(),
                'meta' => array_merge($refund->meta ?? [], ['gateway_refunded' => false]),
            ]);

            $completed = (float) Refund::where('refundable_type', Ride::class)
                ->where('refundable_id', $locked->id)
                ->where('status', 'COMPLETED')
                ->sum('amount');
            $locked->update([
                'payment_status' => $completed + 0.005 >= $locked->payableAmount() ? 'REFUNDED' : 'PARTIALLY_REFUNDED',
            ]);

            return $refund;
        });

        return $this->processAfterCommit($refund);
    }

    /**
     * What can still be refunded on a ride: its fare minus every refund of
     * the ride that is open or completed (failed/rejected ones free it up).
     */
    public function rideRefundableAmount(Ride $ride): Money
    {
        $fare = Money::fromMajor($ride->payableAmount())->paise();
        $open = 0;

        foreach (Refund::where('refundable_type', Ride::class)
            ->where('refundable_id', $ride->id)
            ->whereNotIn('status', ['FAILED', 'REJECTED'])
            ->get() as $refund) {
            $open += Money::fromMajor($refund->amount)->paise();
        }

        return Money::fromPaise(max(0, $fare - $open));
    }

    /**
     * Server-side refund position of a ride for the admin panel: what was
     * paid, what has been refunded, what remains and whether a refund can be
     * issued right now (with the reason when it cannot).
     *
     * @return array<string, mixed>
     */
    public function rideRefundSummary(Ride $ride): array
    {
        $payment = Payment::where('payable_type', Ride::class)
            ->where('payable_id', $ride->id)
            ->whereIn('status', ['SUCCESS', 'PAID', 'PARTIALLY_REFUNDED', 'REFUNDED'])
            ->whereNull('duplicate_of_payment_id')
            ->orderByDesc('id')
            ->first();

        $method = strtolower((string) $ride->payment_method);
        $paymentStatus = strtoupper((string) $ride->payment_status);
        $settledOffline = in_array($method, ['wallet', 'cash'], true)
            && in_array($paymentStatus, [Ride::PAYMENT_STATUS_PAID, 'PARTIALLY_REFUNDED', 'REFUNDED'], true);
        $paid = $payment ? (float) $payment->amount : ($settledOffline ? $ride->payableAmount() : 0.0);

        $refunds = Refund::where('refundable_type', Ride::class)->where('refundable_id', $ride->id)->get();
        $refunded = (float) $refunds->where('status', 'COMPLETED')->sum('amount');
        $pending = (float) $refunds->whereNotIn('status', ['COMPLETED', 'FAILED', 'REJECTED'])->sum('amount');

        $remaining = $this->rideRefundableAmount($ride)->major();
        if ($payment) {
            $remaining = min($remaining, $this->refundableAmount($payment)->major());
        } elseif (! $settledOffline) {
            $remaining = 0.0;
        }

        $blockReason = null;
        if (! in_array(strtoupper((string) $ride->status), [Ride::STATUS_COMPLETED, Ride::STATUS_CANCELLED], true)) {
            $blockReason = 'Only a completed or cancelled ride can be refunded.';
        } elseif (! $payment && ! $settledOffline) {
            $blockReason = 'This ride has no settled payment to refund.';
        } elseif ($remaining <= 0) {
            $blockReason = 'No refundable amount remaining.';
        }

        return [
            'original_paid_amount' => round($paid, 2),
            'previously_refunded_amount' => round($refunded, 2),
            'pending_refund_amount' => round($pending, 2),
            'remaining_refundable_amount' => round(max(0.0, $remaining), 2),
            'paid_via' => $payment ? 'online' : $method,
            // Wallet and cash rides can only be refunded to the wallet.
            'allowed_destinations' => $payment
                ? [self::DESTINATION_WALLET, self::DESTINATION_ORIGINAL]
                : [self::DESTINATION_WALLET],
            'can_approve_refund' => $blockReason === null,
            'approval_block_reason' => $blockReason,
        ];
    }

    /**
     * Proportional vendor/platform reversal for a refunded order.
     *
     * A partial refund never deletes the original settlement history: a
     * debit settlement item (auditable recovery) is written instead and the
     * settlement's net payable is reduced by the same amount. The vendor
     * wallet is debited only up to its spendable balance; the remainder
     * stays as a receivable inside the settlement.
     *
     * @return array{settlement_ids: array<int>, wallet_debited: float, receivable: float}
     */
    private function reverseVendorShareForOrder(Order $order, float $refundAmount, string $idempotencyPrefix): array
    {
        $result = ['settlement_ids' => [], 'wallet_debited' => 0.0, 'receivable' => 0.0];

        if ($refundAmount <= 0) {
            return $result;
        }

        $orderTotal = max(0.0001, (float) $order->total_amount);
        $ratio = min(1.0, $refundAmount / $orderTotal);
        $isFull = abs($refundAmount - (float) $order->total_amount) < 0.005;

        $netRecorded = (float) ($order->net_vendor_payout ?? 0);
        $reversalNet = $isFull ? round($netRecorded, 2) : round($netRecorded * $ratio, 2);

        if ($reversalNet <= 0) {
            return $result;
        }

        $existingItems = SettlementItem::where('source_type', 'order')
            ->where('source_id', $order->id)
            ->lockForUpdate()
            ->get();

        $settlementIds = $existingItems->pluck('settlement_id')
            ->merge(
                SettlementItem::where('source_type', 'refund')
                    ->where('meta->order_id', $order->id)
                    ->pluck('settlement_id')
            )
            ->unique()
            ->values();

        foreach ($settlementIds as $settlementId) {
            $settlement = Settlement::whereKey($settlementId)->lockForUpdate()->first();

            if (! $settlement) {
                continue;
            }
            if ($settlement->party_type === 'delivery_partner' || $settlement->delivery_partner_id !== null) {
                continue;
            }

            $alreadyReversed = SettlementItem::where('settlement_id', $settlement->id)
                ->where('source_type', 'refund')
                ->where('meta->order_id', $order->id)
                ->exists();

            if ($alreadyReversed) {
                $result['settlement_ids'][] = (int) $settlement->id;

                continue;
            }

            SettlementItem::create([
                'settlement_id' => $settlement->id,
                'source_type' => 'refund',
                'source_id' => $order->id,
                'amount' => $reversalNet,
                'direction' => 'debit',
                'description' => 'Refund reversal for order '.$order->order_number,
                'meta' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'reversal_ratio' => round($ratio, 6),
                    'refund_amount' => $refundAmount,
                    'idempotency_prefix' => $idempotencyPrefix,
                ],
            ]);

            // The debit line above is the correction; the totals follow from
            // the settlement's items and are never edited in place.
            $settlement->recalculateTotals();

            if ((float) $settlement->net_payable <= 0.0) {
                $settlement->transitionStatus('REVERSED', reason: 'Refunds reversed the full net payable', context: ['order_id' => $order->id]);
            }

            $result['settlement_ids'][] = (int) $settlement->id;

            if (! $order->vendor?->user) {
                $result['receivable'] += $reversalNet;

                continue;
            }

            $available = $this->walletService->availableForUpdate($order->vendor->user, 'vendor')->paise();
            $wanted = Money::fromMajor($reversalNet)->paise();
            $toDebit = min($available, $wanted);

            if ($toDebit > 0) {
                $this->walletService->debit(
                    $order->vendor->user,
                    'vendor',
                    Money::fromPaise($toDebit)->major(),
                    'REVERSAL',
                    Settlement::class,
                    $settlement->id,
                    'Refund reversal for order '.$order->order_number,
                    $idempotencyPrefix.':settlement:'.$settlement->id,
                    [
                        'order_id' => $order->id,
                        'settlement_id' => $settlement->id,
                        'source' => 'refund_reconciliation',
                    ]
                );
                $result['wallet_debited'] += Money::fromPaise($toDebit)->major();
            }

            $remainder = Money::fromPaise($wanted - $toDebit)->major();
            if ($remainder > 0) {
                $result['receivable'] += $remainder;
            }
        }

        return $result;
    }

    /**
     * Commission reversal for a refunded order. The commission row is never
     * rewritten: the refunded share is booked as an append-only
     * CommissionReversal entry, idempotent per commission and reversal key.
     * `$cumulative` marks `$refundAmount` as the order's total refunded so far.
     */
    private function markCommissionsReversed(Order $order, float $refundAmount, ?string $reversalKey = null, bool $cumulative = false): void
    {
        app(CommissionReversalService::class)->reverseForOrderRefund(
            order: $order,
            refundAmount: $refundAmount,
            reversalKey: $reversalKey ?? 'refund-amount:'.number_format($refundAmount, 2, '.', ''),
            cumulative: $cumulative,
            referenceType: str_starts_with((string) $reversalKey, 'refund:') ? Refund::class : Order::class,
            referenceId: str_starts_with((string) $reversalKey, 'refund:') ? (int) substr((string) $reversalKey, 7) : $order->id,
            recordedBy: auth('sanctum')->id(),
        );
    }

    /**
     * Keep payment, order and ride statuses in step with the completed
     * refund amount. Every refund has exactly one reimbursement outcome, so
     * the payable status is derived from completed refunds only.
     */
    private function syncPayableAfterRefund(Payment $payment, Refund $refund): void
    {
        $completed = 0.0;
        foreach (Refund::where('payment_id', $payment->id)->where('status', 'COMPLETED')->get() as $row) {
            $completed += (float) $row->amount;
        }

        $paid = (float) $payment->amount;
        $fullyRefunded = $completed + 0.005 >= $paid;

        $fundsPayable = $this->paymentFundsPayable($payment);

        if ($completed <= 0.0) {
            // No completed refund remains (e.g. the gateway reported a
            // refund as failed after it was booked): the payment stands.
            $payment->transitionStatus('SUCCESS');
            if (! $fundsPayable) {
                return;
            }
            $payable = $payment->payable;
            if ($payable instanceof Order) {
                $payable->update(['payment_status' => 'paid', 'refund_amount' => 0, 'refund_status' => 'failed']);
            } elseif ($payable instanceof Ride) {
                $payable->update(['payment_status' => 'paid']);
            }

            return;
        }

        $payment->transitionStatus($fullyRefunded ? 'REFUNDED' : 'PARTIALLY_REFUNDED');

        // Refunding a duplicate capture leaves the payable alone: the
        // original payment still fully pays for it (and an Order update to
        // REFUNDED would release its coupon).
        if (! $fundsPayable) {
            return;
        }

        $payable = $payment->payable;

        if ($payable instanceof Order) {
            $payable->update([
                'payment_status' => $fullyRefunded ? 'REFUNDED' : 'PARTIALLY_REFUNDED',
                'refund_amount' => $completed,
                'refund_status' => $fullyRefunded ? 'completed' : 'partial',
                'refunded_at' => $fullyRefunded ? now() : ($payable->refunded_at ?? null),
            ]);
        }

        if ($payable instanceof Ride) {
            $payable->update([
                'payment_status' => $fullyRefunded ? 'REFUNDED' : 'PARTIALLY_REFUNDED',
            ]);
        }
    }

    /**
     * The payment a refund of an order/ride should run against: the newest
     * captured, still-refundable, non-duplicate payment. A payable can carry
     * failed or abandoned attempts and refunded duplicate captures, which
     * must never be picked just because they have the lowest id. Falls back
     * to the newest settled payment (so idempotent lookups of an already
     * refunded payment still work), then to any payment. Locks the row.
     */
    public function paymentForRefund(Model $payable): ?Payment
    {
        $base = fn () => Payment::where('payable_type', get_class($payable))
            ->where('payable_id', $payable->getKey());

        return $base()
            ->whereIn('status', ['SUCCESS', 'PAID', 'PARTIALLY_REFUNDED'])
            ->whereNull('duplicate_of_payment_id')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first()
            ?? $base()
                ->where('status', 'REFUNDED')
                ->whereNull('duplicate_of_payment_id')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first()
            ?? $base()->orderByDesc('id')->lockForUpdate()->first();
    }

    /**
     * Whether a payment pays for its payable. A duplicate capture (or one
     * flagged for automatic refund as a duplicate) does not, so refunding it
     * must never change the payable's own payment/refund state.
     */
    private function paymentFundsPayable(Payment $payment): bool
    {
        if ($payment->duplicate_of_payment_id) {
            return false;
        }

        return ! PaymentTransaction::where('payment_id', $payment->id)
            ->where('status', 'AUTO_REFUND_PENDING')
            ->get()
            ->contains(fn (PaymentTransaction $transaction) => ($transaction->payload['reason'] ?? null) === 'duplicate');
    }

    private function normalizeDestination(string $destination): string
    {
        $destination = strtolower(trim($destination));

        return in_array($destination, [self::DESTINATION_WALLET, self::DESTINATION_ORIGINAL, self::DESTINATION_BANK], true)
            ? $destination
            : self::DESTINATION_ORIGINAL;
    }

    /**
     * Kept for backward compatibility with callers that still hold a
     * wallet transaction reference type check.
     */
    public function hasWalletCredit(Refund $refund): bool
    {
        return WalletTransaction::where('reference_type', Refund::class)
            ->where('reference_id', $refund->id)
            ->where('direction', 'credit')
            ->exists();
    }
}
