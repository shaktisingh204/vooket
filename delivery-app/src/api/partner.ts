import { api, apiList, appendFile, queryString, type LocalFile } from './client';
import { buildDocumentsForm } from './auth';
import type {
  ActiveBatchJob,
  Availability,
  CashConfirmResponse,
  DeliveryOrder,
  DeliveryPartner,
  DeliveryPartnerEarnings,
  DispatchLog,
  EarningPeriod,
  DocumentList,
  Paginated,
  PartnerRank,
  Payout,
  SettlementRecord,
  PaymentCheckoutPayload,
  TopupMethod,
  WalletSummary,
  WalletTopupVerifyResult,
  WalletTransactionEntry,
  ZoneClosureStatus,
} from './types';

export const partnerApi = {
  profile: () => api<DeliveryPartner>('/delivery-partner/profile'),
  /** Own rank: tier, stats, benefits, progress to the next tier and the rank chart. */
  rank: () => api<PartnerRank>('/delivery-partner/rank'),
  /** An admin pause of a vertical the partner delivers for, in their zone. */
  zoneClosure: () => api<ZoneClosureStatus>('/delivery-partner/zone-closure'),
  update: (body: Record<string, unknown>) => api<DeliveryPartner>('/delivery-partner/profile', { method: 'PUT', body }),
  updateBank: (body: Record<string, unknown>) =>
    api<DeliveryPartner>('/delivery-partner/bank-details', { method: 'POST', body }),
  uploadDocuments: (documents: { type: string; file: LocalFile }[]) =>
    api<unknown>('/delivery-partner/documents', { method: 'POST', body: buildDocumentsForm(documents) }),
  toggleAvailability: () => api<Availability>('/delivery-partner/availability', { method: 'POST' }),
  /** Idempotent: sets the state instead of flipping it (safe to repeat). */
  setAvailability: (online: boolean) => api<Availability>('/delivery-partner/availability', { method: 'POST', body: { online } }),
  updateLocation: (body: { latitude: number; longitude: number; heading?: number; speed?: number; accuracy?: number }) =>
    api<null>('/delivery-partner/location', { method: 'POST', body }),
  incomingOrders: () => api<DispatchLog[]>('/delivery-partner/incoming-orders'),
  activeJob: () => api<DeliveryOrder | ActiveBatchJob | null>('/delivery-partner/active-job'),
  acceptOrder: (dispatchLogId: number) =>
    api<DispatchLog>(`/delivery-partner/orders/${dispatchLogId}/accept`, { method: 'POST' }),
  rejectOrder: (dispatchLogId: number) =>
    api<null>(`/delivery-partner/orders/${dispatchLogId}/reject`, { method: 'POST' }),
  updateOrderStatus: (orderId: number, status: 'picked_up' | 'out_for_delivery' | 'arrived' | 'delivered') =>
    api<DeliveryOrder>(`/delivery-partner/orders/${orderId}/status`, { method: 'POST', body: { status } }),
  confirmPayment: (orderId: number) =>
    api<CashConfirmResponse>(`/delivery-partner/orders/${orderId}/confirm-payment`, {
      method: 'POST',
      body: { method: 'cash' },
    }),
  settleCash: (orderId: number) =>
    api<CashConfirmResponse & { settled: boolean }>(`/delivery-partner/orders/${orderId}/settle-cash`, {
      method: 'POST',
    }),
  requestDeliveryOtp: (orderId: number) =>
    api<{ active: boolean; expires_at: string; resend_count: number; max_resend_attempts: number }>(
      `/delivery-partner/orders/${orderId}/delivery-otp`,
      { method: 'POST' },
    ),
  verifyDeliveryOtp: (orderId: number, otp: string) =>
    api<DeliveryOrder>(`/delivery-partner/orders/${orderId}/verify-delivery-otp`, { method: 'POST', body: { otp } }),
  uploadProof: (orderId: number, proof: LocalFile, notes?: string) => {
    const form = new FormData();
    appendFile(form, 'proof_image', proof);
    if (notes) form.append('notes', notes);
    return api<{ proof_path: string }>(`/delivery-partner/orders/${orderId}/proof`, { method: 'POST', body: form });
  },
  earnings: (params?: { period?: EarningPeriod; page?: number; per_page?: number }) =>
    api<DeliveryPartnerEarnings>(`/delivery-partner/earnings${queryString(params)}`),
  withdrawals: (params: { page?: number; per_page?: number } = {}) =>
    api<Paginated<Payout>>(`/delivery-partner/withdrawals${queryString(params)}`),
  requestWithdrawal: (amount: number) => api<Payout>('/delivery-partner/withdrawals', { method: 'POST', body: { amount } }),
  /** Settlement records, one per payout marked paid, newest first. */
  settlements: (params: { page?: number; per_page?: number } = {}) =>
    apiList<SettlementRecord>(`/delivery-partner/settlements${queryString(params)}`),
  wallet: () => api<WalletSummary>('/delivery-partner/wallet'),
  walletTransactions: (params: { page?: number; per_page?: number } = {}) =>
    api<Paginated<WalletTransactionEntry>>(`/delivery-partner/wallet/transactions${queryString(params)}`),
  /** Uploaded KYC documents with their review status. */
  documents: () => api<DocumentList>('/delivery-partner/documents'),
  /** Starts a wallet top-up (Razorpay order, or a mock intent when no gateway is configured). */
  walletTopup: (amount: number, paymentMethod: TopupMethod, idempotencyKey: string) =>
    api<PaymentCheckoutPayload>('/delivery-partner/wallet/topup', {
      method: 'POST',
      body: { amount, payment_method: paymentMethod, idempotency_key: idempotencyKey },
    }),
  /** Server-side signature check; the wallet is credited only after this succeeds. */
  verifyWalletTopup: (body: { payment_number: string; provider_order_id: string; provider_payment_id: string; signature: string }) =>
    api<WalletTopupVerifyResult>('/delivery-partner/wallet/verify-topup', { method: 'POST', body }),
};
