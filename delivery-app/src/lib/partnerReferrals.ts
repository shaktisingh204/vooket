/**
 * Partner / rider referral programme as the referrer sees it
 * (GET /partner-referrals).
 *
 * An approved delivery partner or rider shares their code with people who
 * want to join as a delivery partner or rider. A new partner who registers
 * with it is `pending`, becomes `approved` with their account and
 * `completed` once they finish the qualifying deliveries / rides, when the
 * incentive is credited to the referrer's wallet.
 */
import type { ReferralStatus } from './referrals';

export type ReferredType = 'delivery_partner' | 'driver';

export interface PartnerProgram {
  referred_type: ReferredType;
  label: string;
  is_enabled: boolean;
  incentive_amount: number;
  min_completed_jobs: number;
  window_days: number;
}

export interface PartnerReferral {
  id: number;
  partner_name: string | null;
  referred_type: ReferredType;
  status: ReferralStatus;
  incentive_amount: number;
  qualifying_jobs: number;
  required_jobs: number;
  window_days: number;
  created_at: string | null;
  rejection_reason: string | null;
}

export interface MyPartnerReferrals {
  referral_code: string | null;
  can_refer: boolean;
  programs: PartnerProgram[];
  summary: { total: number; pending: number; approved: number; completed: number; total_earned: number; pending_incentive: number };
  referrals: PartnerReferral[];
}

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};

const referredType = (v: unknown): ReferredType => (v === 'driver' ? 'driver' : 'delivery_partner');

export function normalisePartnerReferrals(raw: Record<string, unknown> | null | undefined): MyPartnerReferrals {
  const r = raw ?? {};
  const summary = (r.summary ?? {}) as Record<string, unknown>;
  return {
    referral_code: typeof r.referral_code === 'string' && r.referral_code ? r.referral_code : null,
    can_refer: r.can_refer === true,
    programs: ((Array.isArray(r.programs) ? r.programs : []) as Record<string, unknown>[]).map((p) => ({
      referred_type: referredType(p.referred_type),
      label: typeof p.label === 'string' ? p.label : referredType(p.referred_type) === 'driver' ? 'Rider (driver)' : 'Delivery partner',
      is_enabled: p.is_enabled === true,
      incentive_amount: num(p.incentive_amount),
      min_completed_jobs: num(p.min_completed_jobs),
      window_days: num(p.window_days),
    })),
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
      partner_name: (row.partner_name as string | null) ?? null,
      referred_type: referredType(row.referred_type),
      status: (row.status as ReferralStatus) ?? 'pending',
      incentive_amount: num(row.incentive_amount),
      qualifying_jobs: num(row.qualifying_jobs),
      required_jobs: num(row.required_jobs),
      window_days: num(row.window_days),
      created_at: (row.created_at as string | null) ?? null,
      rejection_reason: (row.rejection_reason as string | null) ?? null,
    })),
  };
}

const jobs = (type: ReferredType) => (type === 'driver' ? 'rides' : 'deliveries');

/** "Earn ₹300 when a delivery partner you refer completes 20 deliveries within 30 days." */
export function programLine(p: PartnerProgram, money: (n: number) => string): string {
  const who = p.referred_type === 'driver' ? 'a rider' : 'a delivery partner';
  return `Earn ${money(p.incentive_amount)} when ${who} you refer completes ${p.min_completed_jobs} ${jobs(p.referred_type)} within ${p.window_days} days of approval.`;
}

/** Progress line for one partner referral. */
export function partnerReferralProgress(r: PartnerReferral): string {
  if (r.status === 'pending') return 'Waiting for their account to be approved';
  if (r.status === 'approved') return `${r.qualifying_jobs} of ${r.required_jobs} ${jobs(r.referred_type)} done`;
  if (r.status === 'completed') return 'Reward credited to your wallet';
  if (r.status === 'expired') return `Did not reach ${r.required_jobs} ${jobs(r.referred_type)} in ${r.window_days} days`;
  return r.rejection_reason ? `Not approved: ${r.rejection_reason}` : 'Not approved';
}

/** Invite text for a would-be partner or rider. */
export function partnerShareMessage(code: string): string {
  return `Join Vooket as a delivery partner or rider. Download the Vooket Partner app and enter my referral code ${code} when you sign up.`;
}
