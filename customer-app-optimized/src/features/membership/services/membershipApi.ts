/**
 * Vooket Gold + customer rank API (backend: GET /membership/strip,
 * GET /membership, POST /membership/purchase). Purchases are paid from the
 * customer wallet; online payment goes through the wallet top-up first.
 */
import { apiClient } from '@/shared/services/client';
import type { RankPerks } from '@/shared/utils/rankDiscount';

export const GOLD_BRAND = 'Vooket Gold';

export interface GoldStrip {
  plan_id: number;
  plan_name: string;
  free_delivery_min_order: number;
  discount_percent: number;
  text: string;
}

export interface RankStats {
  completed_orders: number;
  completed_rides: number;
  completed_count: number;
  spend: number;
}

export interface CustomerRank {
  slug: string | null;
  name: string | null;
  is_override: boolean;
  stats: RankStats;
  next: {
    slug: string;
    name: string;
    min_completed: number;
    min_spend: number;
    remaining_completed: number;
    remaining_spend: number;
  } | null;
  progress_percent: number | null;
}

export interface RankChartRow {
  slug: string;
  name: string;
  color: string | null;
  min_completed: number;
  min_spend: number;
  benefits: string[];
  /** What the rank gives on every order, applied automatically (older backends omit it). */
  perks?: RankPerks;
  is_current: boolean;
  is_reached: boolean;
  gold: { plan_id: number; included: boolean; extra_discount_percent: number }[];
}

export interface GoldPlan {
  id: number;
  name: string;
  description: string | null;
  price: number;
  validity_days: number;
  order_limit: number | null;
  free_delivery_min_order: number | null;
  discount_percent: number;
  your_discount_percent: number;
  max_discount_per_order: number | null;
  min_order_value: number;
  min_completed_orders: number;
  min_rank: string | null;
  min_rank_name: string | null;
  features: string[];
  available_in_your_area: boolean;
  included_with_your_rank: boolean;
  can_buy: boolean;
  ineligible_reason: string | null;
  rank_benefits: {
    rank: string;
    rank_name: string;
    included: boolean;
    extra_discount_percent: number;
    total_discount_percent: number;
    is_yours: boolean;
  }[];
}

export interface GoldMembership {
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
}

export interface MembershipOverview {
  brand: string;
  rank: CustomerRank;
  rank_chart: RankChartRow[];
  plans: GoldPlan[];
  membership: GoldMembership | null;
  upcoming: GoldMembership[];
  benefit: { source: 'membership' | 'rank'; plan_name: string } | null;
  wallet_balance: number;
  strip: GoldStrip | null;
}

type Point = { latitude?: number | null; longitude?: number | null };

function locationQuery(point: Point): string {
  if (point.latitude == null || point.longitude == null) return '';
  return `?latitude=${encodeURIComponent(String(point.latitude))}&longitude=${encodeURIComponent(String(point.longitude))}`;
}

export const membershipApi = {
  /** Public: the "FREE delivery with Gold above ₹X" strip for a location (null when no plan runs there). */
  strip: (point: Point) => apiClient.get<GoldStrip | null>(`/membership/strip${locationQuery(point)}`),
  overview: (point: Point) => apiClient.get<MembershipOverview>(`/membership${locationQuery(point)}`),
  purchase: (planId: number, idempotencyKey: string) =>
    apiClient.post<{ membership: GoldMembership }>('/membership/purchase', { plan_id: planId, payment_method: 'wallet' }, { 'Idempotency-Key': idempotencyKey }),
};

/** "₹49" in whole rupees (customers never see decimals). */
export function rupees(value: number | null | undefined): string {
  return `₹${Math.round(Number(value) || 0).toLocaleString('en-IN')}`;
}

/** Plain-English benefit lines for a plan card. */
export function planBenefitLines(plan: GoldPlan): string[] {
  const lines: string[] = [];
  if (plan.free_delivery_min_order != null) {
    lines.push(plan.free_delivery_min_order > 0 ? `FREE delivery on orders above ${rupees(plan.free_delivery_min_order)}` : 'FREE delivery on every order');
  }
  if (plan.your_discount_percent > 0) {
    lines.push(
      `Extra ${plan.your_discount_percent}% off on orders` +
        (plan.max_discount_per_order != null ? ` (up to ${rupees(plan.max_discount_per_order)} per order)` : '') +
        (plan.min_order_value > 0 ? ` above ${rupees(plan.min_order_value)}` : ''),
    );
  }
  lines.push(`Stays active for ${plan.validity_days} days`);
  lines.push(plan.order_limit ? `Benefits on ${plan.order_limit} orders` : 'Benefits on every order');
  return lines;
}
