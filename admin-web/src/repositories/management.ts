/**
 * Admin management endpoints: people detail pages, outlet create/edit, dark
 * stores (C10) and tax rules. Kept apart from
 * `admin.ts` so parallel work on the main repository stays conflict-free.
 */
import { api, apiClient, apiPayload } from '@/lib/api';
import type {
  AdminDeliveryPartnerDetail,
  AdminDriverDetail,
  AdminRestaurant,
  AdminStore,
  AdminUser,
} from '@/typings/models';
import type { Paginated } from '@/typings/api';

export interface MoneySummary {
  [key: string]: number | string | null | undefined;
}

export interface UserHistoryOrder {
  id: number;
  order_number: string;
  order_type?: string | null;
  status: string;
  payment_status?: string | null;
  total_amount: string | number;
  delivery_fee?: string | number | null;
  created_at: string;
}

export interface UserHistoryRide {
  id: number;
  ride_number: string;
  status: string;
  pickup_address?: string | null;
  destination_address?: string | null;
  distance_km?: string | number | null;
  estimated_fare?: string | number | null;
  final_fare?: string | number | null;
  created_at: string;
}

export interface AdminUserDetail extends AdminUser {
  addresses?: Array<{ id: number; label?: string | null; address_line_1?: string | null; city?: string | null }>;
  recent_orders?: UserHistoryOrder[];
  recent_rides?: UserHistoryRide[];
  summary?: {
    orders_count: number;
    delivered_orders: number;
    cancelled_orders: number;
    total_spent: number;
    rides_count: number;
    completed_rides: number;
    ride_spend: number;
    wallet_balance: number;
  };
}

export interface DriverFullDetail extends AdminDriverDetail {
  recent_rides?: UserHistoryRide[];
  earnings_summary?: {
    total_earnings: number;
    pending_earnings: number;
    paid_earnings: number;
    commission_paid: number;
    last_7_days: number;
    completed_rides: number;
    cancelled_rides: number;
  };
}

export interface PartnerFullDetail extends AdminDeliveryPartnerDetail {
  recent_deliveries?: UserHistoryOrder[];
  earnings_summary?: {
    total_earnings: number;
    pending_earnings: number;
    paid_earnings: number;
    last_7_days: number;
    delivered_orders: number;
    total_orders: number;
  };
}

export interface OutletPayload {
  name?: string;
  description?: string | null;
  address?: string | null;
  latitude?: number | null;
  longitude?: number | null;
  phone?: string | null;
  opens_at?: string | null;
  closes_at?: string | null;
  is_open?: boolean;
  is_featured?: boolean;
  min_order_amount?: number | null;
  delivery_fee?: number | null;
  cuisine_type?: string | null;
  avg_prep_time_min?: number | null;
  /** Restaurant only: 14-digit FSSAI licence shown on the customer restaurant page. */
  fssai_license_number?: string | null;
  store_type?: string | null;
  /** State -> District -> Zone of the outlet; the levels must agree. */
  state_id?: number | null;
  district_id?: number | null;
  zone_id?: number | null;
  vendor_id?: number | null;
  vendor?: {
    business_name: string;
    owner_name: string;
    email: string;
    phone: string;
    password: string;
    commission_rate?: number | null;
  };
}

export interface DarkStore {
  id: number;
  name: string;
  phone?: string | null;
  email?: string | null;
  manager_name?: string | null;
  address?: string | null;
  latitude?: number | string | null;
  longitude?: number | string | null;
  zone?: { id: number; name: string } | null;
  state_id?: number | null;
  district_id?: number | null;
  state?: { id: number; name: string } | null;
  district?: { id: number; name: string } | null;
  status?: string;
  is_active?: boolean;
  is_dark_store?: boolean;
  commission_rate?: string | number | null;
  store?: {
    id: number;
    name: string;
    is_open: boolean;
    opens_at?: string | null;
    closes_at?: string | null;
    hours?: WeeklyHoursRow[] | null;
  } | null;
  staff_count?: number;
  active_orders_count?: number;
  staff?: DarkStoreStaff[] | null;
  created_at?: string;
}

export interface DarkStoreStaff {
  id: number;
  name: string;
  email?: string | null;
  phone?: string | null;
  is_active?: boolean;
}

/** One opening window of a day ("HH:MM"); closing before opening runs past midnight. */
export interface WeeklyHoursSlot {
  open: string;
  close: string;
}

/**
 * One weekday of an outlet's schedule; day 0 is Sunday. A day has up to
 * three `slots` (split shifts); `open` / `close` mirror the first slot.
 */
export interface WeeklyHoursRow {
  day: number;
  open: string | null;
  close: string | null;
  closed: boolean;
  slots?: WeeklyHoursSlot[];
}

