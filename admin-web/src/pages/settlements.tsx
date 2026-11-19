import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CalendarClock, Eye, RefreshCw, Wallet } from 'lucide-react';
import { settlementsApi } from '@/repositories/settlements';
import { ApiError } from '@/lib/api';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Input, Select, Field } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { Modal } from '@/components/ui/modal';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatCard } from '@/components/ui/stat';
import { DateRangeFilter } from '@/components/ui/date-range-filter';
import { toast } from '@/components/ui/toast';
import { cn, formatCurrency, formatDateTime } from '@/lib/utils';
import type {
  AdminSettlementCycle,
  AdminSettlementRow,
  SettlementCycleType,
  SettlementPartyType,
  SettlementStatusFilter,
} from '@/typings/settlements';

const PER_PAGE = 20;

const PARTY_LABELS: Record<SettlementPartyType, string> = {
  vendor: 'Vendor',
  driver: 'Driver',
  delivery_partner: 'Delivery partner',
};

const WEEK_DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

const capitalize = (value: string) => value.charAt(0).toUpperCase() + value.slice(1);

function periodLabel(start: string | null, end: string | null): string {
  if (!start && !end) return '—';
  return start === end ? start ?? '—' : `${start ?? '…'} – ${end ?? '…'}`;
}

function partyLabel(type: string): string {
  return PARTY_LABELS[type as SettlementPartyType] ?? type.replace(/_/g, ' ');
}

function cycleLabel(cycle: AdminSettlementCycle | null | undefined): string {
  if (!cycle) return '—';
  return cycle.cycle === 'weekly' ? `Weekly, settled every ${capitalize(cycle.week_day)}` : 'Daily';
}

/** Unpaid comes from the server's `is_unpaid`; any other status is shown as recorded. */
function SettlementStatus({ status, unpaid }: { status: string; unpaid: boolean }) {
  const tone = unpaid
    ? 'bg-amber-50 text-amber-700 ring-amber-200'
    : status === 'reversed'
      ? 'bg-neutral-100 text-neutral-700 ring-neutral-200'
      : 'bg-emerald-50 text-emerald-700 ring-emerald-200';
  const label = unpaid ? 'Unpaid' : capitalize(status.replace(/_/g, ' '));
  return <span className={cn('inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset', tone)}>{label}</span>;
}

