import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { MapPin, RefreshCw } from 'lucide-react';
import { sosAdminApi } from '@/repositories/ops';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { toast } from '@/components/ui/toast';
import { formatDateTime } from '@/lib/utils';

export function SosIncidentsPage() {
  const qc = useQueryClient();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('active');

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-sos', page, status],
    queryFn: () => sosAdminApi.list({ page, status: status || null }),
    // Safety-critical queue: keep it fresh even without realtime.
    refetchInterval: 10000,
  });

  const update = useMutation({
    mutationFn: ({ id, next, notes }: { id: number; next: 'acknowledged' | 'resolved'; notes?: string }) =>
      sosAdminApi.update(id, next, notes),
    onSuccess: (_d, { next }) => {
      toast(next === 'resolved' ? 'Incident resolved' : 'Incident acknowledged');
      void qc.invalidateQueries({ queryKey: ['admin-sos'] });
      void qc.invalidateQueries({ queryKey: ['admin-dashboard'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  const openCount = Number((data?.meta as { open_count?: number } | undefined)?.open_count ?? 0);

  return (
    <>
      <PageHeader
        title="SOS incidents"
        description={openCount > 0 ? `${openCount} open incident${openCount === 1 ? '' : 's'} need attention` : 'Emergency alerts raised during rides'}
      />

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
          <option value="active">Open + acknowledged</option>
          <option value="open">Open</option>
          <option value="acknowledged">Acknowledged</option>
          <option value="resolved">Resolved</option>
          <option value="">All</option>
        </select>
        <Button variant="outline" size="sm" onClick={() => void refetch()} disabled={isFetching}>
          <RefreshCw className="h-4 w-4" /> Refresh
        </Button>
      </div>

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState message="Failed to load SOS incidents" onRetry={() => void refetch()} />
        ) : (
          <>
            <Table>
              <THead>
                <THeadRow>
                  <THeadCell>Raised</THeadCell>
                  <THeadCell>Ride</THeadCell>
                  <THeadCell>Customer</THeadCell>
                  <THeadCell>Driver</THeadCell>
                  <THeadCell>Message</THeadCell>
                  <THeadCell>Status</THeadCell>
                  <THeadCell className="text-right">Actions</THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.length === 0 && (
                  <TRow>
                    <TCell colSpan={7} className="text-center text-neutral-400">
                      No incidents.
                    </TCell>
                  </TRow>
                )}
                {data.data.map((s) => (
                  <TRow key={s.id}>
                    <TCell className="text-xs text-neutral-500">{formatDateTime(s.created_at)}</TCell>
                    <TCell>
                      <p className="font-semibold text-neutral-900">{s.ride?.ride_number ?? `#${s.ride_id ?? '—'}`}</p>
                      <p className="text-xs text-neutral-400">{(s.ride_status ?? s.ride?.status ?? '').toLowerCase().replace(/_/g, ' ')}</p>
                    </TCell>
                    <TCell className="text-sm">
                      {s.user?.name ?? '—'}
                      <span className="block text-xs text-neutral-400">{s.user?.phone ?? ''}</span>
                    </TCell>
                    <TCell className="text-sm">
                      {s.driver?.user?.name ?? '—'}
                      <span className="block text-xs text-neutral-400">{s.driver?.user?.phone ?? ''}</span>
                    </TCell>
                    <TCell className="max-w-[260px] text-sm">
                      {s.message ?? '—'}
                      {s.latitude != null && s.longitude != null && (
                        <a
                          href={`https://maps.google.com/?q=${s.latitude},${s.longitude}`}
                          target="_blank"
                          rel="noreferrer"
                          className="mt-1 flex items-center gap-1 text-xs font-medium text-brand-600 hover:underline"
                        >
                          <MapPin className="h-3 w-3" /> Location
                        </a>
                      )}
                      {s.admin_notes && <p className="mt-1 text-xs text-neutral-400">Note: {s.admin_notes}</p>}
                    </TCell>
                    <TCell>
                      <StatusBadge status={s.status} />
                    </TCell>
                    <TCell className="whitespace-nowrap text-right">
                      {s.status === 'open' && (
                        <Button size="sm" variant="outline" className="mr-2" disabled={update.isPending} onClick={() => update.mutate({ id: s.id, next: 'acknowledged' })}>
                          Acknowledge
                        </Button>
                      )}
                      {s.status !== 'resolved' && (
                        <Button
                          size="sm"
                          variant="success"
                          disabled={update.isPending}
                          onClick={() => {
                            const notes = window.prompt('Resolution notes (optional)');
                            if (notes === null) return;
                            update.mutate({ id: s.id, next: 'resolved', notes: notes || undefined });
                          }}
                        >
                          Resolve
                        </Button>
                      )}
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
