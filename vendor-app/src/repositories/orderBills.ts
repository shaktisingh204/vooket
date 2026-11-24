import { api, http } from '@/lib/api';
import type { ThermalWidth } from '@/store/printStore';

export type BillLayout = 'a4' | 'thermal';

export interface BillLink {
  url: string;
  expires_at: string;
}

export interface OrderAlertSettings {
  /** How long a new order rings before it goes quiet (admin setting, default 5). */
  ring_minutes: number;
  thermal_widths: ThermalWidth[];
}

export const orderBillsApi = {
  /**
   * A short-lived signed link to the printable bill. The system browser that
   * opens it cannot send the bearer token; the page opens the print dialog.
   */
  link: (orderId: number, layout: BillLayout, paper: ThermalWidth, kot: boolean) =>
    http.post<BillLink>(`/vendor/orders/${orderId}/bill/link`, {
      layout,
      ...(layout === 'thermal' ? { paper, kot } : {}),
      autoprint: true,
    }),
  alertSettings: () => api<OrderAlertSettings>('/vendor/order-alerts/settings'),
};
