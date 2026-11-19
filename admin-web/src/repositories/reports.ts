import { api, apiBlob } from '@/lib/api';

export type ReportService = 'food' | 'grocery' | 'ride';
export type ReportExportType = 'transactions' | 'day' | 'service' | 'vendor' | 'zone' | 'penalties';

export interface ReportFilters {
  from: string;
  to: string;
  service?: ReportService | '';
  vendor_id?: number | '';
  zone_id?: number | '';
}

/** Every figure the backend reports for a row (see AdminReportService). */
export interface ReportMetrics {
  orders: number;
  completed: number;
  cancelled: number;
  gmv: number;
  commission: number;
  refunds: number;
  delivery_fees: number;
  ride_fares: number;
  partner_earnings: number;
  driver_earnings: number;
}

export interface ReportRow extends ReportMetrics {
  key: string;
  label: string;
}

export interface ReportServiceRow extends ReportRow {
  service: ReportService;
}

export interface ReportVendorRow extends ReportRow {
  vendor_id: number | null;
  vendor_type: string | null;
}

export interface ReportZoneRow extends ReportRow {
  zone_id: number | null;
}

export interface ReportDayRow extends ReportRow {
  date: string;
  gmv_by_service: Record<ReportService, number>;
}

export interface AdminReport {
  filters: { from: string; to: string; service: ReportService | null; vendor_id: number | null; zone_id: number | null };
  totals: ReportMetrics;
  by_service: ReportServiceRow[];
  by_vendor: ReportVendorRow[];
  vendor_count: number;
  by_zone: ReportZoneRow[];
  series: ReportDayRow[];
  /**
   * Vendor penalties charged in the range (count and amount by reason). Raw
   * shape from the API; read it through `normalizeSummary` from
   * `@/repositories/penalties`. Absent on servers without penalties.
   */
  penalties?: unknown;
}

export interface ReportFilterOptions {
  vendors: { id: number; name: string; vendor_type: string | null }[];
  zones: { id: number; name: string }[];
}

function query(filters: ReportFilters, extra: Record<string, string> = {}): string {
  const params = new URLSearchParams({ from: filters.from, to: filters.to, ...extra });
  if (filters.service) params.set('service', filters.service);
  if (filters.vendor_id) params.set('vendor_id', String(filters.vendor_id));
  if (filters.zone_id) params.set('zone_id', String(filters.zone_id));
  return params.toString();
}

export const reportsApi = {
  get: (filters: ReportFilters, vendorLimit = 25) =>
    api<AdminReport>(`/admin/reports?${query(filters, { vendor_limit: String(vendorLimit) })}`),

  /** Vendor and zone choices for the filters (needs only reports.view). */
  options: () => api<ReportFilterOptions>('/admin/reports/options'),

  /** Download the streamed CSV export and hand it to the browser as a file. */
  async download(filters: ReportFilters, type: ReportExportType): Promise<void> {
    const blob = await apiBlob(`/admin/reports/export?${query(filters, { type })}`);
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `vooket-${type}-report-${filters.from}-to-${filters.to}.csv`;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  },
};
