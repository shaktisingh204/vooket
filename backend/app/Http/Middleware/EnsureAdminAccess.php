<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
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
        'feature-flags' => 'feature_flags',
        'zones' => 'zones',
        'vehicle-types' => 'vehicles',
        'delivery-fee-rules' => 'delivery_config',
        'fare-rules' => 'pricing',
        'tax-rules' => 'taxes',
        'integrations' => 'integrations',
        'drivers' => 'drivers',
        'delivery-partners' => 'delivery_partners',
        'rides' => 'rides',
        'sos-incidents' => 'rides',
        'support-tickets' => 'support',
        'audit-logs' => 'audit_logs',
        'roles' => 'roles',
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

        if ($this->isSuperAdminOnly($segments)) {
            return $this->deny();
        }

        $grantedSlugs = $user->roles()
            ->with('permissions:permissions.id,permissions.slug')
            ->get()
            ->flatMap(fn ($role) => $role->permissions->pluck('slug'))
            ->unique()
            ->values()
            ->all();

        if ($grantedSlugs === []) {
            return $this->deny();
        }

        // Any admin with at least one permission may load their own profile.
        if ($first === 'me') {
            return $next($request);
        }

        $module = self::MODULE_MAP[$first] ?? Str::snake(str_replace('-', '_', $first));

        foreach ($this->requiredActions($request, $segments) as $action) {
            if (in_array("{$module}.{$action}", $grantedSlugs, true)) {
                return $next($request);
            }
        }

        return $this->deny();
    }

    /**
     * Path segments after `api/v1/admin/`.
     *
     * @return list<string>
     */
    private function adminSegments(Request $request): array
    {
        $path = trim($request->path(), '/');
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
