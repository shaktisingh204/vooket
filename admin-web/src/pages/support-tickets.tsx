import { useState, useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import { supportTicketsApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Pagination } from '@/components/ui/pagination';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';
import { formatCurrency, formatDateTime } from '@/lib/utils';

const STATUS_OPTIONS: { value: string; label: string }[] = [
  { value: 'open,in_progress,pending,waiting_for_customer,waiting_for_vendor,waiting_for_driver', label: 'All active' },
  { value: 'open', label: 'Open' },
  { value: 'in_progress', label: 'In progress' },
  { value: 'pending', label: 'Pending' },
  { value: 'waiting_for_customer', label: 'Waiting for customer' },
  { value: 'resolved', label: 'Resolved' },
  { value: 'closed', label: 'Closed' },
  { value: 'rejected', label: 'Rejected' },
];

/** Mirrors the backend's allowed status transitions (Admin\SupportTicketController::TRANSITIONS). */
const TRANSITIONS: Record<string, string[]> = {
  open: ['in_progress', 'waiting_for_customer', 'resolved', 'closed', 'rejected'],
  in_progress: ['waiting_for_customer', 'resolved', 'closed', 'rejected'],
  pending: ['in_progress', 'waiting_for_customer', 'resolved', 'closed', 'rejected'],
  waiting_for_customer: ['in_progress', 'resolved', 'closed', 'rejected'],
  waiting_for_vendor: ['in_progress', 'resolved', 'closed', 'rejected'],
  waiting_for_driver: ['in_progress', 'resolved', 'closed', 'rejected'],
  resolved: ['closed', 'open'],
  closed: ['open'],
  rejected: ['open'],
  approved: ['resolved', 'closed'],
};

const ACTION_LABEL: Record<string, string> = {
  in_progress: 'Start working',
  waiting_for_customer: 'Wait for customer',
  resolved: 'Resolve',
  closed: 'Close',
  rejected: 'Reject',
  open: 'Reopen',
};

const statusLabel = (s?: string | null) => (s ? s.replace(/_/g, ' ') : '');

const DESTINATION_LABEL: Record<string, string> = {
  wallet: 'Customer wallet',
  original_payment: 'Original payment method',
  bank: 'Bank (manual)',
};

export function SupportTicketsPage() {
  const qc = useQueryClient();
  const profile = useAuthStore((s) => s.profile);
  const canUpdate = hasPermission(profile, 'support.update');
  const canRefund = hasPermission(profile, 'support.refund');
  const [params, setParams] = useSearchParams();
  const [status, setStatus] = useState('');
  const [priority, setPriority] = useState('');
  const [referenceType, setReferenceType] = useState('');
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [selectedId, setSelectedId] = useState<number | null>(() => Number(params.get('ticket')) || null);
  const [replyText, setReplyText] = useState('');
  const [internalNote, setInternalNote] = useState('');
  const [refundAmount, setRefundAmount] = useState('');
  const [refundReason, setRefundReason] = useState('');
  const [refundDestination, setRefundDestination] = useState('wallet');

  const tickets = useQuery({
    queryKey: ['admin-support-tickets', status, priority, referenceType, search, page],
    queryFn: () =>
      supportTicketsApi.list({
        status: status || undefined,
        priority: priority || undefined,
        reference_type: referenceType || undefined,
        search: search || undefined,
        page,
        per_page: 20,
      }),
  });

  const detail = useQuery({
    queryKey: ['admin-support-ticket', selectedId],
    queryFn: () => supportTicketsApi.get(selectedId as number),
    enabled: selectedId != null,
  });

  const invalidate = () => {
    void qc.invalidateQueries({ queryKey: ['admin-support-tickets'] });
    void qc.invalidateQueries({ queryKey: ['admin-support-ticket', selectedId] });
  };

  const update = useMutation({
    mutationFn: ({ id, body }: { id: number; body: Parameters<typeof supportTicketsApi.update>[1] }) => supportTicketsApi.update(id, body),
    onSuccess: () => {
      invalidate();
      toast('Support ticket updated');
    },
    onError: (err: Error) => toast(err.message, 'error'),
  });

  const refund = useMutation({
    mutationFn: ({ id, body }: { id: number; body: Parameters<typeof supportTicketsApi.refund>[1] }) => supportTicketsApi.refund(id, body),
    onSuccess: () => {
      invalidate();
      if (t?.ride?.id) void qc.invalidateQueries({ queryKey: ['admin-ride', t.ride.id] });
      setRefundReason('');
      toast('Refund processed');
    },
    onError: (err: Error) => toast(err.message, 'error'),
  });

  const t = detail.data;
  const order = t?.order;
  const ride = t?.ride;
  const rs = t?.refund_summary;
  const meta = (t?.meta ?? {}) as Record<string, any>;
  const allowedDestinations: string[] = Array.isArray(rs?.allowed_destinations) && rs.allowed_destinations.length > 0 ? rs.allowed_destinations : ['wallet'];

  useEffect(() => {
    if (rs?.suggested_refund_amount != null) {
      setRefundAmount(String(rs.suggested_refund_amount));
    }
    const requested = meta.refund_destination;
    setRefundDestination(requested && allowedDestinations.includes(requested) ? requested : allowedDestinations[0]);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [t?.id, rs?.suggested_refund_amount, rs?.allowed_destinations?.join(',')]);

  const closeDetail = () => {
    setSelectedId(null);
    if (params.get('ticket')) {
      const next = new URLSearchParams(params);
      next.delete('ticket');
      setParams(next, { replace: true });
    }
  };

  useEffect(() => {
    if (selectedId == null) return;
    const prev = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') closeDetail();
    };
    window.addEventListener('keydown', onKey);
    return () => {
      document.body.style.overflow = prev;
      window.removeEventListener('keydown', onKey);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selectedId]);

  const openTicket = (id: number) => {
    setSelectedId(id);
    setInternalNote('');
    setReplyText('');
    setRefundAmount('');
    setRefundReason('');
  };

  const amountNum = Number(refundAmount);
  const remainingNum = Number(rs?.remaining_refundable_amount ?? 0);
  const amountInvalid =
    !refundAmount.trim() ||
    !Number.isFinite(amountNum) ||
    amountNum <= 0 ||
    amountNum > remainingNum + 1e-9 ||
    rs?.can_approve_refund === false;

  const messages: any[] = Array.isArray(t?.messages) ? t.messages.filter((m: any) => !m.is_internal) : [];
  const internalNotes: any[] = Array.isArray(meta.internal_notes) ? meta.internal_notes : [];
  const nextStatuses = TRANSITIONS[t?.status ?? ''] ?? [];
  const listData = tickets.data;
  const rows: any[] = listData?.data ?? [];

  return (
    <>
      <PageHeader title="Support tickets" description="Customer and partner complaints, conversations and refund requests" />
      <div className="mb-4 flex flex-wrap gap-2">
        <Input
          placeholder="Ticket, customer, order or ride number"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter') {
              setSearch(query.trim());
              setPage(1);
            }
          }}
          className="w-full max-w-xs"
        />
        <select
          aria-label="Filter by status"
          className="rounded-lg border border-neutral-200 px-3 py-2 text-sm"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All statuses</option>
          {STATUS_OPTIONS.map((o) => (
            <option key={o.value} value={o.value}>
              {o.label}
            </option>
          ))}
        </select>
        <select
          aria-label="Filter by priority"
          className="rounded-lg border border-neutral-200 px-3 py-2 text-sm"
          value={priority}
          onChange={(e) => {
            setPriority(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All priorities</option>
          <option value="urgent">Urgent</option>
          <option value="high">High</option>
          <option value="medium">Medium</option>
          <option value="low">Low</option>
        </select>
        <select
          aria-label="Filter by linked record"
          className="rounded-lg border border-neutral-200 px-3 py-2 text-sm"
          value={referenceType}
          onChange={(e) => {
            setReferenceType(e.target.value);
            setPage(1);
          }}
        >
          <option value="">Any linked record</option>
          <option value="order">Order tickets</option>
          <option value="ride">Ride tickets</option>
          <option value="none">Not linked</option>
        </select>
      </div>
      {tickets.isLoading ? (
        <Skeleton className="py-10" />
      ) : tickets.isError ? (
        <ErrorState onRetry={() => void tickets.refetch()} />
      ) : (
        <div className="space-y-3">
          {rows.map((tk: any) => (
            <Card key={tk.id} className="p-4">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                  <p className="text-sm font-bold text-neutral-900">{tk.ticket_number}</p>
                  <p className="text-xs text-neutral-500">
                    {tk.user?.name ?? 'Unknown'} · {tk.subject}
                  </p>
                  <p className="text-xs text-neutral-500">
                    Module: {tk.meta?.module || tk.ticket_type} · Priority: {tk.priority} · Status: {statusLabel(tk.status)}
                    {typeof tk.messages_count === 'number' ? ` · ${tk.messages_count} message${tk.messages_count === 1 ? '' : 's'}` : ''}
                  </p>
                  {tk.reference && (
                    <p className="text-xs text-neutral-600">
                      Linked {tk.reference.type}: <span className="font-medium">{tk.reference.number}</span> ({statusLabel(String(tk.reference.status ?? '').toLowerCase())})
                    </p>
                  )}
                  <p className="text-xs text-neutral-400">
                    Created: {tk.created_at ? formatDateTime(tk.created_at) : '—'} · Updated: {tk.updated_at ? formatDateTime(tk.updated_at) : '—'}
                  </p>
                </div>
                <div className="flex gap-2">
                  <Button size="sm" variant="ghost" onClick={() => openTicket(tk.id)}>
                    Review
                  </Button>
                </div>
              </div>
            </Card>
          ))}
          {rows.length === 0 && (
            <div className="rounded-2xl border border-dashed border-ink-200 p-10 text-center text-sm text-neutral-400">No support tickets found.</div>
          )}
          {listData && (
            <Pagination page={listData.current_page ?? 1} lastPage={listData.last_page ?? 1} total={listData.total ?? rows.length} onChange={setPage} />
          )}
        </div>
      )}

      {selectedId != null && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
          onClick={(e) => {
            if (e.target === e.currentTarget) closeDetail();
          }}
        >
          <div
            role="dialog"
            aria-modal="true"
            aria-labelledby="ticket-details-title"
            className="flex w-full flex-col overflow-hidden rounded-2xl bg-white shadow-xl"
            style={{ width: 'min(1100px, calc(100vw - 16px))', maxHeight: 'calc(100dvh - 16px)' }}
          >
            <div className="flex shrink-0 items-center justify-between border-b border-neutral-200 px-5 py-4">
              <div>
                <h2 id="ticket-details-title" className="text-base font-bold text-neutral-900">
                  Ticket details
                </h2>
                <p className="text-xs text-neutral-500">
                  {t?.ticket_number ?? ''} · {statusLabel(t?.status)}
                </p>
              </div>
              <button
                type="button"
                aria-label="Close"
                onClick={closeDetail}
                className="rounded-md p-1 text-neutral-400 hover:bg-neutral-100 hover:text-neutral-600 focus:outline-none focus:ring-2 focus:ring-neutral-400"
              >
                ✕
              </button>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto px-5 py-4">
              {detail.isLoading ? (
                <Skeleton className="py-10" />
              ) : detail.isError ? (
                <ErrorState onRetry={() => void detail.refetch()} />
              ) : (
                <div className="space-y-5">
                  <section>
                    <h3 className="mb-2 text-sm font-semibold text-neutral-900">Ticket information</h3>
                    <div className="grid grid-cols-1 gap-3 text-sm md:grid-cols-2">
                      <div>
                        <span className="text-neutral-500">Ticket:</span> {t?.ticket_number}
                      </div>
                      <div>
                        <span className="text-neutral-500">Status:</span> {statusLabel(t?.status)}
                      </div>
                      <div>
                        <span className="text-neutral-500">Type:</span> {t?.ticket_type}
                      </div>
                      <div>
                        <span className="text-neutral-500">Module:</span> {meta.module ?? t?.ticket_type}
                      </div>
                      <div>
                        <span className="text-neutral-500">Priority:</span> {t?.priority}
                      </div>
                      <div>
                        <span className="text-neutral-500">Issue:</span> {meta.issue_category ?? 'Not provided'}
                      </div>
                      <div>
                        <span className="text-neutral-500">Created:</span> {t?.created_at ? formatDateTime(t.created_at) : 'Not provided'}
                      </div>
                      <div>
                        <span className="text-neutral-500">Updated:</span> {t?.updated_at ? formatDateTime(t.updated_at) : 'Not provided'}
                      </div>
                      {t?.resolved_at && (
                        <div>
                          <span className="text-neutral-500">Resolved:</span> {formatDateTime(t.resolved_at)}
                        </div>
                      )}
                      {t?.closed_at && (
                        <div>
                          <span className="text-neutral-500">Closed:</span> {formatDateTime(t.closed_at)}
                        </div>
                      )}
                    </div>
                    <div className="mt-3">
                      <p className="text-sm">
                        <span className="text-neutral-500">Raised by:</span> {t?.user?.name ?? 'Not provided'} (ID: {t?.user?.id ?? 'Not provided'}
                        {t?.user?.user_type ? `, ${t.user.user_type}` : ''})
                      </p>
                    </div>
                    <div className="mt-3">
                      <p className="text-sm font-medium">Description</p>
                      <p className="whitespace-pre-wrap break-words text-sm">{t?.description ?? 'Not provided'}</p>
                    </div>
                    <div className="mt-3">
                      <p className="text-sm font-medium">Requested resolution</p>
                      <p className="text-sm">Destination: {meta.refund_destination ?? 'Not provided'}</p>
                      <p className="text-sm">
                        Amount: {meta.requested_refund_amount != null ? formatCurrency(meta.requested_refund_amount) : 'Not provided'}
                      </p>
                    </div>
                  </section>

                  {canUpdate && nextStatuses.length > 0 && (
                    <section aria-label="Status controls">
                      <h3 className="mb-2 text-sm font-semibold text-neutral-900">Status</h3>
                      <div className="flex flex-wrap gap-2">
                        {nextStatuses.map((next) => (
                          <Button
                            key={next}
                            size="sm"
                            variant={next === 'resolved' ? 'success' : next === 'rejected' ? 'danger' : next === 'open' ? 'primary' : 'outline'}
                            disabled={update.isPending}
                            onClick={() => update.mutate({ id: selectedId as number, body: { status: next } })}
                          >
                            {ACTION_LABEL[next] ?? statusLabel(next)}
                          </Button>
                        ))}
                      </div>
                    </section>
                  )}

                  <section aria-label="Conversation">
                    <h3 className="mb-2 text-sm font-semibold text-neutral-900">Conversation ({messages.length})</h3>
                    {messages.length === 0 ? (
                      <p className="text-sm text-neutral-500">No messages yet.</p>
                    ) : (
                      <ol className="space-y-2">
                        {messages.map((m: any) => {
                          const fromCustomer = m.is_from_customer !== false;
                          return (
                            <li key={m.id} className={`flex ${fromCustomer ? 'justify-start' : 'justify-end'}`}>
                              <div
                                className={`max-w-[80%] rounded-xl px-3 py-2 text-sm ${
                                  fromCustomer ? 'bg-neutral-100 text-neutral-900' : 'bg-blue-50 text-neutral-900'
                                }`}
                              >
                                <p className="mb-0.5 text-xs font-semibold text-neutral-500">
                                  {fromCustomer ? m.user?.name ?? 'Customer' : `Support${m.user?.name ? ` (${m.user.name})` : ''}`}
                                </p>
                                <p className="whitespace-pre-wrap break-words">{m.message}</p>
                                <p className="mt-1 text-[11px] text-neutral-400">{m.created_at ? formatDateTime(m.created_at) : ''}</p>
                              </div>
                            </li>
                          );
                        })}
                      </ol>
                    )}
                    {canUpdate && (
                      <div className="mt-3 flex flex-col gap-2 sm:flex-row">
                        <Input
                          placeholder="Reply to the customer"
                          aria-label="Reply to the customer"
                          value={replyText}
                          onChange={(e) => setReplyText(e.target.value)}
                          className="sm:flex-1"
                        />
                        <Button
                          size="sm"
                          variant="secondary"
                          onClick={() => {
                            update.mutate({ id: selectedId as number, body: { reply: replyText.trim() } });
                            setReplyText('');
                          }}
                          disabled={update.isPending || !replyText.trim()}
                        >
                          Send reply
                        </Button>
                      </div>
                    )}
                  </section>

                  {Array.isArray(t?.attachments) && t.attachments.length > 0 && (
                    <section>
                      <h3 className="mb-2 text-sm font-semibold text-neutral-900">Customer evidence</h3>
                      <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 md:grid-cols-4">
                        {t.attachments.map((att: any) => (
                          <a
                            key={att.id}
                            href={att.url || att.download_url}
                            target="_blank"
                            rel="noreferrer"
                            className="block overflow-hidden rounded-lg border border-neutral-200"
                            title={att.original_name}
                          >
                            <img
                              src={att.url || att.download_url}
                              alt={att.original_name || 'Evidence'}
                              className="h-24 w-full object-cover"
                              onError={(e) => {
                                (e.currentTarget as HTMLImageElement).style.display = 'none';
                              }}
                            />
                            <p className="truncate px-2 py-1 text-xs text-neutral-500">{att.original_name}</p>
                          </a>
                        ))}
                      </div>
                    </section>
                  )}

                  {t?.reference_type === 'ride' ? (
                    <section aria-label="Linked ride">
                      <h3 className="mb-2 text-sm font-semibold text-neutral-900">Linked ride</h3>
                      {ride ? (
                        <div className="space-y-1 text-sm">
                          <p className="break-words">
                            <Link to={`/rides?search=${encodeURIComponent(ride.ride_number)}`} className="font-semibold text-blue-700 hover:underline">
                              {ride.ride_number}
                            </Link>{' '}
                            · {statusLabel(String(ride.status).toLowerCase())}
                          </p>
                          <p className="break-words">
                            {ride.pickup?.address ?? '—'} → {ride.drop?.address ?? '—'}
                          </p>
                          <p>
                            Customer: {ride.user?.name ?? '—'} {ride.user?.phone ? `(${ride.user.phone})` : ''} · Driver: {ride.driver?.name ?? 'Unassigned'}
                            {ride.driver?.phone ? ` (${ride.driver.phone})` : ''}
                            {ride.driver?.vehicle_number ? ` · ${ride.driver.vehicle_number}` : ''}
                          </p>
                          <p>
                            Fare: {formatCurrency(ride.total_amount)} · {ride.vehicle_type ?? '—'} · {ride.distance_km ?? '—'} km · Payment: {ride.payment_method ?? '—'} ·{' '}
                            {String(ride.payment_status ?? '').toLowerCase()}
                          </p>
                          <p>
                            Booked: {ride.created_at ? formatDateTime(ride.created_at) : '—'}
                            {ride.completed_at ? ` · Completed: ${formatDateTime(ride.completed_at)}` : ''}
                          </p>
                          {ride.cancel_reason && <p className="text-rose-600">Cancelled: {ride.cancel_reason}</p>}
                          {Array.isArray(ride.sos_incidents) && ride.sos_incidents.length > 0 && (
                            <div className="mt-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2">
                              <p className="text-xs font-semibold text-rose-700">SOS raised on this ride ({ride.sos_incidents.length})</p>
                              {ride.sos_incidents.map((s: any) => (
                                <p key={s.id} className="text-xs text-rose-800">
                                  {s.created_at ? formatDateTime(s.created_at) : ''} · {s.status}
                                  {s.message ? ` · ${s.message}` : ''}
                                </p>
                              ))}
                            </div>
                          )}
                        </div>
                      ) : (
                        <p className="text-sm text-neutral-500">Linked ride not available.</p>
                      )}
                    </section>
                  ) : (
                    <section aria-label="Linked order">
                      <h3 className="mb-2 text-sm font-semibold text-neutral-900">Linked order</h3>
                      {order ? (
                        <div className="space-y-1 text-sm">
                          <p className="break-words">
                            {order.order_number} · {order.status}
                          </p>
                          <p className="break-words">{order.restaurant?.name ?? order.store?.name ?? 'Not provided'}</p>
                          <p>
                            Subtotal: {formatCurrency(order.subtotal)} · Delivery: {formatCurrency(order.delivery_fee)} · Discount:{' '}
                            {formatCurrency(order.discount_amount)} · Total: {formatCurrency(order.total_amount)}
                          </p>
                          <p>
                            Payment: {order.payment_method} · {order.payment_status}
                          </p>
                          <p>Created: {order.created_at ? formatDateTime(order.created_at) : 'Not provided'}</p>
                          {(order.items ?? []).length > 0 && (
                            <ul className="list-disc pl-5">
                              {order.items.map((it: any) => (
                                <li key={it.id} className="break-words">
                                  {it.product_name}
                                  {it.variant_name ? ` (${it.variant_name})` : ''} × {it.quantity} — {formatCurrency(it.line_total)}
                                  {Array.isArray(it.customizations) && it.customizations.length > 0 && (
                                    <span className="block text-xs text-neutral-500">
                                      {it.customizations
                                        .map((c: { group_name: string | null; option_name: string }) => (c.group_name ? `${c.group_name}: ${c.option_name}` : c.option_name))
                                        .join(' · ')}
                                    </span>
                                  )}
                                </li>
                              ))}
                            </ul>
                          )}
                        </div>
                      ) : (
                        <p className="text-sm text-neutral-500">{t?.reference_type === 'order' ? 'Linked order not available.' : 'This ticket is not linked to an order or ride.'}</p>
                      )}
                    </section>
                  )}

                  <section>
                    <h3 className="mb-2 text-sm font-semibold text-neutral-900">Financial review</h3>
                    <div className="grid grid-cols-1 gap-3 text-sm md:grid-cols-2">
                      <div>
                        <span className="text-neutral-500">Payment amount:</span>{' '}
                        {t?.financial_review?.transaction_summary?.payment_amount != null
                          ? formatCurrency(t.financial_review.transaction_summary.payment_amount)
                          : 'Not provided'}
                      </div>
                      <div>
                        <span className="text-neutral-500">Payment method:</span> {t?.financial_review?.transaction_summary?.payment_method ?? 'Not provided'}
                      </div>
                      <div>
                        <span className="text-neutral-500">Subtotal:</span>{' '}
                        {t?.financial_review?.transaction_summary?.subtotal != null ? formatCurrency(t.financial_review.transaction_summary.subtotal) : 'Not provided'}
                      </div>
                      <div>
                        <span className="text-neutral-500">Total:</span>{' '}
                        {t?.financial_review?.transaction_summary?.total_amount != null
                          ? formatCurrency(t.financial_review.transaction_summary.total_amount)
                          : 'Not provided'}
                      </div>
                    </div>
                    <p className="mt-1 text-xs text-neutral-500">{t?.financial_review?.note}</p>
                  </section>

                  <section aria-label="Refund review">
                    <h3 className="mb-2 text-sm font-semibold text-neutral-900">Refund review</h3>
                    <div className="grid grid-cols-1 gap-2 text-sm md:grid-cols-2">
                      <div>
                        <span className="text-neutral-500">Original paid:</span> {rs?.original_paid_amount != null ? formatCurrency(rs.original_paid_amount) : 'Not provided'}
                      </div>
                      <div>
                        <span className="text-neutral-500">Previously refunded:</span>{' '}
                        {rs?.previously_refunded_amount != null ? formatCurrency(rs.previously_refunded_amount) : 'Not provided'}
                      </div>
                      <div>
                        <span className="text-neutral-500">Remaining refundable:</span>{' '}
                        {rs?.remaining_refundable_amount != null ? formatCurrency(rs.remaining_refundable_amount) : 'Not provided'}
                      </div>
                      <div>
                        <span className="text-neutral-500">Suggested amount:</span>{' '}
                        {rs?.suggested_refund_amount != null ? formatCurrency(rs.suggested_refund_amount) : 'Not provided'}
                      </div>
                    </div>
                    {meta.refund_id && (
                      <p className="mt-2 text-sm text-emerald-700">
                        Refund #{meta.refund_id} issued{meta.refund_amount != null ? ` for ${formatCurrency(meta.refund_amount)}` : ''}
                        {meta.refund_destination ? ` to ${DESTINATION_LABEL[meta.refund_destination] ?? meta.refund_destination}` : ''}.
                      </p>
                    )}
                    <p className="mt-1 text-xs text-neutral-500">
                      {t?.reference_type === 'ride'
                        ? 'Wallet and cash rides are refunded to the customer wallet. The driver earning is kept.'
                        : 'Delivery-partner earnings are never reversed.'}
                    </p>

                    {rs?.can_approve_refund === false || remainingNum <= 0 ? (
                      <p className="mt-2 rounded-md bg-neutral-100 px-3 py-2 text-sm text-neutral-600">{rs?.approval_block_reason ?? 'No refundable amount remaining.'}</p>
                    ) : !canRefund ? (
                      <p className="mt-2 text-sm text-neutral-500">You do not have permission to approve refunds.</p>
                    ) : (
                      <div className="mt-3 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                        <Input
                          placeholder="Refund amount"
                          aria-label="Refund amount"
                          type="number"
                          value={refundAmount}
                          onChange={(e) => setRefundAmount(e.target.value)}
                          className="sm:w-40"
                        />
                        <select
                          aria-label="Refund destination"
                          className="h-10 rounded-lg border border-neutral-200 px-3 text-sm"
                          value={refundDestination}
                          onChange={(e) => setRefundDestination(e.target.value)}
                        >
                          {allowedDestinations.map((d) => (
                            <option key={d} value={d}>
                              {DESTINATION_LABEL[d] ?? d}
                            </option>
                          ))}
                        </select>
                        <Input
                          placeholder="Admin reason (required)"
                          aria-label="Refund reason"
                          value={refundReason}
                          onChange={(e) => setRefundReason(e.target.value)}
                          className="sm:flex-1"
                        />
                        <Button
                          size="sm"
                          onClick={() =>
                            refund.mutate({
                              id: selectedId as number,
                              body: { amount: Number(refundAmount), reason: refundReason.trim(), destination: refundDestination },
                            })
                          }
                          disabled={refund.isPending || amountInvalid || !refundReason.trim()}
                        >
                          {refund.isPending ? 'Processing…' : 'Approve refund'}
                        </Button>
                      </div>
                    )}
                  </section>

                  <section>
                    <h3 className="mb-2 text-sm font-semibold text-neutral-900">Internal notes (staff only)</h3>
                    <div className="space-y-2">
                      {internalNotes.map((n: any, idx: number) => (
                        <div key={idx} className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
                          <p className="whitespace-pre-wrap break-words">{n.note}</p>
                          <p className="mt-1 text-xs text-amber-700">{n.added_at ? formatDateTime(n.added_at) : ''}</p>
                        </div>
                      ))}
                      {internalNotes.length === 0 && <p className="text-sm text-neutral-500">No internal notes.</p>}
                    </div>
                    {canUpdate && (
                      <div className="mt-3 flex flex-col gap-2 sm:flex-row">
                        <Input
                          placeholder="Add internal note (staff only)"
                          aria-label="Internal note"
                          value={internalNote}
                          onChange={(e) => setInternalNote(e.target.value)}
                          className="sm:flex-1"
                        />
                        <Button
                          size="sm"
                          onClick={() => {
                            update.mutate({ id: selectedId as number, body: { internal_note: internalNote.trim() } });
                            setInternalNote('');
                          }}
                          disabled={update.isPending || !internalNote.trim()}
                        >
                          Add internal note
                        </Button>
                      </div>
                    )}
                  </section>
                </div>
              )}
            </div>
          </div>
        </div>
      )}
    </>
  );
}
