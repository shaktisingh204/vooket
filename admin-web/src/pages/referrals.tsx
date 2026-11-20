import { useState } from 'react';
import type { FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, RefreshCw } from 'lucide-react';
import { referralRulesApi, referralsApi, REFERRAL_STATUSES, REFERRER_TYPES } from '@/repositories/referrals';
import type { ReferralAction, ReferralRule, ReferralStatus, ReferrerType, VendorReferral } from '@/repositories/referrals';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { Switch } from '@/components/ui/controls';
import { Badge } from '@/components/ui/badge';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Pagination } from '@/components/ui/pagination';
import { DateRangeFilter } from '@/components/ui/date-range-filter';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatCurrency, formatDate, formatNumber } from '@/lib/utils';
import { useAuthStore } from '@/store/authStore';
import { AddReferralModal, ReviewReferralModal } from '@/components/referrals/referral-modals';
import {
  REFERRAL_STATUS_LABELS,
  REFERRAL_STATUS_TONES,
  REFERRER_TYPE_LABELS,
  REFERRER_WALLET_LABELS,
  canCreateReferrals,
  canEditReferralRules,
  canReviewReferrals,
} from '@/components/referrals/referral-meta';

type Tab = 'referrals' | 'referrers' | 'rules';

const TABS: { id: Tab; label: string }[] = [
  { id: 'referrals', label: 'Referrals' },
  { id: 'referrers', label: 'By referrer' },
  { id: 'rules', label: 'Rules & incentives' },
];

export function ReferralsPage() {
  const [tab, setTab] = useState<Tab>('referrals');
  const [referrerFilter, setReferrerFilter] = useState<{ id: number; name: string } | null>(null);

  return (
    <>
      <PageHeader
        title="Restaurant referrals"
        description="Restaurants, delivery partners and riders refer new restaurants and stores. A referral is approved with the vendor and completes once the vendor delivers the qualifying orders; the incentive is then credited to the referrer's wallet."
      />
      <div role="tablist" aria-label="Referral views" className="mb-4 flex flex-wrap gap-1 border-b border-ink-100">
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
      {tab === 'referrals' && <ReferralsTab referrer={referrerFilter} onClearReferrer={() => setReferrerFilter(null)} />}
      {tab === 'referrers' && (
        <ReferrersTab
          onOpen={(id, name) => {
            setReferrerFilter({ id, name });
            setTab('referrals');
          }}
        />
      )}
      {tab === 'rules' && <RulesTab />}
    </>
  );
}

