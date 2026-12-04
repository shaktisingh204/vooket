import { apiClient, apiPayload } from '@/lib/api';

/**
 * Vendor penalty charges (backend: vendor_penalty_rules / vendor_penalties).
 *
 * A vendor is charged when an order fails on their side: an item is out of
 * stock, the store is closed while it should be open (including orders that
 * expire without acceptance inside operating hours), or any other issue an
 * admin records by hand. Amounts are write-once: a waiver never edits the
 * amount, it posts a reversing entry, and applied penalties are deducted from
 * the vendor's next settlement.
 */
/**
 * Built-in reasons the backend hooks trigger automatically. Admins may now
 * add further rules with custom slugs (manual-charge only), so `PenaltyReason`
 * is a plain string on new rows.
 */
export type PenaltyReason = 'out_of_stock' | 'store_closed' | 'other' | string;
export type PenaltyStatus = 'applied' | 'waived' | 'reversed';
export type PenaltySource = 'auto' | 'admin';
export type PenaltyChargeType = 'fixed' | 'percent';
export type PenaltyAppliesTo = 'food' | 'grocery' | 'all';

export const PENALTY_REASONS: PenaltyReason[] = ['out_of_stock', 'store_closed', 'other'];

export interface VendorPenaltyRule {
  id?: number;
  reason: PenaltyReason;
  /** Admin-facing name shown to vendors on their statement. */
  label?: string;
  description?: string | null;
  /** True for the three backend-hooked rules; admin-added rules are false and can be deleted. */
  is_system?: boolean;
  is_enabled: boolean;
  charge_type: PenaltyChargeType;
  /** Rupees for `fixed`, percent of the order value for `percent`. */
  amount: number;
  min_amount: number | null;
  max_amount: number | null;
  /** Grace: this many penalties per vendor per month are not charged. */
  free_per_month: number;
  applies_to: PenaltyAppliesTo;
  updated_at?: string | null;
}

export interface VendorPenalty {
  id: number;
  vendor_id: number;
  vendor?: { id: number; business_name: string; vendor_type?: string | null } | null;
  order_id: number | null;
  order?: { id: number; order_number: string; status?: string | null; total_amount?: string | number | null } | null;
  reason: PenaltyReason;
  description: string | null;
  amount: number;
  status: PenaltyStatus;
  source: PenaltySource;
  created_by?: number | null;
  creator?: { id: number; name: string } | null;
  waived_by?: number | null;
  waiver?: { id: number; name: string } | null;
  waived_reason?: string | null;
  waived_at?: string | null;
  settlement_id?: number | null;
  settlement?: { id: number; settlement_number?: string | null; status?: string | null } | null;
  /** Human reference (PEN_…). */
  penalty_number?: string | null;
  /** Recorded at ₹0 because it fell within the rule's free-per-month grace. */
  is_grace?: boolean;
  created_at: string;
  updated_at?: string | null;
}

export interface PenaltyReasonTotal {
  reason: PenaltyReason;
  count: number;
  amount: number;
}

/** Totals for the current filter: applied (net) amounts by reason plus waived figures. */
export interface PenaltySummary {
  total_count: number;
  total_amount: number;
  waived_count: number;
  waived_amount: number;
  by_reason: PenaltyReasonTotal[];
}

export interface PenaltyFilters {
  page?: number;
  per_page?: number;
  /** Penalties of vendors in this zone (the vendor's `zone_id`). */
  zone_id?: number | null;
  vendor_id?: number | null;
  order_id?: number | null;
  reason?: PenaltyReason | '' | null;
  status?: PenaltyStatus | '' | null;
  source?: PenaltySource | '' | null;
  from?: string | null;
  to?: string | null;
}

export interface PenaltyList {
  data: VendorPenalty[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  summary: PenaltySummary;
}

export interface CreatePenaltyPayload {
  reason: PenaltyReason;
  amount: number;
  description: string;
  order_id?: number | null;
}

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};
const numOrNull = (v: unknown): number | null => (v === null || v === undefined || v === '' ? null : num(v));

