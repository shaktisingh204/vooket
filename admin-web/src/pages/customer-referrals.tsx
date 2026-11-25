import { useState } from 'react';
import type { FormEvent } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  CUSTOMER_REFERRAL_STATUSES,
  CUSTOMER_REFERRAL_STATUS_LABELS,
  CUSTOMER_REFERRAL_STATUS_TONES,
  customerReferralsApi,
} from '@/repositories/customer-referrals';
import type { CustomerReferral, CustomerReferralAction, CustomerReferralRule, CustomerReferralStatus } from '@/repositories/customer-referrals';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { Switch } from '@/components/ui/controls';
import { Badge } from '@/components/ui/badge';
import { Modal } from '@/components/ui/modal';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Pagination } from '@/components/ui/pagination';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatCurrency, formatDate } from '@/lib/utils';
import { useAuthStore } from '@/store/authStore';
import { canEditReferralRules, canReviewReferrals } from '@/components/referrals/referral-meta';

type Tab = 'referrals' | 'rules';

const TABS: { id: Tab; label: string }[] = [
  { id: 'referrals', label: 'Referrals' },
  { id: 'rules', label: 'Rewards & rules' },
];

function errorText(err: unknown, fallback: string): string {
  if (err instanceof ApiError && err.errors) return Object.values(err.errors).flat()[0] ?? err.message;
  return err instanceof Error ? err.message : fallback;
}

/** Customer Refer & Earn: register of referred customers, rewards and fraud review, and the reward rules. */
export function CustomerReferralsPage() {
  const [tab, setTab] = useState<Tab>('referrals');

  return (
    <>
      <PageHeader
        title="Customer Refer & Earn"
        description="Customers share their code; a friend who signs up with it gets a wallet reward after their first completed order, and so does the customer who referred them. Same-device, same-phone and repeat referrals are blocked automatically."
      />
      <div role="tablist" aria-label="Customer referral views" className="mb-4 flex flex-wrap gap-1 border-b border-ink-100">
        {TABS.map((t) => (
          <button
            key={t.id}
            type="button"
            role="tab"
            aria-selected={tab === t.id}
            onClick={() => setTab(t.id)}
            className={`-mb-px border-b-2 px-4 py-2 text-sm font-semibold transition-colors ${
              tab === t.id ? 'border-brand-600 text-brand-700' : 'border-transparent text-neutral-500 hover:text-neutral-800'
            }`}
          >
            {t.label}
          </button>
        ))}
      </div>
      {tab === 'referrals' ? <ReferralsTab /> : <RulesTab />}
    </>
  );
}