function ReferralsTab({ referrer, onClearReferrer }: { referrer: { id: number; name: string } | null; onClearReferrer: () => void }) {
  const profile = useAuthStore((s) => s.profile);
  const canReview = canReviewReferrals(profile);
  const canCreate = canCreateReferrals(profile);
  const [status, setStatus] = useState<ReferralStatus | ''>('');
  const [type, setType] = useState<ReferrerType | ''>('');
  const [search, setSearch] = useState('');
  const [range, setRange] = useState({ from: '', to: '' });
  const [page, setPage] = useState(1);
  const [reviewing, setReviewing] = useState<{ referral: VendorReferral; action: ReferralAction } | null>(null);
  const [adding, setAdding] = useState(false);

  const filters = { page, status, referrer_type: type, search, referrer_user_id: referrer?.id ?? null, from: range.from || null, to: range.to || null };
  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-referrals', 'list', filters],
    queryFn: () => referralsApi.list(filters),
    placeholderData: keepPreviousData,
  });

  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Input
          aria-label="Search referrals"
          className="w-64"
          placeholder="Restaurant, referrer or code"
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            setPage(1);
          }}
        />
        <Select
          aria-label="Filter by status"
          className="w-40"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value as ReferralStatus | '');
            setPage(1);
          }}
        >
          <option value="">All statuses</option>
          {REFERRAL_STATUSES.map((s) => (
            <option key={s} value={s}>
              {REFERRAL_STATUS_LABELS[s]}
            </option>
          ))}
        </Select>
        <Select
          aria-label="Filter by referrer type"
          className="w-48"
          value={type}
          onChange={(e) => {
            setType(e.target.value as ReferrerType | '');
            setPage(1);
          }}
        >
          <option value="">All referrer types</option>
          {REFERRER_TYPES.map((t) => (
            <option key={t} value={t}>
              {REFERRER_TYPE_LABELS[t]}
            </option>
          ))}
        </Select>
        <DateRangeFilter
          from={range.from}
          to={range.to}
          onChange={(r) => {
            setRange(r);
            setPage(1);
          }}
        />
        {referrer && (
          <Badge tone="info">
            Referrer: {referrer.name}
            <button type="button" className="ml-1 font-bold" aria-label="Clear referrer filter" onClick={onClearReferrer}>
              ×
            </button>
          </Badge>
        )}
        <div className="ml-auto flex items-center gap-2">
          <Button variant="outline" size="sm" onClick={() => void refetch()}>
            <RefreshCw className="h-3.5 w-3.5" /> Refresh
          </Button>
          {canCreate && (
            <Button size="sm" onClick={() => setAdding(true)}>
              <Plus className="h-3.5 w-3.5" /> Add referral
            </Button>
          )}
        </div>
      </div>

      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <div className={isFetching ? 'opacity-70 transition-opacity' : 'transition-opacity'}>
          <section className="grid grid-cols-2 gap-3 md:grid-cols-5" aria-label="Referral totals">
            <SummaryCard label="Total referrals" value={formatNumber(data.summary.total)} sub={`${formatNumber(data.summary.rejected)} rejected · ${formatNumber(data.summary.expired)} expired`} />
            <SummaryCard label="Pending" value={formatNumber(data.summary.pending)} sub="Vendor not approved yet" />
            <SummaryCard label="Approved" value={formatNumber(data.summary.approved)} sub="Working towards the target" />
            <SummaryCard label="Completed" value={formatNumber(data.summary.completed)} sub="Incentive credited" />
            <SummaryCard label="Commission paid" value={formatCurrency(data.summary.total_earned)} sub={`${formatCurrency(data.summary.pending_incentive)} still open`} />
          </section>
          <Card className="mt-4 px-0 py-0">
            <ReferralsTable rows={data.data} canReview={canReview} onReview={(referral, action) => setReviewing({ referral, action })} />
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </Card>
        </div>
      )}

      <ReviewReferralModal referral={reviewing?.referral ?? null} action={reviewing?.action ?? null} onClose={() => setReviewing(null)} />
      <AddReferralModal open={adding} onOpenChange={setAdding} />
    </>
  );
}

