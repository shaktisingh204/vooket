import { useState, type ReactNode } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { RefreshCw, CheckCircle2, XCircle, Loader2, Eye, AlertTriangle, Landmark, History, MoreHorizontal } from 'lucide-react';
import { payoutsApi } from '@/repositories/admin';
import { ApiError } from '@/lib/api';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Dropdown } from '@/components/ui/dropdown';
import { Modal } from '@/components/ui/modal';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { formatCompactCurrency, formatCurrency, formatDateTime, timeFromNow } from '@/lib/utils';
import type { AdminPayout, AdminPayoutCategory, AdminPayoutDetail, AdminSettlementAllocation } from '@/typings/models';

const statusOptions = ['', 'PENDING', 'PROCESSING', 'SUCCESS', 'FAILED'];
const MAX_REMARK_LENGTH = 1000;
const MAX_REASON_LENGTH = 1000;

/** Same rule the server enforces: 10-30 letters and digits once spaces and dashes are removed. */
const UTR_PATTERN = /^[A-Z0-9]{10,30}$/;
const IFSC_PATTERN = /^[A-Z]{4}0[A-Z0-9]{6}$/;

const PAYOUT_CATEGORIES: { value: AdminPayoutCategory; label: string; hint: string }[] = [
  { value: 'vendor', label: 'Vendor', hint: 'Restaurant and grocery vendor settlement payouts.' },
  { value: 'partner', label: 'Partner', hint: 'Delivery partners doing food and on-demand deliveries.' },
  { value: 'rider', label: 'Rider', hint: 'Ride drivers paid out from their trip earnings.' },
  {
    value: 'grocery_schedule_partner',
    label: 'Grocery Schedule Partner',
    hint: 'Delivery partners who have delivered slot-scheduled grocery orders or completed a grocery batch.',
  },
];

function isCategory(value: string | null): value is AdminPayoutCategory {
  return PAYOUT_CATEGORIES.some((c) => c.value === value);
}

function Muted({ children }: { children: ReactNode }) {
  return <p className="text-xs text-neutral-400">{children}</p>;
}

function vehicleLabel(p: AdminPayout): string {
  const d = p.category_details;
  const parts = [d?.vehicle_type, d?.vehicle_number].filter(Boolean);
  return parts.length ? parts.join(' · ') : '—';
}

type CategoryColumn = { header: string; className?: string; render: (p: AdminPayout) => ReactNode };

/** Columns shown between the payout reference and the amount, per category. */
const CATEGORY_COLUMNS: Record<AdminPayoutCategory, CategoryColumn[]> = {
  vendor: [
    {
      header: 'Vendor',
      render: (p) => (
        <>
          <p className="text-sm font-medium leading-snug">{p.category_details?.business_name ?? partyName(p)}</p>
          <Muted>
            <span className="capitalize">{p.category_details?.vendor_type ?? 'vendor'}</span>
            {p.category_details?.phone ? ` · ${p.category_details.phone}` : ''}
          </Muted>
        </>
      ),
    },
    {
      header: 'Outlet & zone',
      render: (p) => {
        const outlets = p.category_details?.outlets ?? [];
        return (
          <>
            <p className="line-clamp-2 text-sm" title={outlets.join(', ')}>
              {outlets.length ? outlets.join(', ') : '—'}
            </p>
            <Muted>{p.category_details?.zone ?? 'No zone'}</Muted>
          </>
        );
      },
    },
  ],
  partner: [
    {
      header: 'Partner',
      render: (p) => (
        <>
          <p className="text-sm font-medium">{partyName(p)}</p>
          <Muted>{p.category_details?.phone ?? '—'}</Muted>
        </>
      ),
    },
    {
      header: 'Vehicle & zone',
      render: (p) => (
        <>
          <p className="text-sm capitalize">{vehicleLabel(p)}</p>
          <Muted>{p.category_details?.zone ?? 'No zone'}</Muted>
        </>
      ),
    },
    {
      header: 'Deliveries',
      render: (p) => (
        <>
          <p className="text-sm">{p.category_details?.total_deliveries ?? 0}</p>
          <Muted>
            <span className="capitalize">{(p.category_details?.service_types ?? []).join(', ') || '—'}</span>
          </Muted>
        </>
      ),
    },
  ],
  rider: [
    {
      header: 'Rider',
      render: (p) => (
        <>
          <p className="text-sm font-medium">{partyName(p)}</p>
          <Muted>{p.category_details?.phone ?? '—'}</Muted>
        </>
      ),
    },
    {
      header: 'Vehicle & zone',
      render: (p) => (
        <>
          <p className="text-sm">{vehicleLabel(p)}</p>
          <Muted>
            {[p.category_details?.vehicle_model, p.category_details?.zone ?? 'No zone'].filter(Boolean).join(' · ')}
          </Muted>
        </>
      ),
    },
    {
      header: 'Trips',
      render: (p) => <p className="text-sm">{p.category_details?.total_trips ?? 0}</p>,
    },
  ],
  grocery_schedule_partner: [
    {
      header: 'Partner',
      render: (p) => (
        <>
          <p className="text-sm font-medium">{partyName(p)}</p>
          <Muted>{p.category_details?.phone ?? '—'}</Muted>
        </>
      ),
    },
    {
      header: 'Vehicle & zone',
      render: (p) => (
        <>
          <p className="text-sm capitalize">{vehicleLabel(p)}</p>
          <Muted>{p.category_details?.zone ?? 'No zone'}</Muted>
        </>
      ),
    },
    {
      header: 'Scheduled deliveries',
      render: (p) => {
        const d = p.category_details;
        const orders = d?.scheduled_orders_delivered ?? 0;
        const batches = d?.batches_completed ?? 0;
        return (
          <>
            <p className="text-sm">
              {orders} slot order{orders === 1 ? '' : 's'} · {batches} batch{batches === 1 ? '' : 'es'}
            </p>
            <Muted>{d?.last_scheduled_delivery_at ? `Last ${formatDateTime(d.last_scheduled_delivery_at)}` : '—'}</Muted>
          </>
        );
      },
    },
  ],
};

