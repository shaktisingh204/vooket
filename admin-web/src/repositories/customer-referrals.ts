import { apiClient, apiPayload } from '@/lib/api';

/**
 * Customer Refer & Earn (backend: referrals / referral_rules [customer],
 * /admin/referrals/customers).
 *
 * A customer shares their code; the friend signs up with it (or applies it
 * soon after joining) and the referral is `pending`. After the friend's
 * qualifying delivered order both customer wallets are credited (exactly
 * once) and it is `rewarded`; otherwise it `expires`. Fraud checks (same
 * device, phone or email) record it as `rejected`.
 */
export type CustomerReferralStatus = 'pending' | 'rewarded' | 'expired' | 'rejected';

export const CUSTOMER_REFERRAL_STATUSES: CustomerReferralStatus[] = ['pending', 'rewarded', 'expired', 'rejected'];

export const CUSTOMER_REFERRAL_STATUS_LABELS: Record<CustomerReferralStatus, string> = {
  pending: 'Pending',
  rewarded: 'Rewarded',
  expired: 'Expired',
  rejected: 'Rejected',
};

export const CUSTOMER_REFERRAL_STATUS_TONES: Record<CustomerReferralStatus, 'warning' | 'success' | 'danger' | 'slate'> = {
  pending: 'warning',
  rewarded: 'success',
  expired: 'slate',
  rejected: 'danger',
};

export type CustomerReferralAction = 'reject' | 'restore' | 'reward';

export interface CustomerReferral {
  id: number;
  status: CustomerReferralStatus;
  source: 'signup' | 'applied' | string;
  referral_code: string;
  referrer: { id: number; name: string | null; phone: string | null };
  referee: { id: number; name: string | null; phone: string | null };
  referrer_reward: number;
  referee_reward: number;
  referrer_capped: boolean;
  required_orders: number;
  min_order_amount: number;
  qualifying_order_id: number | null;
  device_id: string | null;
  signup_ip: string | null;
  rejection_reason: string | null;
  created_at: string | null;
  expires_at: string | null;
  rewarded_at: string | null;
}

export interface CustomerReferralSummary {
  total: number;
  pending: number;
  rewarded: number;
  expired: number;
  rejected: number;
  referrer_paid: number;
  referee_paid: number;
}

export interface CustomerReferralRule {
  is_active: boolean;
  referrer_reward: number;
  referee_reward: number;
  min_orders_for_reward: number;
  min_order_amount_threshold: number;
  window_days: number;
  apply_within_days: number;
  /** null = no cap */
  max_rewards_per_referrer: number | null;
  /** null = no cap */
  max_earnings_per_referrer: number | null;
}

export interface CustomerReferralPage {
  data: CustomerReferral[];
  current_page: number;
  last_page: number;
  total: number;
  summary: CustomerReferralSummary;
}

export interface CustomerReferralFilters {
  page?: number;
  status?: CustomerReferralStatus | '';
  search?: string;
}

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};

const numOrNull = (v: unknown): number | null => (v === null || v === undefined || v === '' ? null : num(v));

function normalizeReferral(raw: Record<string, unknown>): CustomerReferral {
  return {
    ...(raw as unknown as CustomerReferral),
    referrer_reward: num(raw.referrer_reward),
    referee_reward: num(raw.referee_reward),
    referrer_capped: raw.referrer_capped === true,
    required_orders: num(raw.required_orders),
    min_order_amount: num(raw.min_order_amount),
  };
}

export function normalizeCustomerRule(raw: Record<string, unknown> | null | undefined): CustomerReferralRule {
  const r = raw ?? {};
  return {
    is_active: r.is_active === true || r.is_active === 1 || r.is_active === '1',
    referrer_reward: num(r.referrer_reward),
    referee_reward: num(r.referee_reward),
    min_orders_for_reward: num(r.min_orders_for_reward) || 1,
    min_order_amount_threshold: num(r.min_order_amount_threshold),
    window_days: num(r.window_days) || 30,
    apply_within_days: num(r.apply_within_days),
    max_rewards_per_referrer: numOrNull(r.max_rewards_per_referrer),
    max_earnings_per_referrer: numOrNull(r.max_earnings_per_referrer),
  };
}

function normalizeSummary(raw: unknown): CustomerReferralSummary {
  const s = (raw ?? {}) as Record<string, unknown>;
  return {
    total: num(s.total),
    pending: num(s.pending),
    rewarded: num(s.rewarded),
    expired: num(s.expired),
    rejected: num(s.rejected),
    referrer_paid: num(s.referrer_paid),
    referee_paid: num(s.referee_paid),
  };
}

function query(filters: CustomerReferralFilters): string {
  const q = new URLSearchParams();
  if (filters.page) q.set('page', String(filters.page));
  if (filters.status) q.set('status', filters.status);
  if (filters.search?.trim()) q.set('search', filters.search.trim());
  const qs = q.toString();
  return qs ? `?${qs}` : '';
}

export const customerReferralsApi = {
  list: async (filters: CustomerReferralFilters = {}): Promise<CustomerReferralPage> => {
    const payload = await apiPayload<unknown>(`/admin/referrals/customers${query(filters)}`);
    const rows = (Array.isArray(payload.data) ? payload.data : []) as Record<string, unknown>[];
    const meta = (payload.meta ?? {}) as { pagination?: { current_page?: number; last_page?: number; total?: number }; summary?: unknown };
    const pg = meta.pagination ?? {};
    return {
      data: rows.map(normalizeReferral),
      current_page: pg.current_page ?? 1,
      last_page: pg.last_page ?? 1,
      total: pg.total ?? rows.length,
      summary: normalizeSummary(meta.summary),
    };
  },
  review: async (id: number, action: CustomerReferralAction, reason?: string): Promise<CustomerReferral> =>
    normalizeReferral(
      await apiClient.post<Record<string, unknown>>(`/admin/referrals/customers/${id}/review`, { action, ...(reason ? { reason } : {}) }),
    ),
  rules: async (): Promise<CustomerReferralRule> =>
    normalizeCustomerRule(await apiClient.get<Record<string, unknown>>('/admin/referrals/customers/rules')),
  updateRules: async (rule: CustomerReferralRule): Promise<CustomerReferralRule> =>
    normalizeCustomerRule(await apiClient.put<Record<string, unknown>>('/admin/referrals/customers/rules', rule)),
};
