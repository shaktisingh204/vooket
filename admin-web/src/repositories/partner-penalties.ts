import { apiClient, apiPayload } from '@/lib/api';

/**
 * Delivery partner / rider penalties (backend: partner_penalty_reasons /
 * partner_penalties, module `partner_penalties`).
 *
 * Reasons are admin-managed: add, edit, switch off. An admin applies a
 * penalty from a partner's or rider's detail page or the Partner penalties
 * page; it is recovered from their wallet and withheld from their next
 * payout. A waiver never edits the amount; it credits back what was taken.
 */
export type PartyType = 'delivery_partner' | 'driver';
export type PartnerPenaltyStatus = 'applied' | 'waived' | 'reversed';
export type PartnerPenaltySource = 'auto' | 'admin';
export type ReasonAppliesTo = PartyType | 'all';
export type ReasonChargeType = 'fixed' | 'percent';

export interface PartnerPenaltyReason {
  id: number;
  code: string;
  label: string;
  description: string | null;
  applies_to: ReasonAppliesTo;
  charge_type: ReasonChargeType;
  /** Rupees for `fixed`, percent of the job earning for `percent`. 0 = admin enters it. */
  amount: number;
  min_amount: number | null;
  max_amount: number | null;
  is_enabled: boolean;
  requires_note: boolean;
  /** Automatic trigger this reason can be charged by; null = manual only. */
  auto_trigger: string | null;
  auto_apply: boolean;
  is_system: boolean;
  sort_order: number;
  text: string;
}

export interface PartnerPenaltyReasons {
  auto_penalties_enabled: boolean;
  reasons: PartnerPenaltyReason[];
}

export interface PartnerPenalty {
  id: number;
  penalty_number: string | null;
  party_type: PartyType;
  party_id: number;
  party_name: string | null;
  party_phone: string | null;
  zone_id: number | null;
  zone_name: string | null;
  reason_id: number | null;
  reason: string;
  reason_label: string;
  description: string | null;
  order_id: number | null;
  order_number: string | null;
  ride_id: number | null;
  ride_number: string | null;
  amount: number;
  status: PartnerPenaltyStatus;
  source: PartnerPenaltySource;
  created_by_name: string | null;
  waived_by_name: string | null;
  waived_reason: string | null;
  waived_at: string | null;
  recovered_amount: number;
  outstanding_amount: number;
  created_at: string;
}

export interface PartnerPenaltyReasonTotal {
  reason: string;
  label: string;
  count: number;
  amount: number;
}

export interface PartnerPenaltySummary {
  total_count: number;
  total_amount: number;
  waived_count: number;
  waived_amount: number;
  by_reason: PartnerPenaltyReasonTotal[];
}

export interface PartnerPenaltyFilters {
  page?: number;
  per_page?: number;
  party_type?: PartyType | null;
  zone_id?: number | null;
  delivery_partner_id?: number | null;
  driver_id?: number | null;
  reason?: string | null;
  status?: PartnerPenaltyStatus | '' | null;
  from?: string | null;
  to?: string | null;
}

export interface PartnerPenaltyList {
  data: PartnerPenalty[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  summary: PartnerPenaltySummary;
}

export interface PenaltyParty {
  id: number;
  name: string | null;
  phone: string | null;
  status?: string | null;
  zone_id?: number | null;
}

export interface ApplyPenaltyPayload {
  reason_id: number;
  amount?: number | null;
  description?: string;
  order_id?: number | null;
  ride_id?: number | null;
}

export interface ReasonPayload {
  label?: string;
  description?: string | null;
  applies_to?: ReasonAppliesTo;
  charge_type?: ReasonChargeType;
  amount?: number;
  min_amount?: number | null;
  max_amount?: number | null;
  is_enabled?: boolean;
  requires_note?: boolean;
  auto_apply?: boolean;
}

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};
const numOrNull = (v: unknown): number | null => (v === null || v === undefined || v === '' ? null : num(v));
const bool = (v: unknown): boolean => v === true || v === 1 || v === '1' || v === 'true';
const strOrNull = (v: unknown): string | null => (v === null || v === undefined || v === '' ? null : String(v));

