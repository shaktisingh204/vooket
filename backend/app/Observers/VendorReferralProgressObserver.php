<?php

namespace App\Observers;

use App\Models\Order;
use App\Models\Vendor;
use App\Models\VendorReferral;
use App\Services\VendorReferralService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moves restaurant referrals along whichever code path changed the record:
 * a vendor becoming approved approves its pending referral, and a delivered
 * order re-evaluates the vendor's approved referral (completing it and
 * crediting the referrer once the qualifying orders are reached).
 *
 * Runs after the surrounding transaction commits and never throws, so a
 * referral problem can never roll back an approval or a delivery.
 */
class VendorReferralProgressObserver
{
    public function __construct(private VendorReferralService $referrals) {}

    public function updated(Order|Vendor $model): void
    {
        // The change is detected now (a later save in the same transaction
        // would reset wasChanged), the work runs once the transaction commits.
        if ($model instanceof Vendor) {
            if ($model->wasChanged('status') && $model->status === 'approved') {
                $this->afterCommit($model, fn () => $this->referrals->vendorApproved($model->fresh() ?? $model));
            }

            return;
        }

        if ($model->wasChanged('status') && strtoupper((string) $model->status) === 'DELIVERED' && $model->vendor_id) {
            $vendorId = (int) $model->vendor_id;

            $this->afterCommit($model, function () use ($vendorId) {
                if (VendorReferral::where('referred_vendor_id', $vendorId)->where('status', VendorReferral::STATUS_APPROVED)->exists()) {
                    $this->referrals->evaluateForVendor($vendorId);
                }
            });
        }
    }

    private function afterCommit(Order|Vendor $model, \Closure $work): void
    {
        DB::afterCommit(function () use ($model, $work) {
            try {
                $work();
            } catch (\Throwable $e) {
                Log::warning('vendor_referral.progress_failed', [
                    'model' => $model::class,
                    'id' => $model->getKey(),
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
