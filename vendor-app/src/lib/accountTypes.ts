/**
 * Types for the vendor app's account area: business profile, store location,
 * payout bank details, settlements/payouts and the notification inbox.
 */
import type { VendorChangeRequestSummary, VendorProfile } from './types';

/** The owner's full vendor row as returned by /vendor/me and /vendor/profile (sensitive fields revealed). */
export interface VendorProfileDetails extends VendorProfile {
  cover_image?: string | null;
  latitude?: string | number | null;
  longitude?: string | number | null;
  zone_id?: number | null;
  state_id?: number | null;
  district_id?: number | null;
  gst_number?: string | null;
  pan_number?: string | null;
  fssai_number?: string | null;
  bank_account_name?: string | null;
  bank_account_number?: string | null;
  bank_ifsc?: string | null;
  bank_name?: string | null;
  /** A changed payout account waiting for admin approval (account number masked). */
  pending_bank_change?: VendorChangeRequestSummary | null;
  last_rejected_bank_change?: VendorChangeRequestSummary | null;
}

export interface BankDetailsInput {
  bank_account_name: string;
  bank_account_number: string;
  bank_account_number_confirmation: string;
  bank_ifsc: string;
  bank_name: string;
}

export interface Settlement {
  id: number;
  settlement_number: string;
  party_type: string;
  gross_earnings: string;
  total_commission: string;
  total_incentives?: string | null;
  total_bonuses?: string | null;
  total_adjustments?: string | null;
  total_refunds?: string | null;
  net_payable: string;
  status: string;
  period_start: string;
  period_end: string;
  period_type: string;
  approved_at?: string | null;
  paid_at?: string | null;
  payout_id?: number | null;
  notes?: string | null;
  /** Paid so far through linked payouts, and what is still owed. */
  amount_paid?: string | number | null;
  outstanding?: string | number | null;
  settlement_items_count?: number;
  /** Payouts that paid (part of) this settlement. */
  payouts?: SettlementPayout[];
  created_at?: string;
}

export interface SettlementPayout {
  id: number;
  payout_number: string;
  amount: string;
  status: string;
  utr?: string | null;
  processed_at?: string | null;
}

export interface SettlementItem {
  id: number;
  source_type: string;
  source_id: number | null;
  amount: string;
  direction: 'credit' | 'debit' | string;
  description?: string | null;
  created_at?: string;
}

export interface SettlementDetail extends Settlement {
  settlement_items?: SettlementItem[];
  payout?: Pick<Payout, 'id' | 'payout_number' | 'amount' | 'status' | 'mode' | 'provider_reference' | 'utr' | 'processed_at' | 'created_at'> | null;
}

export interface Payout {
  id: number;
  payout_number: string;
  party_type?: string;
  amount: string;
  currency?: string;
  bank_account_name?: string | null;
  bank_account_number?: string | null;
  bank_ifsc?: string | null;
  bank_name?: string | null;
  status: string;
  mode?: string | null;
  /** Bank / gateway reference (UTR) recorded when the transfer was made. */
  provider_reference?: string | null;
  utr?: string | null;
  failure_reason?: string | null;
  admin_remark?: string | null;
  processed_at?: string | null;
  meta?: Record<string, unknown> | null;
  /** Settlements this payout paid. */
  linked_settlements?: Pick<Settlement, 'id' | 'settlement_number' | 'period_start' | 'period_end' | 'net_payable' | 'amount_paid' | 'status'>[];
  created_at: string;
}

export interface AppNotification {
  id: number;
  title: string;
  body: string;
  type?: string | null;
  reference_type?: string | null;
  reference_id?: number | null;
  data?: Record<string, unknown> | null;
  is_read: boolean;
  read_at?: string | null;
  created_at: string;
}

export interface PlaceResult {
  id: string;
  place_id?: string | null;
  main: string;
  text: string;
  secondary: string | null;
  formatted_address?: string | null;
  address?: string | null;
  latitude: number | null;
  longitude: number | null;
}

export interface SearchPlacesResponse {
  results: PlaceResult[];
  provider?: string | null;
  fallback?: boolean;
}

export interface ResolvedPlace {
  latitude: number;
  longitude: number;
  address?: string | null;
  formatted_address?: string | null;
}

export interface Serviceability {
  serviceable: boolean;
  zone: { id: number; name: string } | null;
  service: string;
  reason: string | null;
}
