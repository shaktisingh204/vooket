<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Vendors whose application is not approved yet (pending, rejected,
 * suspended) may only read their panel and maintain their profile / KYC /
 * application. Every other write on the vendor API is refused server-side so
 * an unapproved business can never list products, accept orders, open the
 * store or request payouts by calling the API directly.
 */
class EnsureVendorApproved
{
    /**
     * Route paths (relative to api/v1/vendor/) an unapproved vendor may still write.
     *
     * @var list<string>
     */
    public const ALLOWED_PATHS = [
        'profile',
        'profile/*',
        'documents',
        'documents/*',
        'impersonation/*',
        'onboarding-fee',
        'onboarding-fee/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $request->isMethodSafe()) {
            return $next($request);
        }

        $vendor = method_exists($user, 'currentVendor') ? $user->currentVendor() : $user->vendor;

        if (! $vendor || $vendor->status === 'approved') {
            return $next($request);
        }

        foreach (self::ALLOWED_PATHS as $pattern) {
            if ($request->is('api/v1/vendor/'.$pattern)) {
                return $next($request);
            }
        }

        return response()->json([
            'success' => false,
            'message' => 'Your vendor account is not approved yet. Only profile and KYC updates are allowed until approval.',
            'errors' => ['vendor_status' => [(string) $vendor->status]],
        ], 403);
    }
}
