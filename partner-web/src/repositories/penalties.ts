import { apiPayload } from '@/lib/api';
import type { PartnerRole } from '@/typings/models';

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
  order_number: string | null;
  ride_number: string | null;
  waived_reason: string | null;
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
  current_page: number;
  last_page: number;
  total: number;
}

/** The caller's own penalties (GET /delivery-partner/penalties or /driver/penalties). */
export const penaltiesApi = {
  list: async (role: PartnerRole, page = 1): Promise<PenaltyPage> => {
    const base = role === 'driver' ? '/driver/penalties' : '/delivery-partner/penalties';
    const payload = await apiPayload<{ penalties?: PartnerPenalty[]; summary?: PenaltySummary }>(`${base}?page=${page}&per_page=15`);
    const data = payload.data ?? {};
    const p = (payload.meta?.pagination ?? {}) as { current_page?: number; last_page?: number; total?: number };
    const rows = Array.isArray(data.penalties) ? data.penalties : [];
    return {
      penalties: rows,
      summary: data.summary ?? { applied_count: 0, applied_amount: 0, waived_count: 0, waived_amount: 0 },
      current_page: p.current_page ?? page,
      last_page: p.last_page ?? 1,
      total: p.total ?? rows.length,
    };
  },
};
