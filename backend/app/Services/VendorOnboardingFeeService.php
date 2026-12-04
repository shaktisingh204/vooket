<?php

namespace App\Services;

use App\Models\Vendor;
use App\Models\VendorFeeInvoice;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Lifecycle of the one-time vendor listing fee.
 *
 * A vendor that has just been approved sees the onboarding fee screen and
 * picks one of two paths:
 *  - prepay: pay the full `fee_total` once through the gateway
 *      (choosePrepay → initiates one `VendorFeeInvoice`; `markPrepaidPaid`
 *      flips it to paid and the vendor's status to 'prepaid'/'completed').
 *  - emi:    split the fee across N months
 *      (chooseEmi → records the schedule and the per-installment amount;
 *      `collectInstallmentFromPayout` is called at the end of every
 *      successful vendor payout, deducting one installment at a time until
 *      the schedule is cleared).
 *
 * The service guards every transition with the current status so a vendor
 * cannot stack schedules or double-charge themselves.
 */
class VendorOnboardingFeeService
{
    /** Resolve the fee total for a vendor, falling back to the configured default. */
    public function feeTotalFor(Vendor $vendor): float
    {
        return (float) ($vendor->onboarding_fee_total ?? config('onboarding.fee_amount'));
    }

    /**
     * Snapshot shown to the vendor app and the admin (pure read, no writes).
     */
    public function snapshot(Vendor $vendor): array
    {
        $total = $this->feeTotalFor($vendor);
        $paid = (float) ($vendor->onboarding_fee_paid ?? 0);

        return [
            'status' => $vendor->onboarding_fee_status ?? Vendor::FEE_STATUS_PENDING,
            'mode' => $vendor->onboarding_fee_mode,
            'total' => $total,
            'paid' => $paid,
            'outstanding' => max(0.0, $total - $paid),
            'emi_months' => $vendor->onboarding_fee_emi_months,
            'emi_per_installment' => $vendor->onboarding_fee_per_installment !== null
                ? (float) $vendor->onboarding_fee_per_installment
                : null,
            'emi_installments_paid' => $vendor->feeInvoices()
                ->where('kind', VendorFeeInvoice::KIND_EMI)
                ->where('status', VendorFeeInvoice::STATUS_PAID)
                ->count(),
            'chosen_at' => optional($vendor->onboarding_fee_chosen_at)->toIso8601String(),
            'completed_at' => optional($vendor->onboarding_fee_completed_at)->toIso8601String(),
            'available_emi_months' => config('onboarding.emi_months', [3, 6, 12]),
        ];
    }

    /** Start a prepay: create (or reuse) a pending VendorFeeInvoice for the full fee. */
    public function choosePrepay(Vendor $vendor): VendorFeeInvoice
    {
        $this->assertCanChoose($vendor);

        return DB::transaction(function () use ($vendor) {
            $existing = $vendor->feeInvoices()
                ->where('kind', VendorFeeInvoice::KIND_PREPAY)
                ->where('status', VendorFeeInvoice::STATUS_PENDING)
                ->first();

            $invoice = $existing ?? VendorFeeInvoice::create([
                'vendor_id' => $vendor->id,
                'kind' => VendorFeeInvoice::KIND_PREPAY,
                'amount' => $this->feeTotalFor($vendor),
                'status' => VendorFeeInvoice::STATUS_PENDING,
            ]);

            $vendor->forceFill([
                'onboarding_fee_total' => $this->feeTotalFor($vendor),
                'onboarding_fee_mode' => Vendor::FEE_MODE_PREPAY,
                'onboarding_fee_chosen_at' => $vendor->onboarding_fee_chosen_at ?? now(),
            ])->save();

            return $invoice;
        });
    }

    /** Commit to an EMI schedule. Vendor goes live immediately; installments pulled from payouts. */
    public function chooseEmi(Vendor $vendor, int $months): array
    {
        $this->assertCanChoose($vendor);

        $allowed = (array) config('onboarding.emi_months', [3, 6, 12]);
        if (! in_array($months, $allowed, true)) {
            throw new RuntimeException('EMI term must be one of '.implode(', ', $allowed).' months');
        }

        $total = $this->feeTotalFor($vendor);
        $perInstallment = round($total / $months, 2);

        $vendor->forceFill([
            'onboarding_fee_total' => $total,
            'onboarding_fee_mode' => Vendor::FEE_MODE_EMI,
            'onboarding_fee_emi_months' => $months,
            'onboarding_fee_per_installment' => $perInstallment,
            'onboarding_fee_status' => Vendor::FEE_STATUS_EMI_ACTIVE,
            'onboarding_fee_chosen_at' => now(),
        ])->save();

        return [
            'months' => $months,
            'per_installment' => $perInstallment,
            'total' => $total,
        ];
    }

    /**
     * Mark the vendor's open prepay invoice as paid (after a gateway success).
     * In local/test the caller can pass source='mock' without a payment_id.
     */
    public function markPrepaidPaid(Vendor $vendor, ?string $gatewayPaymentId = null, string $source = 'razorpay'): VendorFeeInvoice
    {
        return DB::transaction(function () use ($vendor, $gatewayPaymentId, $source) {
            $invoice = $vendor->feeInvoices()
                ->where('kind', VendorFeeInvoice::KIND_PREPAY)
                ->where('status', VendorFeeInvoice::STATUS_PENDING)
                ->lockForUpdate()
                ->first();

            if (! $invoice) {
                throw new RuntimeException('No pending prepay invoice for this vendor');
            }

            $invoice->forceFill([
                'status' => VendorFeeInvoice::STATUS_PAID,
                'source' => $source,
                'gateway_payment_id' => $gatewayPaymentId,
                'paid_at' => now(),
            ])->save();

            $vendor->forceFill([
                'onboarding_fee_paid' => min(
                    (float) $vendor->onboarding_fee_total,
                    (float) $vendor->onboarding_fee_paid + (float) $invoice->amount
                ),
                'onboarding_fee_status' => Vendor::FEE_STATUS_PREPAID,
                'onboarding_fee_completed_at' => now(),
            ])->save();

            return $invoice;
        });
    }

    /**
     * Called by SettlementService after a vendor payout is applied. Collects
     * one EMI installment from the amount of this payout. Returns the newly
     * paid invoice, or null when the vendor is not on EMI or already clear.
     */
    public function collectInstallmentFromPayout(Vendor $vendor, int $payoutId, float $payoutAmount): ?VendorFeeInvoice
    {
        if (! $vendor->hasActiveEmiPlan() || $payoutAmount <= 0) {
            return null;
        }

        return DB::transaction(function () use ($vendor, $payoutId, $payoutAmount) {
            $vendor = $vendor->newQuery()->lockForUpdate()->find($vendor->id);
            if (! $vendor->hasActiveEmiPlan()) {
                return null;
            }

            $installment = min(
                (float) $vendor->onboarding_fee_per_installment,
                $vendor->onboardingFeeOutstanding(),
                $payoutAmount,
            );
            if ($installment <= 0) {
                return null;
            }

            $nextNumber = ((int) $vendor->feeInvoices()
                ->where('kind', VendorFeeInvoice::KIND_EMI)
                ->max('installment_number')) + 1;

            $invoice = VendorFeeInvoice::create([
                'vendor_id' => $vendor->id,
                'kind' => VendorFeeInvoice::KIND_EMI,
                'installment_number' => $nextNumber,
                'amount' => $installment,
                'status' => VendorFeeInvoice::STATUS_PAID,
                'source' => 'payout_deduction',
                'payout_id' => $payoutId,
                'paid_at' => now(),
            ]);

            $paid = min((float) $vendor->onboarding_fee_total, (float) $vendor->onboarding_fee_paid + $installment);
            $completed = $paid >= (float) $vendor->onboarding_fee_total;

            $vendor->forceFill([
                'onboarding_fee_paid' => $paid,
                'onboarding_fee_status' => $completed ? Vendor::FEE_STATUS_COMPLETED : Vendor::FEE_STATUS_EMI_ACTIVE,
                'onboarding_fee_completed_at' => $completed ? now() : $vendor->onboarding_fee_completed_at,
            ])->save();

            return $invoice;
        });
    }

    private function assertCanChoose(Vendor $vendor): void
    {
        $status = $vendor->onboarding_fee_status ?? Vendor::FEE_STATUS_PENDING;
        if ($status !== Vendor::FEE_STATUS_PENDING || $vendor->onboarding_fee_mode !== null) {
            throw new RuntimeException('Onboarding fee already committed for this vendor');
        }
    }
}
