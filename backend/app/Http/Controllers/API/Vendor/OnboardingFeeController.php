<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Models\Vendor;
use App\Models\VendorFeeInvoice;
use App\Services\PaymentService;
use App\Services\VendorOnboardingFeeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Vendor-facing lifecycle for the one-time onboarding fee: show status,
 * commit to prepay or EMI, initiate a prepay checkout, and mark the prepay
 * invoice paid on gateway success.
 *
 * EMI installments themselves are collected server-side by
 * {@see VendorOnboardingFeeService::collectInstallmentFromPayout} whenever a
 * payout is processed — the vendor does not confirm each installment by hand.
 */
class OnboardingFeeController extends BaseController
{
    public function __construct(
        private readonly VendorOnboardingFeeService $fees,
        private readonly PaymentService $payments,
    ) {}

    /** GET /vendor/onboarding-fee — current status + choices available. */
    public function show(Request $request): JsonResponse
    {
        $vendor = $this->currentVendor($request);

        return $this->success([
            'fee' => $this->fees->snapshot($vendor),
            'invoices' => $vendor->feeInvoices()
                ->orderBy('id')
                ->get()
                ->map(fn (VendorFeeInvoice $i) => [
                    'id' => $i->id,
                    'kind' => $i->kind,
                    'installment_number' => $i->installment_number,
                    'amount' => (float) $i->amount,
                    'status' => $i->status,
                    'source' => $i->source,
                    'paid_at' => optional($i->paid_at)->toIso8601String(),
                    'created_at' => $i->created_at->toIso8601String(),
                ])
                ->all(),
        ]);
    }

    /** POST /vendor/onboarding-fee/choose — body: {mode: 'prepay'|'emi', emi_months?: int}. */
    public function choose(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in([Vendor::FEE_MODE_PREPAY, Vendor::FEE_MODE_EMI])],
            'emi_months' => ['required_if:mode,emi', 'integer', Rule::in(config('onboarding.emi_months', [3, 6, 12]))],
        ]);

        $vendor = $this->currentVendor($request);

        try {
            if ($data['mode'] === Vendor::FEE_MODE_PREPAY) {
                $invoice = $this->fees->choosePrepay($vendor);

                return $this->success([
                    'fee' => $this->fees->snapshot($vendor->refresh()),
                    'prepay_invoice_id' => $invoice->id,
                ]);
            }

            $schedule = $this->fees->chooseEmi($vendor, (int) $data['emi_months']);

            return $this->success([
                'fee' => $this->fees->snapshot($vendor->refresh()),
                'schedule' => $schedule,
            ]);
        } catch (RuntimeException $e) {
            return $this->error($e->getMessage(), null, 422);
        }
    }

    /**
     * POST /vendor/onboarding-fee/mark-paid — body: {payment_id?: string}.
     *
     * Confirms the vendor's open prepay invoice (used by the client after a
     * successful Razorpay checkout). In local/testing environments and when
     * no payment id is supplied, the invoice is marked paid with source=mock
     * so the vendor flow can be exercised without a live gateway.
     */
    public function markPaid(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payment_id' => ['nullable', 'string', 'max:120'],
        ]);

        $vendor = $this->currentVendor($request);

        try {
            $source = app()->environment(['local', 'testing']) && empty($data['payment_id']) ? 'mock' : 'razorpay';
            $invoice = $this->fees->markPrepaidPaid($vendor, $data['payment_id'] ?? null, $source);

            return $this->success([
                'fee' => $this->fees->snapshot($vendor->refresh()),
                'invoice_id' => $invoice->id,
            ]);
        } catch (Throwable $e) {
            return $this->error($e->getMessage(), null, 422);
        }
    }

    private function currentVendor(Request $request): Vendor
    {
        $user = $request->user();
        $vendor = method_exists($user, 'currentVendor') ? $user->currentVendor() : ($user->vendor ?? null);
        if (! $vendor) {
            abort(404, 'No vendor profile for this account');
        }

        return $vendor;
    }
}
