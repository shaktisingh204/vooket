import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Crown, Pencil, Plus, Trash2 } from 'lucide-react';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { Checkbox, Switch } from '@/components/ui/controls';
import { Badge } from '@/components/ui/badge';
import { Modal } from '@/components/ui/modal';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { canOpenRoute, hasPermission } from '@/lib/permissions';
import { useAuthStore } from '@/store/authStore';
import { settingsApi, zonesApi } from '@/repositories/admin';
import { GOLD_ORDER_KEY, PRICING_OPTIONS_GROUP, goldOrderLabel } from '@/components/settings/pricing-options-card';
import {
  describeCustomerPerks,
  describePlan,
  membershipPlansApi,
  membershipsApi,
  ranksApi,
  rupees,
  validateDriverTiers,
  validatePartnerTiers,
  type CustomerRankTier,
  type DriverRankTier,
  type MembershipPlan,
  type MembershipPlanInput,
  type PartnerRankTier,
} from '@/repositories/memberships';

type Tab = 'customer' | 'partner' | 'rider' | 'gold';

const TABS: { key: Tab; label: string }[] = [
  { key: 'customer', label: 'Customer ranks' },
  { key: 'partner', label: 'Delivery partner ranks' },
  { key: 'rider', label: 'Rider ranks' },
  { key: 'gold', label: 'Vooket Gold plans' },
];

function errorMessage(err: unknown): string {
  if (err instanceof ApiError && err.errors) return Object.values(err.errors).flat()[0] ?? err.message;
  return err instanceof Error ? err.message : 'Save failed';
}

const linesToText = (lines?: string[] | null) => (lines ?? []).join('\n');
const textToLines = (text: string) => text.split('\n');

export function RanksPage() {
  const profile = useAuthStore((s) => s.profile);
  const canEdit = hasPermission(profile, 'loyalty.update');
  const [tab, setTab] = useState<Tab>('customer');
  const { data, isLoading, isError, refetch, dataUpdatedAt } = useQuery({ queryKey: ['admin-ranks'], queryFn: ranksApi.get });

  return (
    <>
      <PageHeader
        title="Ranks"
        description="Customer, delivery partner and rider ranks, their requirements and benefits, and the Vooket Gold membership plans."
      />
      <div role="tablist" aria-label="Ranks sections" className="mb-4 flex flex-wrap gap-2">
        {TABS.map((t) => (
          <Button key={t.key} role="tab" aria-selected={tab === t.key} size="sm" variant={tab === t.key ? 'primary' : 'outline'} onClick={() => setTab(t.key)}>
            {t.label}
          </Button>
        ))}
      </div>
      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : tab === 'customer' ? (
        <CustomerRanksForm key={`c-${dataUpdatedAt}`} tiers={data.customer.tiers} canEdit={canEdit} />
      ) : tab === 'partner' ? (
        <PartnerRanksForm key={`p-${dataUpdatedAt}`} tiers={data.delivery_partner.tiers} onTimeMinutes={data.delivery_partner.on_time_minutes} canEdit={canEdit} />
      ) : tab === 'rider' ? (
        <RiderRanksForm key={`r-${dataUpdatedAt}`} tiers={data.driver?.tiers ?? []} canEdit={canEdit} />
      ) : (
        <GoldPlans customerTiers={data.customer.tiers} />
      )}
    </>
  );
}

/* ----------------------------- Customer ranks ---------------------------- */

type CustomerDraft = CustomerRankTier & { benefitsText: string };

export function validateCustomerTiers(tiers: CustomerRankTier[]): string | null {
  if (tiers.length === 0) return 'Add at least one rank.';
  const slugs = new Set<string>();
  for (let i = 0; i < tiers.length; i++) {
    const t = tiers[i];
    if (!t.name.trim()) return `Rank ${i + 1} needs a name.`;
    if (!/^[a-z0-9_]+$/.test(t.slug)) return `Rank ${i + 1} key may use only lowercase letters, numbers and _.`;
    if (slugs.has(t.slug)) return `The key "${t.slug}" is used twice.`;
    slugs.add(t.slug);
    if (i > 0 && (Number(t.min_completed) < Number(tiers[i - 1].min_completed) || Number(t.min_spend) < Number(tiers[i - 1].min_spend))) {
      return `${t.name} must need at least as many orders and as much spend as ${tiers[i - 1].name}.`;
    }
    const pct = Number(t.discount_percent ?? 0);
    if (!Number.isFinite(pct) || pct < 0 || pct > 50) return `${t.name}: member discount must be between 0 and 50%.`;
    const optional: [number | string | null | undefined, string][] = [
      [t.max_discount, 'maximum discount'],
      [t.free_delivery_min_order, 'free delivery amount'],
    ];
    for (const [value, label] of optional) {
      if (value !== null && value !== undefined && String(value).trim() !== '' && (!Number.isFinite(Number(value)) || Number(value) < 0)) {
        return `${t.name}: ${label} must be 0 or more, or blank.`;
      }
    }
  }
  return null;
}

