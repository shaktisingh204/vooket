/**
 * Ranks (customer + delivery partner) and Vooket Gold membership.
 * Backend: /admin/ranks, /admin/membership-plans, /admin/memberships and
 * /admin/delivery-partners/{id}/rank. Kept in its own file so parallel work
 * on admin.ts / management.ts stays conflict-free.
 */
import { api, apiClient } from '@/lib/api';
import type { Paginated } from '@/typings/api';

export interface CustomerRankTier {
  id?: number;
  slug: string;
  name: string;
  min_completed: number;
  min_spend: number | string;
  benefits?: string[] | null;
  color?: string | null;
  sort_order?: number;
}

export interface PartnerRankTier {
  id?: number;
  slug: string;
  name: string;
  min_deliveries: number;
  min_rating: number | string;
  min_on_time_percent: number | string;
  incentive_percent: number | string;
  dispatch_priority: number;
  benefits?: string[] | null;
  color?: string | null;
  sort_order?: number;
}

export interface RanksConfig {
  customer: { tiers: CustomerRankTier[] };
  delivery_partner: { tiers: PartnerRankTier[]; on_time_minutes: number };
}

export interface PartnerRankStats {
  deliveries: number;
  rating: number;
  rating_count: number;
  timed_deliveries: number;
  on_time_deliveries: number;
  on_time_percent: number | null;
}

/** A delivery partner's rank as the admin list and detail return it. */
export interface PartnerRank {
  slug: string | null;
  name: string | null;
  color?: string | null;
  is_override: boolean;
  computed_slug: string | null;
  computed_name: string | null;
  incentive_percent: number;
  dispatch_priority: number;
  benefits: string[];
  stats: PartnerRankStats;
  next: {
    slug: string;
    name: string;
    min_deliveries: number;
    min_rating: number;
    min_on_time_percent: number;
    remaining_deliveries: number;
  } | null;
}

export interface RankDiscount {
  rank: string;
  extra_discount_percent: number | string;
}

export interface MembershipPlan {
  id: number;
  name: string;
  description: string | null;
  price: number | string;
  validity_days: number;
  order_limit: number | null;
  free_delivery_min_order: number | string | null;
  discount_percent: number | string;
  max_discount_per_order: number | string | null;
  min_order_value: number | string;
  min_completed_orders: number;
  min_rank: string | null;
  rank_discounts: RankDiscount[] | null;
  included_ranks: string[] | null;
  zone_ids: number[] | null;
  features: string[] | null;
  is_active: boolean;
  sort_order: number;
  active_members_count?: number;
}

export type MembershipPlanInput = Omit<MembershipPlan, 'id' | 'active_members_count'>;

export interface CustomerMembership {
  id: number;
  plan_id: number | null;
  plan_name: string;
  status: 'active' | 'cancelled';
  source: 'wallet' | 'admin';
  amount_paid: number;
  starts_at: string | null;
  expires_at: string | null;
  days_left: number;
  orders_used: number;
  order_limit: number | null;
  orders_left: number | null;
  discount_percent: number;
  free_delivery_min_order: number | null;
  max_discount_per_order: number | null;
  reason: string | null;
  cancelled_at: string | null;
  cancel_reason: string | null;
  created_at: string | null;
  user?: { id: number; name: string; email?: string | null; phone?: string | null } | null;
  granted_by?: { id: number; name: string } | null;
}

export const ranksApi = {
  get: () => api<RanksConfig>('/admin/ranks'),
  saveCustomer: (tiers: CustomerRankTier[]) =>
    apiClient.put<CustomerRankTier[]>('/admin/ranks/customer', {
      tiers: tiers.map(({ slug, name, min_completed, min_spend, benefits, color }) => ({
        slug,
        name,
        min_completed,
        min_spend,
        benefits: cleanLines(benefits),
        color: color || null,
      })),
    }),
  saveDeliveryPartner: (tiers: PartnerRankTier[], onTimeMinutes: number) =>
    apiClient.put<{ tiers: PartnerRankTier[]; on_time_minutes: number }>('/admin/ranks/delivery-partner', {
      on_time_minutes: onTimeMinutes,
      tiers: tiers.map((t) => ({
        slug: t.slug,
        name: t.name,
        min_deliveries: Number(t.min_deliveries),
        min_rating: Number(t.min_rating),
        min_on_time_percent: Number(t.min_on_time_percent),
        incentive_percent: Number(t.incentive_percent),
        dispatch_priority: Number(t.dispatch_priority),
        benefits: cleanLines(t.benefits),
        color: t.color || null,
      })),
    }),
  overridePartner: (partnerId: number, rank: string | null, reason: string) =>
    apiClient.put<PartnerRank>(`/admin/delivery-partners/${partnerId}/rank`, { rank, reason }),
};

