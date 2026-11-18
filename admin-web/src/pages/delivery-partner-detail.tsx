import { useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Bike, CircleDollarSign, Clock, ExternalLink, Wallet } from 'lucide-react';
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
import { BackLink, InfoGrid, OrderHistory } from '@/components/people/history';
import { approvalStatus } from '@/components/people/status';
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
            ['Rating', partner.rating ? `${Number(partner.rating).toFixed(1)} (${partner.rating_count ?? 0})` : '—'],
            ['Rejection / suspension reason', partner.rejection_reason ?? '—'],
            ['Joined', formatDateTime(partner.created_at)],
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
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() =>
                    // A partner's documents are addressed by their position in the list.
                    void kycDocumentsApi
                      .open('delivery_partner', partner.id, i)
                      .catch((err: unknown) => toast(err instanceof Error ? err.message : 'Could not open the document.', 'error'))
                  }
                >
                  View <ExternalLink className="h-3 w-3" />
                </Button>
              </div>
            ))}
          </div>
        )}
      </Card>

      <OrderHistory title="Recent deliveries" orders={partner.recent_deliveries ?? []} />
    </>
  );
}
