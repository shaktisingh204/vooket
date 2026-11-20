import { apiClient, apiPayload } from '@/lib/api';
import { normalizeReferralSummary, type ReferralStatus, type ReferralSummary } from '@/repositories/referrals';

/**
 * Partner / rider referral programme (backend: fleet_referrals /
 * fleet_referral_rules, /admin/referrals/fleet).
 *
 * Approved delivery partners and riders share their code with new partners
 * and riders; the referral is `pending` at sign-up, `approved` with the new
 * partner's account and `completed` once they finish the qualifying
 * deliveries / rides, when the referrer's wallet is credited (exactly once).
 */
export type FleetType = 'delivery_partner' | 'driver';

export const FLEET_TYPES: FleetType[] = ['delivery_partner', 'driver'];

export const FLEET_TYPE_LABELS: Record<FleetType, string> = {
  delivery_partner: 'Delivery partner',
  driver: 'Rider (driver)',
};

export interface FleetReferral {
  id: number;
  status: ReferralStatus;
  source: 'registration' | 'admin';
  referral_code: string;
  referrer: { id: number; name: string | null; phone: string | null; referral_code: string | null; type: FleetType; type_label: string };
  referred: { type: FleetType; type_label: string; profile_id: number; user_id: number | null; name: string | null; phone: string | null; status: string | null };
  incentive_amount: number;
  qualifying_jobs: number;
  required_jobs: number;
  window_days: number;
  created_at: string | null;
  approved_at: string | null;
  expires_at: string | null;
  completed_at: string | null;
  rejection_reason: string | null;
}

export interface FleetReferrerRow {
  referrer: FleetReferral['referrer'];
  total_referrals: number;
  completed_referrals: number;
  open_referrals: number;
  total_earned: number;
  pending_incentive: number;
}

export interface FleetReferralRule {
  referred_type: FleetType;
  label?: string;
  is_enabled: boolean;
  incentive_amount: number;
  min_completed_jobs: number;
  window_days: number;
}

export interface FleetPaged<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
}

export interface FleetReferralFilters {
  page?: number;
  status?: ReferralStatus | '';
  referred_type?: FleetType | '';
  referrer_user_id?: number | null;
  search?: string;
}

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};

function query(filters: FleetReferralFilters): string {
  const q = new URLSearchParams();
  if (filters.page) q.set('page', String(filters.page));
  if (filters.status) q.set('status', filters.status);
  if (filters.referred_type) q.set('referred_type', filters.referred_type);
  if (filters.referrer_user_id) q.set('referrer_user_id', String(filters.referrer_user_id));
  if (filters.search?.trim()) q.set('search', filters.search.trim());
  const qs = q.toString();
  return qs ? `?${qs}` : '';
}

function paged<T>(payload: { data: unknown; meta?: unknown }, map: (row: Record<string, unknown>) => T): FleetPaged<T> {
  const rows = (Array.isArray(payload.data) ? payload.data : []) as Record<string, unknown>[];
  const pg = ((payload.meta ?? {}) as { pagination?: Partial<FleetPaged<T>> }).pagination ?? {};
  return { data: rows.map(map), current_page: pg.current_page ?? 1, last_page: pg.last_page ?? 1, total: pg.total ?? rows.length };
}

function normalizeReferral(raw: Record<string, unknown>): FleetReferral {
  return {
    ...(raw as unknown as FleetReferral),
    incentive_amount: num(raw.incentive_amount),
    qualifying_jobs: num(raw.qualifying_jobs),
    required_jobs: num(raw.required_jobs),
    window_days: num(raw.window_days),
  };
}

export function normalizeFleetRule(raw: Record<string, unknown>): FleetReferralRule {
  return {
    referred_type: raw.referred_type === 'driver' ? 'driver' : 'delivery_partner',
    label: typeof raw.label === 'string' ? raw.label : undefined,
    is_enabled: raw.is_enabled === true || raw.is_enabled === 1 || raw.is_enabled === '1',
    incentive_amount: num(raw.incentive_amount),
    min_completed_jobs: num(raw.min_completed_jobs),
    window_days: num(raw.window_days),
  };
}

export const partnerReferralsApi = {
  list: async (filters: FleetReferralFilters = {}): Promise<FleetPaged<FleetReferral> & { summary: ReferralSummary }> => {
    const payload = await apiPayload<unknown>(`/admin/referrals/fleet${query(filters)}`);
    const meta = (payload.meta ?? {}) as { summary?: unknown };
    return { ...paged(payload, normalizeReferral), summary: normalizeReferralSummary(meta.summary) };
  },
  referrers: async (page = 1): Promise<FleetPaged<FleetReferrerRow>> => {
    const payload = await apiPayload<unknown>(`/admin/referrals/fleet/referrers${query({ page })}`);
    return paged(payload, (row) => ({
      ...(row as unknown as FleetReferrerRow),
      total_referrals: num(row.total_referrals),
      completed_referrals: num(row.completed_referrals),
      open_referrals: num(row.open_referrals),
      total_earned: num(row.total_earned),
      pending_incentive: num(row.pending_incentive),
    }));
  },
  create: async (referredType: FleetType, profileId: number, referralCode: string): Promise<FleetReferral> =>
    normalizeReferral(
      await apiClient.post<Record<string, unknown>>('/admin/referrals/fleet', {
        referred_type: referredType,
        profile_id: profileId,
        referral_code: referralCode.trim().toUpperCase(),
      }),
    ),
  review: async (id: number, action: 'approve' | 'reject' | 'complete', reason?: string): Promise<FleetReferral> =>
    normalizeReferral(await apiClient.post<Record<string, unknown>>(`/admin/referrals/fleet/${id}/review`, { action, ...(reason ? { reason } : {}) })),
  rules: async (): Promise<FleetReferralRule[]> => {
    const data = await apiClient.get<unknown>('/admin/referrals/fleet/rules');
    const rows = (Array.isArray(data) ? data : []) as Record<string, unknown>[];
    const byType = new Map(rows.map((r) => [r.referred_type, normalizeFleetRule(r)]));
    return FLEET_TYPES.map((type) => byType.get(type) ?? { referred_type: type, is_enabled: true, incentive_amount: 0, min_completed_jobs: 20, window_days: 30 });
  },
  updateRules: async (rules: FleetReferralRule[]): Promise<FleetReferralRule[]> => {
    const data = await apiClient.put<unknown>('/admin/referrals/fleet/rules', {
      rules: rules.map(({ referred_type, is_enabled, incentive_amount, min_completed_jobs, window_days }) => ({
        referred_type,
        is_enabled,
        incentive_amount,
        min_completed_jobs,
        window_days,
      })),
    });
    return Array.isArray(data) ? (data as Record<string, unknown>[]).map(normalizeFleetRule) : rules;
  },
};
