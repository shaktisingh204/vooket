<?php

namespace App\Services\Ride;

use App\Exceptions\RideActionException;
use App\Models\Ride;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\PaymentService;
use App\Services\WalletService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The customer's money position on a ride once its final fare is known:
 * what was paid (online, wallet, cash to the driver), what is still due,
 * and any overpayment that is credited back to the customer wallet.
 *
 * Policy:
 *  - an online ride may complete while (part of) its fare is unpaid; the
 *    customer then pays the amount due from the app (Razorpay or wallet)
 *    and cannot book another ride until they do;
 *  - a final fare above what was paid is collected as the difference only;
 *  - a final fare below what was paid is credited to the customer wallet.
 */
class RidePaymentService
{
    /** Ride payment statuses that already account for the fare. */
    public const SETTLED_STATUSES = ['PAID', 'paid'];

    /** Ride payment statuses after a refund: nothing more is ever collected. */
    public const REFUNDED_STATUSES = ['REFUNDED', 'PARTIALLY_REFUNDED', 'refunded', 'partially_refunded'];

    /** Idempotency prefix of the wallet credit for a fare below what was paid. */
    private const EXCESS_KEY_PREFIX = 'ride:fare-excess:';

    public function __construct(
        private PaymentService $paymentService,
        private WalletService $walletService,
    ) {}

    /**
     * Money position of a ride against its current fare (the final fare
     * once known, the estimate before).
     *
     * @return array{fare: float, paid: float, paid_online_or_wallet: float, cash_collected: float, amount_due: float, excess: float, excess_credited: float, payable_now: bool}
     */
    public function summary(Ride $ride): array
    {
        $fare = Money::fromMajor($ride->payableAmount());
        $status = (string) $ride->payment_status;
        $cancelled = in_array($ride->status, [Ride::STATUS_CANCELLED, Ride::STATUS_NO_DRIVER_FOUND], true);

        $recorded = $this->paymentService->paidForPayable($ride);
        $cash = $ride->cash_collected ? Money::fromMajor($ride->cash_collected_amount ?? 0) : Money::zero();
        $covered = $recorded->add($cash);

        // A ride marked paid with no recorded money behind it (an admin or a
        // pre-ledger record) is trusted as paid rather than billed again.
        if ($covered->isZero() && in_array($status, self::SETTLED_STATUSES, true)) {
            $covered = $fare;
        }

        $due = $fare->sub($covered);
        $due = ($due->isNegative() || $cancelled || in_array($status, self::REFUNDED_STATUSES, true)) ? Money::zero() : $due;

        $excess = $covered->sub($fare);
        $excess = ($excess->isNegative() || $cancelled) ? Money::zero() : $excess;

        return [
            'fare' => (float) $fare->major(),
            'paid' => (float) $covered->major(),
            'paid_online_or_wallet' => (float) $recorded->major(),
            'cash_collected' => (float) $cash->major(),
            'amount_due' => (float) $due->major(),
            'excess' => (float) $excess->major(),
            'excess_credited' => (float) $this->excessCredited($ride)->major(),
            // The customer settles a balance from the app once the trip is over.
            'payable_now' => $ride->status === Ride::STATUS_COMPLETED && $due->paise() > 0,
        ];
    }

    /**
     * Customer-facing summary, cheap for history lists: a ride that is
     * cancelled, still being searched for, or already paid with no fare
     * adjustment needs no ledger queries.
     *
     * @return array{fare: float, amount_due: float, excess_credited: float, payable_now: bool}
     */
    public function customerSummary(Ride $ride): array
    {
        $needsLedger = in_array($ride->status, [
            Ride::STATUS_DRIVER_ARRIVED,
            Ride::STATUS_IN_PROGRESS,
            Ride::STATUS_COMPLETED,
        ], true) && (! in_array((string) $ride->payment_status, self::SETTLED_STATUSES, true) || isset($ride->meta['fare_adjustment']));

        if (! $needsLedger) {
            return [
                'fare' => $ride->payableAmount(),
                'amount_due' => 0.0,
                'excess_credited' => (float) ($ride->meta['fare_adjustment']['credited'] ?? 0),
                'payable_now' => false,
            ];
        }

        $summary = $this->summary($ride);

        return [
            'fare' => $summary['fare'],
            'amount_due' => $summary['amount_due'],
            'excess_credited' => $summary['excess_credited'],
            'payable_now' => $summary['payable_now'],
        ];
    }

