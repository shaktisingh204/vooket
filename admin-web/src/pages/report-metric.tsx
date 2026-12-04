import { useMemo } from 'react';
import { Link, useParams, useNavigate } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import {
  ArrowLeft,
  Download,
  ReceiptText,
  TrendingUp,
  Wallet,
  Store,
  Users,
  PackageCheck,
  Bike,
  CarTaxiFront,
  UtensilsCrossed,
  ShoppingBag,
  Warehouse,
  type LucideIcon,
} from 'lucide-react';
import { dashboardApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { OrderStatusBadge } from '@/components/ui/status';
import {
  formatCurrency,
  formatCompactCurrency,
  formatNumber,
  formatDateTime,
} from '@/lib/utils';

type ValueKind = 'currency' | 'number';
type Slice = 'orders' | 'rides' | 'vendors' | 'customers' | 'partners' | 'none';

interface MetricDef {
  title: string;
  subtitle: string;
  icon: LucideIcon;
  tone: string;
  // Which dashboard counts field feeds the headline value
  valueKey:
    | 'today_orders'
    | 'total_orders'
    | 'today_gross_order_value'
    | 'total_gross_order_value'
    | 'today_ride_fare_value'
    | 'total_ride_fare_value'
    | 'today_gross_value'
    | 'total_gross_value'
    | 'today_platform_revenue'
    | 'total_platform_revenue'
    | 'pending_vendors'
    | 'total_users'
    | 'delivered_orders'
    | 'total_delivery_partners'
    | 'total_drivers'
    | 'total_restaurants'
    | 'total_stores'
    | 'total_dark_stores'
    | 'today_rides';
  valueKind: ValueKind;
  // Which series column to graph on the 7-day trend
  seriesKey?: 'orders' | 'gross_order_value' | 'rides' | 'ride_fare_value' | 'commission';
  seriesKind?: ValueKind;
  // Which bottom table to render
  slice: Slice;
  // CTA that routes to the full management page
  openLabel: string;
  openTo: string;
}

const REGISTRY: Record<string, MetricDef> = {
  'today-orders': {
    title: "Today's Orders",
    subtitle: 'Orders placed in the last 24 hours (IST calendar day).',
    icon: ReceiptText,
    tone: 'brand',
    valueKey: 'today_orders',
    valueKind: 'number',
    seriesKey: 'orders',
    seriesKind: 'number',
    slice: 'orders',
    openLabel: 'Open orders ledger',
    openTo: '/orders',
  },
  'today-gross-order-value': {
    title: "Today's Gross Order Value",
    subtitle: 'Sum of food + grocery order totals that have not been cancelled, rejected, failed or refunded.',
    icon: TrendingUp,
    tone: 'success',
    valueKey: 'today_gross_order_value',
    valueKind: 'currency',
    seriesKey: 'gross_order_value',
    seriesKind: 'currency',
    slice: 'orders',
    openLabel: 'Open orders ledger',
    openTo: '/orders',
  },
  'total-gross-order-value': {
    title: 'Total Gross Order Value',
    subtitle: 'Lifetime food + grocery money customers paid, excluding cancelled / refunded.',
    icon: Wallet,
    tone: 'accent',
    valueKey: 'total_gross_order_value',
    valueKind: 'currency',
    seriesKey: 'gross_order_value',
    seriesKind: 'currency',
    slice: 'orders',
    openLabel: 'Open orders ledger',
    openTo: '/orders',
  },
  'today-ride-fares': {
    title: "Today's Ride Fares",
    subtitle: 'Fares of rides completed today (non-refunded).',
    icon: CarTaxiFront,
    tone: 'success',
    valueKey: 'today_ride_fare_value',
    valueKind: 'currency',
    seriesKey: 'ride_fare_value',
    seriesKind: 'currency',
    slice: 'rides',
    openLabel: 'Open rides ledger',
    openTo: '/rides',
  },
  'total-ride-fares': {
    title: 'Total Ride Fares',
    subtitle: 'Lifetime fares of completed, non-refunded rides.',
    icon: CarTaxiFront,
    tone: 'accent',
    valueKey: 'total_ride_fare_value',
    valueKind: 'currency',
    seriesKey: 'ride_fare_value',
    seriesKind: 'currency',
    slice: 'rides',
    openLabel: 'Open rides ledger',
    openTo: '/rides',
  },
  'today-gross-value': {
    title: "Today's Gross Value",
    subtitle: "Today's order value + ride fares, combined.",
    icon: TrendingUp,
    tone: 'brand',
    valueKey: 'today_gross_value',
    valueKind: 'currency',
    seriesKey: 'gross_order_value',
    seriesKind: 'currency',
    slice: 'orders',
    openLabel: 'View orders',
    openTo: '/orders',
  },
  'total-gross-value': {
    title: 'Total Gross Value',
    subtitle: 'Lifetime order value + ride fares.',
    icon: Wallet,
    tone: 'brand',
    valueKey: 'total_gross_value',
    valueKind: 'currency',
    seriesKey: 'gross_order_value',
    seriesKind: 'currency',
    slice: 'orders',
    openLabel: 'View orders',
    openTo: '/orders',
  },
  'today-platform-revenue': {
    title: "Today's Platform Revenue",
    subtitle: 'Commission the platform keeps from today’s non-reversed orders & rides.',
    icon: TrendingUp,
    tone: 'success',
    valueKey: 'today_platform_revenue',
    valueKind: 'currency',
    seriesKey: 'commission',
    seriesKind: 'currency',
    slice: 'orders',
    openLabel: 'View payouts',
    openTo: '/payouts',
  },
  'total-platform-revenue': {
    title: 'Total Platform Revenue',
    subtitle: 'Lifetime net commission earned.',
    icon: Wallet,
    tone: 'accent',
    valueKey: 'total_platform_revenue',
    valueKind: 'currency',
    seriesKey: 'commission',
    seriesKind: 'currency',
    slice: 'orders',
    openLabel: 'View payouts',
    openTo: '/payouts',
  },
  'pending-vendors': {
    title: 'Pending Vendors',
    subtitle: 'Vendors awaiting admin KYC approval.',
    icon: Store,
    tone: 'violet',
    valueKey: 'pending_vendors',
    valueKind: 'number',
    slice: 'vendors',
    openLabel: 'Open vendor approvals',
    openTo: '/vendor-approvals',
  },
  customers: {
    title: 'Customers',
    subtitle: 'All registered customers across the platform.',
    icon: Users,
    tone: 'slate',
    valueKey: 'total_users',
    valueKind: 'number',
    slice: 'customers',
    openLabel: 'Open customer directory',
    openTo: '/users',
  },
  delivered: {
    title: 'Delivered Orders',
    subtitle: 'Orders that reached the customer and were marked delivered.',
    icon: PackageCheck,
    tone: 'success',
    valueKey: 'delivered_orders',
    valueKind: 'number',
    seriesKey: 'orders',
    seriesKind: 'number',
    slice: 'orders',
    openLabel: 'Open orders ledger',
    openTo: '/orders',
  },
  'delivery-partners': {
    title: 'Delivery Partners',
    subtitle: 'All registered delivery partners (any status).',
    icon: Bike,
    tone: 'brand',
    valueKey: 'total_delivery_partners',
    valueKind: 'number',
    slice: 'partners',
    openLabel: 'Open delivery partners',
    openTo: '/delivery-partners',
  },
  drivers: {
    title: 'Drivers',
    subtitle: 'All registered cab/auto drivers.',
    icon: CarTaxiFront,
    tone: 'violet',
    valueKey: 'total_drivers',
    valueKind: 'number',
    slice: 'partners',
    openLabel: 'Open drivers',
    openTo: '/riders',
  },
  restaurants: {
    title: 'Restaurants',
    subtitle: 'Food vendors onboarded on the platform.',
    icon: UtensilsCrossed,
    tone: 'accent',
    valueKey: 'total_restaurants',
    valueKind: 'number',
    slice: 'vendors',
    openLabel: 'Open restaurants',
    openTo: '/restaurants',
  },
  'grocery-stores': {
    title: 'Grocery Stores',
    subtitle: 'Grocery vendors onboarded (excluding dark stores).',
    icon: ShoppingBag,
    tone: 'success',
    valueKey: 'total_stores',
    valueKind: 'number',
    slice: 'vendors',
    openLabel: 'Open grocery stores',
    openTo: '/stores',
  },
  'dark-stores': {
    title: 'Dark Stores',
    subtitle: 'Hyperlocal micro-warehouses serving 10-minute grocery.',
    icon: Warehouse,
    tone: 'slate',
    valueKey: 'total_dark_stores',
    valueKind: 'number',
    slice: 'vendors',
    openLabel: 'Open dark stores',
    openTo: '/dark-stores',
  },
  'rides-today': {
    title: 'Rides Today',
    subtitle: 'Ride bookings created today (all statuses).',
    icon: CarTaxiFront,
    tone: 'brand',
    valueKey: 'today_rides',
    valueKind: 'number',
    seriesKey: 'rides',
    seriesKind: 'number',
    slice: 'rides',
    openLabel: 'Open rides ledger',
    openTo: '/rides',
  },
};

function formatValue(kind: ValueKind, n: number): string {
  return kind === 'currency' ? formatCompactCurrency(n) : formatNumber(n);
}
function formatValueFull(kind: ValueKind, n: number): string {
  return kind === 'currency' ? formatCurrency(n) : formatNumber(n);
}

export function ReportMetricPage() {
  const { metric } = useParams<{ metric: string }>();
  const navigate = useNavigate();
  const def = metric ? REGISTRY[metric] : undefined;

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-dashboard', 'report', metric],
    queryFn: () => dashboardApi.get(7),
    enabled: !!def,
  });

  const stats = useMemo(() => {
    if (!data || !def?.seriesKey) return null;
    const vals = data.revenue_series.map((p) => Number((p as Record<string, unknown>)[def.seriesKey!] ?? 0));
    const total = vals.reduce((s, v) => s + v, 0);
    const avg = vals.length ? total / vals.length : 0;
    const peak = Math.max(0, ...vals);
    return { total, avg, peak };
  }, [data, def]);

  if (!def) {
    return (
      <div className="flex min-h-[50vh] items-center justify-center">
        <ErrorState message={`Unknown report: ${metric}`} onRetry={() => navigate('/')} />
      </div>
    );
  }
  if (isLoading) return <Skeleton className="h-[520px]" />;
  if (isError || !data) {
    return (
      <div className="flex min-h-[50vh] items-center justify-center">
        <ErrorState message="Failed to load report" onRetry={() => refetch()} />
      </div>
    );
  }

  const { counts, revenue_series, recent_orders, top_vendors } = data;
  const headline = Number((counts as Record<string, unknown>)[def.valueKey] ?? 0);
  const Icon = def.icon;
  const maxSeries = def.seriesKey ? Math.max(1, ...revenue_series.map((p) => Number((p as Record<string, unknown>)[def.seriesKey!] ?? 0))) : 1;

  return (
    <>
      <PageHeader
        title={def.title}
        description={def.subtitle}
        actions={
          <div className="flex items-center gap-2">
            <Link
              to="/"
              className="inline-flex items-center gap-1 text-sm font-medium text-neutral-500 hover:text-neutral-900"
            >
              <ArrowLeft className="h-4 w-4" /> Dashboard
            </Link>
            <Link
              to={def.openTo}
              className="inline-flex items-center gap-1 rounded-lg bg-brand-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-brand-700"
            >
              {def.openLabel}
            </Link>
          </div>
        }
      />

      <section className="grid gap-4 md:grid-cols-3">
        <Card className="md:col-span-1">
          <div className="flex items-center gap-3">
            <div className="flex h-11 w-11 items-center justify-center rounded-xl bg-brand-50 text-brand-600">
              <Icon className="h-5 w-5" />
            </div>
            <div>
              <p className="text-xs font-medium uppercase tracking-wide text-neutral-500">Current</p>
              <p className="text-3xl font-bold tracking-tight text-neutral-900">{formatValueFull(def.valueKind, headline)}</p>
            </div>
          </div>
        </Card>
        {stats && (
          <>
            <Card>
              <p className="text-xs font-medium uppercase tracking-wide text-neutral-500">7-day total</p>
              <p className="mt-1 text-2xl font-bold text-neutral-900">{formatValueFull(def.seriesKind ?? def.valueKind, stats.total)}</p>
              <p className="mt-1 text-xs text-neutral-400">Sum across last 7 days</p>
            </Card>
            <Card>
              <p className="text-xs font-medium uppercase tracking-wide text-neutral-500">7-day average · peak</p>
              <p className="mt-1 text-2xl font-bold text-neutral-900">
                {formatValue(def.seriesKind ?? def.valueKind, stats.avg)}
                <span className="ml-2 text-base font-medium text-neutral-500">·</span>
                <span className="ml-2 text-base font-semibold text-emerald-600">{formatValue(def.seriesKind ?? def.valueKind, stats.peak)}</span>
              </p>
              <p className="mt-1 text-xs text-neutral-400">Mean per day · best day</p>
            </Card>
          </>
        )}
      </section>

      {def.seriesKey && (
        <Card>
          <CardHeader>
            <CardTitle>Last 7 days · {def.title.toLowerCase()}</CardTitle>
          </CardHeader>
          <div className="flex h-56 items-end gap-2">
            {revenue_series.map((point) => {
              const v = Number((point as Record<string, unknown>)[def.seriesKey!] ?? 0);
              const h = v > 0 ? Math.max(4, (v / maxSeries) * 100) : 2;
              return (
                <div key={point.date} className="group flex flex-1 flex-col items-center gap-2" title={`${point.date} · ${formatValueFull(def.seriesKind ?? def.valueKind, v)}`}>
                  <div className="flex w-full flex-1 flex-col justify-end">
                    <div className="w-full rounded-t-lg bg-brand-500 transition-all group-hover:bg-brand-600" style={{ height: `${h}%` }} />
                  </div>
                  <span className="text-[10px] font-medium text-neutral-500">
                    {new Date(point.date).toLocaleDateString('en-IN', { weekday: 'short' })}
                  </span>
                  <span className="text-[10px] text-neutral-400">{formatValue(def.seriesKind ?? def.valueKind, v)}</span>
                </div>
              );
            })}
          </div>
        </Card>
      )}

      <Card className="px-0 py-0">
        <CardHeader className="flex items-center justify-between px-5 pt-5">
          <CardTitle>
            {def.slice === 'vendors'
              ? 'Top vendors'
              : def.slice === 'orders'
              ? 'Recent orders'
              : def.slice === 'rides'
              ? 'Recent orders & rides'
              : def.slice === 'customers'
              ? 'Recent orders by customers'
              : def.slice === 'partners'
              ? 'Recent orders & assignments'
              : 'Details'}
          </CardTitle>
          <button
            type="button"
            onClick={() => alert('CSV export coming soon.')}
            className="inline-flex items-center gap-1 rounded-lg border border-ink-100 px-3 py-1.5 text-sm font-medium text-neutral-600 hover:bg-ink-50"
          >
            <Download className="h-4 w-4" /> Export CSV
          </button>
        </CardHeader>

        {def.slice === 'vendors' ? (
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>#</THeadCell>
                <THeadCell>Business</THeadCell>
                <THeadCell>Type</THeadCell>
                <THeadCell>Orders</THeadCell>
                <THeadCell>GOV</THeadCell>
                <THeadCell>Commission</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {top_vendors.length === 0 ? (
                <TRow>
                  <TCell>—</TCell>
                  <TCell>No data yet</TCell>
                  <TCell>—</TCell>
                  <TCell>—</TCell>
                  <TCell>—</TCell>
                  <TCell>—</TCell>
                </TRow>
              ) : (
                top_vendors.map((v, i) => (
                  <TRow key={v.id} onClick={() => navigate(`/vendors/${v.id}`)}>
                    <TCell>{i + 1}</TCell>
                    <TCell className="font-semibold">{v.business_name}</TCell>
                    <TCell className="capitalize">{v.vendor_type}</TCell>
                    <TCell>{formatNumber(v.orders_count)}</TCell>
                    <TCell>{formatCurrency(v.gross_order_value)}</TCell>
                    <TCell className="font-semibold text-emerald-600">{formatCurrency(v.commission)}</TCell>
                  </TRow>
                ))
              )}
            </TBody>
          </Table>
        ) : (
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Order</THeadCell>
                <THeadCell>Customer</THeadCell>
                <THeadCell>Vendor</THeadCell>
                <THeadCell>Total</THeadCell>
                <THeadCell>Status</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {recent_orders.length === 0 ? (
                <TRow>
                  <TCell>—</TCell>
                  <TCell>No orders yet</TCell>
                  <TCell>—</TCell>
                  <TCell>—</TCell>
                  <TCell>—</TCell>
                </TRow>
              ) : (
                recent_orders.map((o) => (
                  <TRow key={o.id} onClick={() => navigate(`/orders?focus=${o.id}`)}>
                    <TCell>
                      <span className="font-semibold text-neutral-900">{o.order_number}</span>
                      <span className="block text-xs text-neutral-400">{formatDateTime(o.created_at)}</span>
                    </TCell>
                    <TCell>{o.user?.name ?? '—'}</TCell>
                    <TCell>
                      {o.vendor?.business_name ?? '—'}
                      <span className="block text-xs capitalize text-neutral-400">{o.vendor?.vendor_type}</span>
                    </TCell>
                    <TCell className="font-semibold">{formatCurrency(o.total_amount)}</TCell>
                    <TCell>
                      <OrderStatusBadge status={o.status} />
                    </TCell>
                  </TRow>
                ))
              )}
            </TBody>
          </Table>
        )}
      </Card>

      <p className="text-center text-xs text-neutral-400">
        Report template · deeper filters, date range and CSV export land in the next pass.
      </p>
    </>
  );
}
