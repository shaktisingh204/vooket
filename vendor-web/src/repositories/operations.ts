import { api, apiClient, apiPayload, upload } from '@/lib/api';

/** One weekday's hours. day: 0 = Sunday … 6 = Saturday. */
export interface DayHours {
  day: number;
  open: string | null;
  close: string | null;
  closed: boolean;
}

export interface OrderEarningRow {
  order_id: number;
  order_number: string;
  created_at: string | null;
  subtotal: number;
  coupon_code?: string | null;
  /** Whole coupon discount on the order. */
  discount?: number;
  /** Part of the coupon deducted from this payout. */
  vendor_discount?: number;
  /** Part of the coupon funded by the platform (not deducted). */
  platform_discount?: number;
  commission: number;
  /** GST already included in the subtotal; informational, never deducted. */
  tax: number;
  tax_included?: boolean;
  adjustment?: number;
  payout: number;
  settlement_status: string;
}

export interface VendorKycDocument {
  id: number;
  type: string;
  filename: string | null;
  status: string;
  rejection_reason: string | null;
  created_at: string | null;
  download_path: string;
}

export interface PageResult<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
}

export const storeStatusApi = {
  get: () => api<{ is_open: boolean; vendor_status: string }>('/vendor/status'),
  set: (isOpen: boolean) => apiClient.patch<{ is_open: boolean }>('/vendor/status', { is_open: isOpen }),
};

export const hoursApi = {
  get: () => api<{ vendor_type: string; hours: DayHours[] }>('/vendor/hours'),
  save: (hours: DayHours[]) => apiClient.put<{ vendor_type: string; hours: DayHours[] }>('/vendor/hours', { hours }),
};

export const orderEarningsApi = {
  list: async (page = 1): Promise<PageResult<OrderEarningRow>> => {
    const payload = await apiPayload<OrderEarningRow[]>(`/vendor/earnings/orders?page=${page}&per_page=15`);
    const pagination = (payload.meta?.pagination ?? {}) as Partial<PageResult<OrderEarningRow>>;
    const rows = payload.data ?? [];
    return {
      data: rows,
      current_page: pagination.current_page ?? page,
      last_page: pagination.last_page ?? 1,
      total: pagination.total ?? rows.length,
    };
  },
};

export const kycDocumentsApi = {
  list: () => api<{ types: string[]; documents: VendorKycDocument[] }>('/vendor/documents'),
  upload: (type: string, file: File) => {
    const formData = new FormData();
    formData.append('documents[0][type]', type);
    formData.append('documents[0][file]', file);
    return upload<VendorKycDocument[]>('/vendor/documents', formData);
  },
};
