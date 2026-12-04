<?php

namespace App\Http\Middleware;

use App\Models\VendorSubscription;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R4-4: gate vendor-panel routes that require an active subscription (Grow
 * surfaces: ad campaigns, growth tools). The route may also declare a
 * `plan_feature` default — when it does, the vendor's current plan must list
 * that feature as truthy in the `features` map.
 */
class EnsureVendorHasActivePlan
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401, 'unauthenticated');
        }

        $vendor = method_exists($user, 'currentVendor') ? $user->currentVendor() : ($user->vendor ?? null);

        if (! $vendor) {
            abort(402, 'subscription_required');
        }

        $subscription = VendorSubscription::with('plan')
            ->where('vendor_id', $vendor->id)
            ->latest('id')
            ->first();

        if (! $subscription || ! $subscription->isActive()) {
            abort(402, 'subscription_required');
        }

        $requiredFeature = $request->route()?->defaults['plan_feature'] ?? null;

        if ($requiredFeature !== null) {
            $features = $subscription->plan?->features ?? [];

            $hasFeature = array_key_exists($requiredFeature, $features)
                ? (bool) $features[$requiredFeature]
                : in_array($requiredFeature, array_values($features), true);

            if (! $hasFeature) {
                abort(403, 'plan_feature_missing');
            }
        }

        return $next($request);
    }
}
