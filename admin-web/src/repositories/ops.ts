import { api, apiClient, apiPayload } from '@/lib/api';
import type { Paginated } from '@/typings/api';
import type {
  AdminAuditLog,
  AdminLiveSnapshot,
  AdminPayment,
  AdminRefundRow,
  AdminRide,
  AdminRideDetail,
  AdminSosIncident,
} from '@/typings/ops';

type Params = Record<string, string | number | null | undefined>;

type PaginationMeta = { current_page: number; last_page: number; per_page: number; total: number };

function qs(params: Params): string {
  const query = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v !== null && v !== undefined && v !== '') query.set(k, String(v));
  });
  const s = query.toString();
  return s ? `?${s}` : '';
}

/**
 * Normalises both response shapes used by the backend: a plain array with
 * meta.pagination, or a Laravel paginator object in `data`.
 */
async function list<T>(path: string, params: Params): Promise<Paginated<T>> {
  const payload = await apiPayload<T[] | (PaginationMeta & { data: T[] })>(`${path}${qs(params)}`);
  const raw = payload.data;
  const paginator = !Array.isArray(raw) && raw && Array.isArray(raw.data) ? raw : null;
  const items: T[] = paginator ? paginator.data : Array.isArray(raw) ? raw : [];
  const meta = (payload.meta?.pagination ?? {}) as Partial<PaginationMeta>;
  return {
    data: items,
    current_page: meta.current_page ?? paginator?.current_page ?? 1,
    last_page: meta.last_page ?? paginator?.last_page ?? 1,
    per_page: meta.per_page ?? paginator?.per_page ?? items.length,
    total: meta.total ?? paginator?.total ?? items.length,
    meta: payload.meta && typeof payload.meta === 'object' && !Array.isArray(payload.meta) ? payload.meta : undefined,
  };
}

export const ridesAdminApi = {
  list: (
    params: {
      page?: number;
      status?: string | null;
      search?: string | null;
      per_page?: number;
      driver_id?: number | null;
      user_id?: number | null;
    } = {},
  ) => list<AdminRide>('/admin/rides', params),
  get: (id: number) => api<AdminRideDetail>(`/admin/rides/${id}`),
  cancel: (id: number, reason: string, refund = false) =>
    apiClient.post<AdminRideDetail>(`/admin/rides/${id}/cancel`, refund ? { reason, refund: true } : { reason }),
  /** Refund a completed/cancelled ride; the key makes a retried submit return the same refund. */
  refund: (id: number, body: { amount: number; reason: string; destination?: string }, idempotencyKey: string) =>
    apiClient.post<{ refund: { id: number; refund_number: string; amount: string; status: string; destination: string | null }; ride: AdminRideDetail | null }>(
      `/admin/rides/${id}/refund`,
      body,
      { 'Idempotency-Key': idempotencyKey },
    ),
};

export const paymentsAdminApi = {
  list: (
    params: {
      page?: number;
      status?: string | null;
      search?: string | null;
      service?: string | null;
      method?: string | null;
      gateway?: string | null;
      source?: string | null;
      from?: string | null;
      to?: string | null;
    } = {}
  ) => list<AdminPayment>('/admin/payments', params),
};

export const refundsQueueApi = {
  list: (params: { page?: number; status?: string | null } = {}) => list<AdminRefundRow>('/admin/refunds', params),
  approve: (id: number) => apiClient.post(`/admin/refunds/${id}/approve`),
  process: (id: number) => apiClient.post(`/admin/refunds/${id}/process`),
  reject: (id: number, reason?: string) => apiClient.post(`/admin/refunds/${id}/reject`, reason ? { reason } : {}),
};

export const sosAdminApi = {
  list: (params: { page?: number; status?: string | null } = {}) => list<AdminSosIncident>('/admin/sos-incidents', params),
  update: (id: number, status: 'acknowledged' | 'resolved', adminNotes?: string) =>
    apiClient.put<AdminSosIncident>(`/admin/sos-incidents/${id}`, { status, admin_notes: adminNotes ?? null }),
};

export const auditLogsApi = {
  list: (params: { page?: number; search?: string | null; level?: string | null } = {}) =>
    list<AdminAuditLog>('/admin/audit-logs', params),
};

export const liveOpsApi = {
  snapshot: () => api<AdminLiveSnapshot>('/admin/dashboard/live'),
};

/**
 * Admin order interventions. Unassign / cancel are delivered by the Wave 2
 * order-state work; until those routes exist the backend answers 404 and the
 * UI shows a "not available" toast instead of failing silently.
 */
export const orderOpsApi = {
  // Admin cancel goes through the status endpoint, which applies admin-only
  // transitions (PARTNER_ASSIGNED / PICKED_UP) and releases the partner.
  cancel: (id: number, reason: string) =>
    apiClient.put(`/admin/orders/${id}/status`, { status: 'cancelled', note: reason.slice(0, 255) }),
  unassign: (id: number, reason?: string) =>
    apiClient.post(`/admin/orders/${id}/unassign-partner`, reason ? { note: reason.slice(0, 255) } : {}),
  reassign: (id: number, partnerId: number, note?: string) =>
    apiClient.post(`/admin/orders/${id}/reassign-partner`, { partner_id: partnerId, ...(note ? { note: note.slice(0, 255) } : {}) }),
  adjustItems: (
    id: number,
    body: {
      items: { order_item_id: number; quantity: number }[];
      reason: string;
      /** out_of_stock / item_unavailable also charge the store's out-of-stock penalty. */
      reason_code?: 'out_of_stock' | 'item_unavailable' | 'missing' | 'damaged' | 'quality' | 'other';
      notes?: string;
      destination?: 'wallet' | 'original_payment';
    }
  ) =>
    apiClient.post<{ refund_amount: number | string; penalty?: { id: number; amount: number | string } | null }>(
      `/admin/orders/${id}/adjust-items`,
      body,
    ),
};
