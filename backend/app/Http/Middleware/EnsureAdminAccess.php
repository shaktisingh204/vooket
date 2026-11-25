<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for the whole `/api/v1/admin/*` surface.
 *
 * `super_admin` keeps unrestricted access. Any other admin role is granted a
 * request only when one of its roles carries the permission that matches the
 * route: the first path segment after `admin/` names the permission module
 * and the HTTP verb (or a trailing action word such as `approve` / `refund`)
 * names the action, e.g. `GET admin/refunds` needs `transactions.view` and
 * `POST admin/refunds/5/approve` needs `transactions.approve`.
 *
 * Role and permission management, role assignment and vendor impersonation
 * stay super-admin only so a granular admin can never escalate itself.
 */
class EnsureAdminAccess
{
    public const SUPER_ADMIN_ROLE = 'super_admin';

    /**
     * First admin path segment => permission module.
     *
     * @var array<string, string>
     */
    public const MODULE_MAP = [
        'dashboard' => 'dashboard',
        'users' => 'users',
        'refunds' => 'transactions',
        'payments' => 'transactions',
        'payouts' => 'payouts',
        'vendors' => 'vendors',
        'vendor-penalties' => 'vendor_penalties',
        'vendor-penalty-rules' => 'vendor_penalties',
        'partner-penalties' => 'partner_penalties',
        'partner-penalty-reasons' => 'partner_penalties',
        'partner-penalty-settings' => 'partner_penalties',
        'vendor-change-requests' => 'vendors',
        'restaurants' => 'restaurants',
        'stores' => 'stores',
        'dark-stores' => 'stores',
        'products' => 'products',
        'categories' => 'categories',
        'orders' => 'orders',
        'dispatch-logs' => 'orders',
        'coupons' => 'coupons',
        'banners' => 'banners',
        'app-settings' => 'settings',
        'app-setting-groups' => 'settings',
        'settings' => 'settings',
        'cms-pages' => 'settings',
        'feature-flags' => 'feature_flags',
        'zones' => 'zones',
        // Unserved areas ranked by "bring Vooket here" votes.
        'area-requests' => 'area_requests',
        // Creating or renaming a district is zone management.
        'geo' => 'zones',
        'vehicle-types' => 'vehicles',
        'delivery-fee-rules' => 'delivery_config',
        'fare-rules' => 'pricing',
        'pricing-markup' => 'pricing',
        'tax-rules' => 'taxes',
        'commission-rules' => 'commissions',
        'integrations' => 'integrations',
        'drivers' => 'drivers',
        'delivery-partners' => 'delivery_partners',
        'rides' => 'rides',
        'sos-incidents' => 'rides',
        'support-tickets' => 'support',
        'audit-logs' => 'audit_logs',
        'roles' => 'roles',
        'staff' => 'staff',
        'staff-departments' => 'staff',
        'staff-tasks' => 'staff',
        'staff-reports' => 'staff',
        'live-map' => 'live_map',
        // Ranks and Vooket Gold are loyalty features.
        'ranks' => 'loyalty',
        'membership-plans' => 'loyalty',
        'memberships' => 'loyalty',
    ];

    /**
     * Trailing path words that map to a dedicated permission action.
     *
     * @var array<string, string>
     */
    public const ACTION_WORDS = [
        'approve' => 'approve',
        'reject' => 'approve',
        'review' => 'approve',
        'refund' => 'refund',
        'cancel' => 'cancel',
        'adjust-items' => 'adjust',
        'wallet' => 'adjust',
        'export' => 'export',
        // Waiving a vendor penalty gives money back: a finance adjustment.
        'waive' => 'adjust',
        // Paying out a refund moves money, so it needs the refund permission
        // rather than the create/update fallback.
        'process' => 'refund',
        // Admin password actions on a rider / delivery partner account are
        // account updates, never a side effect of the create permission.
        'password-reset' => 'update',
        'temporary-password' => 'update',
    ];

    /**
     * System roles whose permissions open the admin panel. Custom roles
     * (is_system = false, created by a super admin from /admin/roles) count
     * too unless they reuse a non-admin slug.
     *
     * @var list<string>
     */
    public const ADMIN_ROLES = [
        'admin',
        'operations_admin',
        'finance_admin',
        'support_admin',
        'marketing_admin',
        'customer_support',
    ];

    /**
     * Roles held by vendors, partners and customers. Their permissions (for
     * example the vendor's categories.update) never grant `/admin/*` access.
     *
     * @var list<string>
     */
    public const NON_ADMIN_ROLES = [
        'vendor',
        'vendor_manager',
        'dark_store_staff',
        'delivery_partner',
        'driver',
        'customer',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $this->deny('Unauthenticated.', 401);
        }

