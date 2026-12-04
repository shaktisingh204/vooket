/**
 * R4 vendor-onboarding fee: the one-time listing fee a vendor commits to at
 * onboarding. Two paths:
 *  - prepay: pay the full amount once (Razorpay in prod, 'mock' in dev)
 *  - emi:    split across N months, deducted from each payout as it settles
 *
 * The server owns the state machine; this repository is a thin wrapper around
 * the four read/write endpoints the vendor app talks to.
 */
import { api } from '@/lib/api';

export type FeeStatus = 'pending' | 'prepaid' | 'emi_active' | 'completed';
export type FeeMode = 'prepay' | 'emi' | null;

export interface OnboardingFeeSnapshot {
  status: FeeStatus;
  mode: FeeMode;
  total: number;
  paid: number;
  outstanding: number;
  emi_months: number | null;
  emi_per_installment: number | null;
  emi_installments_paid: number;
  chosen_at: string | null;
  completed_at: string | null;
  available_emi_months: number[];
}

export interface FeeInvoice {
  id: number;
  kind: 'prepay' | 'emi';
  installment_number: number | null;
  amount: number;
  status: 'pending' | 'paid' | 'failed' | 'waived';
  source: string | null;
  paid_at: string | null;
  created_at: string;
}

export interface OnboardingFeeResponse {
  fee: OnboardingFeeSnapshot;
  invoices: FeeInvoice[];
}

export const onboardingFeeApi = {
  get: () => api<OnboardingFeeResponse>('/vendor/onboarding-fee'),

  choosePrepay: () =>
    api<{ fee: OnboardingFeeSnapshot; prepay_invoice_id: number }>('/vendor/onboarding-fee/choose', {
      method: 'POST',
      body: { mode: 'prepay' },
    }),

  chooseEmi: (months: number) =>
    api<{ fee: OnboardingFeeSnapshot; schedule: { months: number; per_installment: number; total: number } }>(
      '/vendor/onboarding-fee/choose',
      { method: 'POST', body: { mode: 'emi', emi_months: months } },
    ),

  markPaid: (paymentId?: string) =>
    api<{ fee: OnboardingFeeSnapshot; invoice_id: number }>('/vendor/onboarding-fee/mark-paid', {
      method: 'POST',
      body: paymentId ? { payment_id: paymentId } : {},
    }),
};