function SummaryCard({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return (
    <div className="rounded-2xl border border-ink-100 bg-white p-4 shadow-card">
      <p className="text-xs font-medium text-neutral-500">{label}</p>
      <p className="mt-1 text-2xl font-bold tracking-tight text-neutral-900">{value}</p>
      {sub && <p className="mt-1 text-xs text-neutral-400">{sub}</p>}
    </div>
  );
}

export function ReferralsTable({
  rows,
  canReview,
  onReview,
}: {
  rows: VendorReferral[];
  canReview: boolean;
  onReview: (referral: VendorReferral, action: ReferralAction) => void;
}) {
  if (rows.length === 0) return <p className="px-5 py-8 text-center text-sm text-neutral-500">No referrals match these filters.</p>;
  return (
    <Table>
      <THead>
        <THeadRow>
          <THeadCell>Referred restaurant</THeadCell>
          <THeadCell>Referred by</THeadCell>
          <THeadCell className="text-right">Incentive</THeadCell>
          <THeadCell>Progress</THeadCell>
          <THeadCell>Status</THeadCell>
          <THeadCell>Dates</THeadCell>
          <THeadCell className="text-right">Actions</THeadCell>
        </THeadRow>
      </THead>
      <TBody>
        {rows.map((r) => (
          <TRow key={r.id}>
            <TCell>
              {r.referred_vendor ? (
                <Link to={`/vendors/${r.referred_vendor.id}`} className="font-semibold text-neutral-900 hover:text-brand-700 hover:underline">
                  {r.referred_vendor.business_name}
                </Link>
              ) : (
                <span className="text-neutral-400">Deleted vendor</span>
              )}
              <p className="text-xs text-neutral-400">
                {r.referred_vendor?.vendor_type === 'grocery' ? 'Grocery store' : 'Restaurant'}
                {r.referred_vendor?.status ? ` · vendor ${r.referred_vendor.status}` : ''}
                {r.source === 'admin' ? ' · added by admin' : ''}
              </p>
            </TCell>
            <TCell>
              <p className="font-medium text-neutral-900">{r.referrer.display_name ?? r.referrer.name ?? `User #${r.referrer.id}`}</p>
              <p className="text-xs text-neutral-500">
                {REFERRER_TYPE_LABELS[r.referrer.type] ?? r.referrer.type_label} · <span className="font-mono">{r.referral_code}</span>
              </p>
            </TCell>
            <TCell className="text-right font-semibold">{formatCurrency(r.incentive_amount)}</TCell>
            <TCell className="text-sm">
              {r.status === 'pending' ? (
                <span className="text-neutral-400">Starts on approval</span>
              ) : (
                <span>
                  {formatNumber(r.qualifying_orders)} / {formatNumber(r.required_orders)} orders
                  <span className="block text-xs text-neutral-400">within {r.window_days} days</span>
                </span>
              )}
            </TCell>
            <TCell>
              <Badge tone={REFERRAL_STATUS_TONES[r.status] ?? 'neutral'}>{REFERRAL_STATUS_LABELS[r.status] ?? r.status}</Badge>
              {r.status === 'rejected' && r.rejection_reason && <p className="mt-0.5 max-w-[14rem] text-xs text-red-700">{r.rejection_reason}</p>}
              {r.status === 'completed' && r.wallet_transaction && (
                <p className="mt-0.5 text-xs text-neutral-500" title={`Credited to the ${REFERRER_WALLET_LABELS[r.referrer.type]}`}>
                  {r.wallet_transaction.transaction_id}
                </p>
              )}
            </TCell>
            <TCell className="text-xs text-neutral-500">
              <p>Referred {formatDate(r.created_at)}</p>
              {r.approved_at && <p>Approved {formatDate(r.approved_at)}</p>}
              {r.status === 'approved' && r.expires_at && <p>Ends {formatDate(r.expires_at)}</p>}
              {r.completed_at && <p>Completed {formatDate(r.completed_at)}</p>}
            </TCell>
            <TCell className="text-right">
              {canReview && (
                <div className="flex flex-wrap justify-end gap-1.5">
                  {(r.status === 'pending' || r.status === 'rejected') && (
                    <Button size="sm" variant="outline" onClick={() => onReview(r, 'approve')}>
                      Approve
                    </Button>
                  )}
                  {(r.status === 'approved' || r.status === 'expired') && (
                    <Button size="sm" variant="success" onClick={() => onReview(r, 'complete')}>
                      Complete
                    </Button>
                  )}
                  {r.status !== 'completed' && r.status !== 'rejected' && (
                    <Button size="sm" variant="outline" onClick={() => onReview(r, 'reject')}>
                      Reject
                    </Button>
                  )}
                </div>
              )}
            </TCell>
          </TRow>
        ))}
      </TBody>
    </Table>
  );
}

function ReferrersTab({ onOpen }: { onOpen: (referrerId: number, name: string) => void }) {
  const [type, setType] = useState<ReferrerType | ''>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const filters = { page, referrer_type: type, search };
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-referrals', 'referrers', filters],
    queryFn: () => referralsApi.referrers(filters),
    placeholderData: keepPreviousData,
  });

  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Input
          aria-label="Search referrers"
          className="w-64"
          placeholder="Referrer name, phone or code"
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            setPage(1);
          }}
        />
        <Select
          aria-label="Filter by referrer type"
          className="w-48"
          value={type}
          onChange={(e) => {
            setType(e.target.value as ReferrerType | '');
            setPage(1);
          }}
        >
          <option value="">All referrer types</option>
          {REFERRER_TYPES.map((t) => (
            <option key={t} value={t}>
              {REFERRER_TYPE_LABELS[t]}
            </option>
          ))}
        </Select>
      </div>
      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <Card className="px-0 py-0">
          {data.data.length === 0 ? (
            <p className="px-5 py-8 text-center text-sm text-neutral-500">No referrers yet.</p>
          ) : (
            <Table>
              <THead>
                <THeadRow>
                  <THeadCell>Referrer</THeadCell>
                  <THeadCell>Code</THeadCell>
                  <THeadCell className="text-right">Referrals</THeadCell>
                  <THeadCell className="text-right">Completed</THeadCell>
                  <THeadCell className="text-right">In progress</THeadCell>
                  <THeadCell className="text-right">Total commission earned</THeadCell>
                  <THeadCell className="text-right">Open incentive</THeadCell>
                  <THeadCell className="text-right" />
                </THeadRow>
              </THead>
              <TBody>
                {data.data.map((row) => (
                  <TRow key={`${row.referrer.id}-${row.referrer.type}`}>
                    <TCell>
                      <p className="font-semibold text-neutral-900">{row.referrer.display_name ?? row.referrer.name ?? `User #${row.referrer.id}`}</p>
                      <p className="text-xs text-neutral-500">
                        {REFERRER_TYPE_LABELS[row.referrer.type] ?? row.referrer.type_label}
                        {row.referrer.phone ? ` · ${row.referrer.phone}` : ''}
                      </p>
                    </TCell>
                    <TCell className="font-mono text-sm">{row.referrer.referral_code ?? '—'}</TCell>
                    <TCell className="text-right">{formatNumber(row.total_referrals)}</TCell>
                    <TCell className="text-right">{formatNumber(row.completed_referrals)}</TCell>
                    <TCell className="text-right">{formatNumber(row.open_referrals)}</TCell>
                    <TCell className="text-right font-semibold text-emerald-700">{formatCurrency(row.total_earned)}</TCell>
                    <TCell className="text-right text-neutral-500">{formatCurrency(row.pending_incentive)}</TCell>
                    <TCell className="text-right">
                      <Button size="sm" variant="outline" onClick={() => onOpen(row.referrer.id, row.referrer.display_name ?? row.referrer.name ?? `User #${row.referrer.id}`)}>
                        View referrals
                      </Button>
                    </TCell>
                  </TRow>
                ))}
              </TBody>
            </Table>
          )}
          <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </Card>
      )}
    </>
  );
}

