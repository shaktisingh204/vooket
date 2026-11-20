import { apiClient, apiPayload } from '@/lib/api';

/**
 * Restaurant referral programme (backend: vendor_referrals / vendor_referral_rules).
 *
 * Vendors, delivery partners and riders share their referral code; a new
 * restaurant/store that registers with it is recorded as `pending`, becomes
 * `approved` when the vendor is approved, and `completed` once it delivers the
 * qualifying orders inside the window, when the referrer's wallet is credited
 * the incentive (exactly once). Admins can approve, reject or complete by hand.
 */
export type ReferralStatus = 'pending' | 'approved' | 'completed' | 'rejected' | 'expired';
export type ReferrerType = 'vendor' | 'delivery_partner' | 'driver';

export const REFERRAL_STATUSES: ReferralStatus[] = ['pending', 'approved', 'completed', 'rejected', 'expired'];
export const REFERRER_TYPES: ReferrerType[] = ['vendor', 'delivery_partner', 'driver'];

export interface ReferrerInfo {
  id: number;
  name: string | null;
  /** Business name for a vendor referrer, otherwise the person's name. */
  display_name: string | null;
  phone: string | null;
  referral_code: string | null;
  type: ReferrerType;
  type_label: string;
}

export interface VendorReferral {
  id: number;
  status: ReferralStatus;
  source: 'registration' | 'admin';
  referral_code: string;
  referrer: ReferrerInfo;
  referred_vendor: { id: number; business_name: string; vendor_type: string | null; owner_name: string | null; status: string | null } | null;
  incentive_amount: number;
  qualifying_orders: number;
  required_orders: number;
  window_days: number;
  created_at: string | null;
  approved_at: string | null;
  expires_at: string | null;
  completed_at: string | null;
  rejected_at: string | null;
  rejection_reason: string | null;
  reviewer: { id: number; name: string } | null;
  wallet_transaction: { id: number; transaction_id: string } | null;
}

export interface ReferralSummary {
  total: number;
  pending: number;
  approved: number;
  completed: number;
  rejected: number;
  expired: number;
  total_earned: number;
  pending_incentive: number;
}

export interface ReferrerSummaryRow {
  referrer: ReferrerInfo;
  total_referrals: number;
  completed_referrals: number;
  open_referrals: number;
  rejected_referrals: number;
  total_earned: number;
  pending_incentive: number;
  last_referral_at: string | null;
}

export interface ReferralRule {
  referrer_type: ReferrerType;
  label?: string;
  is_enabled: boolean;
  incentive_amount: number;
  min_delivered_orders: number;
  window_days: number;
  updated_at?: string | null;
}

export interface ReferralFilters {
  page?: number;
  per_page?: number;
  status?: ReferralStatus | '' | null;
  referrer_type?: ReferrerType | '' | null;
  referrer_user_id?: number | null;
  search?: string | null;
  from?: string | null;
  to?: string | null;
}

interface Paged<T> {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export type ReferralAction = 'approve' | 'reject' | 'complete';

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};
const bool = (v: unknown): boolean => v === true || v === 1 || v === '1' || v === 'true';

function normalizeReferral(raw: Record<string, unknown>): VendorReferral {
  return {
    ...(raw as unknown as VendorReferral),
    incentive_amount: num(raw.incentive_amount),
    qualifying_orders: num(raw.qualifying_orders),
    required_orders: num(raw.required_orders),
    window_days: num(raw.window_days),
  };
}

export function normalizeReferralSummary(raw: unknown): ReferralSummary {
  const s = (raw && typeof raw === 'object' ? raw : {}) as Record<string, unknown>;
  return {
    total: num(s.total),
    pending: num(s.pending),
    approved: num(s.approved),
    completed: num(s.completed),
    rejected: num(s.rejected),
    expired: num(s.expired),
    total_earned: num(s.total_earned),
    pending_incentive: num(s.pending_incentive),
  };
}

export function normalizeReferralRule(raw: Record<string, unknown>): ReferralRule {
  const type = REFERRER_TYPES.includes(raw.referrer_type as ReferrerType) ? (raw.referrer_type as ReferrerType) : 'vendor';
  return {
    referrer_type: type,
    label: typeof raw.label === 'string' ? raw.label : undefined,
    is_enabled: bool(raw.is_enabled),
    incentive_amount: num(raw.incentive_amount),
    min_delivered_orders: num(raw.min_delivered_orders),
    window_days: num(raw.window_days),
    updated_at: (raw.updated_at as string | null | undefined) ?? null,
  };
}

