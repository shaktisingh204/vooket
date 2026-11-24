import { apiClient, apiPayload } from '@/lib/api';

/**
 * Vendor changes waiting for admin approval (backend: vendor_change_requests).
 *
 * - opening_hours: new weekly hours (up to three time slots a day, or a
 *   holiday). Customers keep seeing the approved hours until approval.
 * - bank_details: a changed payout bank account. Payouts keep going to the
 *   approved account until approval. The first account a vendor adds is
 *   saved without a request.
 *
 * Permissions: vendors.view to read, vendors.approve to approve or reject.
 */
export type VendorChangeType = 'opening_hours' | 'bank_details';
export type VendorChangeStatus = 'pending' | 'approved' | 'rejected' | 'superseded' | 'cancelled';

export interface ChangeTimeSlot {
  open: string;
  close: string;
}

export interface ChangeDayHours {
  day: number;
  open: string | null;
  close: string | null;
  closed: boolean;
  slots?: ChangeTimeSlot[];
}

export interface BankValues {
  bank_account_name: string | null;
  bank_account_number: string | null;
  bank_ifsc: string | null;
  bank_name: string | null;
}

export interface VendorChangeRequest {
  id: number;
  vendor_id: number;
  vendor: { id: number; business_name: string; vendor_type?: string | null } | null;
  type: VendorChangeType;
  type_label?: string;
  status: VendorChangeStatus;
  requested: { hours?: ChangeDayHours[] } & Partial<BankValues>;
  previous: { hours?: ChangeDayHours[] } & Partial<BankValues>;
  requested_by: { id: number; name: string } | null;
  reviewed_by: { id: number; name: string } | null;
  reviewed_at: string | null;
  review_note: string | null;
  created_at: string | null;
}

export interface VendorChangeFilters {
  page?: number;
  per_page?: number;
  status?: VendorChangeStatus | 'all';
  type?: VendorChangeType | '';
  vendor_id?: number | null;
}

export interface VendorChangeList {
  data: VendorChangeRequest[];
  current_page: number;
  last_page: number;
  total: number;
  pending_count: number;
}

export const CHANGE_TYPE_LABELS: Record<VendorChangeType, string> = {
  opening_hours: 'Opening hours',
  bank_details: 'Bank account',
};

export const CHANGE_STATUS_LABELS: Record<VendorChangeStatus, string> = {
  pending: 'Pending',
  approved: 'Approved',
  rejected: 'Rejected',
  superseded: 'Replaced',
  cancelled: 'Withdrawn',
};

function query(filters: VendorChangeFilters): string {
  const q = new URLSearchParams();
  if (filters.page) q.set('page', String(filters.page));
  if (filters.per_page) q.set('per_page', String(filters.per_page));
  if (filters.status) q.set('status', filters.status);
  if (filters.type) q.set('type', filters.type);
  if (filters.vendor_id) q.set('vendor_id', String(filters.vendor_id));
  const qs = q.toString();
  return qs ? `?${qs}` : '';
}

type Pagination = { current_page: number; last_page: number; total: number };

export const vendorChangesApi = {
  list: async (filters: VendorChangeFilters = {}): Promise<VendorChangeList> => {
    const payload = await apiPayload<VendorChangeRequest[]>(`/admin/vendor-change-requests${query(filters)}`);
    const rows = Array.isArray(payload.data) ? payload.data : [];
    const meta = (payload.meta ?? {}) as { pagination?: Partial<Pagination>; pending_count?: number };
    const pg = meta.pagination ?? {};
    return {
      data: rows,
      current_page: pg.current_page ?? 1,
      last_page: pg.last_page ?? 1,
      total: pg.total ?? rows.length,
      pending_count: Number(meta.pending_count ?? 0),
    };
  },
  approve: (id: number) => apiClient.post<VendorChangeRequest>(`/admin/vendor-change-requests/${id}/approve`),
  reject: (id: number, reason: string) => apiClient.post<VendorChangeRequest>(`/admin/vendor-change-requests/${id}/reject`, { reason }),
};
