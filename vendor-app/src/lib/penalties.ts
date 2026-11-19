/**
 * Vendor penalty charges: rejection reasons, the policy rules served by
 * GET /vendor/penalties, and the helpers the order and earnings screens use.
 *
 * Pure TypeScript (no React / platform imports): the same file lives in
 * vendor-web/src/lib/penalties.ts, keep the two in sync.
 *
 * Policy (business owner request): the store is charged a penalty when it
 * rejects or cancels an order because an item is out of stock, because the
 * store is closed / too busy, or for any other store-side issue. The rules
 * (amount, percent, min/max, free per month) are set by the admin and read
 * from the API, never hard-coded here.
 */

export type PenaltyReason = 'out_of_stock' | 'store_closed' | 'other';
export type PenaltyStatus = 'applied' | 'waived' | 'reversed';

export interface PenaltyRule {
  reason: PenaltyReason | string;
  is_enabled?: boolean | number | null;
  charge_type?: 'fixed' | 'percent' | string | null;
  amount?: string | number | null;
  min_amount?: string | number | null;
  max_amount?: string | number | null;
  free_per_month?: number | string | null;
  applies_to?: 'food' | 'grocery' | 'all' | string | null;
  /** Server-written policy sentence, preferred over the generated one. */
  text?: string | null;
  description?: string | null;
  label?: string | null;
}

export interface VendorPenalty {
  id: number;
  penalty_number?: string | null;
  vendor_id?: number;
  order_id?: number | null;
  order_number?: string | null;
  order?: { id: number; order_number?: string | null } | null;
  reason: PenaltyReason | string;
  reason_label?: string | null;
  description?: string | null;
  amount: string | number;
  status: PenaltyStatus | string;
  source?: 'auto' | 'admin' | string | null;
  waived_reason?: string | null;
  waived_at?: string | null;
  settlement_id?: number | null;
  /** Inside the rule's free-per-month allowance: recorded at ₹0 as a warning. */
  is_grace?: boolean | null;
  created_at: string;
}

export interface PenaltyReasonTotal {
  reason: string;
  count: number;
  amount: number;
}

export interface PenaltySummary {
  /** YYYY-MM of the month summarised (current month by default). */
  month?: string | null;
  /** Net amount charged this month (applied, not waived). */
  total_amount: number;
  count: number;
  waived_amount?: number;
  waived_count?: number;
  by_reason: PenaltyReasonTotal[];
}

export interface PenaltiesPage {
  penalties: VendorPenalty[];
  current_page: number;
  last_page: number;
  total: number;
  summary: PenaltySummary | null;
  rules: PenaltyRule[];
  /** Policy text lines for the vendor (server text, else generated from the rules). */
  policy: string[];
}

/** The reasons a vendor picks from when rejecting or cancelling an order. */
export const REJECT_REASONS: { code: PenaltyReason; label: string; hint: string }[] = [
  { code: 'out_of_stock', label: 'Out of stock', hint: 'One or more items are not available' },
  { code: 'store_closed', label: 'Store closed / too busy', hint: 'The store cannot take this order right now' },
  { code: 'other', label: 'Other', hint: 'Tell the customer what went wrong' },
];

export const REASON_LABELS: Record<string, string> = {
  out_of_stock: 'Out of stock',
  store_closed: 'Store closed / too busy',
  other: 'Other issue',
};

export const reasonLabel = (reason: string | null | undefined, fallback?: string | null): string =>
  (fallback && fallback.trim()) || REASON_LABELS[String(reason ?? '')] || titleCase(String(reason ?? 'other'));

export const statusLabel = (status: string): string =>
  status === 'applied' ? 'Applied' : status === 'waived' ? 'Waived' : status === 'reversed' ? 'Reversed' : titleCase(status);

function titleCase(v: string): string {
  return v.replace(/[_-]+/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase()).trim();
}

/** Minimum length of a free-text reason ("Other"), matching the old free-text rule. */
export const MIN_REASON_TEXT = 3;

/**
 * Body fields for PUT /vendor/orders/{id}/status when cancelling.
 *
 * `reason` stays the customer-facing text the backend has always accepted
 * (it is stored as the order's cancel reason and shown to the customer), and
 * it starts with the reason label so a text-based reader still sees
 * "Out of stock" / "Store closed". `reason_code` is the machine value the
 * penalty trigger keys on. Returns null while the choice is incomplete.
 */
export function cancellationPayload(
  code: PenaltyReason | null | undefined,
  details: string,
): { reason: string; reason_code: PenaltyReason } | null {
  if (!code) return null;
  const extra = details.trim();
  if (code === 'other') {
    return extra.length >= MIN_REASON_TEXT ? { reason: extra, reason_code: 'other' } : null;
  }
  const label = REASON_LABELS[code];
  return { reason: extra ? `${label}: ${extra}` : label, reason_code: code };
}