function ReferralsTab() {
  const profile = useAuthStore((s) => s.profile);
  const canReview = canReviewReferrals(profile);
  const [status, setStatus] = useState<CustomerReferralStatus | ''>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [rejecting, setRejecting] = useState<CustomerReferral | null>(null);
  const qc = useQueryClient();

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-customer-referrals', { status, search, page }],
    queryFn: () => customerReferralsApi.list({ status, search, page }),
    placeholderData: keepPreviousData,
  });

  const review = useMutation({
    mutationFn: ({ id, action, reason }: { id: number; action: CustomerReferralAction; reason?: string }) =>
      customerReferralsApi.review(id, action, reason),
    onSuccess: (row) => {
      toast(`Referral ${CUSTOMER_REFERRAL_STATUS_LABELS[row.status].toLowerCase()}`);
      setRejecting(null);
      void qc.invalidateQueries({ queryKey: ['admin-customer-referrals'] });
    },
    onError: (err) => toast(errorText(err, 'Could not update the referral'), 'error'),
  });

  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select aria-label="Filter by status" className="w-40" value={status} onChange={(e) => { setStatus(e.target.value as CustomerReferralStatus | ''); setPage(1); }}>
          <option value="">All statuses</option>
          {CUSTOMER_REFERRAL_STATUSES.map((s) => (
            <option key={s} value={s}>{CUSTOMER_REFERRAL_STATUS_LABELS[s]}</option>
          ))}
        </Select>
        <Input aria-label="Search referrals" className="w-60" placeholder="Name, phone or code" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
      </div>

      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <>
          <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <Card data-testid="customer-referrals-total"><p className="text-xs text-neutral-500">Referrals</p><p className="text-xl font-bold">{data.summary.total}</p></Card>
            <Card><p className="text-xs text-neutral-500">Waiting for first order</p><p className="text-xl font-bold">{data.summary.pending}</p></Card>
            <Card><p className="text-xs text-neutral-500">Paid to referrers</p><p className="text-xl font-bold">{formatCurrency(data.summary.referrer_paid)}</p></Card>
            <Card><p className="text-xs text-neutral-500">Paid to new customers</p><p className="text-xl font-bold">{formatCurrency(data.summary.referee_paid)}</p></Card>
          </div>
          <Card className="px-0 py-0">
            {data.data.length === 0 ? (
              <p className="px-5 py-6 text-sm text-neutral-400">No customer referrals yet.</p>
            ) : (
              <Table>
                <THead>
                  <THeadRow>
                    <THeadCell>New customer</THeadCell>
                    <THeadCell>Referred by</THeadCell>
                    <THeadCell>Rewards</THeadCell>
                    <THeadCell>Status</THeadCell>
                    {canReview && <THeadCell>Actions</THeadCell>}
                  </THeadRow>
                </THead>
                <TBody>
                  {data.data.map((r) => (
                    <TRow key={r.id}>
                      <TCell>
                        <p className="text-sm font-semibold text-neutral-900">{r.referee.name ?? `#${r.referee.id}`}</p>
                        <p className="text-xs text-neutral-500">
                          {r.referee.phone ?? '—'} · joined {formatDate(r.created_at)}{r.source === 'applied' ? ' · code applied later' : ''}
                        </p>
                      </TCell>
                      <TCell>
                        <p className="text-sm">{r.referrer.name ?? `#${r.referrer.id}`}</p>
                        <p className="text-xs text-neutral-500">{r.referrer.phone ?? '—'} · {r.referral_code}</p>
                      </TCell>
                      <TCell className="text-sm">
                        <p>Referrer {formatCurrency(r.referrer_reward)}{r.referrer_capped ? ' (cap reached)' : ''}</p>
                        <p className="text-xs text-neutral-500">New customer {formatCurrency(r.referee_reward)}</p>
                        {r.status === 'pending' && r.expires_at ? (
                          <p className="text-xs text-neutral-400">
                            Needs {r.required_orders} order{r.required_orders === 1 ? '' : 's'} of {formatCurrency(r.min_order_amount)}+ by {formatDate(r.expires_at)}
                          </p>
                        ) : null}
                        {r.qualifying_order_id ? <p className="text-xs text-neutral-400">Order #{r.qualifying_order_id}</p> : null}
                      </TCell>
                      <TCell>
                        <Badge tone={CUSTOMER_REFERRAL_STATUS_TONES[r.status]}>{CUSTOMER_REFERRAL_STATUS_LABELS[r.status]}</Badge>
                        {r.rejection_reason ? <p className="mt-1 max-w-56 text-xs text-neutral-500">{r.rejection_reason}</p> : null}
                      </TCell>
                      {canReview && (
                        <TCell>
                          <div className="flex flex-wrap gap-1">
                            {r.status === 'rejected' && (
                              <Button size="sm" variant="outline" onClick={() => review.mutate({ id: r.id, action: 'restore' })}>Restore</Button>
                            )}
                            {(r.status === 'pending' || r.status === 'expired') && (
                              <Button size="sm" variant="outline" onClick={() => review.mutate({ id: r.id, action: 'reward' })}>Reward now</Button>
                            )}
                            {(r.status === 'pending' || r.status === 'expired') && (
                              <Button size="sm" variant="danger" onClick={() => setRejecting(r)}>Reject</Button>
                            )}
                          </div>
                        </TCell>
                      )}
                    </TRow>
                  ))}
                </TBody>
              </Table>
            )}
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </Card>
        </>
      )}

      <RejectModal
        referral={rejecting}
        busy={review.isPending}
        onClose={() => setRejecting(null)}
        onSubmit={(reason) => rejecting && review.mutate({ id: rejecting.id, action: 'reject', reason })}
      />
    </>
  );
}

