export type SettlementPartyType = 'vendor' | 'driver' | 'delivery_partner';
export type SettlementCycleType = 'daily' | 'weekly';
export type SettlementStatusFilter = 'unpaid' | 'paid' | 'reversed';

/** One row of the admin settlement register (GET /admin/settlements). */
export interface AdminSettlementRow {
  id: number;
  settlement_number: string;
  party_type: SettlementPartyType;
  party: { id: number | null; name: string | null; phone: string | null };
  /** Lower-cased: processing (unpaid), paid or reversed. */
  status: string;
  is_unpaid: boolean;
  period_type: string;
  period_start: string | null;
  period_end: string | null;
  gross_earnings: string;
  total_commission: string;
  total_adjustments: string;
  total_refunds: string;
  net_payable: string;
  amount_paid: string;
  outstanding: string;
  items_count: number;
  payouts_count: number;
  paid_at: string | null;
  created_at: string | null;
}

export interface AdminSettlementItem {
  id: number;
  source_type: string;
  source_id: number;
  amount: string;
  direction: 'credit' | 'debit' | string;
  description: string | null;
  meta: Record<string, unknown> | null;
  created_at: string | null;
}

export interface AdminSettlementPayoutLink {
  id: number;
  payout_number: string;
  amount: string;
  applied: string;
  status: string;
  utr: string | null;
  processed_at: string | null;
}

export interface AdminSettlementStatusChange {
  id: number;
  from: string | null;
  to: string | null;
  reason: string | null;
  actor_id: number | null;
  created_at: string | null;
}

export interface AdminSettlementDetail extends AdminSettlementRow {
  breakdown: Record<string, unknown> | null;
  notes: string | null;
  total_incentives: string;
  total_bonuses: string;
  items: AdminSettlementItem[];
  payouts: AdminSettlementPayoutLink[];
  status_history: AdminSettlementStatusChange[];
}

export interface AdminSettlementCycle {
  cycle: SettlementCycleType;
  week_day: string;
  current_period: { type: SettlementCycleType; start: string; end: string };
  next_generation_on: string;
  week_days?: string[];
}

export interface AdminSettlementSummary {
  unpaid_count: number;
  unpaid_outstanding: string;
  unpaid_by_party: Record<SettlementPartyType, { count: number; outstanding: string }>;
  not_yet_settled: {
    driver: { amount: string; count: number } | null;
    delivery_partner: { amount: string; count: number } | null;
  };
}

export interface AdminSettlementFilters {
  page?: number;
  per_page?: number;
  status?: SettlementStatusFilter | '';
  party_type?: SettlementPartyType | '';
  from?: string;
  to?: string;
  search?: string;
}

export interface AdminSettlementList {
  data: AdminSettlementRow[];
  pagination: { current_page: number; last_page: number; per_page: number; total: number };
  summary: AdminSettlementSummary | null;
  cycle: AdminSettlementCycle | null;
}
