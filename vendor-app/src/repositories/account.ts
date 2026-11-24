/**
 * Vendor account area: profile & store editing, store location (geocoding),
 * payout bank details, settlements & payouts, and the notification inbox.
 * Owner-only endpoints (profile, settlements, payouts) answer 403 for store staff.
 */
import { api, http, list, upload } from '@/lib/api';
import type {
  AppNotification,
  BankDetailsInput,
  Payout,
  PlaceResult,
  ResolvedPlace,
  SearchPlacesResponse,
  Serviceability,
  Settlement,
  SettlementDetail,
  VendorProfileDetails,
} from '@/lib/accountTypes';

export type ImageType = 'logo' | 'cover_image';

export type ProfileUpdate = Partial<{
  business_name: string;
  owner_name: string;
  email: string;
  phone: string;
  address: string;
  latitude: number | null;
  longitude: number | null;
  gst_number: string;
  pan_number: string;
  fssai_number: string;
  logo: string | null;
  cover_image: string | null;
  /** State -> District -> Zone the store delivers from (public /geo lists). */
  state_id: number;
  district_id: number;
  zone_id: number;
}>;

export const profileApi = {
  update: (body: ProfileUpdate) => http.put<VendorProfileDetails>('/vendor/profile', body),
  /** Strictly validated payout bank details (IFSC shape, re-entered account number). */
  saveBank: (body: BankDetailsInput) => http.put<VendorProfileDetails>('/vendor/profile/bank', body),
  uploadImage: (type: ImageType, uri: string, mimeType?: string | null, fileName?: string | null) => {
    const form = new FormData();
    const name = fileName || uri.split('/').pop() || `${type}.jpg`;
    // React Native FormData accepts a {uri,name,type} file descriptor.
    form.append('image', { uri, name, type: mimeType || 'image/jpeg' } as unknown as Blob);
    form.append('type', type);
    return upload<Partial<Record<ImageType, string>>>('/vendor/profile/upload-image', form);
  },
};

export const payoutsApi = {
  settlements: (page = 1) => list<Settlement>('/vendor/settlements', { page, per_page: 20 }),
  settlement: (id: number) => api<SettlementDetail>(`/vendor/settlements/${id}`),
  payouts: (page = 1) => list<Payout>('/vendor/payouts', { page, per_page: 20 }),
  request: (amount: number, idempotencyKey: string) =>
    http.post<Payout>('/vendor/payouts', { amount, idempotency_key: idempotencyKey }),
};

export const notificationsApi = {
  list: (page = 1) => list<AppNotification>('/notifications', { page, per_page: 20 }),
  unreadCount: async (): Promise<number> => {
    const res = await api<{ count?: number }>('/notifications/unread-count');
    return Number(res?.count ?? 0);
  },
  markRead: (id: number) => http.post<AppNotification>(`/notifications/${id}/read`),
  markAllRead: () => http.post('/notifications/read-all'),
};

export const geoApi = {
  search: (q: string) => api<SearchPlacesResponse>(`/geocode/search?${new URLSearchParams({ q }).toString()}`),
  details: (placeId: string) => api<PlaceResult>(`/geocode/details?${new URLSearchParams({ place_id: placeId }).toString()}`),
  reverse: (lat: number, lng: number) =>
    api<ResolvedPlace>(`/geocode/reverse?${new URLSearchParams({ lat: String(lat), lng: String(lng) }).toString()}`),
  serviceability: (lat: number, lng: number, service: 'food' | 'grocery') =>
    api<Serviceability>(
      `/serviceability?${new URLSearchParams({ latitude: String(lat), longitude: String(lng), service }).toString()}`,
    ),
};