export const membershipPlansApi = {
  list: () => api<MembershipPlan[]>('/admin/membership-plans'),
  create: (body: MembershipPlanInput) => apiClient.post<MembershipPlan>('/admin/membership-plans', body),
  update: (id: number, body: MembershipPlanInput) => apiClient.put<MembershipPlan>(`/admin/membership-plans/${id}`, body),
  remove: (id: number) => apiClient.delete(`/admin/membership-plans/${id}`),
};

export const membershipsApi = {
  list: (params: { user_id?: number; status?: 'current'; page?: number } = {}) => {
    const query = new URLSearchParams();
    if (params.user_id) query.set('user_id', String(params.user_id));
    if (params.status) query.set('status', params.status);
    if (params.page) query.set('page', String(params.page));
    return api<Paginated<CustomerMembership>>(`/admin/memberships?${query.toString()}`);
  },
  grant: (body: { user_id: number; plan_id: number; days?: number | null; reason: string }) =>
    apiClient.post<CustomerMembership>('/admin/memberships', body),
  cancel: (id: number, reason: string) => apiClient.post<CustomerMembership>(`/admin/memberships/${id}/cancel`, { reason }),
};

/** Trimmed, non-empty lines (benefits / features). */
export function cleanLines(lines: string[] | null | undefined): string[] {
  return (lines ?? []).map((l) => l.trim()).filter(Boolean);
}

/** "₹49" / "₹49.50" for plan amounts. */
export function rupees(value: number | string | null | undefined): string {
  const num = Number(value) || 0;
  return `₹${Number.isInteger(num) ? num.toLocaleString('en-IN') : num.toFixed(2)}`;
}

/** One-line summary of a plan's benefits, used in lists and the grant dialog. */
export function describePlan(plan: Pick<MembershipPlan, 'free_delivery_min_order' | 'discount_percent' | 'max_discount_per_order' | 'validity_days' | 'order_limit'>): string {
  const parts: string[] = [];
  if (plan.free_delivery_min_order != null && plan.free_delivery_min_order !== '') {
    parts.push(Number(plan.free_delivery_min_order) > 0 ? `Free delivery above ${rupees(plan.free_delivery_min_order)}` : 'Free delivery');
  }
  if (Number(plan.discount_percent) > 0) {
    parts.push(
      `${Number(plan.discount_percent)}% extra off` +
        (plan.max_discount_per_order != null && plan.max_discount_per_order !== '' ? ` (up to ${rupees(plan.max_discount_per_order)} per order)` : ''),
    );
  }
  parts.push(`${plan.validity_days} days`);
  if (plan.order_limit) parts.push(`${plan.order_limit} orders`);
  return parts.join(' · ');
}

/** Validate partner rank rows (lowest first); returns a message or null. */
export function validatePartnerTiers(tiers: PartnerRankTier[]): string | null {
  if (tiers.length === 0) return 'Add at least one rank.';
  const slugs = new Set<string>();
  for (let i = 0; i < tiers.length; i++) {
    const t = tiers[i];
    if (!t.name.trim()) return `Rank ${i + 1} needs a name.`;
    if (!/^[a-z0-9_]+$/.test(t.slug)) return `Rank ${i + 1} key may use only lowercase letters, numbers and _.`;
    if (slugs.has(t.slug)) return `The key "${t.slug}" is used twice.`;
    slugs.add(t.slug);
    const rating = Number(t.min_rating);
    const onTime = Number(t.min_on_time_percent);
    if (!Number.isFinite(rating) || rating < 0 || rating > 5) return `${t.name}: rating must be between 0 and 5.`;
    if (!Number.isFinite(onTime) || onTime < 0 || onTime > 100) return `${t.name}: on-time % must be between 0 and 100.`;
    const incentive = Number(t.incentive_percent);
    if (!Number.isFinite(incentive) || incentive < 0 || incentive > 50) return `${t.name}: incentive must be between 0 and 50%.`;
    if (i > 0) {
      const p = tiers[i - 1];
      if (Number(t.min_deliveries) < Number(p.min_deliveries) || rating < Number(p.min_rating) || onTime < Number(p.min_on_time_percent)) {
        return `${t.name} must need at least as many deliveries, rating and on-time % as ${p.name}.`;
      }
    }
  }
  return null;
}
