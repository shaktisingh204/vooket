<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Models\VendorSubscription;
use App\Models\VendorSubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * R4-4: vendor-facing endpoints for the subscription catalog. A vendor
 * reads the active plan list and subscribes to one; the result seeds a
 * `vendor_subscriptions` row that the `vendor.plan` middleware checks on
 * gated routes (ads, growth tools).
 */
class SubscriptionController extends BaseController
{
    public function plans(Request $request): JsonResponse
    {
        $plans = VendorSubscriptionPlan::where('is_active', true)->get();

        return $this->success(['plans' => $plans]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'plan_id' => 'required|integer|exists:vendor_subscription_plans,id',
        ])->validate();

        $user = $request->user();
        $vendor = method_exists($user, 'currentVendor') ? $user->currentVendor() : ($user->vendor ?? null);

        if (! $vendor) {
            return $this->error('Vendor profile missing for the authenticated user.', null, 422);
        }

        $plan = VendorSubscriptionPlan::where('is_active', true)->findOrFail($data['plan_id']);

        $cycleDays = (int) ($plan->billing_cycle_days ?? 30);

        $subscription = VendorSubscription::create([
            'vendor_id' => $vendor->id,
            'plan_id' => $plan->id,
            'starts_at' => now(),
            'ends_at' => now()->addDays($cycleDays),
            'status' => VendorSubscription::STATUS_ACTIVE,
        ]);

        return $this->success(
            ['subscription' => $subscription->fresh('plan')],
            'Subscription activated.',
            201
        );
    }
}
