import { useState } from 'react';
import type { FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { penaltyRulesApi } from '@/repositories/penalties';
import type { PenaltyAppliesTo, PenaltyChargeType, PenaltyReason, VendorPenaltyRule } from '@/repositories/penalties';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Field, Input, Select } from '@/components/ui/input';
import { Switch } from '@/components/ui/controls';
import { Badge } from '@/components/ui/badge';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { useAuthStore } from '@/store/authStore';
import { REASON_HINTS, REASON_LABELS, canEditPenaltyRules, describeRule } from '@/components/penalties/penalty-meta';

/** Editable copy of a rule: numbers as strings so fields can be blank while typing. */
type Draft = {
  reason: PenaltyReason;
  is_enabled: boolean;
  charge_type: PenaltyChargeType;
  amount: string;
  min_amount: string;
  max_amount: string;
  free_per_month: string;
  applies_to: PenaltyAppliesTo;
};

const toDraft = (r: VendorPenaltyRule): Draft => ({
  reason: r.reason,
  is_enabled: r.is_enabled,
  charge_type: r.charge_type,
  amount: String(r.amount ?? 0),
  min_amount: r.min_amount != null ? String(r.min_amount) : '',
  max_amount: r.max_amount != null ? String(r.max_amount) : '',
  free_per_month: String(r.free_per_month ?? 0),
  applies_to: r.applies_to,
});

const numOrNull = (v: string): number | null => (v.trim() === '' ? null : Number(v));

/** Validate one draft; returns a message or null. Exported for unit tests. */
export function validateDraft(d: Draft): string | null {
  const label = REASON_LABELS[d.reason];
  const amount = Number(d.amount);
  if (d.amount.trim() === '' || !Number.isFinite(amount) || amount < 0) return `${label}: amount must be 0 or more.`;
  if (d.charge_type === 'percent' && amount > 100) return `${label}: a percentage cannot be above 100.`;
  if (d.charge_type === 'fixed' && amount > 50000) return `${label}: a fixed charge cannot exceed ₹50,000.`;
  if (d.is_enabled && d.reason !== 'other' && amount <= 0) return `${label}: enter an amount above 0 or switch the rule off.`;
  const min = numOrNull(d.min_amount);
  const max = numOrNull(d.max_amount);
  if (min != null && (!Number.isFinite(min) || min < 0)) return `${label}: minimum must be 0 or more.`;
  if (max != null && (!Number.isFinite(max) || max < 0)) return `${label}: maximum must be 0 or more.`;
  // A bound of 0 means "no bound" (backend rule), so only compare real caps.
  if (min != null && max != null && min > 0 && max > 0 && min > max) return `${label}: minimum cannot be more than the maximum.`;
  const free = Number(d.free_per_month);
  if (d.free_per_month.trim() === '' || !Number.isInteger(free) || free < 0 || free > 100) return `${label}: free per month must be a whole number from 0 to 100.`;
  return null;
}

const fromDraft = (d: Draft): VendorPenaltyRule => ({
  reason: d.reason,
  is_enabled: d.is_enabled,
  charge_type: d.charge_type,
  amount: Number(d.amount),
  // A cap only makes sense for percentage charges.
  min_amount: d.charge_type === 'percent' ? numOrNull(d.min_amount) : null,
  max_amount: d.charge_type === 'percent' ? numOrNull(d.max_amount) : null,
  free_per_month: Number(d.free_per_month),
  applies_to: d.applies_to,
});

export function VendorPenaltyRulesPage() {
  const profile = useAuthStore((s) => s.profile);
  const canEdit = canEditPenaltyRules(profile);
  const { data, isLoading, isError, refetch, dataUpdatedAt } = useQuery({
    queryKey: ['admin-vendor-penalty-rules'],
    queryFn: () => penaltyRulesApi.list(),
  });

  return (
    <>
      <PageHeader
        title="Penalty rules"
        description="What vendors are charged when an order fails on their side. Charges are deducted from the vendor's next settlement; any penalty can be waived from the Vendor penalties page."
        actions={
          <Button asChild variant="outline" size="sm">
            <Link to="/vendor-penalties">View penalties</Link>
          </Button>
        }
      />
      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <RulesForm key={dataUpdatedAt} rules={data} canEdit={canEdit} />
      )}
    </>
  );
}

