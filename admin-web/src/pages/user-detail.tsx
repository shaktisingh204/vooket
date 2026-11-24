import { useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Car, KeyRound, Pencil, ReceiptText, ShoppingBag, Wallet } from 'lucide-react';
import { peopleApi } from '@/repositories/management';
import { customersApi, formatRupees, type CustomerColumns } from '@/repositories/customers';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Avatar } from '@/components/ui/avatar';
import { StatCard } from '@/components/ui/stat';
import { StatusBadge } from '@/components/ui/status';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { BackLink, InfoGrid, OrderHistory, RideHistory } from '@/components/people/history';
import { LevelBadge, PermissionBadge } from '@/components/customers/customer-badges';
import { CustomerHistoryTab } from '@/components/customers/customer-history';
import { GoldMembershipCard } from '@/components/ranks/gold-membership-card';
import {
  EditNameModal,
  LevelOverrideModal,
  PaymentPermissionsModal,
  TemporaryPasswordModal,
  WalletAdjustModal,
} from '@/components/customers/customer-actions';
import { cn, formatCurrency, formatDateTime } from '@/lib/utils';
import { hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';

type Tab = 'overview' | 'history';
type Dialog = 'permissions' | 'level' | 'name' | 'wallet' | 'password' | null;

export function UserDetailPage() {
  const { id } = useParams();
  const userId = Number(id);
  const qc = useQueryClient();
  const [params, setParams] = useSearchParams();
  const tab: Tab = params.get('tab') === 'history' ? 'history' : 'overview';
  const [dialog, setDialog] = useState<Dialog>(null);
  const profile = useAuthStore((s) => s.profile);
  const canUpdate = hasPermission(profile, 'users.update');
  const canAdjustWallet = hasPermission(profile, 'users.adjust');

  const { data: user, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-user', userId],
    queryFn: () => peopleApi.user(userId),
    enabled: Number.isFinite(userId),
  });

  const refreshCustomer = () => {
    void qc.invalidateQueries({ queryKey: ['admin-user', userId] });
    void qc.invalidateQueries({ queryKey: ['admin-users'] });
    void qc.invalidateQueries({ queryKey: ['admin-customer-history', userId] });
  };

  const statusMutation = useMutation({
    mutationFn: (action: 'ban' | 'activate') => {
      if (action === 'activate') {
        const reason = window.prompt('Reason for activating this account (optional)') ?? undefined;
        return customersApi.activate(userId, reason?.trim() || undefined);
      }
      const reason = window.prompt('Reason for banning this user (optional)') ?? undefined;
      return peopleApi.ban(userId, reason);
    },
    onSuccess: (_d, action) => {
      toast(action === 'ban' ? 'User banned' : 'User activated');
      refreshCustomer();
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Action failed', 'error'),
  });

  const resetMutation = useMutation({
    mutationFn: () => customersApi.sendPasswordReset(userId),
    onSuccess: () => {
      toast('Password reset link sent');
      refreshCustomer();
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not send the reset link', 'error'),
  });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !user) return <ErrorState onRetry={() => void refetch()} />;

  const customer = user as typeof user & CustomerColumns;
  const banned = Boolean(customer.banned_at);
  const active = customer.is_active && !banned;
  const summary = customer.summary;
  // Deep-link to the full, paginated order and ride history of this customer.
  const historyQuery = new URLSearchParams({ user_id: String(customer.id), user_name: customer.name ?? '' }).toString();
  const level = customer.customer_level;
  const codEnabled = customer.cod_enabled !== false;
  const onlineEnabled = customer.online_enabled !== false;

  const selectTab = (next: Tab) => {
    const p = new URLSearchParams(params);
    if (next === 'overview') p.delete('tab');
    else p.set('tab', next);
    setParams(p, { replace: true });
  };

  return (
    <>
      <BackLink to="/users" label="Customers" />
      <PageHeader
        title={customer.name}
        description={`Customer ID #${customer.customer_id ?? customer.id} · joined ${formatDateTime(customer.created_at)}`}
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

      <div role="tablist" aria-label="Customer sections" className="mb-4 flex gap-1 border-b border-ink-100">
        {(['overview', 'history'] as Tab[]).map((t) => (
          <button
            key={t}
            type="button"
            role="tab"
            aria-selected={tab === t}
            onClick={() => selectTab(t)}
            className={cn(
              '-mb-px border-b-2 px-4 py-2 text-sm font-semibold capitalize transition-colors',
              tab === t ? 'border-brand-600 text-brand-700' : 'border-transparent text-neutral-500 hover:text-neutral-800',
            )}
          >
            {t}
          </button>
        ))}
      </div>

      {tab === 'history' ? (
        <CustomerHistoryTab customerId={customer.id} />
      ) : (
        <>
          <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatCard label="Orders" value={summary?.orders_count ?? customer.orders_count ?? 0} sub={`${summary?.delivered_orders ?? 0} delivered · ${summary?.cancelled_orders ?? 0} cancelled`} icon={ShoppingBag} />
            <StatCard label="Total spent (orders)" value={formatCurrency(summary?.total_spent ?? 0)} icon={ReceiptText} tone="success" />
            <StatCard label="Rides" value={summary?.rides_count ?? customer.rides_count ?? 0} sub={`${summary?.completed_rides ?? 0} completed · ${formatCurrency(summary?.ride_spend ?? 0)}`} icon={Car} tone="violet" />
            <StatCard label="Wallet balance" value={formatRupees(customer.wallet_balance ?? summary?.wallet_balance ?? customer.wallet?.balance ?? 0)} icon={Wallet} tone="accent" />
          </div>

          <Card className="mb-4">
            <div className="mb-4 flex items-center gap-4">
              <Avatar name={customer.name} src={customer.profile_photo ?? customer.avatar ?? null} />
              <div className="min-w-0 flex-1">
                <p className="truncate text-base font-semibold text-neutral-900">{customer.name}</p>
                <p className="text-xs text-neutral-400">Customer ID #{customer.customer_id ?? customer.id}</p>
              </div>
              {canUpdate && (
                <Button size="sm" variant="outline" onClick={() => setDialog('name')}>
                  <Pencil className="h-3.5 w-3.5" /> Edit name
                </Button>
              )}
            </div>
            <InfoGrid
              rows={[
                ['Mobile number', customer.phone ? `${customer.country_code ?? ''} ${customer.phone}`.trim() : '—'],
                ['Email', customer.email || '—'],
                ['Status', <StatusBadge key="s" status={banned ? 'banned' : active ? 'active' : 'inactive'} />],
                ['Ban reason', customer.ban_reason ?? '—'],
                ['Last login', formatDateTime(customer.last_login_at ?? null)],
                ['Roles', customer.roles?.map((r) => r.name).join(', ') || 'customer'],
              ]}
            />
          </Card>

          <div className="mb-4 grid gap-4 lg:grid-cols-3">
            <Card>
              <div className="mb-3 flex items-center justify-between gap-2">
                <p className="text-sm font-semibold text-neutral-900">Customer level</p>
                {canUpdate && (
                  <Button size="sm" variant="outline" onClick={() => setDialog('level')}>Change</Button>
                )}
              </div>
              <div className="mb-2"><LevelBadge level={level} /></div>
              {level?.is_override && <p className="text-xs text-neutral-500">Set by an admin · computed level: {level.computed_name ?? 'Unranked'}</p>}
              <p className="text-xs text-neutral-500">
                {level?.stats.completed_count ?? 0} completed ({level?.stats.completed_orders ?? 0} orders, {level?.stats.completed_rides ?? 0} rides) · {formatCurrency(level?.stats.spend ?? 0)} spent
              </p>
              {level?.next && (
                <p className="mt-1 text-xs text-neutral-400">
                  Next: {level.next.name} — {level.next.remaining_completed} more completed and {formatCurrency(level.next.remaining_spend)} more spend
                </p>
              )}
            </Card>

            <Card>
              <div className="mb-3 flex items-center justify-between gap-2">
                <p className="text-sm font-semibold text-neutral-900">Payment permissions</p>
                {canUpdate && (
                  <Button size="sm" variant="outline" onClick={() => setDialog('permissions')}>Change</Button>
                )}
              </div>
              <dl className="space-y-2 text-sm">
                <div className="flex items-center justify-between"><dt className="text-neutral-500">COD</dt><dd><PermissionBadge enabled={codEnabled} /></dd></div>
                <div className="flex items-center justify-between"><dt className="text-neutral-500">Online payment</dt><dd><PermissionBadge enabled={onlineEnabled} /></dd></div>
              </dl>
              <p className="mt-2 text-xs text-neutral-400">Every change needs a reason and is kept in the History tab.</p>
            </Card>

            <Card>
              <div className="mb-3 flex items-center justify-between gap-2">
                <p className="text-sm font-semibold text-neutral-900">Password &amp; wallet</p>
                {canAdjustWallet && (
                  <Button size="sm" variant="outline" onClick={() => setDialog('wallet')}>Adjust wallet</Button>
                )}
              </div>
              <p className="text-sm text-neutral-700">
                Password: <span className="font-medium">{customer.has_password ? 'Set (never displayed)' : 'Not set — signs in with OTP / Google'}</span>
              </p>
              {canUpdate && (
                <div className="mt-3 flex flex-wrap gap-2">
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={resetMutation.isPending || !customer.has_password || !customer.email}
                    title={!customer.email ? 'No email on file' : !customer.has_password ? 'This customer has no password' : undefined}
                    onClick={() => {
                      if (window.confirm(`Send a password reset link to ${customer.email}?`)) resetMutation.mutate();
                    }}
                  >
                    Send password reset
                  </Button>
                  <Button size="sm" variant="outline" onClick={() => setDialog('password')}>
                    <KeyRound className="h-3.5 w-3.5" /> Set temporary password
                  </Button>
                </div>
              )}
            </Card>
          </div>

          {hasPermission(profile, 'loyalty.view') && (
            <GoldMembershipCard
              customerId={customer.id}
              canGrant={hasPermission(profile, 'loyalty.create')}
              canCancel={hasPermission(profile, 'loyalty.cancel')}
            />
          )}

          <div className="space-y-4">
            <OrderHistory
              title="Recent orders"
              orders={customer.recent_orders ?? []}
              action={
                <Link to={`/orders?${historyQuery}`} className="text-xs font-semibold text-brand-600 hover:underline">
                  View all orders ({summary?.orders_count ?? customer.orders_count ?? 0})
                </Link>
              }
            />
            <RideHistory
              title="Recent rides"
              rides={customer.recent_rides ?? []}
              action={
                <Link to={`/rides?${historyQuery}`} className="text-xs font-semibold text-brand-600 hover:underline">
                  View all rides ({summary?.rides_count ?? customer.rides_count ?? 0})
                </Link>
              }
            />
          </div>
        </>
      )}

      <PaymentPermissionsModal
        open={dialog === 'permissions'}
        onOpenChange={(open) => setDialog(open ? 'permissions' : null)}
        customerId={customer.id}
        codEnabled={codEnabled}
        onlineEnabled={onlineEnabled}
      />
      <LevelOverrideModal open={dialog === 'level'} onOpenChange={(open) => setDialog(open ? 'level' : null)} customerId={customer.id} level={level} options={customer.customer_level_options} />
      <EditNameModal open={dialog === 'name'} onOpenChange={(open) => setDialog(open ? 'name' : null)} customerId={customer.id} name={customer.name} />
      <WalletAdjustModal open={dialog === 'wallet'} onOpenChange={(open) => setDialog(open ? 'wallet' : null)} customerId={customer.id} />
      <TemporaryPasswordModal open={dialog === 'password'} onOpenChange={(open) => setDialog(open ? 'password' : null)} customerId={customer.id} />
    </>
  );
}
