import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Car, CircleDollarSign, Clock, Wallet } from 'lucide-react';
import { peopleApi } from '@/repositories/management';
import { settingsApi } from '@/repositories/admin';
import { KycDocumentList } from '@/components/review/kyc-document-list';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/controls';
import { StatCard } from '@/components/ui/stat';
import { StatusBadge } from '@/components/ui/status';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { BackLink, InfoGrid, RideHistory } from '@/components/people/history';
import { DriverVehicleModal } from '@/components/people/driver-vehicle-modal';
import { PersonalDetailsCard } from '@/components/people/personal-details-card';
import { DriverRankCard, driverRankOf } from '@/components/ranks/driver-rank';
import { approvalStatus } from '@/components/people/status';
import { PartnerPenaltyPanel } from '@/components/partner-penalties/partner-penalty-panel';
import { formatCurrency, formatDateTime } from '@/lib/utils';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';

export function DriverDetailPage() {
  const { id } = useParams();
  const driverId = Number(id);
  const qc = useQueryClient();
  const profile = useAuthStore((s) => s.profile);
  const canUpdate = hasPermission(profile, 'drivers.update') || hasPermission(profile, 'drivers.approve');
  const canEditVehicle = hasPermission(profile, 'drivers.update');
  const [editVehicle, setEditVehicle] = useState(false);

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

      <PersonalDetailsCard
        kind="driver"
        partnerId={driver.id}
        details={driver.personal_details}
        fallbackName={driver.user?.name}
        canManagePassword={hasPermission(profile, 'drivers.update')}
      />

      <div className="mb-4">
        <DriverRankCard
          driverId={driver.id}
          rank={driverRankOf(driver)}
          options={(driver as { rank_options?: { slug: string; name: string }[] }).rank_options ?? []}
          canEdit={hasPermission(profile, 'drivers.update')}
        />
      </div>

      <Card className="mb-4">
        {canEditVehicle && (
          <div className="mb-3 flex justify-end">
            <Button size="sm" variant="outline" onClick={() => setEditVehicle(true)}>
              Edit vehicle
            </Button>
          </div>
        )}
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
            [
              'Registered vehicles',
              (driver.vehicles ?? []).length === 0
                ? '—'
                : (driver.vehicles ?? [])
                    .map((v) => [v.registration_number, [v.make, v.model].filter(Boolean).join(' '), v.color, v.year].filter(Boolean).join(' · '))
                    .join(' | '),
            ],
            ['Licence', driver.license_number ?? '—'],
            ['Rejection / suspension reason', driver.rejection_reason ?? '—'],
            ['Last location update', formatDateTime(driver.last_location_at ?? null)],
            ['Joined', formatDateTime(driver.created_at)],
          ]}
        />
      </Card>

      <Card className="mb-4">
        <p className="mb-3 text-sm font-semibold text-neutral-900">Documents ({documents.length})</p>
        <KycDocumentList
          owner="driver"
          ownerId={driver.id}
          documents={documents}
          canReview={hasPermission(profile, 'drivers.update')}
          onChanged={() => void qc.invalidateQueries({ queryKey: ['admin-driver', driverId] })}
        />
      </Card>

      <PartnerPenaltyPanel party={{ type: 'driver', id: driver.id, name: driver.user?.name ?? `Rider #${driver.id}` }} />

      <RideHistory
        title="Recent rides"
        rides={driver.recent_rides ?? []}
        action={
          <Link
            to={`/rides?${new URLSearchParams({
              driver_id: String(driver.id),
              driver_name: driver.user?.name ?? `Rider #${driver.id}`,
            }).toString()}`}
            className="text-sm font-semibold text-brand-600 hover:underline"
          >
            View all rides →
          </Link>
        }
      />
      <DriverVehicleModal driver={driver} open={editVehicle} onOpenChange={setEditVehicle} />
    </>
  );
}
