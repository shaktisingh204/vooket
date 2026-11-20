import { Fragment, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import { ChevronDown, ChevronUp, RefreshCw, RotateCcw, Search, XCircle } from 'lucide-react';
import { ridesAdminApi } from '@/repositories/ops';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Modal } from '@/components/ui/modal';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { RideStatusBadge, StatusBadge } from '@/components/ui/status';
import { LiveEtaChip } from '@/components/live/LiveEta';
import { toast } from '@/components/ui/toast';
import { formatCurrency, formatDateTime } from '@/lib/utils';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';
import type { AdminRide, AdminRideDetail } from '@/typings/ops';

const RIDE_STATUSES = [
  'ACTIVE',
  'REQUESTING',
  'DRIVER_ASSIGNED',
  'DRIVER_ARRIVING',
  'DRIVER_ARRIVED',
  'IN_PROGRESS',
  'COMPLETED',
  'CANCELLED',
  'NO_DRIVER_FOUND',
];

const TERMINAL = ['COMPLETED', 'CANCELLED', 'NO_DRIVER_FOUND'];

const label = (s: string) => s.toLowerCase().replace(/_/g, ' ');

export function RidesPage() {
  const qc = useQueryClient();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('');
  const [params, setParams] = useSearchParams();
  // `?search=RIDE_…` deep-links from a support ticket to its ride.
  const [query, setQuery] = useState(() => params.get('search') ?? '');
  const [search, setSearch] = useState(() => params.get('search') ?? '');
  const [expandedId, setExpandedId] = useState<number | null>(null);
  const [cancelFor, setCancelFor] = useState<AdminRide | null>(null);
  const driverId = Number(params.get('driver_id')) || null;
  const driverName = params.get('driver_name');
  // `?user_id=` comes from a customer's "View all rides" link.
  const userId = Number(params.get('user_id')) || null;
  const userName = params.get('user_name');

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-rides', page, status, search, driverId, userId],
    queryFn: () =>
      ridesAdminApi.list({ page, status: status || null, search: search || null, driver_id: driverId, user_id: userId }),
    refetchInterval: 15000,
  });

  return (
    <>
      <PageHeader title="Rides" description="Every ride booking with its own id space, status and fare" />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        {driverId && (
          <Button
            size="sm"
            variant="outline"
            onClick={() => {
              setParams({});
              setPage(1);
            }}
          >
            Driven by {driverName ?? `driver #${driverId}`} · Clear
          </Button>
        )}
        {userId && (
          <Button
            size="sm"
            variant="outline"
            onClick={() => {
              setParams({});
              setPage(1);
            }}
          >
            Booked by {userName ?? `customer #${userId}`} · Clear
          </Button>
        )}
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            placeholder="Ride number, customer or driver…"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                setSearch(query.trim());
                setPage(1);
              }
            }}
            className="w-72 pl-9"
          />
        </div>
        <select
          aria-label="Filter by status"
          className="h-10 rounded-lg border border-ink-200 bg-white px-3 text-sm"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All statuses</option>
          {RIDE_STATUSES.map((s) => (
            <option key={s} value={s}>
              {s === 'ACTIVE' ? 'active (live)' : label(s)}
            </option>
          ))}
        </select>
        <Button variant="outline" size="sm" onClick={() => void refetch()} disabled={isFetching}>
          <RefreshCw className="h-4 w-4" /> Refresh
        </Button>
      </div>

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState message="Failed to load rides" onRetry={() => void refetch()} />
        ) : (
          <>
            <Table>
              <THead>
                <THeadRow>
                  <THeadCell>Ride</THeadCell>
                  <THeadCell>Customer</THeadCell>
                  <THeadCell>Driver</THeadCell>
                  <THeadCell>Route</THeadCell>
                  <THeadCell>Fare</THeadCell>
                  <THeadCell>Payment</THeadCell>
                  <THeadCell>Status</THeadCell>
                  <THeadCell className="text-right">Actions</THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.length === 0 && (
                  <TRow>
                    <TCell colSpan={8} className="text-center text-neutral-400">
                      No rides found.
                    </TCell>
                  </TRow>
                )}
                {data.data.map((r) => {
                  const expanded = expandedId === r.id;
                  return (
                    <Fragment key={r.id}>
                      <TRow>
                        <TCell>
                          <p className="font-semibold text-neutral-900">{r.ride_number}</p>
                          <p className="text-xs text-neutral-400">{formatDateTime(r.created_at)}</p>
                        </TCell>
                        <TCell className="text-sm">{r.user?.name ?? '—'}</TCell>
                        <TCell className="text-sm">
                          <p className="font-medium text-neutral-800">{r.driver?.name ?? 'Unassigned'}</p>
                          <p className="text-xs text-neutral-400">
                            {r.vehicle_type ?? '—'}
                            {r.driver?.vehicle_number ? ` · ${r.driver.vehicle_number}` : ''}
                          </p>
                        </TCell>
                        <TCell className="max-w-[220px] text-xs text-neutral-600">
                          <p className="truncate">{r.pickup.address ?? '—'}</p>
                          <p className="truncate text-neutral-400">→ {r.drop.address ?? '—'}</p>
                        </TCell>
                        <TCell className="font-medium">{formatCurrency(r.total_amount)}</TCell>
                        <TCell>
                          <p className="text-sm capitalize">{r.payment_method ?? '—'}</p>
                          <p className="text-xs text-neutral-400">{r.payment_status.toLowerCase()}</p>
                        </TCell>
                        <TCell>
                          <RideStatusBadge status={r.status} />
                        </TCell>
                        <TCell className="whitespace-nowrap text-right">
                          {!TERMINAL.includes(r.status) && (
                            <button
                              type="button"
                              onClick={() => setCancelFor(r)}
                              className="mr-2 inline-flex h-8 items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-2.5 text-xs font-semibold text-rose-700 hover:bg-rose-100"
                            >
                              <XCircle className="h-3.5 w-3.5" /> Cancel
                            </button>
                          )}
                          <button
                            type="button"
                            onClick={() => setExpandedId(expanded ? null : r.id)}
                            className="inline-flex h-8 items-center gap-1 rounded-lg border border-ink-200 bg-white px-2 text-xs font-medium text-neutral-700 hover:bg-neutral-50"
                          >
                            {expanded ? <ChevronUp className="h-3.5 w-3.5" /> : <ChevronDown className="h-3.5 w-3.5" />}
                            Details
                          </button>
                        </TCell>
                      </TRow>
                      {expanded && <RideDetail id={r.id} />}
                    </Fragment>
                  );
                })}
              </TBody>
            </Table>
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </>
        )}
      </Card>

      {cancelFor && (
        <CancelRideModal
          ride={cancelFor}
          onClose={() => setCancelFor(null)}
          onDone={() => {
            setCancelFor(null);
            void qc.invalidateQueries({ queryKey: ['admin-rides'] });
            void qc.invalidateQueries({ queryKey: ['admin-ride', cancelFor.id] });
            void qc.invalidateQueries({ queryKey: ['admin-live'] });
          }}
        />
      )}
    </>
  );
}

