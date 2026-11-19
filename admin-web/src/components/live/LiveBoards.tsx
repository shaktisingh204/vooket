import { useCallback } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { Activity, Bike, CarTaxiFront, ReceiptText } from 'lucide-react';
import { liveOpsApi } from '@/repositories/ops';
import { usePrivateChannel } from '@/lib/realtime';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { StatCard } from '@/components/ui/stat';
import { Skeleton } from '@/components/ui/state';
import { OrderStatusBadge } from '@/components/ui/status';
import { formatCurrency, formatNumber, timeFromNow } from '@/lib/utils';
import { cn } from '@/lib/utils';
import { LiveEtaChip } from './LiveEta';

const LIVE_EVENTS = ['order.status', 'order.new', 'order.cancelled', 'ride.status', 'offer.new'];

/**
 * Live operations boards. Subscribes to the private `admin` Reverb channel and
 * refetches the snapshot on every event; when realtime is not connected it
 * polls GET /admin/dashboard/live every 10 seconds instead.
 */
export function LiveBoards() {
  const qc = useQueryClient();

  const onEvent = useCallback(() => {
    void qc.invalidateQueries({ queryKey: ['admin-live'] });
  }, [qc]);

  const realtime = usePrivateChannel('admin', LIVE_EVENTS, onEvent);
  const live = realtime === 'connected';

  const { data, isLoading, isError } = useQuery({
    queryKey: ['admin-live'],
    queryFn: liveOpsApi.snapshot,
    refetchInterval: live ? 60_000 : 10_000,
    refetchIntervalInBackground: false,
  });

  return (
    <>
      <div className="flex items-center gap-2 text-xs text-neutral-500">
        <span className={cn('h-2 w-2 rounded-full', live ? 'animate-pulse bg-emerald-500' : 'bg-amber-400')} />
        {live ? 'Live via realtime' : 'Refreshing every 10s (realtime not connected)'}
      </div>

      <section className="grid grid-cols-2 gap-4 md:grid-cols-4">
        <StatCard label="Active orders" value={data ? formatNumber(data.active_orders) : '—'} icon={ReceiptText} tone="brand" />
        <StatCard label="Active rides" value={data ? formatNumber(data.active_rides) : '—'} icon={CarTaxiFront} tone="violet" />
        <StatCard label="Online partners" value={data ? formatNumber(data.online_partners) : '—'} icon={Bike} tone="success" />
        <StatCard label="Online drivers" value={data ? formatNumber(data.online_drivers) : '—'} icon={Activity} tone="accent" />
      </section>

      <section className="grid gap-6 xl:grid-cols-2">
        <Card>
          <CardHeader className="flex flex-row items-center justify-between">
            <CardTitle>Live orders</CardTitle>
            <Link to="/orders" className="text-xs font-semibold text-brand-600 hover:underline">
              All orders
            </Link>
          </CardHeader>
          {isLoading ? (
            <Skeleton rows={4} />
          ) : isError || !data ? (
            <p className="text-sm text-neutral-400">Live board unavailable.</p>
          ) : data.orders.length === 0 ? (
            <p className="text-sm text-neutral-400">No active orders right now.</p>
          ) : (
            <ul className="max-h-80 divide-y divide-ink-100 overflow-y-auto">
              {data.orders.map((o) => (
                <li key={o.id} className="flex items-center justify-between gap-3 py-2.5">
                  <div className="min-w-0">
                    <p className="truncate text-sm font-semibold text-neutral-900">
                      {o.order_number}
                      <span className="ml-2 text-xs font-medium capitalize text-neutral-400">{o.order_type}</span>
                    </p>
                    <p className="truncate text-xs text-neutral-500">
                      {o.vendor?.business_name ?? '—'} · {o.user?.name ?? '—'} · {o.updated_at ? timeFromNow(o.updated_at) : ''}
                    </p>
                  </div>
                  <div className="flex shrink-0 items-center gap-2">
                    <LiveEtaChip eta={o.live_eta} />
                    <span className="text-xs font-medium text-neutral-700">{formatCurrency(o.total_amount)}</span>
                    <OrderStatusBadge status={o.status} />
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Card>

        <Card>
          <CardHeader className="flex flex-row items-center justify-between">
            <CardTitle>Live rides</CardTitle>
            <Link to="/rides" className="text-xs font-semibold text-brand-600 hover:underline">
              All rides
            </Link>
          </CardHeader>
          {isLoading ? (
            <Skeleton rows={4} />
          ) : isError || !data ? (
            <p className="text-sm text-neutral-400">Live board unavailable.</p>
          ) : data.rides.length === 0 ? (
            <p className="text-sm text-neutral-400">No active rides right now.</p>
          ) : (
            <ul className="max-h-80 divide-y divide-ink-100 overflow-y-auto">
              {data.rides.map((r) => (
                <li key={r.id} className="flex items-center justify-between gap-3 py-2.5">
                  <div className="min-w-0">
                    <p className="truncate text-sm font-semibold text-neutral-900">
                      {r.ride_number}
                      <span className="ml-2 text-xs font-medium text-neutral-400">{r.vehicle_type ?? ''}</span>
                    </p>
                    <p className="truncate text-xs text-neutral-500">
                      {r.pickup_address ?? '—'} → {r.destination_address ?? '—'}
                    </p>
                    <p className="truncate text-xs text-neutral-400">
                      {r.user?.name ?? '—'} · driver {r.driver?.name ?? 'searching…'}
                    </p>
                  </div>
                  <div className="flex shrink-0 items-center gap-2">
                    <LiveEtaChip eta={r.live_eta} />
                    <OrderStatusBadge status={r.status} />
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </section>
    </>
  );
}