    /**
     * Pay the amount still due on a completed ride from the customer wallet.
     * Serialised on the ride row: a replay (or a concurrent second request)
     * finds nothing due and debits nothing.
     *
     * @return array{ride: Ride, amount: float, already_paid: bool}
     */
    public function payDueFromWallet(Ride $ride, User $user): array
    {
        return DB::transaction(function () use ($ride, $user) {
            $locked = Ride::query()->lockForUpdate()->find($ride->id);

            if (! $locked || (int) $locked->user_id !== (int) $user->id) {
                throw new RideActionException('Ride not found', 404);
            }

            if ($locked->status !== Ride::STATUS_COMPLETED) {
                throw new RideActionException('This ride can be paid from the app once the trip is complete.', 409);
            }

            $summary = $this->summary($locked);
            $due = Money::fromMajor($summary['amount_due']);

            if ($due->paise() <= 0) {
                return ['ride' => $locked->fresh(), 'amount' => 0.0, 'already_paid' => true];
            }

            try {
                $this->walletService->debit(
                    $user,
                    'customer',
                    $due->major(),
                    'DEBIT',
                    Ride::class,
                    $locked->id,
                    "Ride fare due ({$locked->ride_number})",
                    'ride:'.$locked->id.':due:'.Money::fromMajor($summary['paid_online_or_wallet'])->paise(),
                    ['service' => 'ride', 'ride_number' => $locked->ride_number, 'reason' => 'amount_due']
                );
            } catch (RuntimeException) {
                throw new RideActionException('Your wallet balance is not enough to pay ₹'.number_format((float) $due->major(), 2).'. Top up your wallet or pay online.', 422);
            }

            $this->markSettledIfCovered($locked);

            return ['ride' => $locked->fresh(), 'amount' => (float) $due->major(), 'already_paid' => false];
        });
    }

    /**
     * After money arrives for a completed ride (online capture or wallet
     * payment): mark it paid once covered and credit any overpayment to the
     * customer wallet. Expects the ride row to be locked by the caller.
     */
    public function reconcileCompletedRide(Ride $ride): void
    {
        if ($ride->status !== Ride::STATUS_COMPLETED) {
            return;
        }

        $this->markSettledIfCovered($ride);
        $this->creditExcess($ride);
    }

    /**
     * Credit the part of what the customer paid above the final fare to the
     * customer wallet. Idempotent per cumulative excess: replays (and a
     * second call with nothing new) never credit twice.
     */
    public function creditExcess(Ride $ride): ?WalletTransaction
    {
        if (! $ride->user || in_array((string) $ride->payment_status, self::REFUNDED_STATUSES, true)) {
            return null;
        }

        $summary = $this->summary($ride);
        $excess = Money::fromMajor($summary['excess']);
        $toCredit = $excess->sub($this->excessCredited($ride));

        if ($toCredit->paise() <= 0) {
            return null;
        }

        $transaction = $this->walletService->credit(
            $ride->user,
            'customer',
            $toCredit->major(),
            'REFUND',
            Ride::class,
            $ride->id,
            "Fare difference for ride #{$ride->ride_number} (final fare below the amount paid)",
            self::EXCESS_KEY_PREFIX.$ride->id.':'.$excess->paise(),
            ['service' => 'ride', 'payable' => 'Ride', 'ride_number' => $ride->ride_number, 'reason' => 'final_fare_below_paid']
        );

        $meta = $ride->meta ?? [];
        $meta['fare_adjustment'] = [
            'type' => 'credit',
            'destination' => 'wallet',
            'credited' => (float) $this->excessCredited($ride)->major(),
            'final_fare' => $summary['fare'],
            'paid' => $summary['paid'],
            'at' => now()->toISOString(),
        ];
        $ride->forceFill(['meta' => $meta])->save();

        return $transaction;
    }

    /**
     * The open balance a customer must settle before booking again: the
     * oldest completed ride that finished with an online amount due.
     */
    public function unpaidCompletedRide(User $user): ?Ride
    {
        $candidates = Ride::where('user_id', $user->id)
            ->where('status', Ride::STATUS_COMPLETED)
            ->whereNotIn('payment_status', array_merge(self::SETTLED_STATUSES, self::REFUNDED_STATUSES))
            ->orderBy('id')
            ->limit(10)
            ->get();

        foreach ($candidates as $ride) {
            if (isset($ride->meta['payment_due']) && $this->summary($ride)['amount_due'] > 0) {
                return $ride;
            }
        }

        return null;
    }

    private function markSettledIfCovered(Ride $ride): void
    {
        if ($this->summary($ride)['amount_due'] > 0) {
            return;
        }

        $meta = $ride->meta ?? [];

        if (isset($meta['payment_due']) && ! isset($meta['payment_due']['settled_at'])) {
            $meta['payment_due']['settled_at'] = now()->toISOString();
        }

        $ride->forceFill([
            'payment_status' => Ride::PAYMENT_STATUS_PAID,
            'meta' => $meta,
        ])->save();
    }

    private function excessCredited(Ride $ride): Money
    {
        $sum = WalletTransaction::where('reference_type', Ride::class)
            ->where('reference_id', $ride->id)
            ->where('type', 'REFUND')
            ->where('direction', 'credit')
            ->where('status', 'completed')
            ->where('idempotency_key', 'like', self::EXCESS_KEY_PREFIX.$ride->id.':%')
            ->get()
            ->reduce(fn (Money $carry, WalletTransaction $row) => $carry->add(Money::fromMajor($row->amount)), Money::zero());

        return $sum;
    }
}