export interface DarkStorePayload {
  name: string;
  phone: string;
  email?: string | null;
  manager_name?: string | null;
  address: string;
  latitude: number;
  longitude: number;
  zone_id?: number | null;
  commission_rate?: number;
  is_open?: boolean;
  is_active?: boolean;
  opens_at?: string | null;
  closes_at?: string | null;
  hours?: WeeklyHoursRow[];
  min_order_amount?: number;
  delivery_fee?: number;
}

export interface TaxRule {
  id: number;
  name: string;
  service: 'food' | 'grocery' | 'ride' | 'all';
  type: 'percentage' | 'fixed';
  rate: string | number;
  country_code?: string;
  is_active: boolean;
}

type PageMeta = { current_page: number; last_page: number; per_page: number; total: number };

/** Normalise either `meta.pagination` or a raw Laravel paginator into Paginated<T>. */
async function paginated<T>(path: string): Promise<Paginated<T>> {
  const payload = await apiPayload<unknown>(path);
  const raw = payload.data as unknown;
  const paginator =
    raw && typeof raw === 'object' && !Array.isArray(raw) && Array.isArray((raw as { data?: unknown }).data)
      ? (raw as PageMeta & { data: T[] })
      : null;
  const items: T[] = paginator ? paginator.data : Array.isArray(raw) ? (raw as T[]) : [];
  const meta = ((payload.meta as { pagination?: Partial<PageMeta> } | undefined)?.pagination ?? {}) as Partial<PageMeta>;
  return {
    data: items,
    current_page: meta.current_page ?? paginator?.current_page ?? 1,
    last_page: meta.last_page ?? paginator?.last_page ?? 1,
    per_page: meta.per_page ?? paginator?.per_page ?? items.length,
    total: meta.total ?? paginator?.total ?? items.length,
  };
}

function qs(params: Record<string, string | number | null | undefined>): string {
  const query = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => {
    if (value !== null && value !== undefined && value !== '') query.set(key, String(value));
  });
  const out = query.toString();
  return out ? `?${out}` : '';
}

export const peopleApi = {
  user: (id: number) => api<AdminUserDetail>(`/admin/users/${id}`),
  driver: (id: number) => api<DriverFullDetail>(`/admin/drivers/${id}`),
  deliveryPartner: (id: number) => api<PartnerFullDetail>(`/admin/delivery-partners/${id}`),
  ban: (id: number, ban_reason?: string) =>
    apiClient.put<AdminUser>(`/admin/users/${id}/status`, { action: 'ban', ban_reason: ban_reason || undefined }),
};

export const outletsApi = {
  createRestaurant: (body: OutletPayload) => apiClient.post<AdminRestaurant>('/admin/restaurants', body),
  updateRestaurant: (id: number, body: OutletPayload) => apiClient.put<AdminRestaurant>(`/admin/restaurants/${id}`, body),
  createStore: (body: OutletPayload) => apiClient.post<AdminStore>('/admin/stores', body),
  updateStore: (id: number, body: OutletPayload) => apiClient.put<AdminStore>(`/admin/stores/${id}`, body),
};

export const darkStoresApi = {
  list: (page = 1, geography: { state_id?: number | null; district_id?: number | null; zone_id?: number | null } = {}) =>
    paginated<DarkStore>(`/admin/dark-stores${qs({ page, ...geography })}`),
  get: (id: number) => api<DarkStore>(`/admin/dark-stores/${id}`),
  create: (body: DarkStorePayload) => apiClient.post<DarkStore>('/admin/dark-stores', body),
  update: (id: number, body: Partial<DarkStorePayload>) => apiClient.put<DarkStore>(`/admin/dark-stores/${id}`, body),
  remove: (id: number) => apiClient.delete(`/admin/dark-stores/${id}`),
  staff: async (id: number) => {
    const data = await api<DarkStoreStaff[] | { data: DarkStoreStaff[] }>(`/admin/dark-stores/${id}/staff`);
    return Array.isArray(data) ? data : (data?.data ?? []);
  },
  addStaff: (id: number, body: { name: string; phone: string; email: string; password?: string }) =>
    apiClient.post<DarkStoreStaff>(`/admin/dark-stores/${id}/staff`, body),
  removeStaff: (id: number, userId: number) => apiClient.delete(`/admin/dark-stores/${id}/staff/${userId}`),
};

export const taxRulesApi = {
  list: () => api<TaxRule[]>('/admin/tax-rules'),
  create: (body: Partial<TaxRule>) => apiClient.post<TaxRule>('/admin/tax-rules', body),
  update: (id: number, body: Partial<TaxRule>) => apiClient.put<TaxRule>(`/admin/tax-rules/${id}`, body),
  remove: (id: number) => apiClient.delete(`/admin/tax-rules/${id}`),
};
