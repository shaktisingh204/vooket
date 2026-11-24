/**
 * Vendor API repository — a React Native port of vendor-web/src/repositories.
 * Endpoints follow the shared contracts (C2, C8, C9, C10) under /api/v1.
 */
import { api, apiPayload, http, list, upload } from '@/lib/api';
import type {
  Category,
  EarningRow,
  EarningsOverview,
  HoursResponse,
  HoursRow,
  MenuSection,
  PlatformCategories,
  SupportTicket,
  VendorDashboard,
  VendorOrder,
  VendorProduct,
  VendorUser,
} from '@/lib/types';
import { normalisePenalties, type PenaltiesPage, type PenaltyReason } from '@/lib/penalties';

export type LoginResult = { token: string; user: VendorUser };

export const authApi = {
  loginEmail: (email: string, password: string) =>
    api<LoginResult>('/auth/login/email', { method: 'POST', body: { email, password }, noRefresh: true }),
  /** C9: customer OTP endpoints accept role:'vendor'. Returns the OTP session token. */
  sendOtp: (phone: string, countryCode = '+91') =>
    api<{ token: string; expires_at?: string }>('/auth/otp/send', {
      method: 'POST',
      body: { phone, country_code: countryCode, purpose: 'login', role: 'vendor' },
      noRefresh: true,
    }),
  verifyOtp: (phone: string, otp: string, token: string, countryCode = '+91') =>
    api<LoginResult>('/auth/otp/verify', {
      method: 'POST',
      body: { phone, otp, token, country_code: countryCode, role: 'vendor' },
      noRefresh: true,
    }),
  me: () => api<VendorUser>('/vendor/me'),
  logout: () => http.post('/auth/logout'),
};

export const dashboardApi = {
  get: (days = 1) => api<VendorDashboard>(`/vendor/dashboard?days=${days}`),
};

export const storeApi = {
  /** C8 */
  setOpen: (isOpen: boolean) => http.patch<{ is_open: boolean }>('/vendor/status', { is_open: isOpen }),
  /** Approved weekly hours plus a change waiting for admin approval, if any. */
  getHours: async (): Promise<HoursResponse> => {
    const data = await api<HoursResponse | HoursRow[]>('/vendor/hours');
    return Array.isArray(data) ? { hours: data } : { ...data, hours: data?.hours ?? [] };
  },
  /** New hours are not applied straight away: they wait for an admin. */
  saveHours: (hours: Array<{ day: number; closed: boolean; slots: { open: string; close: string }[] }>) =>
    http.put<HoursResponse>('/vendor/hours', { hours }),
};

export type OrderListParams = { page?: number; per_page?: number; status?: string | null; search?: string | null };

export const ordersApi = {
  list: (params: OrderListParams = {}) => list<VendorOrder>('/vendor/orders', params),
  get: (id: number) => api<VendorOrder>(`/vendor/orders/${id}`),
  setStatus: (id: number, status: string, note?: string) =>
    http.put<VendorOrder>(`/vendor/orders/${id}/status`, { status, note }),
  accept: (id: number) => ordersApi.setStatus(id, 'accepted'),
  /**
   * Reject a new order, or cancel an accepted one. `reason` is shown to the
   * customer; `reason_code` (out_of_stock | store_closed | other) drives the
   * vendor penalty rules.
   */
  reject: (id: number, reason: string, reasonCode?: PenaltyReason) =>
    http.put<VendorOrder>(`/vendor/orders/${id}/status`, {
      status: 'cancelled',
      reason,
      ...(reasonCode ? { reason_code: reasonCode } : {}),
    }),
  /** C10 grocery/dark-store picking & packing. Falls back to the generic status endpoint if not deployed. */
  picking: async (id: number) => {
    try {
      return await http.post<VendorOrder>(`/vendor/orders/${id}/picking`);
    } catch (e) {
      if ((e as { status?: number }).status === 404 || (e as { status?: number }).status === 405) {
        return ordersApi.setStatus(id, 'preparing');
      }
      throw e;
    }
  },
  packing: async (id: number) => {
    try {
      return await http.post<VendorOrder>(`/vendor/orders/${id}/packing`);
    } catch (e) {
      if ((e as { status?: number }).status === 404 || (e as { status?: number }).status === 405) {
        return ordersApi.setStatus(id, 'preparing');
      }
      throw e;
    }
  },
};