function RideDetail({ id }: { id: number }) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['admin-ride', id],
    queryFn: () => ridesAdminApi.get(id),
  });

  return (
    <TRow>
      <TCell colSpan={8} className="bg-neutral-50/70 px-6 py-4">
        {isLoading ? (
          <Skeleton rows={4} />
        ) : isError || !data ? (
          <p className="text-sm text-rose-600">Could not load ride detail.</p>
        ) : (
          <div className="grid gap-4 md:grid-cols-3">
            <div className="rounded-lg border border-neutral-200 bg-white p-3 text-sm">
              <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">Fare breakdown</p>
              {Object.entries(data.fare_breakdown).map(([k, v]) => (
                <p key={k} className="flex justify-between">
                  <span className="capitalize text-neutral-500">{k.replace(/_/g, ' ')}</span>
                  <span>{formatCurrency(v || 0)}</span>
                </p>
              ))}
              <p className="mt-2 flex justify-between border-t border-neutral-100 pt-2 font-semibold">
                <span>Total</span>
                <span>{formatCurrency(data.total_amount)}</span>
              </p>
              {data.driver_earning !== null && (
                <p className="mt-1 flex justify-between text-xs text-neutral-500">
                  <span>Driver earning / commission</span>
                  <span>
                    {formatCurrency(data.driver_earning)} / {formatCurrency(data.admin_commission ?? 0)}
                  </span>
                </p>
              )}
              <p className="mt-2 text-xs text-neutral-500">
                {data.distance_km ?? '—'} km · {data.duration_min ?? '—'} min · OTP {data.otp_verified ? 'verified' : 'not verified'}
              </p>
              <LiveEtaChip eta={data.live_eta} className="mt-2" />
              {data.cancelled_at && (
                <p className="mt-2 text-xs text-rose-600">
                  Cancelled by {data.cancelled_by_type ?? '—'} {formatDateTime(data.cancelled_at)}: {data.cancel_reason ?? '—'}
                </p>
              )}
            </div>
            <div className="rounded-lg border border-neutral-200 bg-white p-3 text-sm">
              <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">Status timeline</p>
              {data.status_history.length === 0 ? (
                <p className="text-neutral-400">No history</p>
              ) : (
                <ol className="space-y-1.5">
                  {data.status_history.map((h, i) => (
                    <li key={i} className="text-xs">
                      <span className="font-medium capitalize text-neutral-800">{label(h.status)}</span>
                      <span className="text-neutral-400"> · {formatDateTime(h.created_at)}</span>
                      {h.notes && <p className="text-neutral-500">{h.notes}</p>}
                    </li>
                  ))}
                </ol>
              )}
            </div>
            <div className="rounded-lg border border-neutral-200 bg-white p-3 text-sm">
              <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">Payments</p>
              {data.payments.length === 0 ? (
                <p className="text-neutral-400">No gateway payments</p>
              ) : (
                data.payments.map((p) => (
                  <div key={p.id} className="mb-2 flex items-center justify-between gap-2 text-xs">
                    <span>
                      {p.payment_number} · {p.gateway ?? p.method ?? '—'}
                      {p.failure_reason && <span className="block text-rose-600">{p.failure_reason}</span>}
                    </span>
                    <span className="flex items-center gap-2">
                      {formatCurrency(p.amount)} <StatusBadge status={p.status.toLowerCase()} />
                    </span>
                  </div>
                ))
              )}
              <p className="mt-2 text-xs text-neutral-500">
                Customer: {data.user?.name ?? '—'} {data.user?.phone ? `(${data.user.phone})` : ''}
                <br />
                Driver: {data.driver?.name ?? '—'} {data.driver?.phone ? `(${data.driver.phone})` : ''}
              </p>
            </div>
            <RideIssues ride={data} />
          </div>
        )}
      </TCell>
    </TRow>
  );
}

