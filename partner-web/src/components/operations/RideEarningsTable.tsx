import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Card } from '@/components/ui/card';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Badge } from '@/components/ui/badge';
import { formatCurrency, formatDate } from '@/lib/utils';
import { rideEarningsApi } from '@/repositories/operations';

/** Driver per-ride earnings: fare, commission and net earning for each trip. */
export function RideEarningsTable() {
  const [page, setPage] = useState(1);
  const q = useQuery({ queryKey: ['driver-ride-earnings', page], queryFn: () => rideEarningsApi.list(page) });

  if (q.isLoading) return <Skeleton className="py-10" />;
  if (q.isError || !q.data) return <ErrorState onRetry={() => void q.refetch()} />;

  return (
    <Card className="px-0 py-0">
      <div className="overflow-x-auto">
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Ride</THeadCell>
              <THeadCell>Date</THeadCell>
              <THeadCell>Route</THeadCell>
              <THeadCell className="text-right">Fare</THeadCell>
              <THeadCell className="text-right">Commission</THeadCell>
              <THeadCell className="text-right">You earned</THeadCell>
              <THeadCell>Status</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {q.data.data.length === 0 && (
              <TRow>
                <TCell colSpan={7} className="py-8 text-center text-sm text-neutral-500">
                  No completed rides yet.
                </TCell>
              </TRow>
            )}
            {q.data.data.map((row) => (
              <TRow key={row.id}>
                <TCell className="font-medium">{row.ride_number ?? `#${row.ride_id}`}</TCell>
                <TCell>{formatDate(row.created_at)}</TCell>
                <TCell className="max-w-xs truncate text-xs text-neutral-600">
                  {row.pickup ?? '—'} → {row.drop ?? '—'}
                  {row.distance_km != null && <span className="ml-1 text-neutral-400">({row.distance_km} km)</span>}
                </TCell>
                <TCell className="text-right">{formatCurrency(row.trip_fare)}</TCell>
                <TCell className="text-right text-red-600">-{formatCurrency(row.commission)}</TCell>
                <TCell className="text-right font-semibold">{formatCurrency(row.earning)}</TCell>
                <TCell>
                  <Badge tone={row.status === 'paid' ? 'success' : 'warning'}>{row.status}</Badge>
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