function RulesForm({ rules, canEdit }: { rules: VendorPenaltyRule[]; canEdit: boolean }) {
  const qc = useQueryClient();
  const [drafts, setDrafts] = useState<Draft[]>(() => rules.map(toDraft));
  const [error, setError] = useState<string | null>(null);

  const set = <K extends keyof Draft>(reason: PenaltyReason, key: K, value: Draft[K]) =>
    setDrafts((list) => list.map((d) => (d.reason === reason ? { ...d, [key]: value } : d)));

  const save = useMutation({
    mutationFn: () => penaltyRulesApi.update(drafts.map(fromDraft)),
    onSuccess: (saved) => {
      toast('Penalty rules saved');
      qc.setQueryData(['admin-vendor-penalty-rules'], saved);
      void qc.invalidateQueries({ queryKey: ['admin-vendor-penalty-rules'] });
    },
    onError: (err) =>
      setError(err instanceof ApiError && err.errors ? (Object.values(err.errors).flat()[0] ?? err.message) : err instanceof Error ? err.message : 'Save failed'),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const problem = drafts.map(validateDraft).find(Boolean) ?? null;
    setError(problem);
    if (!problem) save.mutate();
  };

  return (
    <form onSubmit={submit} noValidate className="space-y-4">
      {drafts.map((d) => {
        const preview = fromDraft(d);
        return (
          <Card key={d.reason} aria-label={`${REASON_LABELS[d.reason]} rule`} role="group">
            <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
              <div className="min-w-0">
                <h2 className="flex items-center gap-2 text-base font-bold text-neutral-900">
                  {REASON_LABELS[d.reason]}
                  {d.is_enabled ? <Badge tone="danger">Charging</Badge> : <Badge>Off</Badge>}
                </h2>
                <p className="mt-0.5 text-sm text-neutral-500">{REASON_HINTS[d.reason]}</p>
                <p className="mt-1 text-xs text-neutral-400">Vendors see: {describeRule(preview)}</p>
              </div>
              <Switch checked={d.is_enabled} disabled={!canEdit} onChange={(v) => set(d.reason, 'is_enabled', v)} label={d.is_enabled ? 'Enabled' : 'Disabled'} />
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
              <Field label="Charge type" htmlFor={`${d.reason}-type`}>
                <Select
                  id={`${d.reason}-type`}
                  disabled={!canEdit}
                  value={d.charge_type}
                  onChange={(e) => set(d.reason, 'charge_type', e.target.value as PenaltyChargeType)}
                >
                  <option value="fixed">Fixed amount (₹)</option>
                  <option value="percent">Percent of order value</option>
                </Select>
              </Field>
              <Field
                label={d.charge_type === 'percent' ? 'Percent (%)' : 'Amount (₹)'}
                htmlFor={`${d.reason}-amount`}
                hint={d.reason === 'other' ? 'Use 0 to have admins enter the amount each time' : undefined}
              >
                <Input
                  id={`${d.reason}-amount`}
                  type="number"
                  min={0}
                  max={d.charge_type === 'percent' ? 100 : undefined}
                  step="0.01"
                  disabled={!canEdit}
                  value={d.amount}
                  onChange={(e) => set(d.reason, 'amount', e.target.value)}
                />
              </Field>
              {d.charge_type === 'percent' && (
                <>
                  <Field label="Minimum (₹)" htmlFor={`${d.reason}-min`}>
                    <Input id={`${d.reason}-min`} type="number" min={0} step="0.01" disabled={!canEdit} value={d.min_amount} onChange={(e) => set(d.reason, 'min_amount', e.target.value)} />
                  </Field>
                  <Field label="Maximum cap (₹)" htmlFor={`${d.reason}-max`} hint="Blank or 0 = no cap">
                    <Input id={`${d.reason}-max`} type="number" min={0} step="0.01" disabled={!canEdit} value={d.max_amount} onChange={(e) => set(d.reason, 'max_amount', e.target.value)} />
                  </Field>
                </>
              )}
              <Field label="Free per month" htmlFor={`${d.reason}-free`} hint="Grace incidents per vendor each month before charging">
                <Input id={`${d.reason}-free`} type="number" min={0} max={100} step="1" disabled={!canEdit} value={d.free_per_month} onChange={(e) => set(d.reason, 'free_per_month', e.target.value)} />
              </Field>
              <Field label="Applies to" htmlFor={`${d.reason}-applies`}>
                <Select id={`${d.reason}-applies`} disabled={!canEdit} value={d.applies_to} onChange={(e) => set(d.reason, 'applies_to', e.target.value as PenaltyAppliesTo)}>
                  <option value="all">Food and grocery</option>
                  <option value="food">Food only</option>
                  <option value="grocery">Grocery only</option>
                </Select>
              </Field>
            </div>
          </Card>
        );
      })}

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