/** SOS incidents, support tickets and refunds for one ride, plus the admin refund action. */
function RideIssues({ ride }: { ride: AdminRideDetail }) {
  const profile = useAuthStore((s) => s.profile);
  const canRefund = hasPermission(profile, 'rides.refund');
  const [refundOpen, setRefundOpen] = useState(false);
  const sos = ride.sos_incidents ?? [];
  const tickets = ride.support_tickets ?? [];
  const refunds = ride.refunds ?? [];
  const summary = ride.refund_summary;

  return (
    <>
      <div className="rounded-lg border border-neutral-200 bg-white p-3 text-sm" aria-label="SOS incidents">
        <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">SOS incidents ({sos.length})</p>
        {sos.length === 0 ? (
          <p className="text-neutral-400">No SOS raised on this ride</p>
        ) : (
          <ul className="space-y-1.5">
            {sos.map((s) => (
              <li key={s.id} className="text-xs">
                <span className="flex items-center gap-2">
                  <StatusBadge status={s.status} />
                  <span className="text-neutral-400">{formatDateTime(s.created_at)}</span>
                </span>
                {s.message && <p className="text-neutral-600">{s.message}</p>}
                {s.admin_notes && <p className="text-neutral-500">Note: {s.admin_notes}</p>}
              </li>
            ))}
          </ul>
        )}
        {sos.length > 0 && (
          <Link to="/sos-incidents" className="mt-2 inline-block text-xs font-medium text-blue-700 hover:underline">
            Open SOS queue
          </Link>
        )}
      </div>
      <div className="rounded-lg border border-neutral-200 bg-white p-3 text-sm" aria-label="Support tickets">
        <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">Support tickets ({tickets.length})</p>
        {tickets.length === 0 ? (
          <p className="text-neutral-400">No tickets raised about this ride</p>
        ) : (
          <ul className="space-y-1.5">
            {tickets.map((t) => (
              <li key={t.id} className="text-xs">
                <Link to={`/support-tickets?ticket=${t.id}`} className="font-semibold text-blue-700 hover:underline">
                  {t.ticket_number}
                </Link>{' '}
                · {label(t.status)} · {t.priority}
                <p className="text-neutral-600">{t.subject}</p>
                <p className="text-neutral-400">
                  {t.raised_by?.name ?? '—'}
                  {t.raised_by?.user_type ? ` (${t.raised_by.user_type})` : ''} · {formatDateTime(t.created_at)}
                </p>
              </li>
            ))}
          </ul>
        )}
      </div>
      <div className="rounded-lg border border-neutral-200 bg-white p-3 text-sm" aria-label="Refunds">
        <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-neutral-400">Refunds ({refunds.length})</p>
        {refunds.length === 0 ? (
          <p className="text-neutral-400">No refunds</p>
        ) : (
          refunds.map((r) => (
            <div key={r.id} className="mb-2 flex items-center justify-between gap-2 text-xs">
              <span>
                {r.refund_number} · {r.destination ?? '—'}
                {r.ticket_id ? ` · ticket #${r.ticket_id}` : ''}
                {r.notes && <span className="block text-neutral-500">{r.notes}</span>}
              </span>
              <span className="flex items-center gap-2">
                {formatCurrency(r.amount)} <StatusBadge status={r.status.toLowerCase()} />
              </span>
            </div>
          ))
        )}
        {summary && (
          <p className="mt-2 text-xs text-neutral-500">
            Paid {formatCurrency(summary.original_paid_amount)} · refunded {formatCurrency(summary.previously_refunded_amount)} · refundable{' '}
            {formatCurrency(summary.remaining_refundable_amount)}
          </p>
        )}
        {summary && !summary.can_approve_refund && summary.approval_block_reason && (
          <p className="mt-1 text-xs text-neutral-400">{summary.approval_block_reason}</p>
        )}
        {summary?.can_approve_refund && canRefund && (
          <Button size="sm" variant="outline" className="mt-2" onClick={() => setRefundOpen(true)}>
            <RotateCcw className="h-3.5 w-3.5" /> Refund ride
          </Button>
        )}
      </div>
      {refundOpen && summary && <RefundRideModal ride={ride} onClose={() => setRefundOpen(false)} />}
    </>
  );
}

