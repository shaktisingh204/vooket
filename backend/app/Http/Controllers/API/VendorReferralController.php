<?php

namespace App\Http\Controllers\API;

use App\Models\VendorReferral;
use App\Models\VendorReferralRule;
use App\Services\VendorReferralService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in referrer's restaurant referrals (vendor app / web, delivery
 * app, partner web): their code, the programme terms that apply to them,
 * their referrals with progress, and what they have earned.
 */
class VendorReferralController extends BaseController
{
    public function __construct(private VendorReferralService $referrals) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $type = $this->referrals->referrerTypeFor($user);
        $rule = $type ? VendorReferralRule::forType($type) : null;

        $query = VendorReferral::where('referrer_user_id', $user->id);

        $rows = (clone $query)
            ->with('referredVendor:id,business_name,vendor_type,status')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (VendorReferral $referral) => [
                'id' => $referral->id,
                'restaurant_name' => $referral->referredVendor?->business_name,
                'vendor_type' => $referral->referredVendor?->vendor_type,
                'status' => $referral->status,
                'incentive_amount' => Money::fromMajor($referral->incentive_amount)->major(),
                'qualifying_orders' => $referral->qualifying_orders,
                'required_orders' => $referral->required_orders,
                'window_days' => $referral->window_days,
                'created_at' => $referral->created_at?->toIso8601String(),
                'approved_at' => $referral->approved_at?->toIso8601String(),
                'expires_at' => $referral->expires_at?->toIso8601String(),
                'completed_at' => $referral->completed_at?->toIso8601String(),
                'rejection_reason' => $referral->status === VendorReferral::STATUS_REJECTED ? $referral->rejection_reason : null,
            ])
            ->values();

        return $this->success([
            // Only an eligible referrer gets (or generates) a code.
            'referral_code' => $type ? $this->referrals->ensureCode($user) : null,
            'referrer_type' => $type,
            'can_refer' => $type !== null && (bool) $rule?->is_enabled,
            'program' => $rule ? [
                'is_enabled' => (bool) $rule->is_enabled,
                'incentive_amount' => Money::fromMajor($rule->incentive_amount)->major(),
                'min_delivered_orders' => (int) $rule->min_delivered_orders,
                'window_days' => (int) $rule->window_days,
            ] : null,
            'summary' => $this->referrals->totals($query),
            'referrals' => $rows,
        ]);
    }
}
