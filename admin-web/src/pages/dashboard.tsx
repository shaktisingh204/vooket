import { useQuery } from '@tanstack/react-query';
import { Link, useNavigate } from 'react-router-dom';
import {
  ReceiptText,
  TrendingUp,
  Store,
  Users,
  Wallet,
  PackageCheck,
  ArrowRight,
  Bike,
  CarTaxiFront,
  UtensilsCrossed,
  ShoppingBag,
  Warehouse,
  AlertTriangle,
} from 'lucide-react';
import { LiveBoards } from '@/components/live/LiveBoards';
import { dashboardApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { StatCard } from '@/components/ui/stat';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { OrderStatusBadge } from '@/components/ui/status';
import { formatCurrency, formatCompactCurrency, formatNumber, formatDateTime } from '@/lib/utils';

export function DashboardPage() {
  const navigate = useNavigate();
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-dashboard'],
    queryFn: () => dashboardApi.get(7),
  });

  if (isLoading) return <Skeleton className="h-[520px]" />;
  if (isError || !data) {
    return (
      <div className="flex min-h-[50vh] items-center justify-center">
        <ErrorState message="Failed to load dashboard" onRetry={() => refetch()} />
      </div>
    );
  }

  const { counts, revenue_series, order_status_distribution, recent_orders, top_vendors } = data;
  const split = data.service_split;
  const splitTotal = split ? Math.max(1, split.food + split.grocery + split.ride) : 1;
  const issues = data.pending_issues;
  const issueRows: { label: string; value: number; to: string }[] = issues
    ? [
        { label: 'Open SOS incidents', value: issues.open_sos, to: '/sos-incidents' },
        { label: 'Vendors awaiting approval', value: issues.pending_vendors, to: '/vendors' },
        { label: 'Drivers awaiting KYC', value: issues.pending_drivers, to: '/riders' },
        { label: 'Delivery partners awaiting KYC', value: issues.pending_delivery_partners, to: '/delivery-partners' },
        { label: 'Open support tickets', value: issues.open_support_tickets, to: '/support-tickets' },
        { label: 'Refunds in queue', value: issues.pending_refunds, to: '/refunds' },
        { label: 'Failed payments today', value: issues.failed_payments_today, to: '/payments' },
      ]
    : [];
  const dayGross = (p: (typeof revenue_series)[number]) => Number(p.gross_order_value) + Number(p.ride_fare_value ?? 0);
  const maxRevenue = Math.max(1, ...revenue_series.map(dayGross));

  return (
    <>
      <PageHeader
        title="Dashboard"
        description="Live overview of the platform"
        actions={
          <Link to="/orders" className="text-sm font-semibold text-brand-600 hover:underline">
            View all orders
          </Link>
        }
      />

      <section className="grid grid-cols-2 gap-4 md:grid-cols-3 xl:grid-cols-6">
        <StatCard label="Today's Orders" value={formatNumber(counts.today_orders)} icon={ReceiptText} tone="brand" to="/reports/metric/today-orders" />
        <StatCard label="Today's Gross Order Value" value={formatCompactCurrency(counts.today_gross_order_value)} sub="food & grocery" icon={TrendingUp} tone="success" to="/reports/metric/today-gross-order-value" />
        <StatCard label="Total Gross Order Value" value={formatCompactCurrency(counts.total_gross_order_value)} sub="food & grocery" icon={Wallet} tone="accent" to="/reports/metric/total-gross-order-value" />
        <StatCard label="Today's Ride Fares" value={formatCompactCurrency(counts.today_ride_fare_value ?? 0)} sub="completed rides" icon={CarTaxiFront} tone="success" to="/reports/metric/today-ride-fares" />
        <StatCard label="Total Ride Fares" value={formatCompactCurrency(counts.total_ride_fare_value ?? 0)} sub="completed rides" icon={CarTaxiFront} tone="accent" to="/reports/metric/total-ride-fares" />
        <StatCard label="Today's Gross Value" value={formatCompactCurrency(counts.today_gross_value ?? counts.today_gross_order_value)} sub="orders + rides" icon={TrendingUp} tone="brand" to="/reports/metric/today-gross-value" />
        <StatCard label="Total Gross Value" value={formatCompactCurrency(counts.total_gross_value ?? counts.total_gross_order_value)} sub="orders + rides" icon={Wallet} tone="brand" to="/reports/metric/total-gross-value" />
        <StatCard label="Today's Platform Revenue" value={formatCompactCurrency(counts.today_platform_revenue)} sub="commission earned" icon={TrendingUp} tone="success" to="/reports/metric/today-platform-revenue" />
        <StatCard label="Total Platform Revenue" value={formatCompactCurrency(counts.total_platform_revenue)} sub="commission earned" icon={Wallet} tone="accent" to="/reports/metric/total-platform-revenue" />
        <StatCard
          label="Pending Vendors"
          value={formatNumber(counts.pending_vendors)}
          sub="awaiting approval"
          icon={Store}
          tone="violet"
          to="/reports/metric/pending-vendors"
        />
        <StatCard label="Customers" value={formatNumber(counts.total_users)} sub={`${formatNumber(counts.active_users)} active`} icon={Users} tone="slate" to="/reports/metric/customers" />
        <StatCard label="Delivered" value={formatNumber(counts.delivered_orders)} icon={PackageCheck} tone="success" to="/reports/metric/delivered" />
        <StatCard label="Delivery partners" value={formatNumber(counts.total_delivery_partners)} icon={Bike} tone="brand" to="/reports/metric/delivery-partners" />
        <StatCard label="Drivers" value={formatNumber(counts.total_drivers)} icon={CarTaxiFront} tone="violet" to="/reports/metric/drivers" />
        <StatCard label="Restaurants" value={formatNumber(counts.total_restaurants)} icon={UtensilsCrossed} tone="accent" to="/reports/metric/restaurants" />
        <StatCard label="Grocery stores" value={formatNumber(counts.total_stores)} icon={ShoppingBag} tone="success" to="/reports/metric/grocery-stores" />
        <StatCard label="Dark stores" value={formatNumber(counts.total_dark_stores ?? 0)} icon={Warehouse} tone="slate" to="/reports/metric/dark-stores" />
        <StatCard label="Rides today" value={formatNumber(counts.today_rides ?? 0)} sub={`${formatNumber(counts.total_rides ?? 0)} total`} icon={CarTaxiFront} tone="brand" to="/reports/metric/rides-today" />
      </section>

      <LiveBoards />

      <section className="grid gap-6 xl:grid-cols-3">
        <Card>
          <CardHeader>
            <CardTitle>Service split</CardTitle>
          </CardHeader>
          {split ? (
            <div className="space-y-3">
              {(
                [
                  ['Food', split.food, 'bg-brand-500'],
                  ['Grocery', split.grocery, 'bg-amber-500'],
                  ['Ride', split.ride, 'bg-violet-500'],
                ] as const
              ).map(([name, value, color]) => {
                const pct = Math.round((value / splitTotal) * 100);
                return (
                  <div key={name}>
                    <div className="mb-1 flex items-center justify-between text-xs">
                      <span className="font-medium text-neutral-700">{name}</span>
                      <span className="text-neutral-500">
                        {formatNumber(value)} · {pct}%
                      </span>
                    </div>
                    <div className="h-2 overflow-hidden rounded-full bg-neutral-100">
                      <div className={`h-full rounded-full ${color}`} style={{ width: `${pct}%` }} />
                    </div>
                  </div>
                );
              })}
            </div>
          ) : (
            <p className="text-sm text-neutral-400">Not available.</p>
          )}
        </Card>

        <Card className="xl:col-span-2">
          <CardHeader>
            <CardTitle>Pending issues</CardTitle>
          </CardHeader>
          {issueRows.length === 0 ? (
            <p className="text-sm text-neutral-400">Not available.</p>
          ) : (
            <div className="grid gap-2 sm:grid-cols-2">
              {issueRows.map((row) => (
                <Link
                  key={row.label}
                  to={row.to}
                  className={`flex items-center justify-between rounded-xl border px-3 py-2.5 text-sm transition-colors hover:bg-ink-50 ${
                    row.value > 0 ? 'border-amber-200 bg-amber-50/60' : 'border-ink-100'
                  }`}
                >
                  <span className="flex items-center gap-2 text-neutral-700">
                    {row.value > 0 && <AlertTriangle className="h-4 w-4 text-amber-600" />}
                    {row.label}
                  </span>
                  <span className="font-semibold text-neutral-900">{formatNumber(row.value)}</span>
                </Link>
              ))}
            </div>
          )}
        </Card>
      </section>

      <section className="grid gap-6 xl:grid-cols-3">
        <Card className="xl:col-span-2">
          <CardHeader>
            <CardTitle>Orders, rides & gross value — last 7 days</CardTitle>
          </CardHeader>
          <div className="mb-2 flex gap-4 text-xs text-neutral-500">
            <span className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm bg-brand-500" /> Order value</span>
            <span className="flex items-center gap-1.5"><span className="h-2.5 w-2.5 rounded-sm bg-violet-500" /> Ride fares</span>
          </div>
          <div className="flex h-56 items-end gap-2">
            {revenue_series.map((point) => (
              <div key={point.date} className="group flex flex-1 flex-col items-center gap-2">
                <div
                  className="flex w-full flex-1 flex-col justify-end"
                  title={`${formatCurrency(point.gross_order_value)} orders · ${formatCurrency(point.ride_fare_value ?? 0)} rides`}
                >
                  {Number(point.ride_fare_value ?? 0) > 0 && (
                    <div className="w-full rounded-t-lg bg-violet-500 transition-all group-hover:bg-violet-600" style={{ height: `${(Number(point.ride_fare_value) / maxRevenue) * 100}%` }} />
                  )}
                  <div
                    className={`w-full bg-brand-500 transition-all group-hover:bg-brand-600 ${Number(point.ride_fare_value ?? 0) > 0 ? '' : 'rounded-t-lg'}`}
                    style={{ height: dayGross(point) > 0 ? `${(Number(point.gross_order_value) / maxRevenue) * 100}%` : '4%' }}
                  />
                </div>
                <span className="text-[10px] font-medium text-neutral-500">
                  {new Date(point.date).toLocaleDateString('en-IN', { weekday: 'short' })}
                </span>
              </div>
            ))}
          </div>
          <div className="mt-3 flex flex-wrap gap-4 border-t border-ink-100 pt-3 text-xs text-neutral-500">
            {revenue_series.map((point) => (
              <span key={point.date} className="flex items-center gap-1">
                <span className="font-semibold text-neutral-800">{formatNumber(point.orders)}</span> orders ·{' '}
                {formatCurrency(point.gross_order_value)} GV ·{' '}
                <span className="font-semibold text-neutral-800">{formatNumber(point.rides ?? 0)}</span> rides ·{' '}
                {formatCurrency(point.ride_fare_value ?? 0)} fares · {formatCurrency(point.commission)} commission
              </span>
            ))}
          </div>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Order status</CardTitle>
          </CardHeader>
          <div className="space-y-3">
            {order_status_distribution.slice(0, 6).map((row) => {
              const total = counts.total_orders || 1;
              const pct = Math.round((row.total / total) * 100);
              return (
                <div key={row.status}>
                  <div className="mb-1 flex items-center justify-between text-xs">
                    <span className="font-medium capitalize text-neutral-700">{row.status.toLowerCase()}</span>
                    <span className="text-neutral-500">
                      {formatNumber(row.total)} · {pct}%
                    </span>
                  </div>
                  <div className="h-2 overflow-hidden rounded-full bg-neutral-100">
                    <div className="h-full rounded-full bg-brand-500" style={{ width: `${pct}%` }} />
                  </div>
                </div>
              );
            })}
          </div>
        </Card>
      </section>

      <section className="grid gap-6 xl:grid-cols-3">
        <Card className="px-0 py-0 xl:col-span-2">
          <CardHeader className="px-5 pt-5">
            <CardTitle>Recent orders</CardTitle>
          </CardHeader>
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
              {recent_orders.map((o) => (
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
              ))}
            </TBody>
          </Table>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Top vendors by sales</CardTitle>
          </CardHeader>
          <div className="space-y-4">
            {top_vendors.map((v, i) => (
              <div key={v.id} className="flex items-center gap-3">
                <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-ink-50 text-xs font-bold text-neutral-600">
                  {i + 1}
                </span>
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-semibold text-neutral-900">{v.business_name}</p>
                  <p className="text-xs capitalize text-neutral-500">
                    {v.vendor_type === 'grocery' ? 'Grocery store' : 'Restaurant'} · {formatNumber(v.orders_count)} orders ·{' '}
                    {formatCompactCurrency(v.gross_order_value)} GV
                  </p>
                </div>
                <span className="text-sm font-semibold text-emerald-600">{formatCompactCurrency(v.commission)}</span>
              </div>
            ))}
          </div>
          <Link to="/vendors" className="mt-4 flex items-center gap-1 text-sm font-semibold text-brand-600 hover:underline">
            Manage vendors <ArrowRight className="h-4 w-4" />
          </Link>
        </Card>
      </section>
    </>
  );
}