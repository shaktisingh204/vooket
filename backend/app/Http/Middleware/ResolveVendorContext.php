<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the "current vendor" for the vendor panel API.
 *
 * Owners keep using their own `users.vendor` (hasOne) row. Dark store staff
 * have no vendor of their own; for them the vendor they are assigned to via
 * `vendor_users` is bound onto the `vendor` relation of the authenticated
 * user, so every existing `$request->user()->vendor` scope in the vendor
 * controllers transparently resolves to the staff member's store.
 *
 * Staff operate the store (orders, products, inventory) but may not touch the
 * owner-level areas: money (earnings, penalties, settlements, payouts), coupons, the
 * vendor profile, or the admin-controlled hours/status of a dark store.
 */
class ResolveVendorContext
{
    /**
     * Path prefixes (relative to api/v1/vendor/) staff may not call.
     *
     * @var list<string>
     */
    private const OWNER_ONLY_PREFIXES = [
        'earnings',
        'penalties',
        'settlements',
        'payouts',
        'coupons',
        'profile',
        'hours',
        'status',
        'impersonation',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->vendor) {
            return $next($request);
        }

        $vendor = $user->staffVendors()->first();

        if (! $vendor) {
            return $next($request);
        }

        if ($this->isOwnerOnlyPath($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Store staff cannot perform this action.',
                'errors' => null,
            ], 403);
        }

        $user->setRelation('vendor', $vendor);

        return $next($request);
    }

    private function isOwnerOnlyPath(Request $request): bool
    {
        $path = (string) preg_replace('#^api/v\d+/vendor/?#', '', $request->path());
        $segment = strtolower(explode('/', $path)[0] ?? '');

        // Staff may read (not change) the admin-controlled hours and open status.
        if (in_array($segment, ['hours', 'status'], true) && $request->isMethod('GET')) {
            return false;
        }

        return in_array($segment, self::OWNER_ONLY_PREFIXES, true);
    }
}