export const PARTY_LABELS: Record<PartyType, string> = { delivery_partner: 'Delivery partner', driver: 'Rider' };

/** Normalise a reason row; Laravel sends decimals as strings and booleans as 0/1. */
export function normalizeReason(raw: Record<string, unknown>): PartnerPenaltyReason {
  return {
    id: num(raw.id),
    code: String(raw.code ?? ''),
    label: String(raw.label ?? raw.code ?? ''),
    description: strOrNull(raw.description),
    applies_to: raw.applies_to === 'delivery_partner' || raw.applies_to === 'driver' ? raw.applies_to : 'all',
    charge_type: raw.charge_type === 'percent' ? 'percent' : 'fixed',
    amount: num(raw.amount),
    min_amount: numOrNull(raw.min_amount),
    max_amount: numOrNull(raw.max_amount),
    is_enabled: bool(raw.is_enabled),
    requires_note: bool(raw.requires_note),
    auto_trigger: strOrNull(raw.auto_trigger),
    auto_apply: bool(raw.auto_apply),
    is_system: bool(raw.is_system),
    sort_order: num(raw.sort_order),
    text: String(raw.text ?? ''),
  };
}

export function normalizePartnerPenalty(raw: Record<string, unknown>): PartnerPenalty {
  return {
    ...(raw as unknown as PartnerPenalty),
    party_type: raw.party_type === 'driver' ? 'driver' : 'delivery_partner',
    amount: num(raw.amount),
    recovered_amount: num(raw.recovered_amount),
    outstanding_amount: num(raw.outstanding_amount),
    reason_label: String(raw.reason_label ?? raw.reason ?? ''),
  };
}

export function normalizePartnerSummary(raw: unknown): PartnerPenaltySummary {
  const src = (raw && typeof raw === 'object' ? raw : {}) as Record<string, unknown>;
  const rows = Array.isArray(src.by_reason) ? (src.by_reason as Record<string, unknown>[]) : [];
  return {
    total_count: num(src.total_count),
    total_amount: num(src.total_amount),
    waived_count: num(src.waived_count),
    waived_amount: num(src.waived_amount),
    by_reason: rows.map((r) => ({ reason: String(r.reason ?? ''), label: String(r.label ?? r.reason ?? ''), count: num(r.count), amount: num(r.amount) })),
  };
}

/**
 * Default charge a reason implies for a job earning: fixed rupees, or a
 * percent clamped to min / max (same as PartnerPenaltyService::computeAmount).
 * Null when the admin has to enter it.
 */
export function reasonAmount(reason: PartnerPenaltyReason | undefined, base?: number | null): number | null {
  if (!reason) return null;
  let amount = 0;
  if (reason.charge_type === 'fixed') amount = reason.amount;
  else if (base != null && base > 0) amount = (base * reason.amount) / 100;
  else return null;
  if (reason.min_amount != null && reason.min_amount > 0) amount = Math.max(amount, reason.min_amount);
  if (reason.max_amount != null && reason.max_amount > 0) amount = Math.min(amount, reason.max_amount);
  amount = Math.round(amount * 100) / 100;
  return amount > 0 ? amount : null;
}

function query(filters: PartnerPenaltyFilters): string {
  const q = new URLSearchParams();
  const set = (key: string, value: unknown) => {
    if (value !== null && value !== undefined && value !== '') q.set(key, String(value));
  };
  set('page', filters.page);
  set('per_page', filters.per_page);
  set('party_type', filters.party_type);
  set('zone_id', filters.zone_id);
  set('delivery_partner_id', filters.delivery_partner_id);
  set('driver_id', filters.driver_id);
  set('reason', filters.reason);
  set('status', filters.status);
  set('from', filters.from);
  set('to', filters.to);
  const qs = q.toString();
  return qs ? `?${qs}` : '';
}

