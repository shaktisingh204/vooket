import type { AdminUser } from '@/typings/models';

/** Marker for screens only a super admin may open (roles, webhooks). */
export const SUPER_ADMIN_ONLY = '__super_admin__';

/**
 * Admin route path => permission module. Mirrors the backend
 * EnsureAdminAccess::MODULE_MAP so hidden nav matches what the API allows.
 * Paths not listed here stay visible.
 */
export const ROUTE_MODULES: Record<string, string> = {
  '/': 'dashboard',
  '/orders': 'orders',
  '/support-tickets': 'support',
  '/dispatch-logs': 'orders',
  '/restaurants': 'restaurants',
  '/stores': 'stores',
  '/dark-stores': 'stores',
  '/products': 'products',
  '/categories': 'categories',
  '/zones': 'zones',
  '/zone-delivery-configurations': 'zones',
  '/area-requests': 'area_requests',
  '/fare-rules': 'pricing',
  '/tax-rules': 'taxes',
  '/commission-rules': 'commissions',
  '/pricing-markup': 'pricing',
  '/users': 'users',
  '/riders': 'drivers',
  '/delivery-partners': 'delivery_partners',
  '/vendors': 'vendors',
  '/vendor-approvals': 'vendors',
  '/vendor-penalties': 'vendor_penalties',
  '/vendor-penalty-rules': 'vendor_penalties',
  '/partner-penalties': 'partner_penalties',
  '/partner-penalty-reasons': 'partner_penalties',
  '/payouts': 'payouts',
  '/settlements': 'settlements',
  '/payments': 'transactions',
  '/refunds': 'transactions',
  '/reports': 'reports',
  '/rides': 'rides',
  '/sos-incidents': 'rides',
  '/coupons': 'coupons',
  '/referrals': 'referrals',
  '/partner-referrals': 'referrals',
  '/customer-referrals': 'referrals',
  '/ranks': 'loyalty',
  '/banners': 'banners',
  '/feature-flags': 'feature_flags',
  '/settings': 'settings',
  '/integrations': 'integrations',
  '/audit-logs': 'audit_logs',
  '/live-map': 'live_map',
  '/staff': 'staff',
  '/staff-tasks': 'staff',
  '/staff-reports': 'staff',
  '/roles': SUPER_ADMIN_ONLY,
  '/webhooks': SUPER_ADMIN_ONLY,
};

/** True when the admin holds `<module>.<action>` (super admins hold everything). */
export function hasPermission(profile: AdminUser | null | undefined, slug: string): boolean {
  if (!profile) return false;
  if (profile.is_super_admin || profile.roles?.some((r) => r.slug === 'super_admin')) return true;
  // Older API without a permission list: do not hide anything client-side.
  if (!Array.isArray(profile.permissions)) return true;
  return profile.permissions.includes(slug);
}

/** Whether the admin may open the screen at `path` (used to hide nav items). */
export function canOpenRoute(profile: AdminUser | null | undefined, path: string): boolean {
  const module = ROUTE_MODULES[path];
  if (!module) return true;
  if (module === SUPER_ADMIN_ONLY) {
    return Boolean(profile?.is_super_admin || profile?.roles?.some((r) => r.slug === 'super_admin') || !Array.isArray(profile?.permissions));
  }
  return hasPermission(profile, `${module}.view`);
}
