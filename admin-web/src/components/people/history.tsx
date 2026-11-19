import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { ArrowLeft } from 'lucide-react';
import { Card } from '@/components/ui/card';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { OrderStatusBadge, RideStatusBadge } from '@/components/ui/status';
import { formatCurrency, formatDateTime } from '@/lib/utils';
import type { UserHistoryOrder, UserHistoryRide } from '@/repositories/management';

export function BackLink({ to, label }: { to: string; label: string }) {
  return (
    <Link to={to} className="mb-3 inline-flex items-center gap-1.5 text-sm font-medium text-neutral-500 hover:text-neutral-900">
      <ArrowLeft className="h-4 w-4" /> {label}
    </Link>
  );
}

export function InfoGrid({ rows }: { rows: Array<[string, ReactNode]> }) {
  return (
    <dl className="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
      {rows.map(([label, value]) => (
        <div key={label} className="min-w-0">
          <dt className="text-xs font-medium text-neutral-400">{label}</dt>
          <dd className="truncate text-sm text-neutral-900">{value ?? '—'}</dd>
        </div>
      ))}
    </dl>
  );
}

export function OrderHistory({ title, orders, action }: { title: string; orders: UserHistoryOrder[]; action?: ReactNode }) {
  return (
    <Card className="px-0 py-0">
      <div className="flex items-center justify-between gap-3 border-b border-ink-100 px-5 py-3">
        <p className="text-sm font-semibold text-neutral-900">{title}</p>
        {action}
      </div>
      {orders.length === 0 ? (
        <p className="px-5 py-6 text-sm text-neutral-400">No orders yet.</p>
      ) : (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Order</THeadCell>
              <THeadCell>Type</THeadCell>
              <THeadCell>Status</THeadCell>
              <THeadCell className="text-right">Amount</THeadCell>
              <THeadCell>Placed</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {orders.map((o) => (
              <TRow key={o.id}>
                <TCell className="font-semibold">{o.order_number}</TCell>
                <TCell className="capitalize">{o.order_type ?? '—'}</TCell>
                <TCell>
                  <OrderStatusBadge status={o.status} />
                </TCell>
                <TCell className="text-right">{formatCurrency(o.total_amount ?? 0)}</TCell>
                <TCell className="text-xs text-neutral-500">{formatDateTime(o.created_at)}</TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
    </Card>
  );
}

export function RideHistory({ title, rides, action }: { title: string; rides: UserHistoryRide[]; action?: ReactNode }) {
  return (
    <Card className="px-0 py-0">
      <div className="flex items-center justify-between gap-3 border-b border-ink-100 px-5 py-3">
        <p className="text-sm font-semibold text-neutral-900">{title}</p>
        {action}
      </div>
      {rides.length === 0 ? (
        <p className="px-5 py-6 text-sm text-neutral-400">No rides yet.</p>
      ) : (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Ride</THeadCell>
              <THeadCell>Route</THeadCell>
              <THeadCell>Status</THeadCell>
              <THeadCell className="text-right">Fare</THeadCell>
              <THeadCell>Requested</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {rides.map((r) => (
              <TRow key={r.id}>
                <TCell className="font-semibold">{r.ride_number}</TCell>
                <TCell>
                  <p className="max-w-[18rem] truncate text-xs">{r.pickup_address ?? '—'}</p>
                  <p className="max-w-[18rem] truncate text-xs text-neutral-400">{r.destination_address ?? '—'}</p>
                </TCell>
                <TCell>
                  <RideStatusBadge status={r.status} />
                </TCell>
                <TCell className="text-right">{formatCurrency(r.final_fare ?? r.estimated_fare ?? 0)}</TCell>
                <TCell className="text-xs text-neutral-500">{formatDateTime(r.created_at)}</TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
    </Card>
  );
}