/** stock: 'low' = tracked stock at/below its low-stock threshold, 'out' = sold out. */
export type ProductListParams = { page?: number; search?: string | null; per_page?: number; stock?: 'low' | 'out' | null };

export const productsApi = {
  list: (params: ProductListParams = {}) => list<VendorProduct>('/vendor/products', params),
  get: (id: number) => api<VendorProduct>(`/vendor/products/${id}`),
  create: (body: Record<string, unknown>) => http.post<VendorProduct>('/vendor/products', body),
  update: (id: number, body: Record<string, unknown>) => http.put<VendorProduct>(`/vendor/products/${id}`, body),
  /** Soft-deletes the product; customers no longer see it. */
  remove: (id: number) => http.delete(`/vendor/products/${id}`),
  /** Removes the product photo (and the stored file). */
  removeImage: (id: number) => http.delete<VendorProduct>(`/vendor/products/${id}/image`),
  /** Sets the vendor's manual switch to `available` (omitted: flip). */
  toggle: (id: number, available?: boolean) =>
    http.post<VendorProduct>(
      `/vendor/products/${id}/toggle-availability`,
      available === undefined ? undefined : { available },
    ),
  inventory: (id: number, body: { quantity: number; low_stock_threshold?: number; track_inventory?: boolean }) =>
    http.put(`/vendor/products/${id}/inventory`, body),
  categories: () => api<Category[]>('/vendor/products/categories'),
  uploadImage: (uri: string, mimeType?: string | null, fileName?: string | null) => {
    const form = new FormData();
    const name = fileName || uri.split('/').pop() || 'product.jpg';
    // React Native FormData accepts a {uri,name,type} file descriptor.
    form.append('image', { uri, name, type: mimeType || 'image/jpeg' } as unknown as Blob);
    return upload<{ image: string; url?: string }>('/vendor/products/upload-image', form);
  },
};

/** The vendor's own menu sections (vendor_categories) and platform listing. */
export const menuSectionsApi = {
  list: (trashed = false) => api<MenuSection[]>(`/vendor/categories?all=1${trashed ? '&trashed=1' : ''}`),
  create: (body: { name: string; description?: string | null; sort_order?: number }) =>
    http.post<MenuSection>('/vendor/categories', body),
  update: (id: number, body: { name?: string; description?: string | null; is_active?: boolean }) =>
    http.put<MenuSection>(`/vendor/categories/${id}`, body),
  /** `force` keeps the section's products (they move to "no section"). */
  remove: (id: number, force = false) => http.delete(`/vendor/categories/${id}${force ? '?force=1' : ''}`),
  restore: (id: number) => http.post<MenuSection>(`/vendor/categories/${id}/restore`),
  reorder: (items: { id: number; sort_order: number }[]) => http.post('/vendor/categories/reorder', { items }),
  platform: () => api<PlatformCategories>('/vendor/categories/platform'),
  syncPlatform: (categoryIds: number[]) =>
    http.post<{ selected_category_ids: number[] }>('/vendor/categories/platform', { category_ids: categoryIds }),
};

export const earningsApi = {
  overview: () => api<EarningsOverview>('/vendor/earnings'),
  /** C8 per-order earnings rows. */
  orders: (page = 1) => list<EarningRow>('/vendor/earnings/orders', { page }),
};

/** Owner only: penalties charged to the store, this month's summary and the policy rules. */
export const penaltiesApi = {
  list: async (page = 1): Promise<PenaltiesPage> => {
    const payload = await apiPayload<unknown>(`/vendor/penalties?page=${page}`);
    return normalisePenalties(payload.data, payload.meta ?? null);
  },
};

export const pushApi = {
  /** C2: register this device's Expo push token. */
  register: (token: string, platform: 'ios' | 'android' | 'web', appId: string) =>
    http.post('/push-tokens', { token, platform, provider: 'expo', app_id: appId }),
  revoke: (token: string) => http.delete('/push-tokens', { token }),
};

export const supportApi = {
  list: (page = 1) => list<SupportTicket>('/support-tickets', { page }),
  create: (body: { subject: string; description: string; ticket_type?: string; reference_type?: string; reference_id?: number }) =>
    apiPayload<SupportTicket>('/support-tickets', {
      method: 'POST',
      body: { ticket_type: 'general', priority: 'medium', ...body },
    }),
};
