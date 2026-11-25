import { api, apiList, queryString, type LocalFile } from './client';
import { buildDocumentsForm } from './auth';
import type {
  Availability,
  Driver,
  DriverRank,
  EarningPeriod,
  EarningsSummary,
  DocumentList,
  Paginated,
  Payout,
  SettlementRecord,
  PaymentCheckoutPayload,
  TopupMethod,
  Ride,
  RideCashResponse,
  RideEarningRow,
  RideRequest,
  RideSettleResponse,
  VehicleType,
  WalletSummary,
  WalletTopupVerifyResult,
  WalletTransactionEntry,
  Zone,
  ZoneClosureStatus,
} from './types';

export const driverApi = {
  profile: () => api<Driver>('/driver/profile'),
  /** An admin pause of Ride in the driver's zone. */
  zoneClosure: () => api<ZoneClosureStatus>('/driver/zone-closure'),
  /** Own rider rank: tier, stats, benefits, progress to the next tier and the rank chart. */
  rank: () => api<DriverRank>('/driver/rank'),
  update: (body: Record<string, unknown>) => api<Driver>('/driver/profile', { method: 'PUT', body }),
  updateBank: (body: Record<string, unknown>) => api<Driver>('/driver/bank-details', { method: 'POST', body }),
  uploadDocuments: (documents: { type: string; file: LocalFile }[]) =>
    api<unknown>('/driver/documents', { method: 'POST', body: buildDocumentsForm(documents) }),
  toggleAvailability: () => api<Availability>('/driver/availability', { method: 'POST' }),
  /** Idempotent: sets the state instead of flipping it (safe to repeat). */
  setAvailability: (online: boolean) => api<Availability>('/driver/availability', { method: 'POST', body: { online } }),
  updateLocation: (body: { latitude: number; longitude: number; heading?: number; speed?: number; accuracy?: number }) =>
    api<null>('/driver/location', { method: 'POST', body }),
  incomingRequests: () => api<RideRequest[]>('/driver/incoming-requests'),
  acceptRequest: (id: number) => api<Ride>(`/driver/requests/${id}/accept`, { method: 'POST' }),
  rejectRequest: (id: number) => api<null>(`/driver/requests/${id}/reject`, { method: 'POST' }),
  activeTrip: () => api<Ride | null>('/driver/trips/active'),
  updateTripStatus: (rideId: number, status: 'arriving' | 'arrived' | 'in_progress' | 'completed') =>
    api<Ride>(`/driver/trips/${rideId}/status`, { method: 'POST', body: { status } }),
  verifyOtp: (rideId: number, otp: string) =>
    api<Ride>(`/driver/rides/${rideId}/verify-customer-otp`, { method: 'POST', body: { otp } }),
  cashCollect: (rideId: number) =>
    api<RideCashResponse>(`/driver/rides/${rideId}/cash-collect`, { method: 'POST', body: { method: 'cash' } }),
  settleCash: (rideId: number) => api<RideSettleResponse>(`/driver/rides/${rideId}/cash-settle`, { method: 'POST' }),
  earnings: () => api<EarningsSummary>('/driver/earnings'),
  /** C9 per-ride earnings. */
  rideEarnings: (page = 1, period: EarningPeriod = 'all') =>
    apiList<RideEarningRow>(`/driver/earnings/rides${queryString({ page, period })}`),
  withdrawals: (params: { page?: number; per_page?: number } = {}) =>
    api<Paginated<Payout>>(`/driver/withdrawals${queryString(params)}`),
  requestWithdrawal: (amount: number) => api<Payout>('/driver/withdrawals', { method: 'POST', body: { amount } }),
  /** Settlement records, one per payout marked paid, newest first. */
  settlements: (params: { page?: number; per_page?: number } = {}) =>
    apiList<SettlementRecord>(`/driver/settlements${queryString(params)}`),
  wallet: () => api<WalletSummary>('/driver/wallet'),
  walletTransactions: (params: { page?: number; per_page?: number } = {}) =>
    api<Paginated<WalletTransactionEntry>>(`/driver/wallet/transactions${queryString(params)}`),
  /** Uploaded KYC documents with their review status. */
  documents: () => api<DocumentList>('/driver/documents'),
  /** Starts a wallet top-up (Razorpay order, or a mock intent when no gateway is configured). */
  walletTopup: (amount: number, paymentMethod: TopupMethod, idempotencyKey: string) =>
    api<PaymentCheckoutPayload>('/driver/wallet/topup', {
      method: 'POST',
      body: { amount, payment_method: paymentMethod, idempotency_key: idempotencyKey },
    }),
  /** Server-side signature check; the wallet is credited only after this succeeds. */
  verifyWalletTopup: (body: { payment_number: string; provider_order_id: string; provider_payment_id: string; signature: string }) =>
    api<WalletTopupVerifyResult>('/driver/wallet/verify-topup', { method: 'POST', body }),
};

export const catalogApi = {
  vehicleTypes: () => api<VehicleType[]>('/vehicle-types'),
  zones: () => api<Zone[]>('/zones'),
};