const DESTINATION_LABEL: Record<string, string> = {
  wallet: 'Customer wallet',
  original_payment: 'Original payment method',
};

function newIdempotencyKey(): string {
  return `ride-refund-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}

function RefundRideModal({ ride, onClose }: { ride: AdminRideDetail; onClose: () => void }) {
  const qc = useQueryClient();
  const summary = ride.refund_summary!;
  const destinations = summary.allowed_destinations.length > 0 ? summary.allowed_destinations : ['wallet'];
  const [amount, setAmount] = useState(String(summary.remaining_refundable_amount));
  const [reason, setReason] = useState('');
  const [destination, setDestination] = useState(destinations[0]);
  // One key per modal: a double submit or retry returns the same refund.
  const [idempotencyKey] = useState(newIdempotencyKey);
  const amountNum = Number(amount);
  const invalid = !Number.isFinite(amountNum) || amountNum <= 0 || amountNum > summary.remaining_refundable_amount + 1e-9;

  const mutation = useMutation({
    mutationFn: () => ridesAdminApi.refund(ride.id, { amount: amountNum, reason: reason.trim(), destination }, idempotencyKey),
    onSuccess: () => {
      toast(`Refund issued for ride ${ride.ride_number}`);
      void qc.invalidateQueries({ queryKey: ['admin-ride', ride.id] });
      void qc.invalidateQueries({ queryKey: ['admin-rides'] });
      onClose();
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Refund failed', 'error'),
  });

  return (
    <Modal
      open
      onOpenChange={(open) => !open && onClose()}
      title={`Refund ride ${ride.ride_number}`}
      description={`Up to ${formatCurrency(summary.remaining_refundable_amount)} can be refunded. The driver earning is kept.`}
    >
      <label htmlFor="ride-refund-amount" className="mb-1 block text-sm font-medium text-neutral-700">
        Amount
      </label>
      <Input id="ride-refund-amount" type="number" value={amount} onChange={(e) => setAmount(e.target.value)} />
      <label htmlFor="ride-refund-destination" className="mb-1 mt-3 block text-sm font-medium text-neutral-700">
        Refund to
      </label>
      <select
        id="ride-refund-destination"
        className="h-10 w-full rounded-lg border border-ink-200 bg-white px-3 text-sm"
        value={destination}
        onChange={(e) => setDestination(e.target.value)}
      >
        {destinations.map((d) => (
          <option key={d} value={d}>
            {DESTINATION_LABEL[d] ?? d}
          </option>
        ))}
      </select>
      <label htmlFor="ride-refund-reason" className="mb-1 mt-3 block text-sm font-medium text-neutral-700">
        Reason
      </label>
      <textarea
        id="ride-refund-reason"
        className="min-h-[80px] w-full rounded-lg border border-ink-200 p-3 text-sm"
        value={reason}
        onChange={(e) => setReason(e.target.value)}
        placeholder="e.g. Driver took a longer route; customer overcharged"
      />
      <div className="mt-4 flex justify-end gap-2">
        <Button variant="outline" onClick={onClose}>
          Close
        </Button>
        <Button disabled={invalid || reason.trim().length < 3 || mutation.isPending} onClick={() => mutation.mutate()}>
          {mutation.isPending ? 'Refunding…' : 'Issue refund'}
        </Button>
      </div>
    </Modal>
  );
}

function CancelRideModal({ ride, onClose, onDone }: { ride: AdminRide; onClose: () => void; onDone: () => void }) {
  const [reason, setReason] = useState('');
  // A paid ride can only be cancelled together with a refund of the captured
  // payment; the backend refuses a plain cancel for it.
  const isPaid = (ride.payment_status ?? '').toUpperCase() === 'PAID';
  const [refund, setRefund] = useState(isPaid);
  const mutation = useMutation({
    mutationFn: () => ridesAdminApi.cancel(ride.id, reason.trim(), refund),
    onSuccess: () => {
      toast(`Ride ${ride.ride_number} cancelled`);
      onDone();
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Cancel failed', 'error'),
  });

  return (
    <Modal
      open
      onOpenChange={(open) => !open && onClose()}
      title={`Cancel ride ${ride.ride_number}`}
      description="The driver is released and the customer is not charged a cancellation fee."
    >
      <label htmlFor="ride-cancel-reason" className="mb-1 block text-sm font-medium text-neutral-700">
        Reason
      </label>
      <textarea
        id="ride-cancel-reason"
        className="min-h-[90px] w-full rounded-lg border border-ink-200 p-3 text-sm"
        value={reason}
        onChange={(e) => setReason(e.target.value)}
        placeholder="e.g. Customer reported safety issue"
      />
      {isPaid && (
        <label className="mt-3 flex items-start gap-2 text-sm text-neutral-700">
          <input type="checkbox" className="mt-0.5" checked={refund} onChange={(e) => setRefund(e.target.checked)} />
          <span>
            Refund the customer's payment to its original source. Required for a paid ride; rides paid in cash must be
            reconciled with the driver first.
          </span>
        </label>
      )}
      <div className="mt-4 flex justify-end gap-2">
        <Button variant="outline" onClick={onClose}>
          Keep ride
        </Button>
        <Button
          variant="danger"
          disabled={reason.trim().length < 3 || (isPaid && !refund) || mutation.isPending}
          onClick={() => mutation.mutate()}
        >
          {mutation.isPending ? 'Cancelling…' : 'Cancel ride'}
        </Button>
      </div>
    </Modal>
  );
}