const blankOr = (v: number | string | null | undefined) => (v === null || v === undefined || v === '' ? '' : String(Number(v)));

function CustomerRanksForm({ tiers, canEdit }: { tiers: CustomerRankTier[]; canEdit: boolean }) {
  const qc = useQueryClient();
  const [draft, setDraft] = useState<CustomerDraft[]>(() =>
    tiers.map((t) => ({
      ...t,
      min_spend: Number(t.min_spend),
      discount_percent: String(Number(t.discount_percent ?? 0)),
      max_discount: blankOr(t.max_discount),
      free_delivery_min_order: blankOr(t.free_delivery_min_order),
      priority_support: Boolean(t.priority_support),
      benefitsText: linesToText(t.benefits),
    })),
  );
  const rows: CustomerRankTier[] = draft.map(({ benefitsText, ...t }) => ({ ...t, benefits: textToLines(benefitsText) }));
  const error = validateCustomerTiers(rows);
  const update = (index: number, patch: Partial<CustomerDraft>) => setDraft((list) => list.map((row, i) => (i === index ? { ...row, ...patch } : row)));

  const save = useMutation({
    mutationFn: () => ranksApi.saveCustomer(rows),
    onSuccess: () => {
      toast('Customer ranks saved');
      void qc.invalidateQueries({ queryKey: ['admin-ranks'] });
      void qc.invalidateQueries({ queryKey: ['admin-customer-level-tiers'] });
      void qc.invalidateQueries({ queryKey: ['admin-users'] });
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!error && canEdit) save.mutate();
  };

  return (
    <form onSubmit={submit} className="space-y-3">
      <p className="text-sm text-neutral-500">
        A customer reaches a rank when both their completed orders + rides and their total spend meet its thresholds. List ranks from lowest to highest.
        The member discount and free delivery are applied automatically at checkout as one &ldquo;Rank member discount&rdquo; line (paid by the
        platform, after the Gold line and before the coupon); priority support opens the customer&rsquo;s support tickets at high priority. Everything
        here is shown to customers on the rank chart in the app. Change a single customer&rsquo;s rank from their page under Customers.
      </p>
      {draft.map((tier, index) => (
        <Card key={index} role="group" aria-label={`Customer rank ${index + 1}`}>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <Field label="Name"><Input value={tier.name} disabled={!canEdit} onChange={(e) => update(index, { name: e.target.value })} /></Field>
            <Field label="Key"><Input value={tier.slug} disabled={!canEdit} onChange={(e) => update(index, { slug: e.target.value.toLowerCase() })} /></Field>
            <Field label="Min. completed orders + rides"><Input type="number" min="0" step="1" value={tier.min_completed} disabled={!canEdit} onChange={(e) => update(index, { min_completed: Number(e.target.value) })} /></Field>
            <Field label="Min. spend (₹)"><Input type="number" min="0" step="1" value={tier.min_spend} disabled={!canEdit} onChange={(e) => update(index, { min_spend: e.target.value })} /></Field>
            <Field label="Badge colour"><Input type="color" value={tier.color || '#a3a3a3'} disabled={!canEdit} onChange={(e) => update(index, { color: e.target.value })} /></Field>
          </div>
          <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Field label="Member discount (%)" hint="Off the item total on every order. 0 = none.">
              <Input type="number" min="0" max="50" step="0.5" value={tier.discount_percent ?? ''} disabled={!canEdit} onChange={(e) => update(index, { discount_percent: e.target.value })} />
            </Field>
            <Field label="Max discount per order (₹)" hint="Leave blank for no cap.">
              <Input type="number" min="0" step="1" value={tier.max_discount ?? ''} disabled={!canEdit} onChange={(e) => update(index, { max_discount: e.target.value })} />
            </Field>
            <Field label="Free delivery above (₹)" hint="Leave blank for no free delivery.">
              <Input type="number" min="0" step="1" value={tier.free_delivery_min_order ?? ''} disabled={!canEdit} onChange={(e) => update(index, { free_delivery_min_order: e.target.value })} />
            </Field>
            <div className="flex items-end pb-2">
              <Checkbox
                id={`priority-support-${index}`}
                label="Priority support"
                checked={Boolean(tier.priority_support)}
                disabled={!canEdit}
                onChange={() => update(index, { priority_support: !tier.priority_support })}
              />
            </div>
          </div>
          {describeCustomerPerks(tier).length > 0 && (
            <p className="mt-2 text-xs text-neutral-500" aria-label={`${tier.name || 'Rank'} applied benefits`}>
              Applied at checkout: {describeCustomerPerks(tier).join(' · ')}
            </p>
          )}
          <div className="mt-3 flex items-end gap-3">
            <Field label="Benefits shown to customers (one per line)" className="flex-1">
              <Textarea rows={2} value={tier.benefitsText} disabled={!canEdit} onChange={(e) => update(index, { benefitsText: e.target.value })} placeholder="e.g. 2% member discount on every order (up to ₹20)" />
            </Field>
            {canEdit && (
              <Button type="button" variant="ghost" size="sm" aria-label={`Remove ${tier.name || 'rank'}`} onClick={() => setDraft((list) => list.filter((_, i) => i !== index))}>
                <Trash2 className="h-3.5 w-3.5" />
              </Button>
            )}
          </div>
        </Card>
      ))}
      {canEdit && draft.length < 10 && (
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() =>
            setDraft((list) => [
              ...list,
              {
                slug: '',
                name: '',
                min_completed: Number(list[list.length - 1]?.min_completed ?? 0),
                min_spend: Number(list[list.length - 1]?.min_spend ?? 0),
                color: null,
                discount_percent: '0',
                max_discount: '',
                free_delivery_min_order: '',
                priority_support: false,
                benefitsText: '',
              },
            ])
          }
        >
          <Plus className="h-3.5 w-3.5" /> Add rank
        </Button>
      )}
      {error && canEdit && <p className="text-sm text-red-600" role="alert">{error}</p>}
      {canEdit && (
        <div className="flex justify-end">
          <Button type="submit" loading={save.isPending} disabled={Boolean(error) || save.isPending}>Save customer ranks</Button>
        </div>
      )}
    </form>
  );
}

