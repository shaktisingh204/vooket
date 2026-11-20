/**
 * Restaurant referral programme as the referrer sees it (GET /restaurant-referrals).
 *
 * An approved delivery partner or rider shares their code with restaurants
 * and stores; a business that registers with it is `pending`, becomes
 * `approved` with the vendor and `completed` once it delivers the qualifying
 * orders, when the incentive is credited to the referrer's partner or
 * driver wallet.
 */
export type ReferralStatus = 'pending' | 'approved' | 'completed' | 'rejected' | 'expired';

export interface MyReferral {
  id: number;
  restaurant_name: string | null;
  status: ReferralStatus;
  incentive_amount: number;
  qualifying_orders: number;
  required_orders: number;
  window_days: number;
  created_at: string | null;
  expires_at: string | null;
  completed_at: string | null;
  rejection_reason: string | null;
}

export interface MyReferrals {
  referral_code: string | null;
  can_refer: boolean;
  /** Vendor-portal sign-up link with the code prefilled (`/register?ref=CODE`); null when not configured. */
  register_url: string | null;
  program: { is_enabled: boolean; incentive_amount: number; min_delivered_orders: number; window_days: number } | null;
  summary: { total: number; pending: number; approved: number; completed: number; total_earned: number; pending_incentive: number };
  referrals: MyReferral[];
}

export const REFERRAL_STATUS_LABELS: Record<ReferralStatus, string> = {
  pending: 'Pending',
  approved: 'Approved',
  completed: 'Completed',
  rejected: 'Rejected',
  expired: 'Expired',
};

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};

export function normaliseReferrals(raw: Record<string, unknown> | null | undefined): MyReferrals {
  const r = raw ?? {};
  const program = r.program as Record<string, unknown> | null | undefined;
  const summary = (r.summary ?? {}) as Record<string, unknown>;
  return {
    referral_code: typeof r.referral_code === 'string' && r.referral_code ? r.referral_code : null,
    can_refer: r.can_refer === true,
    register_url: typeof r.register_url === 'string' && /^https?:\/\//i.test(r.register_url) ? r.register_url : null,
    program: program
      ? {
          is_enabled: program.is_enabled === true,
          incentive_amount: num(program.incentive_amount),
          min_delivered_orders: num(program.min_delivered_orders),
          window_days: num(program.window_days),
        }
      : null,
    summary: {
      total: num(summary.total),
      pending: num(summary.pending),
      approved: num(summary.approved),
      completed: num(summary.completed),
      total_earned: num(summary.total_earned),
      pending_incentive: num(summary.pending_incentive),
    },
    referrals: ((Array.isArray(r.referrals) ? r.referrals : []) as Record<string, unknown>[]).map((row) => ({
      id: num(row.id),
      restaurant_name: (row.restaurant_name as string | null) ?? null,
      status: (row.status as ReferralStatus) ?? 'pending',
      incentive_amount: num(row.incentive_amount),
      qualifying_orders: num(row.qualifying_orders),
      required_orders: num(row.required_orders),
      window_days: num(row.window_days),
      created_at: (row.created_at as string | null) ?? null,
      expires_at: (row.expires_at as string | null) ?? null,
      completed_at: (row.completed_at as string | null) ?? null,
      rejection_reason: (row.rejection_reason as string | null) ?? null,
    })),
  };
}

/** Progress line for one referral. */
export function referralProgress(r: MyReferral): string {
  if (r.status === 'pending') return 'Waiting for approval';
  if (r.status === 'approved') return `${r.qualifying_orders} of ${r.required_orders} orders delivered`;
  if (r.status === 'completed') return 'Reward credited to your wallet';
  if (r.status === 'expired') return `Did not reach ${r.required_orders} orders in ${r.window_days} days`;
  return r.rejection_reason ? `Not approved: ${r.rejection_reason}` : 'Not approved';
}

/** Invite text shared from the app; carries the sign-up link when the server provides one. */
export function referralShareMessage(code: string, registerUrl?: string | null): string {
  return registerUrl
    ? `List your restaurant or store on Vooket with my referral code ${code}. Sign up here: ${registerUrl}`
    : `List your restaurant or store on Vooket and enter my referral code ${code} when you register.`;
}
