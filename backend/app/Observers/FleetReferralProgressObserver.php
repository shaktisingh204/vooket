<?php

namespace App\Observers;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\FleetReferral;
use App\Models\FleetReferralRule;
use App\Models\Order;
use App\Models\Ride;
use App\Services\FleetReferralService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moves partner / rider referrals along whichever code path changed the
 * record: a delivery partner or rider becoming approved approves their
 * pending referral; a delivered order (partner) or completed ride (rider)
 * re-evaluates the approved referral, completing it and crediting the
 * referrer once the qualifying jobs are reached.
 *
 * Runs after the surrounding transaction commits and never throws, so a
 * referral problem can never roll back an approval, a delivery or a ride.
 */
class FleetReferralProgressObserver
{
    public function __construct(private FleetReferralService $referrals) {}

    public function updated(DeliveryPartner|Driver|Order|Ride $model): void
    {
        if ($model instanceof DeliveryPartner || $model instanceof Driver) {
            if ($model->wasChanged('status') && $model->status === 'approved') {
                $this->afterCommit($model, fn () => $this->referrals->profileApproved($model->fresh() ?? $model));
            }

            return;
        }

        if ($model instanceof Order) {
            if ($model->wasChanged('status') && strtoupper((string) $model->status) === 'DELIVERED' && $model->delivery_partner_id) {
                $this->evaluateLater($model, FleetReferralRule::TYPE_DELIVERY_PARTNER, (int) $model->delivery_partner_id);
            }

            return;
        }

        if ($model->wasChanged('status') && $model->status === Ride::STATUS_COMPLETED && $model->driver_id) {
            $this->evaluateLater($model, FleetReferralRule::TYPE_DRIVER, (int) $model->driver_id);
        }
    }

    private function evaluateLater(Order|Ride $model, string $type, int $profileId): void
    {
        $this->afterCommit($model, function () use ($type, $profileId) {
            if (FleetReferral::where('referred_type', $type)->where('referred_profile_id', $profileId)->where('status', FleetReferral::STATUS_APPROVED)->exists()) {
                $this->referrals->evaluateForProfile($type, $profileId);
            }
        });
    }

    private function afterCommit(DeliveryPartner|Driver|Order|Ride $model, \Closure $work): void
    {
        DB::afterCommit(function () use ($model, $work) {
            try {
                $work();
            } catch (\Throwable $e) {
                Log::warning('fleet_referral.progress_failed', [
                    'model' => $model::class,
                    'id' => $model->getKey(),
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