const isReason = (v: unknown): v is PenaltyReason => PENALTY_REASONS.includes(v as PenaltyReason);

/** Normalise a rule row; the API may send decimals as strings and booleans as 0/1. */
export function normalizeRule(raw: Record<string, unknown>): VendorPenaltyRule {
  const reason = typeof raw.reason === 'string' && raw.reason.length > 0 ? raw.reason : 'other';
  return {
    id: raw.id != null ? num(raw.id) : undefined,
    reason,
    label: typeof raw.label === 'string' && raw.label.length > 0 ? raw.label : undefined,
    description: typeof raw.description === 'string' ? raw.description : null,
    is_system: raw.is_system === true || raw.is_system === 1 || raw.is_system === '1',
    is_enabled: raw.is_enabled === true || raw.is_enabled === 1 || raw.is_enabled === '1' || raw.is_enabled === 'true',
    charge_type: raw.charge_type === 'percent' ? 'percent' : 'fixed',
    amount: num(raw.amount),
    min_amount: numOrNull(raw.min_amount),
    max_amount: numOrNull(raw.max_amount),
    free_per_month: num(raw.free_per_month),
    applies_to: raw.applies_to === 'food' || raw.applies_to === 'grocery' ? raw.applies_to : 'all',
    updated_at: (raw.updated_at as string | null | undefined) ?? null,
  };
}

function normalizePenalty(raw: Record<string, unknown>): VendorPenalty {
  return {
    ...(raw as unknown as VendorPenalty),
    amount: num(raw.amount),
    is_grace: raw.is_grace === true || raw.is_grace === 1 || raw.is_grace === '1',
  };
}

/**
 * Accepts the summary as `{ by_reason: [...] }`, `{ by_reason: { out_of_stock: {...} } }`
 * or a bare array, and always returns every reason (zero-filled) in a fixed order.
 */
export function normalizeSummary(raw: unknown): PenaltySummary {
  const src = (raw && typeof raw === 'object' ? raw : {}) as Record<string, unknown>;
  const list = Array.isArray(raw) ? raw : src.by_reason;
  const byReason = new Map<PenaltyReason, PenaltyReasonTotal>();
  const add = (reason: unknown, row: Record<string, unknown>) => {
    if (!isReason(reason)) return;
    byReason.set(reason, { reason, count: num(row.count), amount: num(row.amount ?? row.total ?? row.total_amount) });
  };
  if (Array.isArray(list)) {
    for (const row of list as Record<string, unknown>[]) add(row?.reason, row ?? {});
  } else if (list && typeof list === 'object') {
    for (const [reason, row] of Object.entries(list as Record<string, Record<string, unknown>>)) add(reason, row ?? {});
  }
  const rows = PENALTY_REASONS.map((reason) => byReason.get(reason) ?? { reason, count: 0, amount: 0 });
  return {
    total_count: src.total_count != null ? num(src.total_count) : rows.reduce((s, r) => s + r.count, 0),
    total_amount: src.total_amount != null ? num(src.total_amount) : rows.reduce((s, r) => s + r.amount, 0),
    waived_count: num(src.waived_count),
    waived_amount: num(src.waived_amount),
    by_reason: rows,
  };
}

function query(filters: PenaltyFilters): string {
  const q = new URLSearchParams();
  if (filters.page) q.set('page', String(filters.page));
  if (filters.per_page) q.set('per_page', String(filters.per_page));
  if (filters.zone_id) q.set('zone_id', String(filters.zone_id));
  if (filters.vendor_id) q.set('vendor_id', String(filters.vendor_id));
  if (filters.order_id) q.set('order_id', String(filters.order_id));
  if (filters.reason) q.set('reason', filters.reason);
  if (filters.status) q.set('status', filters.status);
  if (filters.source) q.set('source', filters.source);
  if (filters.from) q.set('from', filters.from);
  if (filters.to) q.set('to', filters.to);
  const qs = q.toString();
  return qs ? `?${qs}` : '';
}