/* -------------------------- Delivery partner ranks ------------------------- */

type PartnerDraft = PartnerRankTier & { benefitsText: string };

function PartnerRanksForm({ tiers, onTimeMinutes, canEdit }: { tiers: PartnerRankTier[]; onTimeMinutes: number; canEdit: boolean }) {
  const qc = useQueryClient();
  const [minutes, setMinutes] = useState(String(onTimeMinutes));
  const [draft, setDraft] = useState<PartnerDraft[]>(() => tiers.map((t) => ({ ...t, benefitsText: linesToText(t.benefits) })));
  const rows: PartnerRankTier[] = draft.map(({ benefitsText, ...t }) => ({ ...t, benefits: textToLines(benefitsText) }));
  const minutesNum = Number(minutes);
  const error = validatePartnerTiers(rows) ?? (!Number.isInteger(minutesNum) || minutesNum < 5 || minutesNum > 240 ? 'On-time window must be 5 to 240 minutes.' : null);
  const update = (index: number, patch: Partial<PartnerDraft>) => setDraft((list) => list.map((row, i) => (i === index ? { ...row, ...patch } : row)));

  const save = useMutation({
    mutationFn: () => ranksApi.saveDeliveryPartner(rows, minutesNum),
    onSuccess: () => {
      toast('Delivery partner ranks saved');
      void qc.invalidateQueries({ queryKey: ['admin-ranks'] });
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  return (
    <form onSubmit={(e) => { e.preventDefault(); if (!error && canEdit) save.mutate(); }} className="space-y-3">
      <p className="text-sm text-neutral-500">
        A partner reaches a rank when their completed deliveries, rating and on-time % all meet its thresholds. The incentive % is added on top of
        every delivery earning, and a higher dispatch priority gets new orders first among equally near partners. List ranks from lowest to highest.
      </p>
      <Card>
        <Field label="On-time window (minutes from pickup to drop)" hint="A delivery counts as on time when it reaches the customer within this many minutes after pickup." className="max-w-sm">
          <Input type="number" min="5" max="240" step="1" value={minutes} disabled={!canEdit} onChange={(e) => setMinutes(e.target.value)} />
        </Field>
      </Card>
      {draft.map((tier, index) => (
        <Card key={index} role="group" aria-label={`Partner rank ${index + 1}`}>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Field label="Name"><Input value={tier.name} disabled={!canEdit} onChange={(e) => update(index, { name: e.target.value })} /></Field>
            <Field label="Key"><Input value={tier.slug} disabled={!canEdit} onChange={(e) => update(index, { slug: e.target.value.toLowerCase() })} /></Field>
            <Field label="Min. completed deliveries"><Input type="number" min="0" step="1" value={tier.min_deliveries} disabled={!canEdit} onChange={(e) => update(index, { min_deliveries: Number(e.target.value) })} /></Field>
            <Field label="Min. rating (0 to 5)"><Input type="number" min="0" max="5" step="0.1" value={tier.min_rating} disabled={!canEdit} onChange={(e) => update(index, { min_rating: e.target.value })} /></Field>
            <Field label="Min. on-time %"><Input type="number" min="0" max="100" step="1" value={tier.min_on_time_percent} disabled={!canEdit} onChange={(e) => update(index, { min_on_time_percent: e.target.value })} /></Field>
            <Field label="Incentive % on earnings"><Input type="number" min="0" max="50" step="0.5" value={tier.incentive_percent} disabled={!canEdit} onChange={(e) => update(index, { incentive_percent: e.target.value })} /></Field>
            <Field label="Dispatch priority" hint="0 = normal; higher goes first."><Input type="number" min="0" max="100" step="1" value={tier.dispatch_priority} disabled={!canEdit} onChange={(e) => update(index, { dispatch_priority: Number(e.target.value) })} /></Field>
            <Field label="Badge colour"><Input type="color" value={tier.color || '#a3a3a3'} disabled={!canEdit} onChange={(e) => update(index, { color: e.target.value })} /></Field>
          </div>
          <div className="mt-3 flex items-end gap-3">
            <Field label="Other benefits (one per line)" className="flex-1">
              <Textarea rows={2} value={tier.benefitsText} disabled={!canEdit} onChange={(e) => update(index, { benefitsText: e.target.value })} placeholder="e.g. Free rain jacket" />
            </Field>
            {canEdit && (
              <Button type="button" variant="ghost" size="sm" aria-label={`Remove ${tier.name || 'rank'}`} onClick={() => setDraft((list) => list.filter((_, i) => i !== index))}>
                <Trash2 className="h-3.5 w-3.5" />
              </Button>
            )}
          </div>
        </Card>
      ))}
      {canEdit && draft.length < 10 && (
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => {
            const last = draft[draft.length - 1];
            setDraft((list) => [
              ...list,
              {
                slug: '',
                name: '',
                min_deliveries: Number(last?.min_deliveries ?? 0),
                min_rating: Number(last?.min_rating ?? 0),
                min_on_time_percent: Number(last?.min_on_time_percent ?? 0),
                incentive_percent: 0,
                dispatch_priority: Number(last?.dispatch_priority ?? 0),
                color: null,
                benefitsText: '',
              },
            ]);
          }}
        >
          <Plus className="h-3.5 w-3.5" /> Add rank
        </Button>
      )}
      {error && canEdit && <p className="text-sm text-red-600" role="alert">{error}</p>}
      {canEdit && (
        <div className="flex justify-end">
          <Button type="submit" loading={save.isPending} disabled={Boolean(error) || save.isPending}>Save partner ranks</Button>
        </div>
      )}
    </form>
  );
}

/* ------------------------------- Rider ranks ------------------------------- */

type RiderDraft = DriverRankTier & { benefitsText: string };

function RiderRanksForm({ tiers, canEdit }: { tiers: DriverRankTier[]; canEdit: boolean }) {
  const qc = useQueryClient();
  const [draft, setDraft] = useState<RiderDraft[]>(() => tiers.map((t) => ({ ...t, benefitsText: linesToText(t.benefits) })));
  const rows: DriverRankTier[] = draft.map(({ benefitsText, ...t }) => ({ ...t, benefits: textToLines(benefitsText) }));
  const error = validateDriverTiers(rows);
  const update = (index: number, patch: Partial<RiderDraft>) => setDraft((list) => list.map((row, i) => (i === index ? { ...row, ...patch } : row)));

  const save = useMutation({
    mutationFn: () => ranksApi.saveDriver(rows),
    onSuccess: () => {
      toast('Rider ranks saved');
      void qc.invalidateQueries({ queryKey: ['admin-ranks'] });
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  return (
    <form onSubmit={(e) => { e.preventDefault(); if (!error && canEdit) save.mutate(); }} className="space-y-3">
      <p className="text-sm text-neutral-500">
        A ride driver reaches a rank when their completed rides, rating and acceptance % meet its minimums and their cancellation % is at or below
        its maximum. Acceptance counts the ride requests they accepted out of those they answered; cancellation counts accepted rides they later
        released. The incentive % is added on top of every ride earning, and a higher dispatch priority gets ride requests first among equally near
        drivers. List ranks from lowest to highest.
      </p>
      {draft.map((tier, index) => (
        <Card key={index} role="group" aria-label={`Rider rank ${index + 1}`}>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Field label="Name"><Input value={tier.name} disabled={!canEdit} onChange={(e) => update(index, { name: e.target.value })} /></Field>
            <Field label="Key"><Input value={tier.slug} disabled={!canEdit} onChange={(e) => update(index, { slug: e.target.value.toLowerCase() })} /></Field>
            <Field label="Min. completed rides"><Input type="number" min="0" step="1" value={tier.min_rides} disabled={!canEdit} onChange={(e) => update(index, { min_rides: Number(e.target.value) })} /></Field>
            <Field label="Min. rating (0 to 5)"><Input type="number" min="0" max="5" step="0.1" value={tier.min_rating} disabled={!canEdit} onChange={(e) => update(index, { min_rating: e.target.value })} /></Field>
            <Field label="Min. acceptance %"><Input type="number" min="0" max="100" step="1" value={tier.min_acceptance_percent} disabled={!canEdit} onChange={(e) => update(index, { min_acceptance_percent: e.target.value })} /></Field>
            <Field label="Max. cancellation %" hint="100 = no limit."><Input type="number" min="0" max="100" step="1" value={tier.max_cancellation_percent} disabled={!canEdit} onChange={(e) => update(index, { max_cancellation_percent: e.target.value })} /></Field>
            <Field label="Incentive % on ride earnings"><Input type="number" min="0" max="50" step="0.5" value={tier.incentive_percent} disabled={!canEdit} onChange={(e) => update(index, { incentive_percent: e.target.value })} /></Field>
            <Field label="Dispatch priority" hint="0 = normal; higher goes first."><Input type="number" min="0" max="100" step="1" value={tier.dispatch_priority} disabled={!canEdit} onChange={(e) => update(index, { dispatch_priority: Number(e.target.value) })} /></Field>
            <Field label="Badge colour"><Input type="color" value={tier.color || '#a3a3a3'} disabled={!canEdit} onChange={(e) => update(index, { color: e.target.value })} /></Field>
          </div>
          <div className="mt-3 flex items-end gap-3">
            <Field label="Benefits shown to drivers (one per line)" className="flex-1">
              <Textarea rows={2} value={tier.benefitsText} disabled={!canEdit} onChange={(e) => update(index, { benefitsText: e.target.value })} placeholder="e.g. +2% bonus on every ride earning" />
            </Field>
            {canEdit && (
              <Button type="button" variant="ghost" size="sm" aria-label={`Remove ${tier.name || 'rank'}`} onClick={() => setDraft((list) => list.filter((_, i) => i !== index))}>
                <Trash2 className="h-3.5 w-3.5" />
              </Button>
            )}
          </div>
        </Card>
      ))}
      {draft.length === 0 && (
        <Card>
          <p className="text-sm text-neutral-500">No rider ranks yet. Add one to start.</p>
        </Card>
      )}
      {canEdit && draft.length < 10 && (
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => {
            const last = draft[draft.length - 1];
            setDraft((list) => [
              ...list,
              {
                slug: '',
                name: '',
                min_rides: Number(last?.min_rides ?? 0),
                min_rating: Number(last?.min_rating ?? 0),
                min_acceptance_percent: Number(last?.min_acceptance_percent ?? 0),
                max_cancellation_percent: Number(last?.max_cancellation_percent ?? 100),
                incentive_percent: 0,
                dispatch_priority: Number(last?.dispatch_priority ?? 0),
                color: null,
                benefitsText: '',
              },
            ]);
          }}
        >
          <Plus className="h-3.5 w-3.5" /> Add rank
        </Button>
      )}
      {error && canEdit && <p className="text-sm text-red-600" role="alert">{error}</p>}
      {canEdit && (
        <div className="flex justify-end">
          <Button type="submit" loading={save.isPending} disabled={Boolean(error) || save.isPending}>Save rider ranks</Button>
        </div>
      )}
    </form>
  );
}

/* ------------------------------- Gold plans ------------------------------- */

/**
 * Where the Gold % is taken (before or after the coupon) is one platform-wide
 * pricing option, edited in Settings → Pricing options next to the other bill
 * rules. Shown here so whoever sets up Gold plans sees it.
 */
function GoldDiscountOrderNote() {
  const profile = useAuthStore((s) => s.profile);
  const canSeeSettings = canOpenRoute(profile, '/settings');
  const options = useQuery({
    queryKey: ['admin-pricing-options'],
    queryFn: () => settingsApi.list(PRICING_OPTIONS_GROUP),
    enabled: canSeeSettings,
    retry: false,
  });
  const value = options.data?.data.find((s) => s.key === GOLD_ORDER_KEY)?.value;

  return (
    <Card role="note" aria-label="Gold discount order" className="border-amber-100 bg-amber-50/40">
      <p className="text-sm text-neutral-700">
        <span className="font-medium">Gold discount applies: </span>
        {options.isSuccess ? goldOrderLabel(value) : 'see Settings'}.
        {' '}The plan's maximum discount per order applies either way.
        {canSeeSettings && (
          <>
            {' '}
            <Link className="font-medium text-brand-700 underline" to="/settings">
              Change in Settings → Pricing options
            </Link>
          </>
        )}
      </p>
    </Card>
  );
}

function GoldPlans({ customerTiers }: { customerTiers: CustomerRankTier[] }) {
  const profile = useAuthStore((s) => s.profile);
  const canCreate = hasPermission(profile, 'loyalty.create');
  const canEdit = hasPermission(profile, 'loyalty.update');
  const canDelete = hasPermission(profile, 'loyalty.delete');
  const qc = useQueryClient();
  const [editing, setEditing] = useState<MembershipPlan | 'new' | null>(null);
  const plans = useQuery({ queryKey: ['admin-membership-plans'], queryFn: membershipPlansApi.list });
  const members = useQuery({ queryKey: ['admin-memberships', 'current'], queryFn: () => membershipsApi.list({ status: 'current' }) });

  const remove = useMutation({
    mutationFn: (id: number) => membershipPlansApi.remove(id),
    onSuccess: () => {
      toast('Plan deleted');
      void qc.invalidateQueries({ queryKey: ['admin-membership-plans'] });
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  const rankName = (slug: string) => customerTiers.find((t) => t.slug === slug)?.name ?? slug;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <p className="text-sm text-neutral-500">
          Customers join Gold from the app or web (paid from their wallet), or you can give Gold from a customer's page. The Gold discount is
          shown as its own line on the bill and is paid by the platform.
        </p>
        {canCreate && (
          <Button size="sm" onClick={() => setEditing('new')}>
            <Plus className="h-3.5 w-3.5" /> New plan
          </Button>
        )}
      </div>

      <GoldDiscountOrderNote />

      {plans.isLoading ? (
        <Skeleton className="p-6" />
      ) : plans.isError || !plans.data ? (
        <ErrorState onRetry={() => void plans.refetch()} />
      ) : plans.data.length === 0 ? (
        <Card><p className="text-sm text-neutral-500">No Gold plans yet. Create one to show the Gold strip and the Join card to customers.</p></Card>
      ) : (
        plans.data.map((plan) => (
          <Card key={plan.id} role="group" aria-label={`Plan ${plan.name}`}>
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="min-w-0">
                <h2 className="flex items-center gap-2 text-base font-bold text-neutral-900">
                  <Crown className="h-4 w-4 text-amber-500" /> {plan.name}
                  {plan.is_active ? <Badge tone="success">Active</Badge> : <Badge>Off</Badge>}
                </h2>
                <p className="mt-0.5 text-sm text-neutral-600">{rupees(plan.price)} · {describePlan(plan)}</p>
                <p className="mt-1 text-xs text-neutral-400">
                  {plan.active_members_count ?? 0} active members
                  {plan.min_rank ? ` · needs ${rankName(plan.min_rank)} rank` : ''}
                  {plan.min_completed_orders > 0 ? ` · needs ${plan.min_completed_orders} completed orders` : ''}
                  {plan.included_ranks?.length ? ` · free for ${plan.included_ranks.map(rankName).join(', ')}` : ''}
                  {plan.rank_discounts?.length ? ` · extra: ${plan.rank_discounts.map((r) => `${rankName(r.rank)} +${Number(r.extra_discount_percent)}%`).join(', ')}` : ''}
                  {plan.zone_ids?.length ? ` · ${plan.zone_ids.length} zone(s)` : ' · all zones'}
                </p>
              </div>
              <div className="flex gap-2">
                {canEdit && (
                  <Button size="sm" variant="outline" onClick={() => setEditing(plan)}><Pencil className="h-3.5 w-3.5" /> Edit</Button>
                )}
                {canDelete && (
                  <Button
                    size="sm"
                    variant="ghost"
                    aria-label={`Delete ${plan.name}`}
                    onClick={() => { if (window.confirm(`Delete the plan "${plan.name}"?`)) remove.mutate(plan.id); }}
                  >
                    <Trash2 className="h-3.5 w-3.5" />
                  </Button>
                )}
              </div>
            </div>
          </Card>
        ))
      )}

      <Card>
        <h2 className="mb-3 text-base font-bold text-neutral-900">Active Gold members</h2>
        {members.isLoading ? (
          <Skeleton rows={3} />
        ) : members.isError || !members.data ? (
          <ErrorState onRetry={() => void members.refetch()} />
        ) : members.data.data.length === 0 ? (
          <p className="text-sm text-neutral-500">No active members yet.</p>
        ) : (
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Customer</THeadCell>
                <THeadCell>Plan</THeadCell>
                <THeadCell>How</THeadCell>
                <THeadCell>Ends</THeadCell>
                <THeadCell>Orders used</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {members.data.data.map((m) => (
                <TRow key={m.id}>
                  <TCell>{m.user ? <Link className="text-brand-700 hover:underline" to={`/users/${m.user.id}`}>{m.user.name}</Link> : '—'}</TCell>
                  <TCell>{m.plan_name}</TCell>
                  <TCell>{m.source === 'admin' ? `Given by ${m.granted_by?.name ?? 'admin'}` : `Paid ${rupees(m.amount_paid)}`}</TCell>
                  <TCell>{m.expires_at ? new Date(m.expires_at).toLocaleDateString('en-IN') : '—'} ({m.days_left} days left)</TCell>
                  <TCell>{m.orders_used}{m.order_limit ? ` / ${m.order_limit}` : ''}</TCell>
                </TRow>
              ))}
            </TBody>
          </Table>
        )}
      </Card>

      {editing !== null && (
        <PlanModal plan={editing === 'new' ? null : editing} customerTiers={customerTiers} onClose={() => setEditing(null)} />
      )}
    </div>
  );
}

type PlanDraft = {
  name: string;
  description: string;
  price: string;
  validity_days: string;
  order_limit: string;
  free_delivery_min_order: string;
  discount_percent: string;
  max_discount_per_order: string;
  min_order_value: string;
  min_completed_orders: string;
  min_rank: string;
  rank_extra: Record<string, string>;
  included_ranks: string[];
  zone_ids: number[];
  features: string;
  is_active: boolean;
  sort_order: string;
};

const str = (v: number | string | null | undefined) => (v === null || v === undefined ? '' : String(v));
const numOrNull = (v: string) => (v.trim() === '' ? null : Number(v));

function toPlanDraft(plan: MembershipPlan | null): PlanDraft {
  return {
    name: plan?.name ?? 'Vooket Gold',
    description: plan?.description ?? '',
    price: str(plan?.price ?? 99),
    validity_days: str(plan?.validity_days ?? 30),
    order_limit: str(plan?.order_limit),
    free_delivery_min_order: str(plan ? plan.free_delivery_min_order : 49),
    discount_percent: str(plan?.discount_percent ?? 0),
    max_discount_per_order: str(plan?.max_discount_per_order),
    min_order_value: str(plan?.min_order_value ?? 0),
    min_completed_orders: str(plan?.min_completed_orders ?? 0),
    min_rank: plan?.min_rank ?? '',
    rank_extra: Object.fromEntries((plan?.rank_discounts ?? []).map((r) => [r.rank, String(r.extra_discount_percent)])),
    included_ranks: plan?.included_ranks ?? [],
    zone_ids: plan?.zone_ids ?? [],
    features: linesToText(plan?.features),
    is_active: plan?.is_active ?? true,
    sort_order: str(plan?.sort_order ?? 0),
  };
}

/** Validate a plan draft; returns a message or null. Exported for tests. */
export function validatePlanDraft(d: PlanDraft): string | null {
  if (!d.name.trim()) return 'Enter a plan name.';
  const price = Number(d.price);
  if (d.price.trim() === '' || !Number.isFinite(price) || price < 0) return 'Price must be 0 or more.';
  const days = Number(d.validity_days);
  if (!Number.isInteger(days) || days < 1) return 'Validity must be at least 1 day.';
  const pct = Number(d.discount_percent);
  if (!Number.isFinite(pct) || pct < 0 || pct > 100) return 'Discount must be between 0 and 100%.';
  if (d.order_limit.trim() !== '' && (!Number.isInteger(Number(d.order_limit)) || Number(d.order_limit) < 1)) return 'Order limit must be a whole number of at least 1, or blank for no limit.';
  for (const [rank, extra] of Object.entries(d.rank_extra)) {
    const v = Number(extra || 0);
    if (!Number.isFinite(v) || v < 0 || v > 100) return `Extra discount for ${rank} must be between 0 and 100%.`;
  }
  if (d.free_delivery_min_order.trim() === '' && pct <= 0) return 'Give the plan free delivery, a discount, or both.';
  return null;
}

function fromPlanDraft(d: PlanDraft): MembershipPlanInput {
  return {
    name: d.name.trim(),
    description: d.description.trim() || null,
    price: Number(d.price),
    validity_days: Number(d.validity_days),
    order_limit: numOrNull(d.order_limit),
    free_delivery_min_order: numOrNull(d.free_delivery_min_order),
    discount_percent: Number(d.discount_percent),
    max_discount_per_order: numOrNull(d.max_discount_per_order),
    min_order_value: Number(d.min_order_value || 0),
    min_completed_orders: Number(d.min_completed_orders || 0),
    min_rank: d.min_rank || null,
    rank_discounts: Object.entries(d.rank_extra)
      .filter(([, v]) => Number(v) > 0)
      .map(([rank, v]) => ({ rank, extra_discount_percent: Number(v) })),
    included_ranks: d.included_ranks,
    zone_ids: d.zone_ids,
    features: textToLines(d.features).map((l) => l.trim()).filter(Boolean),
    is_active: d.is_active,
    sort_order: Number(d.sort_order || 0),
  };
}

function PlanModal({ plan, customerTiers, onClose }: { plan: MembershipPlan | null; customerTiers: CustomerRankTier[]; onClose: () => void }) {
  const qc = useQueryClient();
  const [d, setD] = useState<PlanDraft>(() => toPlanDraft(plan));
  const [error, setError] = useState<string | null>(null);
  const zones = useQuery({ queryKey: ['admin-zones', 'gold-picker'], queryFn: () => zonesApi.list({ per_page: 100 }) });
  const set = <K extends keyof PlanDraft>(key: K, value: PlanDraft[K]) => setD((prev) => ({ ...prev, [key]: value }));

  useEffect(() => setError(null), [d]);

  const save = useMutation({
    mutationFn: () => (plan ? membershipPlansApi.update(plan.id, fromPlanDraft(d)) : membershipPlansApi.create(fromPlanDraft(d))),
    onSuccess: () => {
      toast(plan ? 'Plan saved' : 'Plan created');
      void qc.invalidateQueries({ queryKey: ['admin-membership-plans'] });
      onClose();
    },
    onError: (err) => setError(errorMessage(err)),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const problem = validatePlanDraft(d);
    setError(problem);
    if (!problem) save.mutate();
  };

  const toggle = <T,>(list: T[], value: T) => (list.includes(value) ? list.filter((v) => v !== value) : [...list, value]);

  return (
    <Modal open onOpenChange={(open) => { if (!open) onClose(); }} wide title={plan ? `Edit ${plan.name}` : 'New Gold plan'} description="Changes apply to new purchases. Customers who already joined keep the terms they bought.">
      <form onSubmit={submit} noValidate className="space-y-4">
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Plan name" required><Input value={d.name} onChange={(e) => set('name', e.target.value)} maxLength={80} /></Field>
          <Field label="Price (₹)" required><Input type="number" min="0" step="1" value={d.price} onChange={(e) => set('price', e.target.value)} /></Field>
          <Field label="Stays active for (days)" required><Input type="number" min="1" step="1" value={d.validity_days} onChange={(e) => set('validity_days', e.target.value)} /></Field>
          <Field label="Number of orders" hint="Orders that get Gold benefits. Leave blank for no limit."><Input type="number" min="1" step="1" value={d.order_limit} onChange={(e) => set('order_limit', e.target.value)} /></Field>
          <Field label="Free delivery above (₹)" hint="Leave blank for no free delivery."><Input type="number" min="0" step="1" value={d.free_delivery_min_order} onChange={(e) => set('free_delivery_min_order', e.target.value)} /></Field>
          <Field label="Extra discount on orders (%)"><Input type="number" min="0" max="100" step="0.5" value={d.discount_percent} onChange={(e) => set('discount_percent', e.target.value)} /></Field>
          <Field label="Max discount per order (₹)" hint="Leave blank for no cap."><Input type="number" min="0" step="1" value={d.max_discount_per_order} onChange={(e) => set('max_discount_per_order', e.target.value)} /></Field>
          <Field label="Min. order value for the discount (₹)"><Input type="number" min="0" step="1" value={d.min_order_value} onChange={(e) => set('min_order_value', e.target.value)} /></Field>
          <Field label="Completed orders needed to join"><Input type="number" min="0" step="1" value={d.min_completed_orders} onChange={(e) => set('min_completed_orders', e.target.value)} /></Field>
          <Field label="Rank needed to join">
            <Select value={d.min_rank} onChange={(e) => set('min_rank', e.target.value)}>
              <option value="">Any rank</option>
              {customerTiers.map((t) => <option key={t.slug} value={t.slug}>{t.name}</option>)}
            </Select>
          </Field>
        </div>

        <div>
          <p className="mb-2 text-sm font-medium text-neutral-700">Rank-wise benefits</p>
          <div className="space-y-2">
            {customerTiers.map((t) => (
              <div key={t.slug} className="grid grid-cols-[1fr_auto_8rem] items-center gap-3">
                <span className="text-sm text-neutral-800">{t.name}</span>
                <Checkbox
                  id={`included-${t.slug}`}
                  label="Gets Gold free"
                  checked={d.included_ranks.includes(t.slug)}
                  onChange={() => set('included_ranks', toggle(d.included_ranks, t.slug))}
                />
                <Input
                  aria-label={`Extra discount % for ${t.name}`}
                  type="number"
                  min="0"
                  max="100"
                  step="0.5"
                  placeholder="+0%"
                  value={d.rank_extra[t.slug] ?? ''}
                  onChange={(e) => set('rank_extra', { ...d.rank_extra, [t.slug]: e.target.value })}
                />
              </div>
            ))}
          </div>
          <p className="mt-1 text-xs text-neutral-400">The extra % is added to the plan discount for members at that rank.</p>
        </div>

        <div>
          <p className="mb-2 text-sm font-medium text-neutral-700">Zones</p>
          {zones.isLoading ? (
            <Skeleton rows={2} />
          ) : (
            <div className="grid max-h-40 grid-cols-1 gap-2 overflow-y-auto sm:grid-cols-2">
              {(zones.data?.data ?? []).map((z) => (
                <Checkbox key={z.id} id={`zone-${z.id}`} label={z.name} checked={d.zone_ids.includes(z.id)} onChange={() => set('zone_ids', toggle(d.zone_ids, z.id))} />
              ))}
            </div>
          )}
          <p className="mt-1 text-xs text-neutral-400">Leave all unticked to run the plan in every zone.</p>
        </div>

        <Field label="Features shown to customers (one per line)">
          <Textarea rows={3} value={d.features} onChange={(e) => set('features', e.target.value)} placeholder={'Free delivery above ₹49\nExtra 10% off on every order'} />
        </Field>
        <Field label="Description"><Textarea rows={2} maxLength={500} value={d.description} onChange={(e) => set('description', e.target.value)} /></Field>
        <div className="flex flex-wrap items-center gap-6">
          <Switch checked={d.is_active} onChange={(v) => set('is_active', v)} label={d.is_active ? 'Plan is active' : 'Plan is off'} />
          <Field label="Display order" className="w-32"><Input type="number" min="0" step="1" value={d.sort_order} onChange={(e) => set('sort_order', e.target.value)} /></Field>
        </div>

        {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          <Button type="submit" loading={save.isPending}>{plan ? 'Save plan' : 'Create plan'}</Button>
        </div>
      </form>
    </Modal>
  );
}
