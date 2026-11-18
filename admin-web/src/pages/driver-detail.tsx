import { useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Car, CircleDollarSign, Clock, ExternalLink, Wallet } from 'lucide-react';
import { peopleApi } from '@/repositories/management';
import { kycDocumentsApi, settingsApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/controls';
import { StatCard } from '@/components/ui/stat';
import { StatusBadge } from '@/components/ui/status';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { BackLink, InfoGrid, RideHistory } from '@/components/people/history';
import { approvalStatus } from '@/components/people/status';
import { formatCurrency, formatDateTime } from '@/lib/utils';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';

export function DriverDetailPage() {
  const { id } = useParams();
  const driverId = Number(id);
  const qc = useQueryClient();
  const profile = useAuthStore((s) => s.profile);
  const canUpdate = hasPermission(profile, 'drivers.update') || hasPermission(profile, 'drivers.approve');

  const { data: driver, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-driver', driverId],
    queryFn: () => peopleApi.driver(driverId),
    enabled: Number.isFinite(driverId),
  });

  const update = useMutation({
    mutationFn: (body: Parameters<typeof settingsApi.updateDriver>[1]) => settingsApi.updateDriver(driverId, body),
    onSuccess: () => {
      toast('Rider updated');
      void qc.invalidateQueries({ queryKey: ['admin-driver', driverId] });
      void qc.invalidateQueries({ queryKey: ['admin-drivers'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !driver) return <ErrorState onRetry={() => void refetch()} />;

  const approval = approvalStatus(driver.status);
  const earnings = driver.earnings_summary;
  const documents = driver.documents ?? [];

  return (
    <>
      <BackLink to="/riders" label="Riders" />
      <PageHeader
        title={driver.user?.name ?? `Rider #${driver.id}`}
        description={`${driver.user?.phone ?? ''} ${driver.user?.email ? `· ${driver.user.email}` : ''}`}
        actions={
          canUpdate ? (
            <div className="flex flex-wrap items-center gap-2">
              {approval !== 'approved' && (
                <Button size="sm" variant="success" disabled={update.isPending} onClick={() => update.mutate({ status: 'approved' })}>
                  Approve
                </Button>
              )}
              {!driver.is_verified && (
                <Button size="sm" variant="outline" disabled={update.isPending} onClick={() => update.mutate({ is_verified: true })}>
                  Verify
                </Button>
              )}
              {approval !== 'suspended' && (
                <Button
                  size="sm"
                  variant="ghost"
                  disabled={update.isPending}
                  onClick={() => update.mutate({ status: 'suspended', rejection_reason: 'Account suspended by admin' })}
                >
                  Suspend
                </Button>
              )}
            </div>
          ) : undefined
        }
      />

      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Total earnings" value={formatCurrency(earnings?.total_earnings ?? 0)} icon={CircleDollarSign} tone="success" />
        <StatCard label="Pending payout" value={formatCurrency(earnings?.pending_earnings ?? 0)} sub={`Paid ${formatCurrency(earnings?.paid_earnings ?? 0)}`} icon={Wallet} tone="accent" />
        <StatCard label="Last 7 days" value={formatCurrency(earnings?.last_7_days ?? 0)} sub={`Commission ${formatCurrency(earnings?.commission_paid ?? 0)}`} icon={Clock} />
        <StatCard label="Completed rides" value={earnings?.completed_rides ?? driver.total_trips ?? 0} sub={`${earnings?.cancelled_rides ?? 0} cancelled`} icon={Car} tone="violet" />
      </div>

      <Card className="mb-4">
        <InfoGrid
          rows={[
            ['Approval', <StatusBadge key="a" status={approval} />],
            ['Verified', <StatusBadge key="v" status={driver.is_verified ? 'verified' : 'unverified'} />],
            [
              'Availability',
              <Switch
                key="o"
                checked={Boolean(driver.is_online)}
                disabled={!canUpdate || update.isPending || approval !== 'approved'}
                onChange={(next) => update.mutate({ is_online: next })}
                label={driver.is_online ? (driver.is_busy ? 'Online · on trip' : 'Online') : 'Offline'}
              />,
            ],
            ['Vehicle', [driver.vehicle_number, driver.vehicle_model, driver.vehicle_color].filter(Boolean).join(' · ') || '—'],
            ['Vehicle type', driver.vehicle_type?.name ?? '—'],
            ['Licence', driver.license_number ?? '—'],
            ['Rating', driver.rating ? `${Number(driver.rating).toFixed(1)} (${driver.rating_count ?? 0})` : '—'],
            ['Rejection / suspension reason', driver.rejection_reason ?? '—'],
            ['Last location update', formatDateTime(driver.last_location_at ?? null)],
            ['Joined', formatDateTime(driver.created_at)],
          ]}
        />
      </Card>

      <Card className="mb-4">
        <p className="mb-3 text-sm font-semibold text-neutral-900">Documents ({documents.length})</p>
        {documents.length === 0 ? (
          <p className="text-sm text-neutral-400">No documents uploaded.</p>
        ) : (
          <div className="space-y-2">
            {documents.map((doc, i) => (
              <div key={doc.id ?? i} className="flex items-center justify-between gap-2">
                <div className="min-w-0">
                  <p className="truncate text-sm capitalize text-neutral-900">{doc.type.replace(/_/g, ' ')}</p>
                  <p className="truncate text-xs text-neutral-400">{doc.filename}</p>
                </div>
                <div className="flex shrink-0 items-center gap-2">
                  <StatusBadge status={doc.status} />
                  <Button
                    size="sm"
                    variant="outline"
                    onClick={() =>
                      void kycDocumentsApi
                        .open('driver', driver.id, doc.id ?? i)
                        .catch((err: unknown) => toast(err instanceof Error ? err.message : 'Could not open the document.', 'error'))
                    }
                  >
                    View <ExternalLink className="h-3 w-3" />
                  </Button>
                </div>
              </div>
            ))}
          </div>
        )}
      </Card>

      <RideHistory title="Recent rides" rides={driver.recent_rides ?? []} />
    </>
  );
}