const num = (v: unknown): number => {
  const n = Number(v ?? 0);
  return Number.isFinite(n) ? n : 0;
};

const enabled = (rule: PenaltyRule): boolean =>
  rule.is_enabled === undefined || rule.is_enabled === null ? true : Boolean(Number(rule.is_enabled)) || rule.is_enabled === true;

const rupees = (v: number): string => `₹${Number.isInteger(v) ? v : v.toFixed(2)}`;

/** The rule for a reason that applies to this kind of order (food / grocery), if any. */
export function ruleFor(rules: PenaltyRule[], reason: string, orderType?: string | null): PenaltyRule | undefined {
  const type = String(orderType ?? '').toLowerCase();
  const candidates = rules.filter((r) => r.reason === reason);
  return (
    candidates.find((r) => type && String(r.applies_to ?? '').toLowerCase() === type) ??
    candidates.find((r) => !r.applies_to || r.applies_to === 'all')
  );
}

/**
 * Penalty this rule charges for an order of `orderAmount`. Null when the rule
 * is off, or when the admin sets the amount case by case (amount 0).
 */
export function estimatePenalty(rule: PenaltyRule | undefined, orderAmount: number): number | null {
  if (!rule || !enabled(rule)) return null;
  const amount = num(rule.amount);
  if (amount <= 0) return null;
  let value = rule.charge_type === 'percent' ? (orderAmount * amount) / 100 : amount;
  const min = num(rule.min_amount);
  const max = num(rule.max_amount);
  if (min > 0) value = Math.max(value, min);
  if (max > 0) value = Math.min(value, max);
  return Math.round(value * 100) / 100;
}

/** One policy sentence for a rule, e.g. "Out of stock: ₹50 per order. First 2 each month are free." */
export function describeRule(rule: PenaltyRule): string {
  const own = (rule.text ?? rule.description ?? '').trim();
  if (own) return own;
  const label = reasonLabel(rule.reason, rule.label);
  if (!enabled(rule)) return `${label}: no penalty.`;
  const amount = num(rule.amount);
  let charge: string;
  if (amount <= 0) {
    charge = 'amount decided by the admin for each case';
  } else if (rule.charge_type === 'percent') {
    const min = num(rule.min_amount);
    const max = num(rule.max_amount);
    const bounds = [min > 0 ? `min ${rupees(min)}` : '', max > 0 ? `max ${rupees(max)}` : ''].filter(Boolean).join(', ');
    charge = `${amount}% of the order value${bounds ? ` (${bounds})` : ''}`;
  } else {
    charge = `${rupees(amount)} per order`;
  }
  const scope = rule.applies_to === 'food' ? ' (food orders)' : rule.applies_to === 'grocery' ? ' (grocery orders)' : '';
  const free = Math.trunc(num(rule.free_per_month));
  const grace = free > 0 ? ` First ${free} each month ${free === 1 ? 'is' : 'are'} free.` : '';
  return `${label}${scope}: ${charge}.${grace}`;
}

/**
 * Warning shown before the vendor confirms a reject/cancel. `rules` is
 * undefined while unknown (loading, or a staff login that cannot read money).
 */
export function penaltyWarning(
  code: PenaltyReason | null | undefined,
  order: { order_type?: string | null; subtotal?: string | number | null; total_amount?: string | number | null },
  rules: PenaltyRule[] | undefined,
): string {
  const generic = 'Rejecting or cancelling an order may add a penalty to your next settlement.';
  if (!code) return generic;
  if (!rules) {
    return 'A penalty may be charged to the store for this cancellation and deducted from your next settlement.';
  }
  const rule = ruleFor(rules, code, order.order_type);
  if (!rule || !enabled(rule)) return 'No penalty applies for this reason.';
  const base = num(order.subtotal) > 0 ? num(order.subtotal) : num(order.total_amount);
  const amount = estimatePenalty(rule, base);
  const free = Math.trunc(num(rule.free_per_month));
  const grace = free > 0 ? ` The first ${free} each month ${free === 1 ? 'is' : 'are'} free.` : '';
  if (amount === null) {
    return `A penalty may be charged for this reason; the admin decides the amount. It is deducted from your next settlement.${grace}`;
  }
  return `A penalty of ${rupees(amount)} may be charged for this and deducted from your next settlement.${grace}`;
}

const isObj = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);

