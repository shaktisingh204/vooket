import { request, queryString, type MetaPagination } from './client';

export type PenaltyStatus = 'applied' | 'waived' | 'reversed';

/** One penalty on the signed-in partner's (or rider's) own account. */
export interface PartnerPenalty {
  id: number;
  penalty_number: string | null;
  reason: string;
  reason_label: string;
  description: string | null;
  amount: string;
  status: PenaltyStatus;
  source: 'auto' | 'admin';
  order_id: number | null;
  order_number: string | null;
  ride_id: number | null;
  ride_number: string | null;
  waived_reason: string | null;
  waived_at: string | null;
  /** Already taken from the wallet. */
  recovered_amount: string;
  /** Still to come off the next earnings. */
  outstanding_amount: string;
  created_at: string;
}

export interface PenaltySummary {
  applied_count: number;
  applied_amount: number;
  waived_count: number;
  waived_amount: number;
}

export interface PenaltyPage {
  penalties: PartnerPenalty[];
  summary: PenaltySummary;
  pagination: MetaPagination | null;
}

/**
 * GET /delivery-partner/penalties or /driver/penalties: the caller's own
 * penalties only (the backend scopes by the signed-in profile).
 */
export async function listPenalties(role: 'delivery_partner' | 'driver', page = 1): Promise<PenaltyPage> {
  const base = role === 'driver' ? '/driver/penalties' : '/delivery-partner/penalties';
  const payload = await request<{ penalties?: PartnerPenalty[]; summary?: PenaltySummary }>(`${base}${queryString({ page, per_page: 20 })}`);
  const data = payload?.data ?? {};
  return {
    penalties: Array.isArray(data.penalties) ? data.penalties : [],
    summary: data.summary ?? { applied_count: 0, applied_amount: 0, waived_count: 0, waived_amount: 0 },
    pagination: (payload?.meta?.pagination ?? null) as MetaPagination | null,
  };
}
