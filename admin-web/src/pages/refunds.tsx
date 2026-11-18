import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { RefreshCw } from 'lucide-react';
import { refundsQueueApi } from '@/repositories/ops';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { formatCurrency, formatDateTime } from '@/lib/utils';

const STATUSES = ['REQUESTED', 'APPROVED', 'PROCESSING', 'COMPLETED', 'FAILED', 'REJECTED'];

type RefundAction = 'approve' | 'process' | 'reject';

export function RefundsPage() {
  const qc = useQueryClient();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('REQUESTED');

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-refunds', page, status],
    queryFn: () => refundsQueueApi.list({ page, status: status || null }),
  });

  const action = useMutation({
    mutationFn: ({ id, kind, reason }: { id: number; kind: RefundAction; reason?: string }) =>
      kind === 'approve' ? refundsQueueApi.approve(id) : kind === 'process' ? refundsQueueApi.process(id) : refundsQueueApi.reject(id, reason),
    onSuccess: (_d, { kind }) => {
      toast(kind === 'approve' ? 'Refund approved' : kind === 'process' ? 'Refund processed' : 'Refund rejected');
      void qc.invalidateQueries({ queryKey: ['admin-refunds'] });
      void qc.invalidateQueries({ queryKey: ['admin-dashboard'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Action failed', 'error'),
  });

  return (
    <>
      <PageHeader title="Refunds" description="Refund queue — approve, process to the customer, or reject" />

      <div className="mb-4 flex flex-wrap items-center gap-3">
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
          {STATUSES.map((s) => (
            <option key={s} value={s}>
              {s.toLowerCase()}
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
          <ErrorState message="Failed to load refunds" onRetry={() => void refetch()} />
        ) : (
          <>
            <Table>
              <THead>
                <THeadRow>
                  <THeadCell>Refund</THeadCell>
                  <THeadCell>Customer</THeadCell>
                  <THeadCell>Reason</THeadCell>
                  <THeadCell>Amount</THeadCell>
                  <THeadCell>Status</THeadCell>
                  <THeadCell className="text-right">Actions</THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.length === 0 && (
                  <TRow>
                    <TCell colSpan={6} className="text-center text-neutral-400">
                      No refunds in this queue.
                    </TCell>
                  </TRow>
                )}
                {data.data.map((r) => {
                  const st = r.status.toUpperCase();
                  return (
                    <TRow key={r.id}>
                      <TCell>
                        <p className="font-semibold text-neutral-900">{r.refund_number}</p>
                        <p className="text-xs text-neutral-400">{formatDateTime(r.created_at)}</p>
                        {r.refundable_type && (
                          <p className="text-xs text-neutral-400">
                            {r.refundable_type.split('\\').pop()} #{r.refundable_id}
                          </p>
                        )}
                      </TCell>
                      <TCell className="text-sm">{r.user?.name ?? '—'}</TCell>
                      <TCell className="max-w-[260px] text-sm">
                        <span className="capitalize">{(r.reason ?? '—').replace(/_/g, ' ')}</span>
                        {r.notes && <p className="truncate text-xs text-neutral-400">{r.notes}</p>}
                      </TCell>
                      <TCell className="font-medium">{formatCurrency(r.amount)}</TCell>
                      <TCell>
                        <StatusBadge status={r.status.toLowerCase()} />
                      </TCell>
                      <TCell className="whitespace-nowrap text-right">
                        {st === 'REQUESTED' && (
                          <Button size="sm" variant="success" className="mr-2" disabled={action.isPending} onClick={() => action.mutate({ id: r.id, kind: 'approve' })}>
                            Approve
                          </Button>
                        )}
                        {st === 'APPROVED' && (
                          <Button size="sm" className="mr-2" disabled={action.isPending} onClick={() => action.mutate({ id: r.id, kind: 'process' })}>
                            Process
                          </Button>
                        )}
                        {(st === 'REQUESTED' || st === 'APPROVED') && (
                          <Button
                            size="sm"
                            variant="outline"
                            disabled={action.isPending}
                            onClick={() => {
                              const reason = window.prompt('Reason for rejecting this refund?') ?? undefined;
                              if (reason === undefined) return;
                              action.mutate({ id: r.id, kind: 'reject', reason: reason || undefined });
                            }}
                          >
                            Reject
                          </Button>
                        )}
                      </TCell>
                    </TRow>
                  );
                })}
              </TBody>
            </Table>
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