function normaliseSummary(raw: unknown): PenaltySummary | null {
  if (!isObj(raw)) return null;
  const byReasonRaw = raw.by_reason;
  const by_reason: PenaltyReasonTotal[] = Array.isArray(byReasonRaw)
    ? byReasonRaw.filter(isObj).map((r) => ({ reason: String(r.reason ?? 'other'), count: num(r.count), amount: num(r.amount ?? r.total ?? r.total_amount) }))
    : isObj(byReasonRaw)
      ? Object.entries(byReasonRaw).map(([reason, v]) =>
          isObj(v) ? { reason, count: num(v.count), amount: num(v.amount ?? v.total ?? v.total_amount) } : { reason, count: 0, amount: num(v) },
        )
      : [];
  return {
    month: (raw.month as string | undefined) ?? null,
    // The API lists every reason, zero rows included: show only reasons that happened.
    by_reason: by_reason.filter((r) => r.count > 0 || r.amount !== 0),
    total_amount: num(raw.total_amount ?? raw.total ?? raw.applied_amount ?? raw.amount),
    count: num(raw.count ?? raw.total_count ?? raw.applied_count),
    waived_amount: raw.waived_amount !== undefined ? num(raw.waived_amount) : undefined,
    waived_count: raw.waived_count !== undefined ? num(raw.waived_count) : undefined,
  };
}

/** Same-month applied penalties, for when the server sends no summary. */
export function summariseMonth(penalties: VendorPenalty[], now = new Date()): PenaltySummary {
  const month = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
  const inMonth = penalties.filter((p) => String(p.created_at ?? '').startsWith(month));
  const applied = inMonth.filter((p) => p.status === 'applied');
  const waived = inMonth.filter((p) => p.status !== 'applied');
  const by: Record<string, PenaltyReasonTotal> = {};
  applied.forEach((p) => {
    const key = String(p.reason);
    by[key] = by[key] ?? { reason: key, count: 0, amount: 0 };
    by[key].count += 1;
    by[key].amount += num(p.amount);
  });
  return {
    month,
    total_amount: applied.reduce((s, p) => s + num(p.amount), 0),
    count: applied.length,
    waived_amount: waived.reduce((s, p) => s + num(p.amount), 0),
    waived_count: waived.length,
    by_reason: Object.values(by),
  };
}

/**
 * Normalise GET /vendor/penalties. Accepted shapes:
 *  - data: { penalties: <paginator | array>, summary, rules, policy? }
 *  - data: <paginator | array>, meta: { summary, rules, policy?, pagination? }
 */
export function normalisePenalties(data: unknown, meta?: Record<string, unknown> | null): PenaltiesPage {
  const src: Record<string, unknown> = isObj(data) ? data : {};
  const extra: Record<string, unknown> = isObj(meta) ? meta : {};
  const pick = (...keys: string[]): unknown => {
    for (const k of keys) if (src[k] !== undefined && src[k] !== null) return src[k];
    for (const k of keys) if (extra[k] !== undefined && extra[k] !== null) return extra[k];
    return undefined;
  };

  const listRaw = Array.isArray(data) || Array.isArray(src.data) ? data : pick('penalties', 'items') ?? [];
  const paginator = isObj(listRaw) && Array.isArray(listRaw.data) ? listRaw : null;
  const rows = paginator ? (paginator.data as unknown[]) : Array.isArray(listRaw) ? listRaw : [];
  const penalties = rows.filter(isObj) as unknown as VendorPenalty[];
  const pagination: Record<string, unknown> = isObj(extra.pagination)
    ? extra.pagination
    : paginator && isObj(paginator.meta)
      ? (paginator.meta as Record<string, unknown>)
      : paginator ?? {};

  const rulesRaw = pick('rules');
  const rules: PenaltyRule[] = Array.isArray(rulesRaw)
    ? (rulesRaw.filter(isObj) as unknown as PenaltyRule[])
    : isObj(rulesRaw)
      ? Object.entries(rulesRaw).map(([reason, r]) => ({ reason, ...(isObj(r) ? r : {}) }) as PenaltyRule)
      : [];

  const policyRaw = pick('policy', 'policy_text', 'rules_text');
  const policy: string[] = Array.isArray(policyRaw)
    ? policyRaw.map(String).filter((s) => s.trim())
    : typeof policyRaw === 'string' && policyRaw.trim()
      ? policyRaw.split(/\n+/).map((s) => s.trim()).filter(Boolean)
      : rules.map(describeRule);

  return {
    penalties,
    current_page: num(pagination.current_page) || 1,
    last_page: num(pagination.last_page) || 1,
    total: num(pagination.total) || penalties.length,
    summary: normaliseSummary(pick('summary', 'monthly_summary')),
    rules,
    policy,
  };
}

/** Order number a penalty refers to, if any. */
export const penaltyOrderNumber = (p: VendorPenalty): string | null =>
  p.order_number ?? p.order?.order_number ?? (p.order_id ? String(p.order_id) : null);

/**
 * Whether a notification (inbox row or push payload) is about a penalty,
 * so tapping it opens the penalties list rather than the order.
 */
export function isPenaltyNotification(n: {
  type?: unknown;
  reference_type?: unknown;
  event?: unknown;
  data?: Record<string, unknown> | null;
}): boolean {
  const fields = [n.type, n.reference_type, n.event, n.data?.event, n.data?.type, n.data?.reference_type, n.data?.screen];
  return fields.some((v) => typeof v === 'string' && v.toLowerCase().includes('penalt'));
}