type Pagination = { current_page: number; last_page: number; per_page: number; total: number };

function normalizeReasons(raw: unknown): PartnerPenaltyReasons {
  const src = (raw && typeof raw === 'object' ? raw : {}) as Record<string, unknown>;
  const rows = Array.isArray(raw) ? raw : Array.isArray(src.reasons) ? src.reasons : [];
  return {
    auto_penalties_enabled: bool(src.auto_penalties_enabled),
    reasons: (rows as Record<string, unknown>[]).map(normalizeReason),
  };
}

export const partnerPenaltyReasonsApi = {
  list: async (): Promise<PartnerPenaltyReasons> => normalizeReasons(await apiClient.get<unknown>('/admin/partner-penalty-reasons')),
  create: async (body: ReasonPayload) => normalizeReason((await apiClient.post<Record<string, unknown>>('/admin/partner-penalty-reasons', body)) ?? {}),
  update: async (id: number, body: ReasonPayload) => normalizeReason((await apiClient.put<Record<string, unknown>>(`/admin/partner-penalty-reasons/${id}`, body)) ?? {}),
  setAuto: async (enabled: boolean) => normalizeReasons(await apiClient.put<unknown>('/admin/partner-penalty-settings', { auto_penalties_enabled: enabled })),
};

export const partnerPenaltiesApi = {
  list: async (filters: PartnerPenaltyFilters = {}): Promise<PartnerPenaltyList> => {
    const payload = await apiPayload<unknown>(`/admin/partner-penalties${query(filters)}`);
    const raw = payload.data as unknown;
    const paginator =
      raw && typeof raw === 'object' && !Array.isArray(raw) && Array.isArray((raw as { data?: unknown }).data)
        ? (raw as Partial<Pagination> & { data: unknown[]; summary?: unknown })
        : null;
    const rows = ((paginator ? paginator.data : Array.isArray(raw) ? raw : []) as Record<string, unknown>[]).map(normalizePartnerPenalty);
    const meta = (payload.meta ?? {}) as { pagination?: Partial<Pagination>; summary?: unknown };
    const pg = meta.pagination ?? {};
    return {
      data: rows,
      current_page: pg.current_page ?? paginator?.current_page ?? 1,
      last_page: pg.last_page ?? paginator?.last_page ?? 1,
      per_page: pg.per_page ?? paginator?.per_page ?? rows.length,
      total: pg.total ?? paginator?.total ?? rows.length,
      summary: normalizePartnerSummary(meta.summary ?? paginator?.summary),
    };
  },
  parties: async (partyType: PartyType, zoneId?: number | null, search?: string): Promise<PenaltyParty[]> => {
    const q = new URLSearchParams({ party_type: partyType });
    if (zoneId) q.set('zone_id', String(zoneId));
    if (search) q.set('search', search);
    const rows = await apiClient.get<unknown>(`/admin/partner-penalties/parties?${q.toString()}`);
    return Array.isArray(rows) ? (rows as PenaltyParty[]) : [];
  },
  apply: async (partyType: PartyType, partyId: number, body: ApplyPenaltyPayload) => {
    const path = partyType === 'driver' ? `/admin/drivers/${partyId}/penalties` : `/admin/delivery-partners/${partyId}/penalties`;
    const payload: Record<string, unknown> = { reason_id: body.reason_id };
    if (body.amount != null) payload.amount = body.amount;
    if (body.description) payload.description = body.description;
    if (body.order_id) payload.order_id = body.order_id;
    if (body.ride_id) payload.ride_id = body.ride_id;
    return normalizePartnerPenalty((await apiClient.post<Record<string, unknown>>(path, payload)) ?? {});
  },
  waive: async (id: number, reason: string) =>
    normalizePartnerPenalty((await apiClient.post<Record<string, unknown>>(`/admin/partner-penalties/${id}/waive`, { reason })) ?? {}),
};
