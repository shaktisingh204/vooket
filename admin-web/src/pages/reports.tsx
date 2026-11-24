import { useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import {
  BadgePercent,
  Bike,
  CarTaxiFront,
  Download,
  ReceiptText,
  RotateCcw,
  TrendingUp,
  Truck,
  Wallet,
} from 'lucide-react';
import { reportsApi, serviceHasVendors, vendorsFor } from '@/repositories/reports';
import { normalizeSummary } from '@/repositories/penalties';
import type { PenaltySummary } from '@/repositories/penalties';
import { REASON_LABELS } from '@/components/penalties/penalty-meta';
import { Link } from 'react-router-dom';
import type { ReportExportType, ReportFilters, ReportMetrics, ReportRow, ReportService } from '@/repositories/reports';
import { useAuthStore } from '@/store/authStore';
import { hasPermission } from '@/lib/permissions';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard } from '@/components/ui/stat';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { ErrorState, Skeleton } from '@/components/ui/state';
import { Table, TBody, TCell, THead, THeadCell, THeadRow, TRow } from '@/components/ui/table';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatCompactCurrency, formatCurrency, formatDate, formatNumber } from '@/lib/utils';

const SERVICE_COLORS: Record<ReportService, string> = {
  food: 'bg-brand-500',
  grocery: 'bg-amber-500',
  ride: 'bg-violet-500',
};

const SERVICE_LABELS: Record<ReportService, string> = { food: 'Food', grocery: 'Grocery', ride: 'Ride' };

/** Service choices until the options endpoint answers (same order: Food, Grocery, Ride). */
const DEFAULT_SERVICES: { key: ReportService; label: string }[] = (['food', 'grocery', 'ride'] as const).map((key) => ({ key, label: SERVICE_LABELS[key] }));

const EXPORT_TYPES: { value: ReportExportType; label: string }[] = [
  { value: 'transactions', label: 'Every order and ride' },
  { value: 'day', label: 'Daily totals' },
  { value: 'service', label: 'By service' },
  { value: 'vendor', label: 'By vendor' },
  { value: 'zone', label: 'By zone' },
  { value: 'penalties', label: 'Vendor penalties' },
];

