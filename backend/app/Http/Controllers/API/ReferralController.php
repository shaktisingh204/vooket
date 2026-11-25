<?php

namespace App\Http\Controllers\API;

use App\Models\Referral;
use App\Models\ReferralRule;
use App\Services\CustomerReferralService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Customer Refer & Earn.
 *
 * GET /referral: the signed-in customer's code, share links, the rules, the
 * friends they referred (first names only) with each reward's status, and
 * whether they were referred themselves. POST /referral/apply: apply a code
 * after joining. GET /referral/code/{code} (public): what a code is worth,
 * for the sign-up screen.
 */
class ReferralController extends BaseController
{
    public function __construct(private CustomerReferralService $referrals) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $code = $this->referrals->ensureCode($user);
        $rule = ReferralRule::customer();

        $referrals = Referral::where('referrer_id', $user->id)
            ->with('referee:id,name')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        $rewarded = $referrals->where('status', Referral::STATUS_REWARDED);
        $pending = $referrals->where('status', Referral::STATUS_PENDING);
        $earned = $rewarded->reduce(fn (Money $sum, Referral $r) => $sum->add(Money::fromMajor($r->referrer_reward)), Money::zero());
        $pendingAmount = $pending->reduce(fn (Money $sum, Referral $r) => $sum->add(Money::fromMajor($r->referrer_reward)), Money::zero());

        $own = Referral::where('referee_id', $user->id)->with('referrer:id,name')->first();
        $links = $this->referrals->shareLinks($code);
        $allowance = $this->referrals->referrerAllowance($user);

        return $this->success([
            'referral_code' => $code,
            'share_url' => $links['web'],
            'app_link' => $links['app'],
            'share_message' => $this->shareMessage($code, $rule, $links['web']),
            'is_active' => (bool) $rule->is_active,
            'rule' => $this->rulePayload($rule),
            'cap_reached' => $allowance !== null && ! $allowance->isPositive(),
            'total_referrals' => $referrals->count(),
            'successful_referrals' => $rewarded->count(),
            'pending_referrals' => $pending->count(),
            'total_earned' => $earned->major(),
            'pending_amount' => $pendingAmount->major(),
            'referrals' => $referrals->map(fn (Referral $r) => [
                'id' => $r->id,
                'friend_name' => $this->referrals->firstName($r->referee),
                'status' => $this->customerStatus($r),
                'reward' => Money::fromMajor($r->referrer_reward)->major(),
                'capped' => (bool) $r->referrer_capped,
                'joined_at' => $r->created_at?->toIso8601String(),
                'expires_at' => $r->expires_at?->toIso8601String(),
                'rewarded_at' => $r->rewarded_at?->toIso8601String(),
            ])->values(),
            'referred_by' => $own ? [
                'name' => $this->referrals->firstName($own->referrer),
                'status' => $this->customerStatus($own),
                'reward' => Money::fromMajor($own->referee_reward)->major(),
                'expires_at' => $own->expires_at?->toIso8601String(),
                'rewarded_at' => $own->rewarded_at?->toIso8601String(),
            ] : null,
            'can_apply_code' => $own === null && $this->referrals->canApply($user),
        ]);
    }

    public function apply(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'referral_code' => 'required|string|max:20',
            'device_id' => 'sometimes|nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $referral = $this->referrals->apply(
                $request->user(),
                (string) $request->input('referral_code'),
                $request->input('device_id'),
                $request->ip(),
            );
        } catch (ValidationException $e) {
            return $this->error($e->validator->errors()->first('referral_code') ?: 'Validation failed', $e->errors(), 422);
        }

        // A blocked referral looks applied to the customer; the reward is
        // simply never paid (and the admin register shows why).
        return $this->success([
            'status' => $referral->status === Referral::STATUS_REJECTED ? Referral::STATUS_PENDING : $referral->status,
            'reward' => Money::fromMajor($referral->referee_reward)->major(),
            'referrer_name' => $this->referrals->firstName($referral->referrer),
        ], 'Referral code applied', 201);
    }

    /**
     * Public: is this code valid, and what does the new customer get?
     */
    public function lookup(string $code): JsonResponse
    {
        $rule = ReferralRule::customer();
        $referrer = $rule->is_active ? $this->referrals->referrerForCode($code) : null;

        return $this->success([
            'valid' => $referrer !== null,
            'is_active' => (bool) $rule->is_active,
            'referrer_name' => $referrer ? $this->referrals->firstName($referrer) : null,
            'referee_reward' => Money::fromMajor($rule->referee_reward)->major(),
            'min_order_amount' => Money::fromMajor($rule->min_order_amount_threshold ?? 0)->major(),
        ]);
    }

    /**
     * Rejected (fraud-blocked) referrals read as "not eligible" to the
     * referrer, never with the reason.
     */
    private function customerStatus(Referral $referral): string
    {
        return match ($referral->status) {
            Referral::STATUS_REWARDED => 'credited',
            Referral::STATUS_EXPIRED => 'expired',
            Referral::STATUS_REJECTED => 'not_eligible',
            default => 'pending',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function rulePayload(ReferralRule $rule): array
    {
        return [
            'referrer_reward' => Money::fromMajor($rule->referrer_reward)->major(),
            'referee_reward' => Money::fromMajor($rule->referee_reward)->major(),
            'min_orders' => max(1, (int) $rule->min_orders_for_reward),
            'min_order_amount' => Money::fromMajor($rule->min_order_amount_threshold ?? 0)->major(),
            'window_days' => (int) $rule->window_days,
            'apply_within_days' => (int) $rule->apply_within_days,
            'max_rewards_per_referrer' => $rule->max_rewards_per_referrer,
            'max_earnings_per_referrer' => $rule->max_earnings_per_referrer !== null ? Money::fromMajor($rule->max_earnings_per_referrer)->major() : null,
        ];
    }

    private function shareMessage(string $code, ReferralRule $rule, string $url): string
    {
        $reward = Money::fromMajor($rule->referee_reward);

        return $reward->isPositive()
            ? "Order food, groceries and rides on Vooket. Sign up with my code {$code} and get ₹".preg_replace('/\.00$/', '', $reward->major())." in your wallet after your first order: {$url}"
            : "Order food, groceries and rides on Vooket. Sign up with my code {$code}: {$url}";
    }
}