/** Editable copy of a rule: numbers as strings so fields can be blank while typing. */
type RuleDraft = { referrer_type: ReferrerType; is_enabled: boolean; incentive_amount: string; min_delivered_orders: string; window_days: string };

/** Validate one draft; returns a message or null. Exported for unit tests. */
export function validateReferralRule(d: RuleDraft): string | null {
  const label = REFERRER_TYPE_LABELS[d.referrer_type];
  const amount = Number(d.incentive_amount);
  if (d.incentive_amount.trim() === '' || !Number.isFinite(amount) || amount < 0 || amount > 100000) return `${label}: incentive must be between ₹0 and ₹1,00,000.`;
  const orders = Number(d.min_delivered_orders);
  if (!Number.isInteger(orders) || orders < 1 || orders > 10000) return `${label}: delivered orders must be a whole number of at least 1.`;
  const days = Number(d.window_days);
  if (!Number.isInteger(days) || days < 1 || days > 730) return `${label}: window must be 1 to 730 days.`;
  return null;
}

function RulesTab() {
  const profile = useAuthStore((s) => s.profile);
  const canEdit = canEditReferralRules(profile);
  const { data, isLoading, isError, refetch, dataUpdatedAt } = useQuery({
    queryKey: ['admin-referrals', 'rules'],
    queryFn: () => referralRulesApi.list(),
  });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />;
  return <RulesForm key={dataUpdatedAt} rules={data} canEdit={canEdit} />;
}