/** Local calendar date as YYYY-MM-DD (the backend works in calendar days). */
function ymd(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

function daysAgo(days: number): string {
  const d = new Date();
  d.setDate(d.getDate() - days);
  return ymd(d);
}

const PRESETS: { label: string; range: () => { from: string; to: string } }[] = [
  { label: 'Today', range: () => ({ from: ymd(new Date()), to: ymd(new Date()) }) },
  { label: '7 days', range: () => ({ from: daysAgo(6), to: ymd(new Date()) }) },
  { label: '30 days', range: () => ({ from: daysAgo(29), to: ymd(new Date()) }) },
  { label: '90 days', range: () => ({ from: daysAgo(89), to: ymd(new Date()) }) },
  {
    label: 'This month',
    range: () => {
      const now = new Date();
      return { from: ymd(new Date(now.getFullYear(), now.getMonth(), 1)), to: ymd(now) };
    },
  },
  {
    label: 'Last month',
    range: () => {
      const now = new Date();
      return {
        from: ymd(new Date(now.getFullYear(), now.getMonth() - 1, 1)),
        to: ymd(new Date(now.getFullYear(), now.getMonth(), 0)),
      };
    },
  },
];

export function ReportsPage() {
  const profile = useAuthStore((s) => s.profile);
  const canExport = hasPermission(profile, 'reports.export');

  const [filters, setFilters] = useState<ReportFilters>(() => ({ ...PRESETS[2].range(), service: '', vendor_id: '', zone_id: '' }));
  const [exportType, setExportType] = useState<ReportExportType>('transactions');
  const [downloading, setDownloading] = useState(false);

  const rangeError = filters.from && filters.to && filters.from > filters.to ? 'Start date must be on or before the end date.' : null;

  const report = useQuery({
    queryKey: ['admin-reports', filters],
    queryFn: () => reportsApi.get(filters),
    enabled: Boolean(filters.from && filters.to && !rangeError),
    placeholderData: keepPreviousData,
  });

  const options = useQuery({
    queryKey: ['admin-report-options'],
    queryFn: () => reportsApi.options(),
    staleTime: 5 * 60 * 1000,
  });

  const update = (patch: Partial<ReportFilters>) => setFilters((current) => ({ ...current, ...patch }));

  // Filters go Service -> Zone -> Vendor. Changing the service or zone clears
  // the vendor, because the vendor list depends on both (and rides have none).
  const vendorService = serviceHasVendors(filters.service) ? filters.service : null;
  const zoneId = filters.zone_id ?? '';
  const zoneVendors = vendorService ? vendorsFor(options.data, vendorService, zoneId) : [];
  const vendorCountHint =
    vendorService && options.data
      ? `${formatNumber(zoneVendors.length)} ${zoneVendors.length === 1 ? 'vendor' : 'vendors'} ${zoneId === '' ? 'across all zones' : 'in this zone'}`
      : undefined;

  // A ride report has no vendors: no vendor breakdown, vendor export or penalties.
  const isRideReport = filters.service === 'ride';
  const exportTypes = isRideReport ? EXPORT_TYPES.filter((t) => t.value !== 'vendor' && t.value !== 'penalties') : EXPORT_TYPES;
  const activeExportType = exportTypes.some((t) => t.value === exportType) ? exportType : 'transactions';

  const download = async () => {
    setDownloading(true);
    try {
      await reportsApi.download(filters, activeExportType);
      toast('Report downloaded');
    } catch (error) {
      toast(error instanceof ApiError ? error.message : 'Could not download the report.', 'error');
    } finally {
      setDownloading(false);
    }
  };

  const data = report.data;

  return (
    <>
      <PageHeader
        title="Reports"
        description="Orders, GMV, commission, refunds, fees and earnings for any date range"
        actions={
          canExport ? (
            <div className="flex items-center gap-2">
              <Select
                aria-label="Export type"
                className="w-48"
                value={activeExportType}
                onChange={(e) => setExportType(e.target.value as ReportExportType)}
              >
                {exportTypes.map((t) => (
                  <option key={t.value} value={t.value}>
                    {t.label}
                  </option>
                ))}
              </Select>
              <Button onClick={download} loading={downloading} disabled={Boolean(rangeError)}>
                <Download className="h-4 w-4" /> Download CSV
              </Button>
            </div>
          ) : null
        }
      />

      <Card className="mb-6">
        <div className="mb-4 flex flex-wrap gap-2">
          {PRESETS.map((preset) => {
            const range = preset.range();
            const active = range.from === filters.from && range.to === filters.to;
            return (
              <button
                key={preset.label}
                type="button"
                onClick={() => update(range)}
                className={`rounded-full border px-3 py-1 text-xs font-semibold transition-colors ${
                  active ? 'border-brand-600 bg-brand-600 text-white' : 'border-ink-200 bg-white text-neutral-700 hover:bg-ink-50'
                }`}
              >
                {preset.label}
              </button>
            );
          })}
        </div>
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
          <Field label="Service" htmlFor="report-service">
            <Select
              id="report-service"
              value={filters.service ?? ''}
              onChange={(e) => update({ service: e.target.value as ReportService | '', vendor_id: '' })}
            >
              <option value="">All services</option>
              {(options.data?.services ?? DEFAULT_SERVICES).map((s) => (
                <option key={s.key} value={s.key}>
                  {s.label}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Zone" htmlFor="report-zone">
            <Select
              id="report-zone"
              value={zoneId}
              onChange={(e) => update({ zone_id: e.target.value ? Number(e.target.value) : '', vendor_id: '' })}
            >
              <option value="">All zones</option>
              {(options.data?.zones ?? []).map((z) => (
                <option key={z.id} value={z.id}>
                  {z.name}
                </option>
              ))}
            </Select>
          </Field>
          {vendorService && (
            <Field label="Vendor" htmlFor="report-vendor" hint={vendorCountHint}>
              <Select
                id="report-vendor"
                value={filters.vendor_id ?? ''}
                onChange={(e) => update({ vendor_id: e.target.value ? Number(e.target.value) : '' })}
              >
                <option value="">All vendors</option>
                {zoneVendors.map((v) => (
                  <option key={v.id} value={v.id}>
                    {v.name}
                  </option>
                ))}
              </Select>
            </Field>
          )}
          <Field label="From" htmlFor="report-from">
            <Input id="report-from" type="date" value={filters.from} max={filters.to || undefined} onChange={(e) => update({ from: e.target.value })} />
          </Field>
          <Field label="To" htmlFor="report-to">
            <Input id="report-to" type="date" value={filters.to} min={filters.from || undefined} max={ymd(new Date())} onChange={(e) => update({ to: e.target.value })} />
          </Field>
        </div>
        {rangeError && <p className="mt-3 text-sm text-red-600">{rangeError}</p>}
      </Card>

      {report.isLoading && !data ? (
        <Skeleton className="h-[420px]" />
      ) : report.isError && !data ? (
        <div className="flex min-h-[40vh] items-center justify-center">
          <ErrorState
            message={report.error instanceof ApiError ? report.error.message : 'Failed to load the report'}
            onRetry={() => report.refetch()}
          />
        </div>
      ) : data ? (
        <div className={report.isFetching ? 'opacity-70 transition-opacity' : 'transition-opacity'}>
          <p className="mb-3 text-xs text-neutral-500">
            {formatDate(data.filters.from)} – {formatDate(data.filters.to)} · figures are attributed to the day each order or ride was placed
          </p>
          <SummaryCards totals={data.totals} />
          <DailyChart rows={data.series} />

          <section className="mt-6 grid gap-6 xl:grid-cols-2">
            <BreakdownCard title="By service" rows={data.by_service} firstColumn="Service" />
            <BreakdownCard title="By zone" rows={data.by_zone} firstColumn="Zone" />
          </section>

          {!isRideReport && (
            <Card className="mt-6 px-0 py-0">
              <CardHeader className="px-5 pt-5">
                <CardTitle>By vendor</CardTitle>
                <p className="text-xs text-neutral-500">
                  {data.vendor_count > data.by_vendor.length
                    ? `Top ${data.by_vendor.length} of ${formatNumber(data.vendor_count)} vendors by GMV. Download "By vendor" for the full list.`
                    : `${formatNumber(data.vendor_count)} vendors with orders in this range`}
                </p>
              </CardHeader>
              <MetricsTable rows={data.by_vendor} firstColumn="Vendor" subLabel={(row) => ('vendor_type' in row && row.vendor_type ? String(row.vendor_type) : null)} />
            </Card>
          )}

          {data.penalties != null && !isRideReport && <PenaltiesCard summary={normalizeSummary(data.penalties)} />}
        </div>
      ) : null}
    </>
  );
}

function PenaltiesCard({ summary }: { summary: PenaltySummary }) {
  return (
    <Card className="mt-6 px-0 py-0" aria-label="Vendor penalties report">
      <CardHeader className="px-5 pt-5">
        <div>
          <CardTitle>Vendor penalties</CardTitle>
          <p className="text-xs text-neutral-500">
            {formatNumber(summary.total_count)} applied · {formatCurrency(summary.total_amount)}
            {summary.waived_count > 0 ? ` · ${formatNumber(summary.waived_count)} waived (${formatCurrency(summary.waived_amount)})` : ''}
          </p>
        </div>
        <Link to="/vendor-penalties" className="text-xs font-semibold text-brand-700 hover:underline">
          View all
        </Link>
      </CardHeader>
      <Table className="table-fixed">
        <THead>
          <THeadRow>
            <THeadCell compact>Reason</THeadCell>
            <THeadCell compact className="w-[25%] text-right">Count</THeadCell>
            <THeadCell compact className="w-[25%] text-right">Amount</THeadCell>
          </THeadRow>
        </THead>
        <TBody>
          {summary.by_reason.map((row) => (
            <TRow key={row.reason}>
              <TCell compact className="font-medium text-neutral-900">{REASON_LABELS[row.reason]}</TCell>
              <TCell compact className="text-right">{formatNumber(row.count)}</TCell>
              <TCell compact className="text-right font-semibold">{formatCurrency(row.amount)}</TCell>
            </TRow>
          ))}
          <TRow>
            <TCell compact className="font-bold text-neutral-900">Total</TCell>
            <TCell compact className="text-right font-bold">{formatNumber(summary.total_count)}</TCell>
            <TCell compact className="text-right font-bold">{formatCurrency(summary.total_amount)}</TCell>
          </TRow>
        </TBody>
      </Table>
    </Card>
  );
}

function SummaryCards({ totals }: { totals: ReportMetrics }) {
  return (
    <section className="grid grid-cols-2 gap-4 md:grid-cols-4">
      <StatCard
        label="Orders & rides"
        value={formatNumber(totals.orders)}
        sub={`${formatNumber(totals.completed)} completed · ${formatNumber(totals.cancelled)} cancelled`}
        icon={ReceiptText}
        tone="brand"
      />
      <StatCard label="GMV" value={formatCompactCurrency(totals.gmv)} sub={formatCurrency(totals.gmv)} icon={TrendingUp} tone="success" />
      <StatCard label="Commission" value={formatCompactCurrency(totals.commission)} sub="platform revenue" icon={BadgePercent} tone="accent" />
      <StatCard label="Refunds" value={formatCompactCurrency(totals.refunds)} sub="completed refunds" icon={RotateCcw} tone="warning" />
      <StatCard label="Delivery fees" value={formatCompactCurrency(totals.delivery_fees)} icon={Truck} tone="slate" />
      <StatCard label="Ride fares" value={formatCompactCurrency(totals.ride_fares)} icon={CarTaxiFront} tone="violet" />
      <StatCard label="Partner earnings" value={formatCompactCurrency(totals.partner_earnings)} icon={Bike} tone="brand" />
      <StatCard label="Driver earnings" value={formatCompactCurrency(totals.driver_earnings)} icon={Wallet} tone="violet" />
    </section>
  );
}

function DailyChart({ rows }: { rows: { date: string; gmv: number; orders: number; commission: number; gmv_by_service: Record<ReportService, number> }[] }) {
  const max = Math.max(1, ...rows.map((r) => r.gmv));
  const labelEvery = Math.max(1, Math.ceil(rows.length / 12));
  const services = Object.keys(SERVICE_COLORS) as ReportService[];

  return (
    <Card className="mt-6">
      <CardHeader>
        <CardTitle>Daily GMV by service</CardTitle>
        <div className="flex flex-wrap gap-3 text-xs text-neutral-600">
          {services.map((s) => (
            <span key={s} className="flex items-center gap-1.5">
              <span className={`h-2.5 w-2.5 rounded-sm ${SERVICE_COLORS[s]}`} />
              {SERVICE_LABELS[s]}
            </span>
          ))}
        </div>
      </CardHeader>
      <div className="flex h-60 items-end gap-px" role="img" aria-label="Daily GMV stacked by service">
        {rows.map((row) => (
          <div
            key={row.date}
            className="group flex h-full min-w-0 flex-1 flex-col justify-end"
            title={`${formatDate(row.date)} · ${formatCurrency(row.gmv)} GMV · ${formatNumber(row.orders)} orders/rides · ${formatCurrency(row.commission)} commission`}
          >
            <div className="flex w-full flex-col-reverse overflow-hidden rounded-t-md group-hover:opacity-80" style={{ height: `${(row.gmv / max) * 100}%` }}>
              {services.map((s) =>
                row.gmv_by_service[s] > 0 ? (
                  <div key={s} className={SERVICE_COLORS[s]} style={{ height: `${(row.gmv_by_service[s] / Math.max(row.gmv, 1)) * 100}%` }} />
                ) : null
              )}
            </div>
          </div>
        ))}
      </div>
      <div className="mt-2 flex gap-px">
        {rows.map((row, i) => (
          <span key={row.date} className="min-w-0 flex-1 truncate text-center text-[10px] text-neutral-500">
            {i % labelEvery === 0 ? new Date(`${row.date}T00:00:00`).toLocaleDateString('en-IN', { day: '2-digit', month: 'short' }) : ''}
          </span>
        ))}
      </div>
    </Card>
  );
}

function BreakdownCard({ title, rows, firstColumn }: { title: string; rows: ReportRow[]; firstColumn: string }) {
  const max = Math.max(1, ...rows.map((r) => r.gmv));
  return (
    <Card className="px-0 py-0">
      <CardHeader className="px-5 pt-5">
        <CardTitle>{title}</CardTitle>
      </CardHeader>
      <div className="space-y-3 px-5 pb-4">
        {rows.length === 0 && <p className="text-sm text-neutral-400">No activity in this range.</p>}
        {rows.map((row) => (
          <div key={row.key}>
            <div className="mb-1 flex items-center justify-between text-xs">
              <span className="font-medium text-neutral-700">{row.label}</span>
              <span className="text-neutral-500">
                {formatCurrency(row.gmv)} · {formatNumber(row.orders)}
              </span>
            </div>
            <div className="h-2 overflow-hidden rounded-full bg-neutral-100">
              <div
                className={`h-full rounded-full ${SERVICE_COLORS[row.key as ReportService] ?? 'bg-brand-500'}`}
                style={{ width: `${(row.gmv / max) * 100}%` }}
              />
            </div>
          </div>
        ))}
      </div>
      <MetricsTable rows={rows} firstColumn={firstColumn} narrow />
    </Card>
  );
}

/** One "label  value" line inside a merged metrics cell; wraps under the label when the cell is narrow. */
function MetricLine({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
  return (
    <div className="flex flex-wrap items-baseline justify-between gap-x-2 text-xs">
      <span className="text-neutral-400">{label}</span>
      <span className={`tabular-nums ${strong ? 'text-sm font-semibold text-neutral-900' : 'text-neutral-700'}`}>{value}</span>
    </div>
  );
}

/**
 * Report metrics per row. Fits a 1366px laptop without sideways scrolling:
 * fixed layout, wrapping cells, and fees / earnings as labelled stacks.
 * `narrow` (the half-width service / zone cards) also stacks GMV, commission
 * and refunds. Every figure is still shown.
 */
function MetricsTable<T extends ReportRow>({
  rows,
  firstColumn,
  subLabel,
  narrow = false,
}: {
  rows: T[];
  firstColumn: string;
  subLabel?: (row: T) => string | null;
  narrow?: boolean;
}) {
  if (rows.length === 0) {
    return <p className="px-5 pb-5 text-sm text-neutral-400">No activity in this range.</p>;
  }
  const nameCell = (row: T) => {
    const sub = subLabel?.(row);
    return (
      <TCell compact>
        <span className="font-semibold leading-snug text-neutral-900">{row.label}</span>
        {sub && <span className="block text-xs capitalize text-neutral-400">{sub}</span>}
      </TCell>
    );
  };
  const ordersCell = (row: T) => (
    <TCell compact className="tabular-nums">
      {formatNumber(row.orders)}
      <span className="block text-xs text-neutral-400">
        {formatNumber(row.completed)} done · {formatNumber(row.cancelled)} cancelled
      </span>
    </TCell>
  );

  if (narrow) {
    return (
      <Table className="table-fixed">
        <THead>
          <THeadRow>
            <THeadCell compact className="w-[26%]">{firstColumn}</THeadCell>
            <THeadCell compact className="w-[20%]">Orders</THeadCell>
            <THeadCell compact className="w-[27%]">GMV &amp; commission</THeadCell>
            <THeadCell compact>Fees &amp; earnings</THeadCell>
          </THeadRow>
        </THead>
        <TBody>
          {rows.map((row) => (
            <TRow key={row.key}>
              {nameCell(row)}
              {ordersCell(row)}
              <TCell compact>
                <MetricLine label="GMV" value={formatCurrency(row.gmv)} strong />
                <MetricLine label="Commission" value={formatCurrency(row.commission)} />
                <MetricLine label="Refunds" value={formatCurrency(row.refunds)} />
              </TCell>
              <TCell compact>
                <MetricLine label="Delivery fees" value={formatCurrency(row.delivery_fees)} />
                <MetricLine label="Ride fares" value={formatCurrency(row.ride_fares)} />
                <MetricLine label="Partner earn." value={formatCurrency(row.partner_earnings)} />
                <MetricLine label="Driver earn." value={formatCurrency(row.driver_earnings)} />
              </TCell>
            </TRow>
          ))}
        </TBody>
      </Table>
    );
  }

  return (
    <Table className="table-fixed">
      <THead>
        <THeadRow>
          <THeadCell compact className="w-[22%]">{firstColumn}</THeadCell>
          <THeadCell compact className="w-[14%]">Orders</THeadCell>
          <THeadCell compact>GMV</THeadCell>
          <THeadCell compact>Commission</THeadCell>
          <THeadCell compact>Refunds</THeadCell>
          <THeadCell compact>Fees</THeadCell>
          <THeadCell compact>Earnings</THeadCell>
        </THeadRow>
      </THead>
      <TBody>
        {rows.map((row) => (
          <TRow key={row.key}>
            {nameCell(row)}
            {ordersCell(row)}
            <TCell compact className="font-semibold tabular-nums">{formatCurrency(row.gmv)}</TCell>
            <TCell compact className="tabular-nums">{formatCurrency(row.commission)}</TCell>
            <TCell compact className="tabular-nums">{formatCurrency(row.refunds)}</TCell>
            <TCell compact>
              <MetricLine label="Delivery" value={formatCurrency(row.delivery_fees)} />
              <MetricLine label="Ride fares" value={formatCurrency(row.ride_fares)} />
            </TCell>
            <TCell compact>
              <MetricLine label="Partners" value={formatCurrency(row.partner_earnings)} />
              <MetricLine label="Drivers" value={formatCurrency(row.driver_earnings)} />
            </TCell>
          </TRow>
        ))}
      </TBody>
    </Table>
  );
}