function RejectModal({ referral, busy, onClose, onSubmit }: { referral: CustomerReferral | null; busy: boolean; onClose: () => void; onSubmit: (reason: string) => void }) {
  const [reason, setReason] = useState('');
  return (
    <Modal open={referral !== null} onOpenChange={(o) => { if (!o) { setReason(''); onClose(); } }} title="Reject referral" description={referral?.referee.name ?? undefined}>
      <form
        onSubmit={(e: FormEvent) => {
          e.preventDefault();
          if (reason.trim().length >= 3) onSubmit(reason.trim());
        }}
      >
        <Field label="Reason" htmlFor="reject-reason" hint="Internal only; customers see the referral as not eligible">
          <Textarea id="reject-reason" value={reason} onChange={(e) => setReason(e.target.value)} />
        </Field>
        <div className="mt-4 flex justify-end">
          <Button type="submit" variant="danger" loading={busy} disabled={reason.trim().length < 3}>Reject referral</Button>
        </div>
      </form>
    </Modal>
  );
}

function RulesTab() {
  const profile = useAuthStore((s) => s.profile);
  const canEdit = canEditReferralRules(profile);
  const { data, isLoading, isError, refetch, dataUpdatedAt } = useQuery({ queryKey: ['admin-customer-referral-rules'], queryFn: () => customerReferralsApi.rules() });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />;

  return <RulesForm key={dataUpdatedAt} initial={data} canEdit={canEdit} />;
}

type RuleDraft = Record<
  'referrer_reward' | 'referee_reward' | 'min_orders_for_reward' | 'min_order_amount_threshold' | 'window_days' | 'apply_within_days' | 'max_rewards_per_referrer' | 'max_earnings_per_referrer',
  string
> & { is_active: boolean };

const toDraft = (r: CustomerReferralRule): RuleDraft => ({
  is_active: r.is_active,
  referrer_reward: String(r.referrer_reward),
  referee_reward: String(r.referee_reward),
  min_orders_for_reward: String(r.min_orders_for_reward),
  min_order_amount_threshold: String(r.min_order_amount_threshold),
  window_days: String(r.window_days),
  apply_within_days: String(r.apply_within_days),
  max_rewards_per_referrer: r.max_rewards_per_referrer === null ? '' : String(r.max_rewards_per_referrer),
  max_earnings_per_referrer: r.max_earnings_per_referrer === null ? '' : String(r.max_earnings_per_referrer),
});

/** Parses the draft, or returns the first problem to show. */
function parseCustomerRuleDraft(d: RuleDraft): CustomerReferralRule | string {
  const n = (v: string) => (v.trim() === '' ? NaN : Number(v));
  const whole = (v: string, min: number) => Number.isInteger(n(v)) && n(v) >= min;
  if (!(n(d.referrer_reward) >= 0) || !(n(d.referee_reward) >= 0)) return 'Enter rewards of ₹0 or more.';
  if (!whole(d.min_orders_for_reward, 1)) return 'The friend needs at least 1 completed order.';
  if (!(n(d.min_order_amount_threshold) >= 0)) return 'Enter a minimum order value of ₹0 or more.';
  if (!whole(d.window_days, 1)) return 'The reward window must be at least 1 day.';
  if (!whole(d.apply_within_days, 0)) return 'Enter how many days after joining a code can be applied (0 or more).';
  if (d.max_rewards_per_referrer.trim() !== '' && !whole(d.max_rewards_per_referrer, 1)) return 'The reward cap must be at least 1 friend, or left empty.';
  if (d.max_earnings_per_referrer.trim() !== '' && !(n(d.max_earnings_per_referrer) >= 1)) return 'The earnings cap must be at least ₹1, or left empty.';
  return {
    is_active: d.is_active,
    referrer_reward: n(d.referrer_reward),
    referee_reward: n(d.referee_reward),
    min_orders_for_reward: n(d.min_orders_for_reward),
    min_order_amount_threshold: n(d.min_order_amount_threshold),
    window_days: n(d.window_days),
    apply_within_days: n(d.apply_within_days),
    max_rewards_per_referrer: d.max_rewards_per_referrer.trim() === '' ? null : n(d.max_rewards_per_referrer),
    max_earnings_per_referrer: d.max_earnings_per_referrer.trim() === '' ? null : n(d.max_earnings_per_referrer),
  };
}

