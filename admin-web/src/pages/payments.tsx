import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, RefreshCw, Search } from 'lucide-react';
import { paymentsAdminApi } from '@/repositories/ops';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { formatCurrency, formatDateTime } from '@/lib/utils';
import { DateRangeFilter } from '@/components/ui/date-range-filter';

const STATUSES = ['INITIATED', 'PENDING', 'SUCCESS', 'FAILED', 'CANCELLED', 'REFUNDED', 'PARTIALLY_REFUNDED'];
const SERVICES = [
  { value: 'food', label: 'Food orders' },
  { value: 'grocery', label: 'Grocery orders' },
  { value: 'ride', label: 'Rides' },
  { value: 'wallet', label: 'Wallet top-ups' },
];
// Gateway methods (PaymentService::PAYMENT_METHODS) plus cash collected at the door.
const METHODS = ['upi', 'card', 'net_banking', 'wallet', 'cash'];
const SOURCES = [
  { value: 'gateway', label: 'Online (gateway)' },
  { value: 'wallet', label: 'Wallet spend' },
  { value: 'cash', label: 'Cash collected' },
];
const selectClass = 'h-10 rounded-lg border border-ink-200 bg-white px-3 text-sm';

export function PaymentsPage() {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('');
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [service, setService] = useState('');
  const [method, setMethod] = useState('');
  const [source, setSource] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-payments', page, status, search, service, method, source, dateFrom, dateTo],
    queryFn: () =>
      paymentsAdminApi.list({
        page,
        status: status || null,
        search: search || null,
        service: service || null,
        method: method || null,
        source: source || null,
        from: dateFrom || null,
        to: dateTo || null,
      }),
  });

  const failedCount = Number((data?.meta as { failed_count?: number } | undefined)?.failed_count ?? 0);

  return (
    <>
      <PageHeader
        title="Payments"
        description="Every food, grocery and ride payment: online attempts (including failures), wallet spend and cash collected on delivery"
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            placeholder="Payment no., order/ride no., gateway ref or customer…"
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
          className={selectClass}
          value={status}
          onChange={(e) => {
            setStatus(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All statuses</option>
          {STATUSES.map((s) => (
            <option key={s} value={s}>
              {s.toLowerCase().replace(/_/g, ' ')}
            </option>
          ))}
        </select>
        <select
          aria-label="Filter by service"
          className={selectClass}
          value={service}
          onChange={(e) => {
            setService(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All services</option>
          {SERVICES.map((s) => (
            <option key={s.value} value={s.value}>
              {s.label}
            </option>
          ))}
        </select>
        <select
          aria-label="Filter by method"
          className={selectClass}
          value={method}
          onChange={(e) => {
            setMethod(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All methods</option>
          {METHODS.map((m) => (
            <option key={m} value={m}>
              {m.replace(/_/g, ' ').toUpperCase()}
            </option>
          ))}
        </select>
        <select
          aria-label="Filter by source"
          className={selectClass}
          value={source}
          onChange={(e) => {
            setSource(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All sources</option>
          {SOURCES.map((s) => (
            <option key={s.value} value={s.value}>
              {s.label}
            </option>
          ))}
        </select>
        <DateRangeFilter
          from={dateFrom}
          to={dateTo}
          onChange={(range) => {
            setDateFrom(range.from);
            setDateTo(range.to);
            setPage(1);
          }}
        />
        {failedCount > 0 && (
          <button
            type="button"
            onClick={() => {
              setStatus('FAILED');
              setPage(1);
            }}
            className="inline-flex h-10 items-center gap-2 rounded-lg border border-rose-200 bg-rose-50 px-3 text-sm font-medium text-rose-700 hover:bg-rose-100"
          >
            <AlertTriangle className="h-4 w-4" /> {failedCount} failed
          </button>
        )}
        <Button variant="outline" size="sm" onClick={() => void refetch()} disabled={isFetching}>
          <RefreshCw className="h-4 w-4" /> Refresh
        </Button>
      </div>

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState message="Failed to load payments" onRetry={() => void refetch()} />
        ) : (
          <>
            <Table>
              <THead>
                <THeadRow>
                  <THeadCell>Payment</THeadCell>
                  <THeadCell>Customer</THeadCell>
                  <THeadCell>For</THeadCell>
                  <THeadCell>Method</THeadCell>
                  <THeadCell>Amount</THeadCell>
                  <THeadCell>Status</THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.length === 0 && (
                  <TRow>
                    <TCell colSpan={6} className="text-center text-neutral-400">
                      No payments found.
                    </TCell>
                  </TRow>
                )}
                {data.data.map((p) => (
                  <TRow key={p.ledger_key ?? p.id}>
                    <TCell>
                      <p className="font-semibold text-neutral-900">{p.payment_number}</p>
                      <p className="text-xs text-neutral-400">{formatDateTime(p.created_at)}</p>
                      {p.provider_reference && <p className="text-xs text-neutral-400">{p.provider_reference}</p>}
                    </TCell>
                    <TCell className="text-sm">
                      {p.user?.name ?? '—'}
                      <span className="block text-xs text-neutral-400">{p.user?.phone ?? ''}</span>
                    </TCell>
                    <TCell className="text-sm">
                      {p.reference_number ?? (p.payable_type ? `${p.payable_type} #${p.payable_id}` : '—')}
                      {p.service && <span className="block text-xs capitalize text-neutral-400">{p.service === 'wallet' ? 'wallet top-up' : p.service}</span>}
                    </TCell>
                    <TCell className="text-sm capitalize">
                      {p.method ?? '—'}
                      <span className="block text-xs text-neutral-400">
                        {p.gateway ?? (p.source === 'cash' ? 'collected on delivery' : p.source === 'wallet' ? 'customer wallet' : '')}
                      </span>
                    </TCell>
                    <TCell className="font-medium">{formatCurrency(p.amount)}</TCell>
                    <TCell>
                      <StatusBadge status={p.status.toLowerCase()} />
                      {p.failure_reason && <p className="mt-1 max-w-[220px] text-xs text-rose-600">{p.failure_reason}</p>}
                    </TCell>
                  </TRow>
                ))}
              </TBody>
            </Table>
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
