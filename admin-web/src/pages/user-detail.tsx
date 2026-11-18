import { useParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Car, ReceiptText, ShoppingBag, Wallet } from 'lucide-react';
import { peopleApi } from '@/repositories/management';
import { usersApi } from '@/repositories/admin';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { StatCard } from '@/components/ui/stat';
import { StatusBadge } from '@/components/ui/status';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { BackLink, InfoGrid, OrderHistory, RideHistory } from '@/components/people/history';
import { formatCurrency, formatDateTime } from '@/lib/utils';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';

export function UserDetailPage() {
  const { id } = useParams();
  const userId = Number(id);
  const qc = useQueryClient();
  const profile = useAuthStore((s) => s.profile);
  const canUpdate = hasPermission(profile, 'users.update');

  const { data: user, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-user', userId],
    queryFn: () => peopleApi.user(userId),
    enabled: Number.isFinite(userId),
  });

  const statusMutation = useMutation({
    mutationFn: (action: 'ban' | 'activate') => {
      if (action === 'activate') return usersApi.setStatus(userId, 'activate');
      const reason = window.prompt('Reason for banning this user (optional)') ?? undefined;
      return peopleApi.ban(userId, reason);
    },
    onSuccess: (_d, action) => {
      toast(action === 'ban' ? 'User banned' : 'User activated');
      void qc.invalidateQueries({ queryKey: ['admin-user', userId] });
      void qc.invalidateQueries({ queryKey: ['admin-users'] });
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Action failed', 'error'),
  });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !user) return <ErrorState onRetry={() => void refetch()} />;

  const banned = Boolean(user.banned_at);
  const active = user.is_active && !banned;
  const summary = user.summary;

  return (
    <>
      <BackLink to="/users" label="Customers" />
      <PageHeader
        title={user.name}
        description={`Customer #${user.id} · joined ${formatDateTime(user.created_at)}`}
        actions={
          canUpdate ? (
            active ? (
              <Button size="sm" variant="outline" disabled={statusMutation.isPending} onClick={() => statusMutation.mutate('ban')}>
                Ban user
              </Button>
            ) : (
              <Button size="sm" variant="success" disabled={statusMutation.isPending} onClick={() => statusMutation.mutate('activate')}>
                Activate
              </Button>
            )
          ) : undefined
        }
      />

      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Orders" value={summary?.orders_count ?? user.orders_count ?? 0} sub={`${summary?.delivered_orders ?? 0} delivered · ${summary?.cancelled_orders ?? 0} cancelled`} icon={ShoppingBag} />
        <StatCard label="Total spent (orders)" value={formatCurrency(summary?.total_spent ?? 0)} icon={ReceiptText} tone="success" />
        <StatCard label="Rides" value={summary?.rides_count ?? user.rides_count ?? 0} sub={`${summary?.completed_rides ?? 0} completed · ${formatCurrency(summary?.ride_spend ?? 0)}`} icon={Car} tone="violet" />
        <StatCard label="Wallet balance" value={formatCurrency(summary?.wallet_balance ?? user.wallet?.balance ?? 0)} icon={Wallet} tone="accent" />
      </div>

      <Card className="mb-4">
        <InfoGrid
          rows={[
            ['Email', user.email],
            ['Phone', user.phone ?? '—'],
            ['Status', <StatusBadge key="s" status={banned ? 'banned' : active ? 'active' : 'inactive'} />],
            ['Ban reason', user.ban_reason ?? '—'],
            ['Roles', user.roles?.map((r) => r.name).join(', ') || 'customer'],
            ['Last login', formatDateTime(user.last_login_at ?? null)],
          ]}
        />
      </Card>

      <div className="space-y-4">
        <OrderHistory title="Recent orders" orders={user.recent_orders ?? []} />
        <RideHistory title="Recent rides" rides={user.recent_rides ?? []} />
      </div>
    </>
  );
}
