import { api, apiText } from '@/lib/api';

export type BillLayout = 'a4' | 'thermal';
export type ThermalWidth = 58 | 80;

export interface BillOptions {
  layout: BillLayout;
  /** Thermal roll width in mm (ignored for A4). */
  paper?: ThermalWidth;
  /** Print the kitchen order ticket (KOT) above a thermal bill. */
  kot?: boolean;
}

export interface OrderAlertSettings {
  /** How long a new order rings before it goes quiet (admin setting, default 5). */
  ring_minutes: number;
  thermal_widths: ThermalWidth[];
}

function billQuery(options: BillOptions): string {
  const params = new URLSearchParams({ layout: options.layout });
  if (options.layout === 'thermal') {
    params.set('paper', String(options.paper ?? 80));
    params.set('kot', options.kot === false ? '0' : '1');
  }
  return params.toString();
}

export const orderBillsApi = {
  /** Printable bill HTML for one of the vendor's own orders. */
  html: (orderId: number, options: BillOptions) => apiText(`/vendor/orders/${orderId}/bill?${billQuery(options)}`),
  alertSettings: () => api<OrderAlertSettings>('/vendor/order-alerts/settings'),
};