function query(filters: ReferralFilters): string {
  const q = new URLSearchParams();
  if (filters.page) q.set('page', String(filters.page));
  if (filters.per_page) q.set('per_page', String(filters.per_page));
  if (filters.status) q.set('status', filters.status);
  if (filters.referrer_type) q.set('referrer_type', filters.referrer_type);
  if (filters.referrer_user_id) q.set('referrer_user_id', String(filters.referrer_user_id));
  if (filters.search?.trim()) q.set('search', filters.search.trim());
  if (filters.from) q.set('from', filters.from);
  if (filters.to) q.set('to', filters.to);
  const qs = q.toString();
  return qs ? `?${qs}` : '';
}

function paged<T>(payload: { data: unknown; meta?: unknown }, map: (row: Record<string, unknown>) => T): Paged<T> {
  const rows = (Array.isArray(payload.data) ? payload.data : []) as Record<string, unknown>[];
  const pg = ((payload.meta ?? {}) as { pagination?: Partial<Omit<Paged<T>, 'data'>> }).pagination ?? {};
  return {
    data: rows.map(map),
    current_page: pg.current_page ?? 1,
    last_page: pg.last_page ?? 1,
    per_page: pg.per_page ?? rows.length,
    total: pg.total ?? rows.length,
  };
}

export const referralsApi = {
  list: async (filters: ReferralFilters = {}): Promise<Paged<VendorReferral> & { summary: ReferralSummary }> => {
    const payload = await apiPayload<unknown>(`/admin/referrals${query(filters)}`);
    const meta = (payload.meta ?? {}) as { summary?: unknown };
    return { ...paged(payload, normalizeReferral), summary: normalizeReferralSummary(meta.summary) };
  },
  referrers: async (filters: ReferralFilters = {}): Promise<Paged<ReferrerSummaryRow>> => {
    const payload = await apiPayload<unknown>(`/admin/referrals/referrers${query(filters)}`);
    return paged(payload, (row) => ({
      ...(row as unknown as ReferrerSummaryRow),
      total_referrals: num(row.total_referrals),
      completed_referrals: num(row.completed_referrals),
      open_referrals: num(row.open_referrals),
      rejected_referrals: num(row.rejected_referrals),
      total_earned: num(row.total_earned),
      pending_incentive: num(row.pending_incentive),
    }));
  },
  create: async (vendorId: number, referralCode: string): Promise<VendorReferral> =>
    normalizeReferral(await apiClient.post<Record<string, unknown>>('/admin/referrals', { vendor_id: vendorId, referral_code: referralCode.trim().toUpperCase() })),
  review: async (id: number, action: ReferralAction, reason?: string): Promise<VendorReferral> =>
    normalizeReferral(
      await apiClient.post<Record<string, unknown>>(`/admin/referrals/${id}/review`, { action, ...(reason ? { reason } : {}) }),
    ),
};

export const referralRulesApi = {
  list: async (): Promise<ReferralRule[]> => {
    const data = await apiClient.get<unknown>('/admin/referrals/rules');
    const rows = (Array.isArray(data) ? data : []) as Record<string, unknown>[];
    const byType = new Map(rows.map((r) => [r.referrer_type, normalizeReferralRule(r)]));
    return REFERRER_TYPES.map(
      (type) => byType.get(type) ?? { referrer_type: type, is_enabled: true, incentive_amount: 0, min_delivered_orders: 10, window_days: 60 },
    );
  },
  update: async (rules: ReferralRule[]): Promise<ReferralRule[]> => {
    const data = await apiClient.put<unknown>('/admin/referrals/rules', {
      rules: rules.map((r) => ({
        referrer_type: r.referrer_type,
        is_enabled: r.is_enabled,
        incentive_amount: r.incentive_amount,
        min_delivered_orders: r.min_delivered_orders,
        window_days: r.window_days,
      })),
    });
    return Array.isArray(data) ? (data as Record<string, unknown>[]).map(normalizeReferralRule) : rules;
  },
};
