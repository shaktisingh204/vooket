import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Card } from '@/components/ui/card';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Badge } from '@/components/ui/badge';
import { formatCurrency, formatDate } from '@/lib/utils';
import { orderEarningsApi } from '@/repositories/operations';

/** Per-order earnings: subtotal, commission, tax, payout and settlement status. */
export function OrderEarningsTable() {
  const [page, setPage] = useState(1);
  const q = useQuery({ queryKey: ['vendor-order-earnings', page], queryFn: () => orderEarningsApi.list(page) });

  if (q.isLoading) return <Skeleton className="py-10" />;
  if (q.isError || !q.data) return <ErrorState onRetry={() => void q.refetch()} />;

  return (
    <Card className="px-0 py-0">
      <div className="overflow-x-auto">
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Order</THeadCell>
              <THeadCell>Date</THeadCell>
              <THeadCell className="text-right">Subtotal</THeadCell>
              <THeadCell className="text-right">Commission</THeadCell>
              <THeadCell className="text-right">Tax</THeadCell>
              <THeadCell className="text-right">Payout</THeadCell>
              <THeadCell>Settlement</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {q.data.data.length === 0 && (
              <TRow>
                <TCell colSpan={7} className="py-8 text-center text-sm text-neutral-500">
                  No delivered orders yet.
                </TCell>
              </TRow>
            )}
            {q.data.data.map((row) => (
              <TRow key={row.order_id}>
                <TCell className="font-medium">{row.order_number}</TCell>
                <TCell>{formatDate(row.created_at)}</TCell>
                <TCell className="text-right">{formatCurrency(row.subtotal)}</TCell>
                <TCell className="text-right text-red-600">-{formatCurrency(row.commission)}</TCell>
                <TCell className="text-right">{formatCurrency(row.tax)}</TCell>
                <TCell className="text-right font-semibold">{formatCurrency(row.payout)}</TCell>
                <TCell>
                  <Badge tone={['paid', 'completed'].includes(row.settlement_status) ? 'success' : 'warning'}>
                    {row.settlement_status}
                  </Badge>
                </TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      </div>
      <Pagination page={q.data.current_page} lastPage={q.data.last_page} total={q.data.total} onChange={setPage} />
    </Card>
  );
}