type Pagination = { current_page: number; last_page: number; per_page: number; total: number };

export const penaltyRulesApi = {
  list: async (): Promise<VendorPenaltyRule[]> => {
    const payload = await apiPayload<unknown>('/admin/vendor-penalty-rules');
    const data = payload.data as unknown;
    const rows = Array.isArray(data) ? data : ((data as { rules?: unknown[] } | null)?.rules ?? []);
    const normalized = (rows as Record<string, unknown>[]).map(normalizeRule);
    const byReason = new Map(normalized.map((r) => [r.reason, r]));
    // Guarantee the three backend-hooked reasons always render, even before
    // the migration seeded them, so admins can configure them on first use.
    for (const reason of PENALTY_REASONS) {
      if (!byReason.has(reason)) {
        byReason.set(reason, {
          reason,
          is_system: true,
          is_enabled: false,
          charge_type: 'fixed',
          amount: 0,
          min_amount: null,
          max_amount: null,
          free_per_month: 0,
          applies_to: 'all',
        });
      }
    }
    // System rules on top in canonical order, then admin-created rules
    // preserving backend order.
    return [
      ...PENALTY_REASONS.map((r) => byReason.get(r) as VendorPenaltyRule),
      ...normalized.filter((r) => !PENALTY_REASONS.includes(r.reason as 'out_of_stock')),
    ];
  },
  update: async (rules: VendorPenaltyRule[]): Promise<VendorPenaltyRule[]> => {
    const body = {
      rules: rules.map((r) => ({
        reason: r.reason,
        label: r.label ?? null,
        description: r.description ?? null,
        is_enabled: r.is_enabled,
        charge_type: r.charge_type,
        amount: r.amount,
        min_amount: r.min_amount,
        max_amount: r.max_amount,
        free_per_month: r.free_per_month,
        applies_to: r.applies_to,
      })),
    };
    const data = await apiClient.put<unknown>('/admin/vendor-penalty-rules', body);
    const rows = Array.isArray(data) ? data : ((data as { rules?: unknown[] } | null)?.rules ?? null);
    return rows ? (rows as Record<string, unknown>[]).map(normalizeRule) : rules;
  },
  create: async (rule: Omit<VendorPenaltyRule, 'id' | 'is_system' | 'updated_at'>): Promise<VendorPenaltyRule[]> => {
    const data = await apiClient.post<{ rules?: unknown[] }>('/admin/vendor-penalty-rules', {
      reason: rule.reason,
      label: rule.label ?? rule.reason,
      description: rule.description ?? null,
      is_enabled: rule.is_enabled,
      charge_type: rule.charge_type,
      amount: rule.amount,
      min_amount: rule.min_amount,
      max_amount: rule.max_amount,
      free_per_month: rule.free_per_month,
      applies_to: rule.applies_to,
    });
    const rows = (data as { rules?: unknown[] } | null)?.rules ?? [];
    return (rows as Record<string, unknown>[]).map(normalizeRule);
  },
  destroy: async (ruleId: number): Promise<VendorPenaltyRule[]> => {
    const data = await apiClient.delete<unknown>(`/admin/vendor-penalty-rules/${ruleId}`);
    const rows = Array.isArray(data) ? data : ((data as { rules?: unknown[] } | null)?.rules ?? []);
    return (rows as Record<string, unknown>[]).map(normalizeRule);
  },
};