type PayoutParty = Pick<AdminPayout, 'party_type' | 'vendor' | 'driver' | 'delivery_partner'>;
type PayoutBank = Pick<AdminPayout, 'bank_name' | 'bank_ifsc'>;

function normalizeUtr(value: string): string {
  return value.replace(/[\s-]+/g, '').toUpperCase();
}

function partyName(p: PayoutParty): string {
  return p.party_type === 'vendor'
    ? p.vendor?.business_name ?? 'Vendor'
    : p.party_type === 'driver'
      ? p.driver?.user?.name ?? 'Driver'
      : p.delivery_partner?.user?.name ?? 'Partner';
}

function partyLabel(p: Pick<AdminPayout, 'party_type'>): string {
  return String(p.party_type).replace(/_/g, ' ');
}

function bankLabel(p: PayoutBank): string {
  const bank = [p.bank_name, p.bank_ifsc].filter(Boolean).join(' · ');
  return bank || '—';
}

function bankWarning(p: PayoutBank & Pick<AdminPayout, 'bank_account_number'>): string | null {
  if (!p.bank_account_number && !p.bank_ifsc) return null;
  if (!p.bank_ifsc || !IFSC_PATTERN.test(p.bank_ifsc.toUpperCase())) return 'The IFSC on this payout does not look valid. Check it before transferring.';
  if (!p.bank_account_number || !/^[0-9]{9,18}$/.test(p.bank_account_number.replace(/[\s-]+/g, ''))) {
    return 'The account number on this payout does not look valid. Check it before transferring.';
  }
  return null;
}

function fieldError(err: unknown, field: string, fallback: string): string {
  if (err instanceof ApiError && err.errors?.[field]?.length) return err.errors[field][0];
  return err instanceof Error ? err.message : fallback;
}

function period(st: Pick<AdminSettlementAllocation, 'period_start' | 'period_end'>): string {
  const start = st.period_start?.slice(0, 10);
  const end = st.period_end?.slice(0, 10);
  if (!start && !end) return '—';
  return start === end ? start ?? '—' : `${start ?? '…'} – ${end ?? '…'}`;
}