function RulesForm({ rules, canEdit }: { rules: ReferralRule[]; canEdit: boolean }) {
  const qc = useQueryClient();
  const [drafts, setDrafts] = useState<RuleDraft[]>(() =>
    rules.map((r) => ({
      referrer_type: r.referrer_type,
      is_enabled: r.is_enabled,
      incentive_amount: String(r.incentive_amount),
      min_delivered_orders: String(r.min_delivered_orders),
      window_days: String(r.window_days),
    })),
  );
  const [error, setError] = useState<string | null>(null);

  const set = <K extends keyof RuleDraft>(type: ReferrerType, key: K, value: RuleDraft[K]) =>
    setDrafts((list) => list.map((d) => (d.referrer_type === type ? { ...d, [key]: value } : d)));

  const save = useMutation({
    mutationFn: () =>
      referralRulesApi.update(
        drafts.map((d) => ({
          referrer_type: d.referrer_type,
          is_enabled: d.is_enabled,
          incentive_amount: Number(d.incentive_amount),
          min_delivered_orders: Number(d.min_delivered_orders),
          window_days: Number(d.window_days),
        })),
      ),
    onSuccess: (saved) => {
      toast('Referral rules saved. They apply to new referrals.');
      qc.setQueryData(['admin-referrals', 'rules'], saved);
    },
    onError: (err) =>
      setError(err instanceof ApiError && err.errors ? (Object.values(err.errors).flat()[0] ?? err.message) : err instanceof Error ? err.message : 'Save failed'),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const problem = drafts.map(validateReferralRule).find(Boolean) ?? null;
    setError(problem);
    if (!problem) save.mutate();
  };

  return (
    <form onSubmit={submit} noValidate className="space-y-4">
      <p className="text-sm text-neutral-500">
        Each referral keeps the terms in force when it was recorded. Changes here apply to new referrals only.
      </p>
      {drafts.map((d) => (
        <Card key={d.referrer_type} role="group" aria-label={`${REFERRER_TYPE_LABELS[d.referrer_type]} referral rule`}>
          <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
            <div>
              <h2 className="flex items-center gap-2 text-base font-bold text-neutral-900">
                Referred by a {REFERRER_TYPE_LABELS[d.referrer_type].toLowerCase()}
                {d.is_enabled ? <Badge tone="success">Open</Badge> : <Badge>Closed</Badge>}
              </h2>
              <p className="mt-0.5 text-sm text-neutral-500">Paid into the referrer's {REFERRER_WALLET_LABELS[d.referrer_type]}. ₹0 tracks referrals without paying.</p>
            </div>
            <Switch checked={d.is_enabled} disabled={!canEdit} onChange={(v) => set(d.referrer_type, 'is_enabled', v)} label={d.is_enabled ? 'Accepting referrals' : 'Not accepting'} />
          </div>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <Field label="Incentive (₹)" htmlFor={`${d.referrer_type}-amount`}>
              <Input id={`${d.referrer_type}-amount`} type="number" min={0} step="0.01" disabled={!canEdit} value={d.incentive_amount} onChange={(e) => set(d.referrer_type, 'incentive_amount', e.target.value)} />
            </Field>
            <Field label="Delivered orders needed" htmlFor={`${d.referrer_type}-orders`}>
              <Input id={`${d.referrer_type}-orders`} type="number" min={1} step="1" disabled={!canEdit} value={d.min_delivered_orders} onChange={(e) => set(d.referrer_type, 'min_delivered_orders', e.target.value)} />
            </Field>
            <Field label="Within (days of approval)" htmlFor={`${d.referrer_type}-days`}>
              <Input id={`${d.referrer_type}-days`} type="number" min={1} max={730} step="1" disabled={!canEdit} value={d.window_days} onChange={(e) => set(d.referrer_type, 'window_days', e.target.value)} />
            </Field>
          </div>
        </Card>
      ))}
      {error && (
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {error}
        </p>
      )}
      {canEdit ? (
        <div className="flex justify-end">
          <Button type="submit" loading={save.isPending}>
            Save rules
          </Button>
        </div>
      ) : (
        <p className="text-sm text-neutral-500">You can view these rules but not change them.</p>
      )}
    </form>
  );
}