export const penaltiesApi = {
  list: async (filters: PenaltyFilters = {}): Promise<PenaltyList> => {
    const payload = await apiPayload<unknown>(`/admin/vendor-penalties${query(filters)}`);
    const raw = payload.data as unknown;
    const paginator = raw && typeof raw === 'object' && !Array.isArray(raw) && Array.isArray((raw as { data?: unknown }).data)
      ? (raw as Partial<Pagination> & { data: unknown[]; summary?: unknown })
      : null;
    const rows = ((paginator ? paginator.data : Array.isArray(raw) ? raw : []) as Record<string, unknown>[]).map(normalizePenalty);
    const meta = (payload.meta ?? {}) as { pagination?: Partial<Pagination>; summary?: unknown };
    const pg = meta.pagination ?? {};
    return {
      data: rows,
      current_page: pg.current_page ?? paginator?.current_page ?? 1,
      last_page: pg.last_page ?? paginator?.last_page ?? 1,
      per_page: pg.per_page ?? paginator?.per_page ?? rows.length,
      total: pg.total ?? paginator?.total ?? rows.length,
      summary: normalizeSummary(meta.summary ?? paginator?.summary),
    };
  },
  create: (vendorId: number, body: CreatePenaltyPayload) =>
    apiClient.post<VendorPenalty>(`/admin/vendors/${vendorId}/penalties`, {
      reason: body.reason,
      amount: body.amount,
      description: body.description,
      ...(body.order_id ? { order_id: body.order_id } : {}),
    }),
  waive: (id: number, reason: string) => apiClient.post<VendorPenalty>(`/admin/vendor-penalties/${id}/waive`, { reason }),
};

/**
 * Per-state amount overrides for a vendor penalty rule.
 *
 * When a state override exists for a rule, vendors operating in that state are
 * charged the overridden amount instead of the rule's default. Overrides may
 * be toggled inactive without being deleted so an admin can turn them back on
 * later.
 */
export interface VendorPenaltyRuleStateOverride {
  id: number;
  rule_id: number;
  state_id: number;
  amount: number;
  is_active: boolean;
  state?: { id: number; name: string } | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface UpsertStateOverridePayload {
  state_id: number;
  amount: number;
  is_active: boolean;
}

function normalizeStateOverride(raw: Record<string, unknown>): VendorPenaltyRuleStateOverride {
  const state = raw.state as Record<string, unknown> | null | undefined;
  return {
    id: num(raw.id),
    rule_id: num(raw.rule_id),
    state_id: num(raw.state_id),
    amount: num(raw.amount),
    is_active: raw.is_active === true || raw.is_active === 1 || raw.is_active === '1' || raw.is_active === 'true',
    state: state && typeof state === 'object' ? { id: num(state.id), name: String(state.name ?? '') } : null,
    created_at: (raw.created_at as string | null | undefined) ?? null,
    updated_at: (raw.updated_at as string | null | undefined) ?? null,
  };
}

/** GET /admin/vendor-penalty-rules/{rule}/state-overrides */
export async function listStateOverrides(ruleId: number): Promise<VendorPenaltyRuleStateOverride[]> {
  const payload = await apiPayload<unknown>(`/admin/vendor-penalty-rules/${ruleId}/state-overrides`);
  const data = payload.data as unknown;
  const rows = Array.isArray(data)
    ? data
    : ((data as { overrides?: unknown[]; data?: unknown[] } | null)?.overrides ??
       (data as { data?: unknown[] } | null)?.data ??
       []);
  return (rows as Record<string, unknown>[]).map(normalizeStateOverride);
}

/** POST /admin/vendor-penalty-rules/{rule}/state-overrides */
export async function upsertStateOverride(
  ruleId: number,
  body: UpsertStateOverridePayload,
): Promise<VendorPenaltyRuleStateOverride> {
  const raw = await apiClient.post<unknown>(`/admin/vendor-penalty-rules/${ruleId}/state-overrides`, {
    state_id: body.state_id,
    amount: body.amount,
    is_active: body.is_active,
  });
  const row = (raw && typeof raw === 'object' && !Array.isArray(raw) && 'data' in (raw as Record<string, unknown>)
    ? (raw as { data: unknown }).data
    : raw) as Record<string, unknown>;
  return normalizeStateOverride(row);
}

/** DELETE /admin/vendor-penalty-rules/{rule}/state-overrides/{override} */
export async function deleteStateOverride(ruleId: number, overrideId: number): Promise<void> {
  await apiClient.delete<unknown>(`/admin/vendor-penalty-rules/${ruleId}/state-overrides/${overrideId}`);
}
