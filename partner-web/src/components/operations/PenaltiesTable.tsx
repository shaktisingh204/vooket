import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Card } from '@/components/ui/card';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Badge } from '@/components/ui/badge';
import { formatCurrency, formatDateTime } from '@/lib/utils';
import { penaltiesApi } from '@/repositories/penalties';
import type { PenaltyStatus } from '@/repositories/penalties';
import type { PartnerRole } from '@/typings/models';

const STATUS: Record<PenaltyStatus, { label: string; tone: 'danger' | 'success' | 'slate' }> = {
  applied: { label: 'Applied', tone: 'danger' },
  waived: { label: 'Waived', tone: 'success' },
  reversed: { label: 'Reversed', tone: 'slate' },
};

/**
 * The partner's (or rider's) own penalties with reason, amount, status and
 * job. Applied penalties come off the wallet and next payout; waived ones are
 * credited back.
 */
export function PenaltiesTable({ role }: { role: PartnerRole }) {
  const [page, setPage] = useState(1);
  const q = useQuery({ queryKey: [`${role}-penalties`, page], queryFn: () => penaltiesApi.list(role, page) });

  if (q.isLoading) return <Skeleton className="py-10" />;
  if (q.isError || !q.data) return <ErrorState onRetry={() => void q.refetch()} />;

  const { summary } = q.data;

  return (
    <div className="space-y-4">
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Card>
          <p className="text-xs font-medium text-neutral-500">Applied penalties</p>
          <p className="mt-1 text-2xl font-bold text-neutral-900">{formatCurrency(summary.applied_amount)}</p>
          <p className="mt-1 text-xs text-neutral-400">{summary.applied_count} penalties · deducted from your wallet and next payout</p>
        </Card>
        <Card>
          <p className="text-xs font-medium text-neutral-500">Waived</p>
          <p className="mt-1 text-2xl font-bold text-neutral-900">{formatCurrency(summary.waived_amount)}</p>
          <p className="mt-1 text-xs text-neutral-400">{summary.waived_count} penalties · think one is wrong? Raise it with Support.</p>
        </Card>
      </div>
      <Card className="px-0 py-0">
        <div className="overflow-x-auto">
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Date</THeadCell>
                <THeadCell>Reason</THeadCell>
                <THeadCell>Job</THeadCell>
                <THeadCell className="text-right">Amount</THeadCell>
                <THeadCell>Status</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {q.data.penalties.length === 0 && (
                <TRow>
                  <TCell colSpan={5} className="py-8 text-center text-sm text-neutral-500">
                    No penalties. Keep it up!
                  </TCell>
                </TRow>
              )}
              {q.data.penalties.map((p) => {
                const status = STATUS[p.status] ?? STATUS.applied;
                const outstanding = Number(p.outstanding_amount) || 0;
                return (
                  <TRow key={p.id}>
                    <TCell className="whitespace-nowrap text-sm">{formatDateTime(p.created_at)}</TCell>
                    <TCell>
                      <p className="font-medium text-neutral-900">{p.reason_label}</p>
                      {p.description && <p className="text-xs text-neutral-500">{p.description}</p>}
                      {p.status !== 'applied' && p.waived_reason && <p className="text-xs text-emerald-700">Waived: {p.waived_reason}</p>}
                    </TCell>
                    <TCell className="text-sm">{p.order_number ? `Order #${p.order_number}` : p.ride_number ? `Ride #${p.ride_number}` : '—'}</TCell>
                    <TCell className={`text-right font-semibold tabular-nums ${p.status === 'applied' ? 'text-red-700' : 'text-neutral-400 line-through'}`}>
                      {formatCurrency(p.amount)}
                    </TCell>
                    <TCell>
                      <Badge tone={status.tone}>{status.label}</Badge>
                      {p.status === 'applied' && outstanding > 0 && <p className="mt-0.5 text-xs text-neutral-500">{formatCurrency(outstanding)} from next earnings</p>}
                    </TCell>
                  </TRow>
                );
              })}
            </TBody>
          </Table>
        </div>
        <Pagination page={q.data.current_page} lastPage={q.data.last_page} total={q.data.total} onChange={setPage} />
      </Card>
    </div>
  );
}
