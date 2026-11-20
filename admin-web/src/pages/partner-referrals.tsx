import { useState } from 'react';
import type { FormEvent } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { partnerReferralsApi, FLEET_TYPES, FLEET_TYPE_LABELS } from '@/repositories/partner-referrals';
import type { FleetReferral, FleetReferralRule, FleetType } from '@/repositories/partner-referrals';
import { REFERRAL_STATUSES } from '@/repositories/referrals';
import type { ReferralStatus } from '@/repositories/referrals';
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
import {
  REFERRAL_STATUS_LABELS,
  REFERRAL_STATUS_TONES,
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

const jobsLabel = (type: FleetType) => (type === 'driver' ? 'rides' : 'deliveries');

function errorText(err: unknown, fallback: string): string {
  if (err instanceof ApiError && err.errors) return Object.values(err.errors).flat()[0] ?? err.message;
  return err instanceof Error ? err.message : fallback;
}

/** Partner / rider referrals: tracking, commission per referrer, rules and manual review. */
export function PartnerReferralsPage() {
  const [tab, setTab] = useState<Tab>('referrals');
  const [referrer, setReferrer] = useState<{ id: number; name: string } | null>(null);

  return (
    <>
      <PageHeader
        title="Partner & rider referrals"
        description="Approved delivery partners and riders refer new delivery partners and riders. A referral is approved with the new partner's account and completes once they finish the qualifying deliveries or rides; the incentive is then credited to the referrer's wallet."
      />
      <div role="tablist" aria-label="Partner referral views" className="mb-4 flex flex-wrap gap-1 border-b border-ink-100">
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
      {tab === 'referrals' && <ReferralsTab referrer={referrer} onClearReferrer={() => setReferrer(null)} />}
      {tab === 'referrers' && (
        <ReferrersTab
          onOpen={(id, name) => {
            setReferrer({ id, name });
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
  const [type, setType] = useState<FleetType | ''>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [rejecting, setRejecting] = useState<FleetReferral | null>(null);
  const [adding, setAdding] = useState(false);
  const qc = useQueryClient();

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-partner-referrals', { status, type, search, page, referrer: referrer?.id ?? null }],
    queryFn: () => partnerReferralsApi.list({ status, referred_type: type, search, page, referrer_user_id: referrer?.id ?? null }),
    placeholderData: keepPreviousData,
  });

  const review = useMutation({
    mutationFn: ({ id, action, reason }: { id: number; action: 'approve' | 'reject' | 'complete'; reason?: string }) =>
      partnerReferralsApi.review(id, action, reason),
    onSuccess: (row) => {
      toast(`Referral ${REFERRAL_STATUS_LABELS[row.status].toLowerCase()}`);
      setRejecting(null);
      void qc.invalidateQueries({ queryKey: ['admin-partner-referrals'] });
      void qc.invalidateQueries({ queryKey: ['admin-partner-referrers'] });
    },
    onError: (err) => toast(errorText(err, 'Could not update the referral'), 'error'),
  });

  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select aria-label="Filter by status" className="w-40" value={status} onChange={(e) => { setStatus(e.target.value as ReferralStatus | ''); setPage(1); }}>
          <option value="">All statuses</option>
          {REFERRAL_STATUSES.map((s) => (
            <option key={s} value={s}>{REFERRAL_STATUS_LABELS[s]}</option>
          ))}
        </Select>
        <Select aria-label="Filter by referred type" className="w-44" value={type} onChange={(e) => { setType(e.target.value as FleetType | ''); setPage(1); }}>
          <option value="">Partners and riders</option>
          {FLEET_TYPES.map((t) => (
            <option key={t} value={t}>{FLEET_TYPE_LABELS[t]}</option>
          ))}
        </Select>
        <Input aria-label="Search referrals" className="w-60" placeholder="Name, phone or code" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
        {referrer && (
          <Badge tone="info">
            Referrer: {referrer.name}{' '}
            <button type="button" className="ml-1 underline" onClick={onClearReferrer}>clear</button>
          </Badge>
        )}
        {canCreate && (
          <Button size="sm" className="ml-auto" onClick={() => setAdding(true)}>
            <Plus className="h-3.5 w-3.5" /> Link referral
          </Button>
        )}
      </div>

      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <>
          <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <Card data-testid="partner-referrals-total"><p className="text-xs text-neutral-500">Referrals</p><p className="text-xl font-bold">{data.summary.total}</p></Card>
            <Card><p className="text-xs text-neutral-500">In progress</p><p className="text-xl font-bold">{data.summary.pending + data.summary.approved}</p></Card>
            <Card><p className="text-xs text-neutral-500">Commission paid</p><p className="text-xl font-bold">{formatCurrency(data.summary.total_earned)}</p></Card>
            <Card><p className="text-xs text-neutral-500">Commission pending</p><p className="text-xl font-bold">{formatCurrency(data.summary.pending_incentive)}</p></Card>
          </div>
          <Card className="px-0 py-0">
            {data.data.length === 0 ? (
              <p className="px-5 py-6 text-sm text-neutral-400">No partner or rider referrals yet.</p>
            ) : (
              <Table>
                <THead>
                  <THeadRow>
                    <THeadCell>Referred</THeadCell>
                    <THeadCell>Referred by</THeadCell>
                    <THeadCell>Progress</THeadCell>
                    <THeadCell>Incentive</THeadCell>
                    <THeadCell>Status</THeadCell>
                    {canReview && <THeadCell>Actions</THeadCell>}
                  </THeadRow>
                </THead>
                <TBody>
                  {data.data.map((r) => (
                    <TRow key={r.id}>
                      <TCell>
                        <p className="text-sm font-semibold text-neutral-900">{r.referred.name ?? `#${r.referred.profile_id}`}</p>
                        <p className="text-xs text-neutral-500">{r.referred.type_label} · joined {formatDate(r.created_at)}</p>
                      </TCell>
                      <TCell>
                        <p className="text-sm">{r.referrer.name ?? '—'}</p>
                        <p className="text-xs text-neutral-500">{r.referrer.type_label} · {r.referral_code}</p>
                      </TCell>
                      <TCell className="text-sm">
                        {r.qualifying_jobs} / {r.required_jobs} {jobsLabel(r.referred.type)}
                        {r.expires_at && r.status === 'approved' ? <p className="text-xs text-neutral-400">by {formatDate(r.expires_at)}</p> : null}
                      </TCell>
                      <TCell className="text-sm">{formatCurrency(r.incentive_amount)}</TCell>
                      <TCell>
                        <Badge tone={REFERRAL_STATUS_TONES[r.status]}>{REFERRAL_STATUS_LABELS[r.status]}</Badge>
                        {r.rejection_reason ? <p className="mt-1 text-xs text-neutral-500">{r.rejection_reason}</p> : null}
                      </TCell>
                      {canReview && (
                        <TCell>
                          <div className="flex flex-wrap gap-1">
                            {(r.status === 'pending' || r.status === 'rejected') && (
                              <Button size="sm" variant="outline" onClick={() => review.mutate({ id: r.id, action: 'approve' })}>Approve</Button>
                            )}
                            {(r.status === 'approved' || r.status === 'expired') && (
                              <Button size="sm" variant="outline" onClick={() => review.mutate({ id: r.id, action: 'complete' })}>Complete &amp; pay</Button>
                            )}
                            {r.status !== 'completed' && r.status !== 'rejected' && (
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
      <LinkReferralModal open={adding} onOpenChange={setAdding} />
    </>
  );
}

function RejectModal({ referral, busy, onClose, onSubmit }: { referral: FleetReferral | null; busy: boolean; onClose: () => void; onSubmit: (reason: string) => void }) {
  const [reason, setReason] = useState('');
  return (
    <Modal open={referral !== null} onOpenChange={(o) => { if (!o) { setReason(''); onClose(); } }} title="Reject referral" description={referral?.referred.name ?? undefined}>
      <form
        onSubmit={(e: FormEvent) => {
          e.preventDefault();
          if (reason.trim().length >= 3) onSubmit(reason.trim());
        }}
      >
        <Field label="Reason" htmlFor="reject-reason" hint="Shown to the referrer">
          <Textarea id="reject-reason" value={reason} onChange={(e) => setReason(e.target.value)} />
        </Field>
        <div className="mt-4 flex justify-end">
          <Button type="submit" variant="danger" loading={busy} disabled={reason.trim().length < 3}>Reject referral</Button>
        </div>
      </form>
    </Modal>
  );
}

function LinkReferralModal({ open, onOpenChange }: { open: boolean; onOpenChange: (o: boolean) => void }) {
  const qc = useQueryClient();
  const [type, setType] = useState<FleetType>('delivery_partner');
  const [profileId, setProfileId] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);

  const create = useMutation({
    mutationFn: () => partnerReferralsApi.create(type, Number(profileId), code),
    onSuccess: () => {
      toast('Referral recorded');
      setProfileId('');
      setCode('');
      setError(null);
      onOpenChange(false);
      void qc.invalidateQueries({ queryKey: ['admin-partner-referrals'] });
    },
    onError: (err) => setError(errorText(err, 'Could not record the referral')),
  });

  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Link referral" description="Attach a referral code to a partner or rider who already signed up.">
      <form
        onSubmit={(e: FormEvent) => {
          e.preventDefault();
          if (!/^\d+$/.test(profileId) || code.trim() === '') {
            setError('Enter the partner / rider id and the referral code.');
            return;
          }
          create.mutate();
        }}
        className="space-y-3"
      >
        <Field label="Referred" htmlFor="link-type">
          <Select id="link-type" value={type} onChange={(e) => setType(e.target.value as FleetType)}>
            {FLEET_TYPES.map((t) => (
              <option key={t} value={t}>{FLEET_TYPE_LABELS[t]}</option>
            ))}
          </Select>
        </Field>
        <Field label={type === 'driver' ? 'Driver id' : 'Delivery partner id'} htmlFor="link-profile">
          <Input id="link-profile" inputMode="numeric" value={profileId} onChange={(e) => setProfileId(e.target.value.trim())} />
        </Field>
        <Field label="Referral code" htmlFor="link-code">
          <Input id="link-code" value={code} onChange={(e) => setCode(e.target.value.toUpperCase())} />
        </Field>
        {error && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
        <div className="flex justify-end">
          <Button type="submit" loading={create.isPending}>Record referral</Button>
        </div>
      </form>
    </Modal>
  );
}

function ReferrersTab({ onOpen }: { onOpen: (id: number, name: string) => void }) {
  const [page, setPage] = useState(1);
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-partner-referrers', page],
    queryFn: () => partnerReferralsApi.referrers(page),
    placeholderData: keepPreviousData,
  });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />;

  return (
    <Card className="px-0 py-0">
      {data.data.length === 0 ? (
        <p className="px-5 py-6 text-sm text-neutral-400">No referrers yet.</p>
      ) : (
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Referrer</THeadCell>
              <THeadCell>Referrals</THeadCell>
              <THeadCell>Completed</THeadCell>
              <THeadCell>In progress</THeadCell>
              <THeadCell>Commission earned</THeadCell>
              <THeadCell>Commission pending</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {data.data.map((row) => (
              <TRow key={`${row.referrer.id}-${row.referrer.type}`}>
                <TCell>
                  <button type="button" className="text-left text-sm font-semibold text-brand-700 hover:underline" onClick={() => onOpen(row.referrer.id, row.referrer.name ?? `#${row.referrer.id}`)}>
                    {row.referrer.name ?? `#${row.referrer.id}`}
                  </button>
                  <p className="text-xs text-neutral-500">{row.referrer.type_label} · {row.referrer.referral_code}</p>
                </TCell>
                <TCell>{row.total_referrals}</TCell>
                <TCell>{row.completed_referrals}</TCell>
                <TCell>{row.open_referrals}</TCell>
                <TCell className="font-semibold">{formatCurrency(row.total_earned)}</TCell>
                <TCell>{formatCurrency(row.pending_incentive)}</TCell>
              </TRow>
            ))}
          </TBody>
        </Table>
      )}
      <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
    </Card>
  );
}

function RulesTab() {
  const profile = useAuthStore((s) => s.profile);
  const canEdit = canEditReferralRules(profile);
  const { data, isLoading, isError, refetch, dataUpdatedAt } = useQuery({ queryKey: ['admin-partner-referral-rules'], queryFn: () => partnerReferralsApi.rules() });

  if (isLoading) return <Skeleton className="p-6" />;
  if (isError || !data) return <ErrorState onRetry={() => void refetch()} />;

  return <RulesForm key={dataUpdatedAt} initial={data} canEdit={canEdit} />;
}

function RulesForm({ initial, canEdit }: { initial: FleetReferralRule[]; canEdit: boolean }) {
  const qc = useQueryClient();
  const [rules, setRules] = useState(initial.map((r) => ({ ...r, incentive: String(r.incentive_amount), jobs: String(r.min_completed_jobs), days: String(r.window_days) })));
  const [error, setError] = useState<string | null>(null);

  const save = useMutation({
    mutationFn: () =>
      partnerReferralsApi.updateRules(
        rules.map((r) => ({ referred_type: r.referred_type, is_enabled: r.is_enabled, incentive_amount: Number(r.incentive), min_completed_jobs: Number(r.jobs), window_days: Number(r.days) })),
      ),
    onSuccess: (saved) => {
      toast('Referral rules saved');
      qc.setQueryData(['admin-partner-referral-rules'], saved);
    },
    onError: (err) => setError(errorText(err, 'Could not save the rules')),
  });

  const update = (type: FleetType, patch: Partial<(typeof rules)[number]>) => setRules((all) => all.map((r) => (r.referred_type === type ? { ...r, ...patch } : r)));

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const bad = rules.find((r) => !(Number(r.incentive) >= 0) || !(Number(r.jobs) >= 1) || !Number.isInteger(Number(r.jobs)) || !(Number(r.days) >= 1) || !Number.isInteger(Number(r.days)));
    if (bad) {
      setError(`${FLEET_TYPE_LABELS[bad.referred_type]}: enter an incentive of ₹0 or more, at least 1 ${jobsLabel(bad.referred_type)} and at least 1 day.`);
      return;
    }
    setError(null);
    save.mutate();
  };

  return (
    <form onSubmit={submit} noValidate className="space-y-4">
      {rules.map((r) => (
        <Card key={r.referred_type} role="group" aria-label={`${FLEET_TYPE_LABELS[r.referred_type]} referral rule`}>
          <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 className="text-base font-bold text-neutral-900">Referring a {FLEET_TYPE_LABELS[r.referred_type].toLowerCase()}</h2>
              <p className="text-sm text-neutral-500">
                Pays {formatCurrency(Number(r.incentive) || 0)} once the new {r.referred_type === 'driver' ? 'rider' : 'partner'} completes {r.jobs || '—'} {jobsLabel(r.referred_type)} within {r.days || '—'} days of approval.
              </p>
            </div>
            <Switch checked={r.is_enabled} disabled={!canEdit} onChange={(v) => update(r.referred_type, { is_enabled: v })} label={r.is_enabled ? 'Open' : 'Paused'} />
          </div>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <Field label="Incentive (₹)" htmlFor={`incentive-${r.referred_type}`}>
              <Input id={`incentive-${r.referred_type}`} type="number" min={0} disabled={!canEdit} value={r.incentive} onChange={(e) => update(r.referred_type, { incentive: e.target.value })} />
            </Field>
            <Field label={`Required ${jobsLabel(r.referred_type)}`} htmlFor={`jobs-${r.referred_type}`}>
              <Input id={`jobs-${r.referred_type}`} type="number" min={1} disabled={!canEdit} value={r.jobs} onChange={(e) => update(r.referred_type, { jobs: e.target.value })} />
            </Field>
            <Field label="Within (days)" htmlFor={`days-${r.referred_type}`}>
              <Input id={`days-${r.referred_type}`} type="number" min={1} disabled={!canEdit} value={r.days} onChange={(e) => update(r.referred_type, { days: e.target.value })} />
            </Field>
          </div>
        </Card>
      ))}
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
