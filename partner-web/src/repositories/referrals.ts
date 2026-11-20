import { api } from '@/lib/api';

/**
 * Restaurant referral programme, seen by the referrer (GET /restaurant-referrals).
 *
 * Approved delivery partners and riders share their referral code with
 * restaurants and stores; a business that registers with it is `pending`,
 * becomes `approved` with the vendor, and `completed` once it delivers the
 * qualifying orders, when the incentive is credited to the referrer's
 * delivery partner or driver wallet.
 */
export type ReferralStatus = 'pending' | 'approved' | 'completed' | 'rejected' | 'expired';

export interface MyReferral {
  id: number;
  restaurant_name: string | null;
  vendor_type: string | null;
  status: ReferralStatus;
  incentive_amount: number;
  qualifying_orders: number;
  required_orders: number;
  window_days: number;
  created_at: string | null;
  approved_at: string | null;
  expires_at: string | null;
  completed_at: string | null;
  rejection_reason: string | null;
}

export interface MyReferrals {
  referral_code: string | null;
  referrer_type: 'vendor' | 'delivery_partner' | 'driver' | null;
  can_refer: boolean;
  program: { is_enabled: boolean; incentive_amount: number; min_delivered_orders: number; window_days: number } | null;
  summary: { total: number; pending: number; approved: number; completed: number; rejected: number; expired: number; total_earned: number; pending_incentive: number };
  referrals: MyReferral[];
}

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};

export function normalizeMyReferrals(raw: Record<string, unknown> | null | undefined): MyReferrals {
  const r = raw ?? {};
  const program = r.program as Record<string, unknown> | null | undefined;
  const summary = (r.summary ?? {}) as Record<string, unknown>;
  return {
    referral_code: (r.referral_code as string | null | undefined) ?? null,
    referrer_type: (r.referrer_type as MyReferrals['referrer_type']) ?? null,
    can_refer: r.can_refer === true,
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
      rejected: num(summary.rejected),
      expired: num(summary.expired),
      total_earned: num(summary.total_earned),
      pending_incentive: num(summary.pending_incentive),
    },
    referrals: ((r.referrals ?? []) as Record<string, unknown>[]).map((row) => ({
      ...(row as unknown as MyReferral),
      incentive_amount: num(row.incentive_amount),
      qualifying_orders: num(row.qualifying_orders),
      required_orders: num(row.required_orders),
      window_days: num(row.window_days),
    })),
  };
}

export const referralsApi = {
  mine: async (): Promise<MyReferrals> => normalizeMyReferrals(await api<Record<string, unknown>>('/restaurant-referrals')),
};