function RulesForm({ initial, canEdit }: { initial: CustomerReferralRule; canEdit: boolean }) {
  const qc = useQueryClient();
  const [draft, setDraft] = useState<RuleDraft>(() => toDraft(initial));
  const [error, setError] = useState<string | null>(null);

  const save = useMutation({
    mutationFn: (rule: CustomerReferralRule) => customerReferralsApi.updateRules(rule),
    onSuccess: (saved) => {
      toast('Refer & Earn rules saved');
      qc.setQueryData(['admin-customer-referral-rules'], saved);
    },
    onError: (err) => setError(errorText(err, 'Could not save the rules')),
  });

  const set = (key: keyof RuleDraft) => (e: { target: { value: string } }) => setDraft((d) => ({ ...d, [key]: e.target.value }));

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const parsed = parseCustomerRuleDraft(draft);
    if (typeof parsed === 'string') {
      setError(parsed);
      return;
    }
    setError(null);
    save.mutate(parsed);
  };

  const field = (key: keyof Omit<RuleDraft, 'is_active'>, label: string, hint?: string) => (
    <Field label={label} htmlFor={`rule-${key}`} hint={hint}>
      <Input id={`rule-${key}`} type="number" min={0} disabled={!canEdit} value={draft[key]} onChange={set(key)} />
    </Field>
  );

  return (
    <form onSubmit={submit} noValidate className="space-y-4">
      <Card role="group" aria-label="Customer referral rule">
        <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
          <div>
            <h2 className="text-base font-bold text-neutral-900">Wallet rewards</h2>
            <p className="text-sm text-neutral-500">
              When a friend completes {draft.min_orders_for_reward || '—'} order{draft.min_orders_for_reward === '1' ? '' : 's'} of{' '}
              {formatCurrency(Number(draft.min_order_amount_threshold) || 0)} or more within {draft.window_days || '—'} days of joining,
              the friend gets {formatCurrency(Number(draft.referee_reward) || 0)} and the referrer gets {formatCurrency(Number(draft.referrer_reward) || 0)} in their Vooket wallet.
            </p>
          </div>
          <Switch checked={draft.is_active} disabled={!canEdit} onChange={(v) => setDraft((d) => ({ ...d, is_active: v }))} label={draft.is_active ? 'Live' : 'Paused'} />
        </div>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          {field('referrer_reward', 'Referrer reward (₹)')}
          {field('referee_reward', 'New customer reward (₹)')}
        </div>
      </Card>
      <Card role="group" aria-label="Qualifying order">
        <h2 className="mb-3 text-base font-bold text-neutral-900">Qualifying order and expiry</h2>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          {field('min_orders_for_reward', 'Completed orders needed')}
          {field('min_order_amount_threshold', 'Minimum order value (₹)')}
          {field('window_days', 'Reward expires after (days)', 'Counted from the day the friend joins')}
          {field('apply_within_days', 'Code can be applied within (days)', 'For friends who joined by OTP or Google')}
        </div>
      </Card>
      <Card role="group" aria-label="Caps">
        <h2 className="mb-1 text-base font-bold text-neutral-900">Caps per referrer</h2>
        <p className="mb-3 text-sm text-neutral-500">Leave empty for no cap. Past the cap the friend is still rewarded; the referrer is not.</p>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          {field('max_rewards_per_referrer', 'Max rewarded friends')}
          {field('max_earnings_per_referrer', 'Max total earnings (₹)')}
        </div>
      </Card>
      {error && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
      {canEdit ? (
        <div className="flex justify-end">
          <Button type="submit" loading={save.isPending}>Save rules</Button>
        </div>
      ) : (
        <p className="text-sm text-neutral-500">You can view these rules but not change them.</p>
      )}
    </form>
  );
}
