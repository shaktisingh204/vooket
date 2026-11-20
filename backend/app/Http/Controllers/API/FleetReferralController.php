<?php

namespace App\Http\Controllers\API;

use App\Models\FleetReferral;
use App\Models\FleetReferralRule;
use App\Services\FleetReferralService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in delivery partner / rider's partner referrals (delivery
 * app): their code, the programme terms for referring a partner and a rider,
 * the partners they referred with progress, and what they have earned.
 */
class FleetReferralController extends BaseController
{
    public function __construct(private FleetReferralService $referrals) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $type = $this->referrals->referrerTypeFor($user);

        $query = FleetReferral::where('referrer_user_id', $user->id);

        $rows = (clone $query)
            ->with('referredUser:id,name')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (FleetReferral $referral) => [
                'id' => $referral->id,
                'partner_name' => $referral->referredUser?->name,
                'referred_type' => $referral->referred_type,
                'status' => $referral->status,
                'incentive_amount' => Money::fromMajor($referral->incentive_amount)->major(),
                'qualifying_jobs' => $referral->qualifying_jobs,
                'required_jobs' => $referral->required_jobs,
                'window_days' => $referral->window_days,
                'created_at' => $referral->created_at?->toIso8601String(),
                'approved_at' => $referral->approved_at?->toIso8601String(),
                'expires_at' => $referral->expires_at?->toIso8601String(),
                'completed_at' => $referral->completed_at?->toIso8601String(),
                'rejection_reason' => $referral->status === FleetReferral::STATUS_REJECTED ? $referral->rejection_reason : null,
            ])
            ->values();

        $programs = array_map(function (string $referredType) {
            $rule = FleetReferralRule::forType($referredType);

            return [
                'referred_type' => $referredType,
                'label' => FleetReferralRule::TYPE_LABELS[$referredType],
                'is_enabled' => (bool) $rule->is_enabled,
                'incentive_amount' => Money::fromMajor($rule->incentive_amount)->major(),
                'min_completed_jobs' => (int) $rule->min_completed_jobs,
                'window_days' => (int) $rule->window_days,
            ];
        }, FleetReferralRule::TYPES);

        return $this->success([
            // Only an approved partner / rider gets (or generates) a code.
            'referral_code' => $type ? $this->referrals->ensureCode($user) : null,
            'referrer_type' => $type,
            'can_refer' => $type !== null && collect($programs)->contains('is_enabled', true),
            'programs' => $programs,
            'summary' => $this->referrals->totals($query),
            'referrals' => $rows,
        ]);
    }
}