        if ($user->hasRole(self::SUPER_ADMIN_ROLE)) {
            return $next($request);
        }

        $segments = $this->adminSegments($request);
        $first = $segments[0] ?? '';

        if ($segments === null || $this->isSuperAdminOnly($segments)) {
            return $this->deny();
        }

        // Only permissions carried by admin roles count: a vendor or dark-store
        // staff account must never reach the admin panel through the
        // categories.* slugs its own role holds.
        $grantedSlugs = $user->roles()
            ->with('permissions:permissions.id,permissions.slug')
            ->get()
            ->filter(fn ($role) => self::isAdminRole($role->slug, (bool) $role->is_system))
            ->flatMap(fn ($role) => $role->permissions->pluck('slug'))
            ->unique()
            ->values()
            ->all();

        if ($grantedSlugs === []) {
            return $this->deny();
        }

        // Any admin with at least one permission may load their own profile,
        // and read the State -> District -> Zone lists every location filter
        // and picker uses (restaurants, stores, products, vendors...).
        if ($first === 'me' || ($first === 'geo' && $request->isMethod('GET'))) {
            return $next($request);
        }

        $module = self::MODULE_MAP[$first] ?? Str::snake(str_replace('-', '_', $first));

        // Charging a vendor a penalty (POST vendors/{id}/penalties) is a
        // penalty right, not a general vendor-management one.
        if ($first === 'vendors' && in_array('penalties', $segments, true)) {
            $module = 'vendor_penalties';
        }

        // Same for a delivery partner or rider (POST delivery-partners/{id}/penalties).
        if (in_array($first, ['delivery-partners', 'drivers'], true) && in_array('penalties', $segments, true)) {
            $module = 'partner_penalties';
        }

        foreach ($this->requiredActions($request, $segments) as $action) {
            if (in_array("{$module}.{$action}", $grantedSlugs, true)) {
                return $next($request);
            }
        }

        return $this->deny();
    }

    public static function isAdminRole(string $slug, bool $isSystem): bool
    {
        if (in_array($slug, self::NON_ADMIN_ROLES, true)) {
            return false;
        }

        return $slug === self::SUPER_ADMIN_ROLE
            || in_array($slug, self::ADMIN_ROLES, true)
            || ! $isSystem;
    }

    /**
     * Segments after `api/v1/admin/` of the matched route's URI template.
     *
     * The decision is made on the route template, never the raw request path:
     * the router matches against the rawurldecode()d path, so a segment such as
     * `%72oles` would otherwise reach the `roles` route while this middleware
     * saw an unknown word. Placeholders (`{id}`) never collide with module or
     * action words. Returns null when no route is resolved (deny).
     *
     * @return list<string>|null
     */
    private function adminSegments(Request $request): ?array
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return null;
        }

        $path = trim($route->uri(), '/');
        $position = strpos($path, 'admin/');
        $tail = $position === false ? '' : substr($path, $position + strlen('admin/'));

        return array_values(array_filter(explode('/', $tail), fn ($segment) => $segment !== ''));
    }

    /**
     * @param  list<string>  $segments
     */
    private function isSuperAdminOnly(array $segments): bool
    {
        $first = $segments[0] ?? '';
        $last = end($segments) ?: '';

        if ($first === 'roles') {
            return true;
        }

        if ($first === 'users' && in_array('roles', $segments, true)) {
            return true;
        }

        // Creating staff accounts and editing their login, role and Staff ID
        // is role assignment, so it stays with the super admin.
        if ($first === 'staff' && (in_array('accounts', $segments, true) || in_array('account', $segments, true))) {
            return true;
        }

        return $first === 'vendors' && $last === 'impersonate';
    }

    /**
     * Permission actions that satisfy this request (any one is enough).
     *
     * @param  list<string>  $segments
     * @return list<string>
     */
    private function requiredActions(Request $request, array $segments): array
    {
        $method = strtoupper($request->method());

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return ['view'];
        }

        if ($method === 'DELETE') {
            return ['delete'];
        }

        $last = count($segments) > 1 ? end($segments) : '';

        if ($last !== '' && isset(self::ACTION_WORDS[$last])) {
            return [self::ACTION_WORDS[$last]];
        }

        return $method === 'POST' ? ['create', 'update'] : ['update'];
    }

    private function deny(string $message = 'You do not have permission to perform this action.', int $status = 403): Response
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => null,
        ], $status);
    }
}
