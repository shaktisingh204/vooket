import { Link, useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Bike, CircleDollarSign, Clock, Wallet } from 'lucide-react';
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
import { BackLink, InfoGrid, OrderHistory } from '@/components/people/history';
import { approvalStatus } from '@/components/people/status';
import { PersonalDetailsCard } from '@/components/people/personal-details-card';
import { PartnerRankCard, partnerRankOf } from '@/components/ranks/partner-rank';
import { PartnerPenaltyPanel } from '@/components/partner-penalties/partner-penalty-panel';
import { formatCurrency, formatDateTime } from '@/lib/utils';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';

export function DeliveryPartnerDetailPage() {
  const { id } = useParams();
  const partnerId = Number(id);
  const qc = useQueryClient();
  const profile = useAuthStore((s) => s.profile);
  const canUpdate = hasPermission(profile, 'delivery_partners.update') || hasPermission(profile, 'delivery_partners.approve');

  const { data: partner, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-delivery-partner', partnerId],
    queryFn: () => peopleApi.deliveryPartner(partnerId),
    enabled: Number.isFinite(partnerId),
  });

  const update = useMutation({
    mutationFn: (body: Parameters<typeof settingsApi.updateDeliveryPartner>[1]) =>
      settingsApi.updateDeliveryPartner(partnerId, body),
    onSuccess: () => {
      toast('Delivery partner updated');
      void qc.invalidateQueries({ queryKey: ['admin-delivery-partner', partnerId] });
      void qc.invalidateQueries({ queryKey: ['admin-delivery-partners'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Update failed', 'error'),
  });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !partner) return <ErrorState onRetry={() => void refetch()} />;

  const approval = approvalStatus(partner.status);
  const earnings = partner.earnings_summary;
  const documents = partner.documents ?? [];

  return (
    <>
      <BackLink to="/delivery-partners" label="Delivery partners" />
      <PageHeader
        title={partner.user?.name ?? `Partner #${partner.id}`}
        description={`${partner.user?.phone ?? ''} ${partner.user?.email ? `· ${partner.user.email}` : ''}`}
        actions={
          canUpdate ? (
            <div className="flex flex-wrap items-center gap-2">
              {approval !== 'approved' && (
                <Button size="sm" variant="success" disabled={update.isPending} onClick={() => update.mutate({ status: 'approved' })}>
                  Approve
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
        <StatCard label="Total earnings" value={formatCurrency(earnings?.total_earnings ?? partner.total_earnings ?? 0)} icon={CircleDollarSign} tone="success" />
        <StatCard label="Pending payout" value={formatCurrency(earnings?.pending_earnings ?? 0)} sub={`Paid ${formatCurrency(earnings?.paid_earnings ?? 0)}`} icon={Wallet} tone="accent" />
        <StatCard label="Last 7 days" value={formatCurrency(earnings?.last_7_days ?? 0)} icon={Clock} />
        <StatCard label="Delivered" value={earnings?.delivered_orders ?? partner.total_deliveries ?? 0} sub={`${earnings?.total_orders ?? 0} assigned`} icon={Bike} tone="violet" />
      </div>

      <PersonalDetailsCard
        kind="delivery_partner"
        partnerId={partner.id}
        details={partner.personal_details}
        fallbackName={partner.user?.name}
        canManagePassword={hasPermission(profile, 'delivery_partners.update')}
      />

      <div className="mb-4">
        <PartnerRankCard
          partnerId={partner.id}
          rank={partnerRankOf(partner)}
          options={(partner as { rank_options?: { slug: string; name: string }[] }).rank_options ?? []}
          canEdit={hasPermission(profile, 'delivery_partners.update')}
        />
      </div>

      <Card className="mb-4">
        <InfoGrid
          rows={[
            ['Approval', <StatusBadge key="a" status={approval} />],
            [
              'Availability',
              <Switch
                key="o"
                checked={Boolean(partner.is_online)}
                disabled={!canUpdate || update.isPending || approval !== 'approved'}
                onChange={(next) => update.mutate({ is_online: next })}
                label={partner.is_online ? (partner.is_busy ? 'Online · on delivery' : 'Online') : 'Offline'}
              />,
            ],
            ['Service', partner.service_type ?? '—'],
            ['Vehicle', [partner.vehicle_type, partner.vehicle_number, partner.vehicle_model].filter(Boolean).join(' · ') || '—'],
            ['Licence', partner.license_number ?? '—'],
            ['Rejection / suspension reason', partner.rejection_reason ?? '—'],
            ['Joined', formatDateTime(partner.created_at)],
          ]}
        />
      </Card>

      <Card className="mb-4">
        <p className="mb-3 text-sm font-semibold text-neutral-900">Documents ({documents.length})</p>
        <KycDocumentList
          owner="delivery_partner"
          ownerId={partner.id}
          documents={documents}
          canReview={hasPermission(profile, 'delivery_partners.update')}
          onChanged={() => void qc.invalidateQueries({ queryKey: ['admin-delivery-partner', partnerId] })}
        />
      </Card>

      <PartnerPenaltyPanel party={{ type: 'delivery_partner', id: partner.id, name: partner.user?.name ?? `Partner #${partner.id}` }} />

      <OrderHistory
        title="Recent deliveries"
        orders={partner.recent_deliveries ?? []}
        action={
          <Link
            to={`/orders?${new URLSearchParams({
              delivery_partner_id: String(partner.id),
              delivery_partner_name: partner.user?.name ?? `Partner #${partner.id}`,
            }).toString()}`}
            className="text-sm font-semibold text-brand-600 hover:underline"
          >
            View all deliveries →
          </Link>
        }
      />
    </>
  );
}
