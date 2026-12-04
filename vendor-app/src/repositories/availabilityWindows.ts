import { api } from '@/lib/api';

/**
 * Scheduled availability window attached to one of the vendor's products
 * (R4-5). Server contract: Vendor\ProductAvailabilityController.
 */
export type AvailabilityWindowType = 'weekly' | 'date_range' | 'one_off';

export interface AvailabilityWindow {
  id: number;
  product_id: number;
  type: AvailabilityWindowType;
  /** 0 = Sunday, 6 = Saturday. Empty / null = every day. */
  days_of_week: number[] | null;
  /** 24-hour time 'HH:mm', or null for a whole-day window. */
  starts_at: string | null;
  ends_at: string | null;
  /** ISO date 'YYYY-MM-DD', used by date_range / one_off. */
  starts_on: string | null;
  ends_on: string | null;
  note: string | null;
  is_active: boolean;
  updated_at: string | null;
}

/**
 * Payload for create/update. All datetime fields are optional; the server
 * enforces that a weekly window names at least one weekday, and date_range /
 * one_off supply `starts_on`.
 */
export interface AvailabilityWindowInput {
  type: AvailabilityWindowType;
  days_of_week?: number[] | null;
  starts_at?: string | null;
  ends_at?: string | null;
  starts_on?: string | null;
  ends_on?: string | null;
  note?: string | null;
  is_active?: boolean;
}

const base = (productId: number) => `/vendor/products/${productId}/availability-windows`;

export const availabilityWindowsApi = {
  list: (productId: number) =>
    api<{ windows: AvailabilityWindow[] }>(base(productId)),

  create: (productId: number, body: AvailabilityWindowInput) =>
    api<AvailabilityWindow>(base(productId), { method: 'POST', body }),

  update: (productId: number, windowId: number, body: AvailabilityWindowInput) =>
    api<AvailabilityWindow>(`${base(productId)}/${windowId}`, { method: 'PUT', body }),

  delete: (productId: number, windowId: number) =>
    api<null>(`${base(productId)}/${windowId}`, { method: 'DELETE' }),
};
