import { api, apiClient, apiPayload, upload } from '@/lib/api';
import type { DayHours, TimeSlot } from '@/lib/hours';

export type { DayHours, TimeSlot };

/** A change waiting for (or decided by) an admin. */
export interface VendorChangeRequestSummary {
  id: number;
  type: 'opening_hours' | 'bank_details';
  status: 'pending' | 'approved' | 'rejected';
  submitted_at: string | null;
  reviewed_at: string | null;
  review_note: string | null;
  requested: { hours?: DayHours[] } & Partial<Record<'bank_account_name' | 'bank_account_number' | 'bank_ifsc' | 'bank_name', string | null>>;
}

export interface HoursResponse {
  vendor_type: string;
  /** Approved hours customers see. */
  hours: DayHours[];
  max_slots_per_day?: number;
  pending_change?: VendorChangeRequestSummary | null;
  last_rejected_change?: VendorChangeRequestSummary | null;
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
  get: () => api<HoursResponse>('/vendor/hours'),
  /** Sends new hours for admin approval; the response still carries the approved hours. */
  save: (hours: Array<{ day: number; closed: boolean; slots: TimeSlot[] }>) =>
    apiPayload<HoursResponse>('/vendor/hours', { method: 'PUT', body: { hours } }),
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
  /** Ten-minute signed link to a private KYC file (a new tab cannot send the bearer token). */
  link: (downloadPath: string) => api<{ url: string; expires_at: string }>(`${downloadPath}/link`),
  /** Open a document in a new tab through a signed link. */
  open: async (downloadPath: string) => {
    // Open the tab synchronously so popup blockers allow it, then point it at the file.
    const tab = window.open('', '_blank');
    try {
      const { url } = await kycDocumentsApi.link(downloadPath);
      if (tab) {
        tab.opener = null;
        tab.location.href = url;
      } else {
        window.open(url, '_blank', 'noopener');
      }
    } catch (err) {
      tab?.close();
      throw err;
    }
  },
};
