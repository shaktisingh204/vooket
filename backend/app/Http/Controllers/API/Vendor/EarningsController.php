<?php

namespace App\Http\Controllers\API\Vendor;

use App\Exceptions\VendorWalletBalanceException;
use App\Http\Controllers\API\BaseController;
use App\Models\Payout;
use App\Models\Settlement;
use App\Models\Wallet;
use App\Services\SettlementService;
use App\Services\WithdrawalService;
use App\Support\BankDetails;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class EarningsController extends BaseController
{
    public function __construct(
        private WithdrawalService $withdrawalService,
        private SettlementService $settlementService,
    ) {}

    public function overview(Request $request)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $wallet = Wallet::where('user_id', $request->user()->id)->where('wallet_type', 'vendor')->first();

        // Settled = money actually transferred (payouts marked paid); due = the
        // unpaid remainder of open settlements, which drops as payouts are paid.
        $summary = $this->settlementService->summary('vendor', $vendor->id);

        // Read through the withdrawal service so the ceiling the vendor sees is
        // the exact one the payout endpoint enforces, floor included.
        return $this->success([
            'vendor' => [
                'id' => $vendor->id,
                'business_name' => $vendor->business_name,
                'vendor_type' => $vendor->vendor_type,
                'commission_rate' => (float) $vendor->commission_rate,
            ],
            'wallet' => $wallet,
            'due_settlement' => (float) $this->settlementService->vendorDue($vendor->id)->major(),
            'minimum_wallet_balance' => (float) $this->withdrawalService->vendorMinimumWalletBalance()->major(),
            'max_withdrawable_amount' => (float) $this->withdrawalService->vendorMaximumPayout($vendor)->major(),
            'total_settled' => $summary['total_settled'],
            'pending_payouts' => $summary['pending_payouts'],
            'settlement_summary' => $summary,
        ]);
    }

    public function settlements(Request $request)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $query = Settlement::where('vendor_id', $vendor->id)
            ->withCount('settlementItems')
            ->with('payouts:payouts.id,payouts.payout_number,payouts.amount,payouts.status,payouts.utr,payouts.processed_at');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $settlements = $query->orderByDesc('period_end')->paginate($request->integer('per_page', 20));

        $rows = collect($settlements->items())->map(fn (Settlement $settlement) => $settlement->toArray() + [
            'outstanding' => Money::fromMajor((string) $settlement->net_payable)->sub(Money::fromMajor((string) $settlement->amount_paid))->major(),
        ]);

        return $this->success($rows, 'Settlements retrieved', 200, [
            'pagination' => [
                'current_page' => $settlements->currentPage(),
                'last_page' => $settlements->lastPage(),
                'per_page' => $settlements->perPage(),
                'total' => $settlements->total(),
            ],
        ]);
    }

    /**
     * One settlement with its line items and the payout that paid it, for the
     * vendor app's settlement history drill-down. Scoped to the caller's own
     * vendor: another vendor's settlement is a 404.
     */
    public function showSettlement(Request $request, int $id)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $settlement = Settlement::where('vendor_id', $vendor->id)
            ->with([
                'settlementItems' => fn ($query) => $query->orderBy('id'),
                'payout:id,payout_number,amount,status,mode,provider_reference,utr,processed_at,created_at',
                'payouts:payouts.id,payouts.payout_number,payouts.amount,payouts.status,payouts.utr,payouts.processed_at',
            ])
            ->withCount('settlementItems')
            ->find($id);

        if (! $settlement) {
            return $this->error('Settlement not found', null, 404);
        }

        return $this->success($settlement, 'Settlement retrieved');
    }

    public function payouts(Request $request)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $query = Payout::where('vendor_id', $vendor->id)
            ->with('linkedSettlements:settlements.id,settlements.settlement_number,settlements.period_start,settlements.period_end,settlements.net_payable,settlements.amount_paid,settlements.status');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $payouts = $query->orderByDesc('created_at')->paginate($request->integer('per_page', 20));

        return $this->success($payouts->items(), 'Payouts retrieved', 200, [
            'pagination' => [
                'current_page' => $payouts->currentPage(),
                'last_page' => $payouts->lastPage(),
                'per_page' => $payouts->perPage(),
                'total' => $payouts->total(),
            ],
        ]);
    }

    public function requestPayout(Request $request)
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:0.01',
            'idempotency_key' => 'sometimes|string|max:120',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if (! $vendor->bank_account_number || ! $vendor->bank_ifsc) {
            return $this->error('Add bank details before requesting a payout', null, 422);
        }

        if (($bankProblem = BankDetails::problem($vendor->bank_account_number, $vendor->bank_ifsc)) !== null) {
            return $this->error($bankProblem, ['bank_details' => [$bankProblem]], 422);
        }

        try {
            $payout = $this->withdrawalService->requestVendorPayout(
                $request->user(),
                Money::fromMajor($request->input('amount')),
                $request->input('idempotency_key')
            );

            return $this->success($payout->fresh(), 'Payout requested', 201);
        } catch (VendorWalletBalanceException $e) {
            // Surface the field so the client can attach the message to the
            // amount input rather than showing a bare toast.
            return $this->error($e->getMessage(), ['amount' => [$e->getMessage()]], 422);
        } catch (\Throwable $e) {
            return $this->error($this->safeMessage($e), null, 422);
        }
    }
}