function SettlementDetail({ id }: { id: number }) {
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-settlement', id],
    queryFn: () => settlementsApi.get(id),
  });

  if (isLoading) return <Skeleton className="h-10 w-full" rows={4} />;
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />;

  return (
    <div className="space-y-5">
      <div className="rounded-xl border border-ink-100 bg-ink-50/60 p-4">
        <dl className="grid gap-3 text-sm sm:grid-cols-3">
          <div>
            <dt className="text-xs uppercase tracking-wide text-neutral-500">Party</dt>
            <dd className="mt-0.5 font-medium text-neutral-900">{data.party.name ?? '—'}</dd>
            <dd className="text-xs text-neutral-500">{partyLabel(data.party_type)}</dd>
          </div>
          <div>
            <dt className="text-xs uppercase tracking-wide text-neutral-500">Period</dt>
            <dd className="mt-0.5 text-neutral-900">{periodLabel(data.period_start, data.period_end)}</dd>
            <dd className="text-xs capitalize text-neutral-500">{data.period_type}</dd>
          </div>
          <div>
            <dt className="text-xs uppercase tracking-wide text-neutral-500">Status</dt>
            <dd className="mt-0.5">
              <SettlementStatus status={data.status} unpaid={data.is_unpaid} />
            </dd>
            {data.paid_at && <dd className="text-xs text-neutral-500">Paid {formatDateTime(data.paid_at)}</dd>}
          </div>
          <div>
            <dt className="text-xs uppercase tracking-wide text-neutral-500">Gross</dt>
            <dd className="mt-0.5 text-neutral-900">{formatCurrency(Number(data.gross_earnings))}</dd>
          </div>
          <div>
            <dt className="text-xs uppercase tracking-wide text-neutral-500">Commission</dt>
            <dd className="mt-0.5 text-neutral-900">{formatCurrency(Number(data.total_commission))}</dd>
          </div>
          <div>
            <dt className="text-xs uppercase tracking-wide text-neutral-500">Refunds</dt>
            <dd className="mt-0.5 text-neutral-900">{formatCurrency(Number(data.total_refunds))}</dd>
          </div>
          <div>
            <dt className="text-xs uppercase tracking-wide text-neutral-500">Net payable</dt>
            <dd className="mt-0.5 font-semibold text-neutral-900">{formatCurrency(Number(data.net_payable))}</dd>
          </div>
          <div>
            <dt className="text-xs uppercase tracking-wide text-neutral-500">Paid</dt>
            <dd className="mt-0.5 text-neutral-900">{formatCurrency(Number(data.amount_paid))}</dd>
          </div>
          <div>
            <dt className="text-xs uppercase tracking-wide text-neutral-500">Outstanding</dt>
            <dd className="mt-0.5 font-semibold text-amber-700">{formatCurrency(Number(data.outstanding))}</dd>
          </div>
        </dl>
        {data.notes && <p className="mt-3 text-xs text-neutral-500">{data.notes}</p>}
      </div>

      <section>
        <p className="mb-2 text-xs uppercase tracking-wide text-neutral-500">Items ({data.items.length})</p>
        {data.items.length === 0 ? (
          <p className="text-sm text-neutral-500">This settlement has no itemised lines.</p>
        ) : (
          <div className="overflow-x-auto rounded-xl border border-ink-100">
            <table className="w-full text-left text-sm">
              <thead className="bg-ink-50/60 text-xs text-neutral-500">
                <tr>
                  <th className="px-3 py-2 font-medium">Line</th>
                  <th className="px-3 py-2 font-medium">Source</th>
                  <th className="px-3 py-2 text-right font-medium">Amount</th>
                </tr>
              </thead>
              <tbody>
                {data.items.map((item) => (
                  <tr key={item.id} className="border-t border-ink-100">
                    <td className="px-3 py-2 text-neutral-800">{item.description ?? '—'}</td>
                    <td className="px-3 py-2 whitespace-nowrap text-xs text-neutral-500">
                      {item.source_type.replace(/_/g, ' ')} #{item.source_id}
                    </td>
                    <td className={cn('px-3 py-2 text-right font-medium', item.direction === 'debit' ? 'text-red-700' : 'text-neutral-900')}>
                      {item.direction === 'debit' ? '−' : ''}
                      {formatCurrency(Number(item.amount))}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <section>
        <p className="mb-2 text-xs uppercase tracking-wide text-neutral-500">Payouts</p>
        {data.payouts.length === 0 ? (
          <p className="text-sm text-neutral-500">No payout has been applied to this settlement yet.</p>
        ) : (
          <div className="overflow-x-auto rounded-xl border border-ink-100">
            <table className="w-full text-left text-sm">
              <thead className="bg-ink-50/60 text-xs text-neutral-500">
                <tr>
                  <th className="px-3 py-2 font-medium">Payout</th>
                  <th className="px-3 py-2 font-medium">UTR</th>
                  <th className="px-3 py-2 text-right font-medium">Applied here</th>
                  <th className="px-3 py-2 font-medium">Paid on</th>
                </tr>
              </thead>
              <tbody>
                {data.payouts.map((payout) => (
                  <tr key={payout.id} className="border-t border-ink-100">
                    <td className="px-3 py-2 font-mono text-xs">{payout.payout_number}</td>
                    <td className="px-3 py-2 font-mono text-xs">{payout.utr ?? '—'}</td>
                    <td className="px-3 py-2 text-right font-medium">{formatCurrency(Number(payout.applied))}</td>
                    <td className="px-3 py-2 text-xs text-neutral-600">{payout.processed_at ? formatDateTime(payout.processed_at) : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      {data.status_history.length > 0 && (
        <section>
          <p className="mb-2 text-xs uppercase tracking-wide text-neutral-500">Status history</p>
          <ol className="space-y-1 text-sm">
            {data.status_history.map((entry) => (
              <li key={entry.id} className="flex flex-wrap items-center gap-2 text-neutral-700">
                <span className="capitalize">{entry.from ? `${entry.from} → ${entry.to}` : `Created as ${entry.to}`}</span>
                {entry.reason && <span className="text-xs text-neutral-500">· {entry.reason}</span>}
                <span className="ml-auto text-xs text-neutral-500">{entry.created_at ? formatDateTime(entry.created_at) : '—'}</span>
              </li>
            ))}
          </ol>
        </section>
      )}
    </div>
  );
}

function CycleModal({ open, cycle, onClose }: { open: boolean; cycle: AdminSettlementCycle | null; onClose: () => void }) {
  const qc = useQueryClient();
  const [value, setValue] = useState<SettlementCycleType>(cycle?.cycle ?? 'daily');
  const [weekDay, setWeekDay] = useState(cycle?.week_day ?? 'monday');
  const [error, setError] = useState<string | null>(null);

  const save = useMutation({
    mutationFn: () => settlementsApi.updateCycle(value, weekDay),
    onSuccess: () => {
      toast('Settlement cycle updated');
      void qc.invalidateQueries({ queryKey: ['admin-settlements'] });
      onClose();
    },
    onError: (err) => {
      if (err instanceof ApiError && err.errors) {
        setError(err.errors.week_day?.[0] ?? err.errors.cycle?.[0] ?? err.message);
        return;
      }
      setError(err instanceof Error ? err.message : 'Could not update the settlement cycle');
    },
  });

  return (
    <Modal
      open={open}
      onOpenChange={(next) => !next && !save.isPending && onClose()}
      title="Settlement cycle"
      description="How earnings are grouped into settlements. The change applies to periods opened from now on; open settlements keep their period."
    >
      <div className="space-y-4">
        <Field label="Cycle" htmlFor="settlement-cycle">
          <Select id="settlement-cycle" value={value} onChange={(e) => setValue(e.target.value as SettlementCycleType)}>
            <option value="daily">Daily</option>
            <option value="weekly">Weekly</option>
          </Select>
        </Field>
        {value === 'weekly' && (
          <Field
            label="Settlement day"
            htmlFor="settlement-week-day"
            hint="Each weekly period starts on this day, and the previous week is settled on it."
          >
            <Select id="settlement-week-day" value={weekDay} onChange={(e) => setWeekDay(e.target.value)}>
              {(cycle?.week_days ?? WEEK_DAYS).map((day) => (
                <option key={day} value={day}>
                  {capitalize(day)}
                </option>
              ))}
            </Select>
          </Field>
        )}
        {error && (
          <p role="alert" className="text-sm text-red-700">
            {error}
          </p>
        )}
        <div className="flex justify-end gap-2">
          <Button variant="outline" onClick={onClose} disabled={save.isPending}>
            Cancel
          </Button>
          <Button
            loading={save.isPending}
            onClick={() => {
              setError(null);
              save.mutate();
            }}
          >
            Save cycle
          </Button>
        </div>
      </div>
    </Modal>
  );
}

export function SettlementsPage() {
  const profile = useAuthStore((s) => s.profile);
  const canEditCycle = hasPermission(profile, 'settlements.update');
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState<SettlementStatusFilter | ''>('unpaid');
  const [partyType, setPartyType] = useState<SettlementPartyType | ''>('');
  const [range, setRange] = useState({ from: '', to: '' });
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [detailId, setDetailId] = useState<number | null>(null);
  const [cycleOpen, setCycleOpen] = useState(false);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-settlements', page, status, partyType, range.from, range.to, search],
    queryFn: () =>
      settlementsApi.list({ page, per_page: PER_PAGE, status, party_type: partyType, from: range.from, to: range.to, search }),
  });

  const rows = data?.data ?? [];
  const summary = data?.summary ?? null;
  const cycle = data?.cycle ?? null;
  const pagination = data?.pagination;

  const notYet = (key: 'driver' | 'delivery_partner') => {
    const entry = summary?.not_yet_settled?.[key];
    return entry && Number(entry.amount) > 0 ? `+ ${formatCurrency(Number(entry.amount))} accruing this period` : undefined;
  };

  return (
    <>
      <PageHeader
        title="Settlements"
        description="Every vendor, driver and delivery-partner settlement, paid or unpaid. Payments are recorded from the Payouts screen."
        actions={
          <Button variant="outline" size="sm" onClick={() => void refetch()}>
            <RefreshCw className="h-3.5 w-3.5" /> Refresh
          </Button>
        }
      />

      <Card className="mb-4 flex flex-wrap items-center gap-4 p-4">
        <CalendarClock className="h-5 w-5 text-brand-600" />
        <div className="min-w-0 flex-1">
          <p className="text-sm font-semibold text-neutral-900">Settlement cycle: {cycleLabel(cycle)}</p>
          {cycle && (
            <p className="text-xs text-neutral-500">
              Current period {periodLabel(cycle.current_period.start, cycle.current_period.end)} · next settlement run on {cycle.next_generation_on}
            </p>
          )}
        </div>
        {canEditCycle && (
          <Button size="sm" variant="outline" onClick={() => setCycleOpen(true)} disabled={!cycle}>
            Change cycle
          </Button>
        )}
      </Card>

      {summary && (
        <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <StatCard
            label="Unpaid, all parties"
            value={formatCurrency(Number(summary.unpaid_outstanding))}
            sub={`${summary.unpaid_count} settlement${summary.unpaid_count === 1 ? '' : 's'}`}
            icon={Wallet}
            tone="warning"
          />
          <StatCard
            label="Vendors unpaid"
            value={formatCurrency(Number(summary.unpaid_by_party.vendor?.outstanding ?? 0))}
            sub={`${summary.unpaid_by_party.vendor?.count ?? 0} settlement(s)`}
            tone="slate"
          />
          <StatCard
            label="Drivers unpaid"
            value={formatCurrency(Number(summary.unpaid_by_party.driver?.outstanding ?? 0))}
            sub={notYet('driver') ?? `${summary.unpaid_by_party.driver?.count ?? 0} settlement(s)`}
            tone="slate"
          />
          <StatCard
            label="Delivery partners unpaid"
            value={formatCurrency(Number(summary.unpaid_by_party.delivery_partner?.outstanding ?? 0))}
            sub={notYet('delivery_partner') ?? `${summary.unpaid_by_party.delivery_partner?.count ?? 0} settlement(s)`}
            tone="slate"
          />
        </div>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="w-full sm:w-64">
          <Input
            placeholder="Search settlement or party…"
            aria-label="Search settlements"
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
            setStatus(e.target.value as SettlementStatusFilter | '');
            setPage(1);
          }}
          className="h-10 rounded-lg border border-ink-200 bg-white px-3 text-sm text-neutral-700"
        >
          <option value="">All statuses</option>
          <option value="unpaid">Unpaid</option>
          <option value="paid">Paid</option>
          <option value="reversed">Reversed</option>
        </select>
        <select
          aria-label="Filter by party"
          value={partyType}
          onChange={(e) => {
            setPartyType(e.target.value as SettlementPartyType | '');
            setPage(1);
          }}
          className="h-10 rounded-lg border border-ink-200 bg-white px-3 text-sm text-neutral-700"
        >
          <option value="">All parties</option>
          <option value="vendor">Vendors</option>
          <option value="driver">Drivers</option>
          <option value="delivery_partner">Delivery partners</option>
        </select>
        <DateRangeFilter
          from={range.from}
          to={range.to}
          onChange={(next) => {
            setRange(next);
            setPage(1);
          }}
        />
      </div>

      {isLoading ? (
        <Card className="p-8">
          <Skeleton className="h-10 w-full" />
        </Card>
      ) : isError ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <Card>
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Settlement</THeadCell>
                <THeadCell>Party</THeadCell>
                <THeadCell>Period</THeadCell>
                <THeadCell className="text-right">Net payable</THeadCell>
                <THeadCell className="text-right">Paid</THeadCell>
                <THeadCell className="text-right">Outstanding</THeadCell>
                <THeadCell>Status</THeadCell>
                <THeadCell className="text-right">Actions</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {rows.length === 0 ? (
                <TRow>
                  <TCell colSpan={8} className="py-10 text-center text-sm text-neutral-500">
                    No settlements match these filters.
                  </TCell>
                </TRow>
              ) : (
                rows.map((row: AdminSettlementRow) => (
                  <TRow key={row.id}>
                    <TCell>
                      <p className="font-mono text-xs font-medium text-neutral-900">{row.settlement_number}</p>
                      <p className="text-xs text-neutral-400">
                        {row.items_count} item{row.items_count === 1 ? '' : 's'}
                        {row.payouts_count ? ` · ${row.payouts_count} payout${row.payouts_count === 1 ? '' : 's'}` : ''}
                      </p>
                    </TCell>
                    <TCell>
                      <p className="text-sm">{row.party.name ?? '—'}</p>
                      <p className="text-xs text-neutral-400">{partyLabel(row.party_type)}</p>
                    </TCell>
                    <TCell>
                      <p className="whitespace-nowrap text-sm">{periodLabel(row.period_start, row.period_end)}</p>
                      <p className="text-xs capitalize text-neutral-400">{row.period_type}</p>
                    </TCell>
                    <TCell className="text-right">{formatCurrency(Number(row.net_payable))}</TCell>
                    <TCell className="text-right text-neutral-600">{formatCurrency(Number(row.amount_paid))}</TCell>
                    <TCell className={cn('text-right font-semibold', Number(row.outstanding) > 0 ? 'text-amber-700' : 'text-neutral-500')}>
                      {formatCurrency(Number(row.outstanding))}
                    </TCell>
                    <TCell>
                      <SettlementStatus status={row.status} unpaid={row.is_unpaid} />
                    </TCell>
                    <TCell className="text-right">
                      <Button size="sm" variant="ghost" onClick={() => setDetailId(row.id)} aria-label={`View ${row.settlement_number}`}>
                        <Eye className="h-3.5 w-3.5" /> Details
                      </Button>
                    </TCell>
                  </TRow>
                ))
              )}
            </TBody>
          </Table>

          <div className="flex items-center justify-between border-t border-neutral-100 px-6 py-4">
            <p className="text-sm text-neutral-500">
              {pagination?.total ?? 0} settlement{pagination?.total === 1 ? '' : 's'}
            </p>
            {pagination && (
              <Pagination page={pagination.current_page} lastPage={pagination.last_page} total={pagination.total} onChange={setPage} />
            )}
          </div>
        </Card>
      )}

      <Modal open={detailId !== null} onOpenChange={(open) => !open && setDetailId(null)} title="Settlement details" wide>
        {detailId !== null && <SettlementDetail id={detailId} />}
      </Modal>

      {cycleOpen && <CycleModal open={cycleOpen} cycle={cycle} onClose={() => setCycleOpen(false)} />}
    </>
  );
}
