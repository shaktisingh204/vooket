<?php

namespace App\Observers;

use App\Models\Order;
use App\Models\Referral;
use App\Services\CustomerReferralService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Customer Refer & Earn: a delivered order re-evaluates the customer's
 * pending referral, rewarding both sides once the qualifying order lands.
 *
 * Runs after the surrounding transaction commits and never throws, so a
 * referral problem can never roll back a delivery.
 */
class CustomerReferralProgressObserver
{
    public function __construct(private CustomerReferralService $referrals) {}

    public function updated(Order $order): void
    {
        if (! $order->wasChanged('status') || strtoupper((string) $order->status) !== 'DELIVERED' || ! $order->user_id) {
            return;
        }

        $refereeId = (int) $order->user_id;

        DB::afterCommit(function () use ($order, $refereeId) {
            try {
                if (Referral::where('referee_id', $refereeId)->where('status', Referral::STATUS_PENDING)->exists()) {
                    $this->referrals->evaluateForReferee($refereeId);
                }
            } catch (\Throwable $e) {
                Log::warning('customer_referral.progress_failed', [
                    'order_id' => $order->getKey(),
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