function SettlementTable({ rows, amountKey, amountLabel }: { rows: AdminSettlementAllocation[]; amountKey: 'applied' | 'would_apply'; amountLabel: string }) {
  return (
    <div className="overflow-x-auto rounded-xl border border-ink-100">
      <table className="w-full text-left text-sm">
        <thead className="bg-ink-50/60 text-xs text-neutral-500">
          <tr>
            <th className="px-3 py-2 font-medium">Settlement</th>
            <th className="px-3 py-2 font-medium">Period</th>
            <th className="px-3 py-2 text-right font-medium">Net payable</th>
            <th className="px-3 py-2 text-right font-medium">{amountLabel}</th>
            <th className="px-3 py-2 text-right font-medium">Paid to date</th>
            {amountKey === 'applied' && <th className="px-3 py-2 font-medium">Status</th>}
          </tr>
        </thead>
        <tbody>
          {rows.map((st) => (
            <tr key={st.id} className="border-t border-ink-100">
              <td className="px-3 py-2 font-mono text-xs font-medium text-neutral-900">{st.settlement_number}</td>
              <td className="px-3 py-2 whitespace-nowrap text-neutral-700">{period(st)}</td>
              <td className="px-3 py-2 text-right">{formatCurrency(Number(st.net_payable))}</td>
              <td className="px-3 py-2 text-right font-semibold">{formatCurrency(Number(st[amountKey] ?? 0))}</td>
              <td className="px-3 py-2 text-right text-neutral-600">{formatCurrency(Number(st.amount_paid))}</td>
              {amountKey === 'applied' && (
                <td className="px-3 py-2">
                  <StatusBadge status={st.status ?? 'processing'} />
                </td>
              )}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function SettlementLinkage({ payout }: { payout: AdminPayoutDetail }) {
  const linked = payout.settlement_allocations ?? [];
  const preview = payout.settlement_preview ?? [];

  if (linked.length > 0) {
    const applied = linked.reduce((sum, st) => sum + Number(st.applied ?? 0), 0);
    const unlinked = Number(payout.amount) - applied;

    return (
      <div>
        <SettlementTable rows={linked} amountKey="applied" amountLabel="Paid by this payout" />
        {unlinked > 0.004 && (
          <p className="mt-2 text-xs text-neutral-500">
            {formatCurrency(unlinked)} of this payout was not matched to an open settlement.
          </p>
        )}
      </div>
    );
  }

  if (preview.length > 0) {
    return (
      <div>
        <p className="mb-2 text-xs text-neutral-500">Marking this payout paid will settle these records, oldest first:</p>
        <SettlementTable rows={preview} amountKey="would_apply" amountLabel="Will pay" />
      </div>
    );
  }

  if (payout.status === 'SUCCESS') {
    return <p className="text-sm text-neutral-500">This payout is not linked to a settlement record.</p>;
  }

  return (
    <p className="text-sm text-neutral-500">
      {payout.party_type === 'vendor'
        ? 'No open settlements are waiting for this vendor.'
        : 'A settlement record listing the earnings covered is generated when this payout is marked paid.'}
    </p>
  );
}

function StatusHistory({ payout }: { payout: AdminPayoutDetail }) {
  const history = payout.status_history ?? [];

  if (history.length === 0) {
    return <p className="text-sm text-neutral-500">No status changes recorded yet.</p>;
  }

  return (
    <ol className="space-y-2">
      {history.map((entry) => (
        <li key={entry.id} className="rounded-lg border border-ink-100 px-3 py-2 text-sm">
          <div className="flex flex-wrap items-center gap-2">
            {entry.action === 'payout.utr_recorded' ? (
              <span className="font-medium text-neutral-900">UTR recorded</span>
            ) : (
              <>
                {entry.from && <StatusBadge status={entry.from} />}
                <span className="text-neutral-400">→</span>
                {entry.to && <StatusBadge status={entry.to} />}
              </>
            )}
            <span className="ml-auto text-xs text-neutral-500">{entry.created_at ? formatDateTime(entry.created_at) : '—'}</span>
          </div>
          <p className="mt-1 text-xs text-neutral-600">
            By {entry.actor?.name ?? entry.actor?.email ?? 'system'}
            {entry.utr ? ` · UTR ${entry.utr}` : ''}
          </p>
          {entry.reason && <p className="mt-1 whitespace-pre-wrap break-words text-xs text-red-700">Reason: {entry.reason}</p>}
          {entry.remark && <p className="mt-1 whitespace-pre-wrap break-words text-xs text-neutral-600">Remark: {entry.remark}</p>}
        </li>
      ))}
    </ol>
  );
}

export function PayoutsPage() {
  const qc = useQueryClient();
  const [params, setParams] = useSearchParams();
  const rawCategory = params.get('category');
  const category: AdminPayoutCategory = isCategory(rawCategory) ? rawCategory : 'vendor';
  const categoryMeta = PAYOUT_CATEGORIES.find((c) => c.value === category) ?? PAYOUT_CATEGORIES[0];
  const columns = CATEGORY_COLUMNS[category];
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('');
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [paidTarget, setPaidTarget] = useState<AdminPayout | null>(null);
  const [utr, setUtr] = useState('');
  const [utrError, setUtrError] = useState<string | null>(null);
  const [remark, setRemark] = useState('');
  const [remarkError, setRemarkError] = useState<string | null>(null);
  const [failTarget, setFailTarget] = useState<AdminPayout | null>(null);
  const [failReason, setFailReason] = useState('');
  const [failError, setFailError] = useState<string | null>(null);
  const [detailsId, setDetailsId] = useState<number | null>(null);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-payouts', category, page, status, search],
    queryFn: () => payoutsApi.list({ category, page, per_page: 20, status: status || null, search: search || null }),
  });

  const selectCategory = (next: string) => {
    const nextParams = new URLSearchParams(params);
    nextParams.set('category', next);
    setParams(nextParams, { replace: true });
    setPage(1);
  };

  const detailsQ = useQuery({
    queryKey: ['admin-payout', detailsId],
    queryFn: () => payoutsApi.get(detailsId as number),
    enabled: detailsId !== null,
  });

  // The confirm dialog shows which settlements the payment will close.
  const paidDetailQ = useQuery({
    queryKey: ['admin-payout', paidTarget?.id],
    queryFn: () => payoutsApi.get(paidTarget!.id),
    enabled: paidTarget !== null,
  });

  const payouts = data?.data ?? [];
  const categoryCounts = (data?.meta as { category_counts?: Partial<Record<AdminPayoutCategory, number>> } | undefined)?.category_counts;

  const invalidate = (id?: number) => {
    void qc.invalidateQueries({ queryKey: ['admin-payouts'] });
    if (id !== undefined) void qc.invalidateQueries({ queryKey: ['admin-payout', id] });
  };

  const processing = useMutation({
    mutationFn: (id: number) => payoutsApi.processing(id),
    onSuccess: (_d, id) => {
      toast('Payout moved to processing');
      invalidate(id);
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Action failed', 'error'),
  });

  const failMutation = useMutation({
    mutationFn: ({ id, reason }: { id: number; reason?: string }) => payoutsApi.failed(id, reason),
    onSuccess: (_d, vars) => {
      toast('Payout marked as failed');
      setFailTarget(null);
      setFailReason('');
      setFailError(null);
      invalidate(vars.id);
    },
    onError: (err) => setFailError(fieldError(err, 'reason', 'Could not mark the payout as failed')),
  });

  const paidMutation = useMutation({
    mutationFn: ({ id, utr: reference, adminRemark }: { id: number; utr: string; adminRemark?: string }) =>
      payoutsApi.paid(id, reference, adminRemark),
    onSuccess: (payout) => {
      toast(paidTarget?.status === 'SUCCESS' ? 'UTR recorded' : 'Payout marked as paid');
      setPaidTarget(null);
      setUtr('');
      setUtrError(null);
      setRemark('');
      setRemarkError(null);
      invalidate(payout.id);
    },
    onError: (err) => {
      if (err instanceof ApiError && err.errors?.utr?.length) {
        setUtrError(err.errors.utr[0]);
        return;
      }
      setRemarkError(fieldError(err, 'admin_remark', 'Could not mark the payout as paid'));
    },
  });

  const openPaidModal = (p: AdminPayout) => {
    setPaidTarget(p);
    setUtr(p.utr ?? '');
    setUtrError(null);
    setRemark(p.admin_remark ?? '');
    setRemarkError(null);
  };

  const closePaidModal = () => {
    if (paidMutation.isPending) return;
    setPaidTarget(null);
    setUtr('');
    setUtrError(null);
    setRemark('');
    setRemarkError(null);
  };

  const confirmPaid = () => {
    if (!paidTarget || paidMutation.isPending) return;

    const reference = normalizeUtr(utr);
    if (!reference) {
      setUtrError('Enter the bank reference (UTR) of the transfer.');
      return;
    }
    if (!UTR_PATTERN.test(reference)) {
      setUtrError('Enter a valid UTR: 10 to 30 letters and digits.');
      return;
    }

    const trimmed = remark.trim();
    if (trimmed.length > MAX_REMARK_LENGTH) {
      setRemarkError(`Admin remark cannot exceed ${MAX_REMARK_LENGTH} characters.`);
      return;
    }

    setUtrError(null);
    setRemarkError(null);
    paidMutation.mutate({ id: paidTarget.id, utr: reference, adminRemark: trimmed || undefined });
  };

  const openFailModal = (p: AdminPayout) => {
    setFailTarget(p);
    setFailReason('');
    setFailError(null);
  };

  const confirmFailed = () => {
    if (!failTarget || failMutation.isPending) return;
    const reason = failReason.trim();
    if (!reason) {
      setFailError('Enter why the transfer failed. The recipient sees this reason.');
      return;
    }
    failMutation.mutate({ id: failTarget.id, reason });
  };

  const recordingUtrOnly = paidTarget?.status === 'SUCCESS';
  const paidWarning = paidTarget ? bankWarning(paidTarget) : null;

  return (
    <>
      <PageHeader
        title="Payouts"
        description="Choose a category to see its payout requests. Transfers are made manually; record each one with its bank UTR."
        actions={
          <Button variant="outline" size="sm" onClick={() => void refetch()}>
            <RefreshCw className="h-3.5 w-3.5" /> Refresh
          </Button>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select aria-label="Payout category" className="w-full sm:w-64" value={category} onChange={(e) => selectCategory(e.target.value)}>
          {PAYOUT_CATEGORIES.map((c) => (
            <option key={c.value} value={c.value}>
              {c.label}
              {categoryCounts?.[c.value] !== undefined ? ` (${categoryCounts[c.value]})` : ''}
            </option>
          ))}
        </Select>
        <div className="relative w-full sm:w-72">
          <Input
            placeholder="Search payout, recipient or UTR…"
            aria-label="Search payouts"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                setSearch(query.trim());
                setPage(1);
              }
            }}
          />
        </div>
        <select
          aria-label="Filter by status"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value);
            setPage(1);
          }}
          className="h-9 rounded-md border border-neutral-200 bg-white px-3 text-sm text-neutral-700"
        >
          {statusOptions.map((s) => (
            <option key={s} value={s}>
              {s === '' ? 'All statuses' : s}
            </option>
          ))}
        </select>
      </div>
      <p className="-mt-2 mb-4 text-xs text-neutral-500">
        <span className="font-semibold text-neutral-700">{categoryMeta.label}:</span> {categoryMeta.hint}
      </p>

      {isLoading ? (
        <Card className="p-8">
          <Skeleton className="h-10 w-full" />
        </Card>
      ) : isError ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <Card className="px-0 py-0">
          {/* Fits a 1366px laptop: fixed layout, wrapping cells, merged columns, one actions menu per row. */}
          <Table className="table-fixed">
            <THead>
              <THeadRow>
                <THeadCell compact className="w-[19%]">Payout</THeadCell>
                {columns.map((col) => (
                  <THeadCell compact key={col.header}>
                    {col.header}
                  </THeadCell>
                ))}
                <THeadCell compact className="w-[13%]">Amount &amp; status</THeadCell>
                <THeadCell compact className="w-[13%]">Requested</THeadCell>
                <THeadCell compact className="w-14 text-right">
                  <span className="sr-only">Actions</span>
                </THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {payouts.map((p: AdminPayout) => {
                const busy = processing.isPending && processing.variables === p.id;
                return (
                  <TRow key={p.id}>
                    <TCell compact>
                      <p className="break-all font-medium leading-snug">#{p.payout_number}</p>
                      <p className="text-xs text-neutral-400">
                        ID {p.id}
                        {p.linked_settlements_count ? ` · ${p.linked_settlements_count} settlement${p.linked_settlements_count === 1 ? '' : 's'}` : ''}
                      </p>
                      {p.utr && (
                        <p className="mt-1 break-all font-mono text-xs text-neutral-700">
                          <span className="font-sans font-semibold">UTR </span>
                          {p.utr}
                        </p>
                      )}
                      {p.status === 'SUCCESS' && p.admin_remark && (
                        <p className="mt-2 whitespace-pre-wrap break-words rounded-lg bg-ink-50 px-2 py-1 text-xs text-neutral-600">
                          <span className="font-semibold text-neutral-700">Admin remark: </span>
                          {p.admin_remark}
                        </p>
                      )}
                    </TCell>
                    {columns.map((col) => (
                      <TCell compact key={col.header}>
                        {col.render(p)}
                      </TCell>
                    ))}
                    <TCell compact>
                      <p className="font-medium" title={formatCurrency(Number(p.amount))}>
                        {formatCompactCurrency(Number(p.amount))}
                      </p>
                      <div className="mt-1">
                        <StatusBadge status={p.status} />
                      </div>
                    </TCell>
                    <TCell compact>
                      <p className="text-sm">{formatDateTime(p.created_at)}</p>
                      <p className="text-xs text-neutral-400">{timeFromNow(p.created_at)}</p>
                    </TCell>
                    <TCell compact className="text-right">
                      <Dropdown
                        trigger={
                          <Button size="sm" variant="outline" aria-label={`Actions for payout #${p.payout_number}`} className="px-2">
                            {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <MoreHorizontal className="h-4 w-4" />}
                          </Button>
                        }
                        items={[
                          { label: 'Details', icon: <Eye className="h-4 w-4" />, onSelect: () => setDetailsId(p.id) },
                          ...(p.status === 'PENDING'
                            ? [
                                {
                                  label: 'Process',
                                  icon: <Loader2 className="h-4 w-4" />,
                                  disabled: processing.isPending,
                                  onSelect: () => processing.mutate(p.id),
                                },
                              ]
                            : []),
                          ...(p.status === 'PENDING' || p.status === 'PROCESSING'
                            ? [
                                { label: 'Mark paid', icon: <CheckCircle2 className="h-4 w-4" />, onSelect: () => openPaidModal(p) },
                                {
                                  label: 'Mark failed',
                                  icon: <XCircle className="h-4 w-4" />,
                                  tone: 'danger' as const,
                                  onSelect: () => openFailModal(p),
                                },
                              ]
                            : []),
                          ...(p.status === 'SUCCESS' && !p.utr
                            ? [{ label: 'Add UTR', icon: <Landmark className="h-4 w-4" />, onSelect: () => openPaidModal(p) }]
                            : []),
                        ]}
                      />
                    </TCell>
                  </TRow>
                );
              })}
            </TBody>
          </Table>

          <div className="flex items-center justify-between border-t border-neutral-100 px-6 py-4">
            <p className="text-sm text-neutral-500">
              {data?.total ?? 0} {categoryMeta.label.toLowerCase()} payout{data?.total === 1 ? '' : 's'}
            </p>
            {data && <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />}
          </div>
        </Card>
      )}

      <Modal
        open={paidTarget !== null}
        onOpenChange={(open) => !open && closePaidModal()}
        title={recordingUtrOnly ? 'Record bank reference' : 'Confirm payout payment'}
        description={
          recordingUtrOnly
            ? 'This payout was marked paid before UTRs were recorded. Add the bank reference of the transfer. It can only be set once.'
            : 'Record the manual bank transfer against this payout. No transfer is initiated from here.'
        }
        wide
      >
        {paidTarget && (
          <div className="space-y-4">
            <div className="rounded-xl border border-ink-100 bg-ink-50/60 p-4">
              <dl className="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                  <dt className="text-xs uppercase tracking-wide text-neutral-500">Payout reference</dt>
                  <dd className="mt-0.5 font-mono text-xs font-semibold text-neutral-900">{paidTarget.payout_number}</dd>
                </div>
                <div>
                  <dt className="text-xs uppercase tracking-wide text-neutral-500">Recipient</dt>
                  <dd className="mt-0.5 font-medium text-neutral-900">{partyName(paidTarget)}</dd>
                  <dd className="text-xs capitalize text-neutral-500">{partyLabel(paidTarget)}</dd>
                </div>
                <div>
                  <dt className="text-xs uppercase tracking-wide text-neutral-500">Amount</dt>
                  <dd className="mt-0.5 text-base font-bold text-neutral-900">{formatCurrency(Number(paidTarget.amount))}</dd>
                </div>
                <div>
                  <dt className="text-xs uppercase tracking-wide text-neutral-500">Bank</dt>
                  <dd className="mt-0.5 text-neutral-800">{bankLabel(paidTarget)}</dd>
                  <dd className="text-xs text-neutral-500">
                    {paidTarget.bank_account_name ?? '—'}
                    {paidTarget.bank_account_number ? ` · ${paidTarget.bank_account_number}` : ''}
                  </dd>
                </div>
              </dl>
            </div>

            {paidWarning && !recordingUtrOnly && (
              <p role="alert" className="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800">
                <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                {paidWarning}
              </p>
            )}

            {!recordingUtrOnly && (
              <div>
                <p className="mb-2 text-xs uppercase tracking-wide text-neutral-500">Settlements</p>
                {paidDetailQ.isLoading ? (
                  <Skeleton className="h-16 w-full" />
                ) : paidDetailQ.data ? (
                  <SettlementLinkage payout={paidDetailQ.data} />
                ) : (
                  <p className="text-sm text-neutral-500">Settlement details could not be loaded.</p>
                )}
              </div>
            )}

            <div>
              <label htmlFor="payout-utr" className="mb-1.5 block text-sm font-medium text-neutral-700">
                Bank reference (UTR) <span className="text-red-600">*</span>
              </label>
              <Input
                id="payout-utr"
                value={utr}
                onChange={(e) => {
                  setUtr(e.target.value.toUpperCase());
                  if (utrError) setUtrError(null);
                }}
                maxLength={40}
                autoComplete="off"
                spellCheck={false}
                disabled={paidMutation.isPending}
                placeholder="e.g. HDFCN52026111812345"
                aria-invalid={utrError ? true : undefined}
                aria-describedby="payout-utr-help"
                className="font-mono uppercase"
              />
              <p id="payout-utr-help" className="mt-1.5 text-xs text-neutral-400">
                The NEFT/IMPS/RTGS reference from your bank statement. Each UTR can be used on one payout only.
              </p>
              {utrError && (
                <p role="alert" className="mt-2 rounded-lg bg-red-50 px-3 py-2 text-xs font-medium text-red-700">
                  {utrError}
                </p>
              )}
            </div>

            {!recordingUtrOnly && (
              <div>
                <label htmlFor="admin-remark" className="mb-1.5 flex items-center justify-between text-sm font-medium text-neutral-700">
                  <span>
                    Admin remark <span className="font-normal text-neutral-400">(optional)</span>
                  </span>
                  <span className="text-xs font-normal text-neutral-400">
                    {remark.length}/{MAX_REMARK_LENGTH}
                  </span>
                </label>
                <Textarea
                  id="admin-remark"
                  value={remark}
                  onChange={(e) => {
                    setRemark(e.target.value);
                    if (remarkError) setRemarkError(null);
                  }}
                  rows={3}
                  maxLength={MAX_REMARK_LENGTH}
                  disabled={paidMutation.isPending}
                  placeholder="e.g. Paid via SBI bank transfer on 23 October 2026."
                />
                <p className="mt-1.5 text-xs text-neutral-400">This note is shown to the recipient in their payout history.</p>
                {remarkError && (
                  <p role="alert" className="mt-2 rounded-lg bg-red-50 px-3 py-2 text-xs font-medium text-red-700">
                    {remarkError}
                  </p>
                )}
              </div>
            )}

            <div className="flex justify-end gap-2 pt-1">
              <Button variant="outline" size="sm" disabled={paidMutation.isPending} onClick={closePaidModal}>
                Cancel
              </Button>
              <Button variant="success" size="sm" loading={paidMutation.isPending} onClick={confirmPaid}>
                <CheckCircle2 className="h-3.5 w-3.5" /> {recordingUtrOnly ? 'Save UTR' : 'Confirm payment'}
              </Button>
            </div>
          </div>
        )}
      </Modal>

      <Modal
        open={failTarget !== null}
        onOpenChange={(open) => {
          if (!open && !failMutation.isPending) setFailTarget(null);
        }}
        title="Mark payout as failed"
        description={failTarget ? `${failTarget.payout_number} · ${formatCurrency(Number(failTarget.amount))} to ${partyName(failTarget)}` : undefined}
      >
        {failTarget && (
          <div className="space-y-4">
            <p className="text-sm text-neutral-600">
              The amount is released back to the recipient&apos;s withdrawable balance so they can request it again.
            </p>
            <div>
              <label htmlFor="fail-reason" className="mb-1.5 flex items-center justify-between text-sm font-medium text-neutral-700">
                <span>
                  Reason <span className="text-red-600">*</span>
                </span>
                <span className="text-xs font-normal text-neutral-400">
                  {failReason.length}/{MAX_REASON_LENGTH}
                </span>
              </label>
              <Textarea
                id="fail-reason"
                value={failReason}
                onChange={(e) => {
                  setFailReason(e.target.value);
                  if (failError) setFailError(null);
                }}
                rows={3}
                maxLength={MAX_REASON_LENGTH}
                disabled={failMutation.isPending}
                placeholder="e.g. Bank returned the transfer: account closed."
              />
              {failError && (
                <p role="alert" className="mt-2 rounded-lg bg-red-50 px-3 py-2 text-xs font-medium text-red-700">
                  {failError}
                </p>
              )}
            </div>
            <div className="flex justify-end gap-2">
              <Button variant="outline" size="sm" disabled={failMutation.isPending} onClick={() => setFailTarget(null)}>
                Cancel
              </Button>
              <Button variant="danger" size="sm" loading={failMutation.isPending} onClick={confirmFailed}>
                <XCircle className="h-3.5 w-3.5" /> Mark failed
              </Button>
            </div>
          </div>
        )}
      </Modal>

      <Modal
        open={detailsId !== null}
        onOpenChange={(open) => !open && setDetailsId(null)}
        title="Payout details"
        description={detailsQ.data ? detailsQ.data.payout_number : undefined}
        wide
      >
        {detailsQ.isLoading ? (
          <Skeleton className="h-40 w-full" />
        ) : detailsQ.isError ? (
          <ErrorState onRetry={() => void detailsQ.refetch()} />
        ) : detailsQ.data ? (
          <div className="space-y-5">
            <dl className="grid gap-4 text-sm sm:grid-cols-2">
              <div>
                <dt className="text-xs uppercase tracking-wide text-neutral-500">Recipient</dt>
                <dd className="mt-0.5 font-medium text-neutral-900">{partyName(detailsQ.data)}</dd>
                <dd className="text-xs capitalize text-neutral-500">{partyLabel(detailsQ.data)}</dd>
              </div>
              <div>
                <dt className="text-xs uppercase tracking-wide text-neutral-500">Amount</dt>
                <dd className="mt-0.5 text-base font-bold text-neutral-900">{formatCurrency(Number(detailsQ.data.amount))}</dd>
              </div>
              <div>
                <dt className="text-xs uppercase tracking-wide text-neutral-500">Status</dt>
                <dd className="mt-0.5">
                  <StatusBadge status={detailsQ.data.status} />
                </dd>
              </div>
              <div>
                <dt className="text-xs uppercase tracking-wide text-neutral-500">Bank reference (UTR)</dt>
                <dd className="mt-0.5 font-mono text-sm text-neutral-900">{detailsQ.data.utr ?? '—'}</dd>
              </div>
              <div>
                <dt className="text-xs uppercase tracking-wide text-neutral-500">Requested</dt>
                <dd className="mt-0.5 text-neutral-800">{formatDateTime(detailsQ.data.created_at)}</dd>
              </div>
              <div>
                <dt className="text-xs uppercase tracking-wide text-neutral-500">Paid</dt>
                <dd className="mt-0.5 text-neutral-800">
                  {detailsQ.data.status === 'SUCCESS' && detailsQ.data.processed_at ? formatDateTime(detailsQ.data.processed_at) : '—'}
                </dd>
                {detailsQ.data.paid_by && (
                  <dd className="text-xs text-neutral-500">by {detailsQ.data.paid_by.name ?? detailsQ.data.paid_by.email}</dd>
                )}
              </div>
              <div className="sm:col-span-2">
                <dt className="text-xs uppercase tracking-wide text-neutral-500">Bank</dt>
                <dd className="mt-0.5 text-neutral-800">{bankLabel(detailsQ.data)}</dd>
                <dd className="text-xs text-neutral-500">
                  {detailsQ.data.bank_account_name ?? '—'}
                  {detailsQ.data.bank_account_number ? ` · ${detailsQ.data.bank_account_number}` : ''}
                </dd>
                {detailsQ.data.bank_details_issue && (
                  <dd className="mt-2 flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800">
                    <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    {detailsQ.data.bank_details_issue}
                  </dd>
                )}
              </div>
              {detailsQ.data.failure_reason && (
                <div className="sm:col-span-2">
                  <dt className="text-xs uppercase tracking-wide text-neutral-500">Failure reason</dt>
                  <dd className="mt-0.5 whitespace-pre-wrap break-words text-neutral-800">{detailsQ.data.failure_reason}</dd>
                </div>
              )}
            </dl>

            <div className="rounded-xl border border-ink-100 bg-ink-50/60 p-4">
              <p className="text-xs uppercase tracking-wide text-neutral-500">Admin remark</p>
              {detailsQ.data.status === 'SUCCESS' && detailsQ.data.admin_remark ? (
                <p className="mt-1 whitespace-pre-wrap break-words text-sm text-neutral-800">{detailsQ.data.admin_remark}</p>
              ) : (
                <p className="mt-1 text-sm text-neutral-500">No admin remark recorded.</p>
              )}
            </div>

            <div>
              <p className="mb-2 text-xs uppercase tracking-wide text-neutral-500">Settlement records</p>
              <SettlementLinkage payout={detailsQ.data} />
            </div>

            <div>
              <p className="mb-2 flex items-center gap-1.5 text-xs uppercase tracking-wide text-neutral-500">
                <History className="h-3.5 w-3.5" /> Status history
              </p>
              <StatusHistory payout={detailsQ.data} />
            </div>
          </div>
        ) : null}
      </Modal>
    </>
  );
}
