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
import { Modal } from '@/components/ui/modal';
import { Plus, Trash2 } from 'lucide-react';
import { useAuthStore } from '@/store/authStore';
import { REASON_HINTS, REASON_LABELS, canEditPenaltyRules, describeRule } from '@/components/penalties/penalty-meta';

/** Editable copy of a rule: numbers as strings so fields can be blank while typing. */
type Draft = {
  id?: number;
  reason: PenaltyReason;
  label: string;
  description: string;
  is_system: boolean;
  is_enabled: boolean;
  charge_type: PenaltyChargeType;
  amount: string;
  min_amount: string;
  max_amount: string;
  free_per_month: string;
  applies_to: PenaltyAppliesTo;
};

const labelOf = (r: VendorPenaltyRule): string =>
  r.label && r.label.length > 0
    ? r.label
    : (REASON_LABELS[r.reason as 'out_of_stock'] ?? r.reason);

const toDraft = (r: VendorPenaltyRule): Draft => ({
  id: r.id,
  reason: r.reason,
  label: labelOf(r),
  description: r.description ?? '',
  is_system: r.is_system ?? false,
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
  const label = d.label || REASON_LABELS[d.reason as 'out_of_stock'] || d.reason;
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
  label: d.label,
  description: d.description || null,
  is_system: d.is_system,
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
  const [addOpen, setAddOpen] = useState(false);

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

  const deleteRule = useMutation({
    mutationFn: (ruleId: number) => penaltyRulesApi.destroy(ruleId),
    onSuccess: (saved) => {
      toast('Penalty rule deleted');
      qc.setQueryData(['admin-vendor-penalty-rules'], saved);
      setDrafts(saved.map(toDraft));
      void qc.invalidateQueries({ queryKey: ['admin-vendor-penalty-rules'] });
    },
    onError: (err) =>
      setError(err instanceof ApiError && err.errors ? (Object.values(err.errors).flat()[0] ?? err.message) : err instanceof Error ? err.message : 'Delete failed'),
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
          <Card key={d.reason} aria-label={`${d.label} rule`} role="group">
            <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
              <div className="min-w-0">
                <h2 className="flex items-center gap-2 text-base font-bold text-neutral-900">
                  {d.label}
                  {d.is_enabled ? <Badge tone="danger">Charging</Badge> : <Badge>Off</Badge>}
                  {!d.is_system && <Badge tone="slate">Custom</Badge>}
                </h2>
                <p className="mt-0.5 text-sm text-neutral-500">{d.description || REASON_HINTS[d.reason as 'out_of_stock'] || 'Custom vendor-side issue.'}</p>
                <p className="mt-1 text-xs text-neutral-400">Vendors see: {describeRule(preview)}</p>
              </div>
              <div className="flex items-center gap-3">
                <Switch checked={d.is_enabled} disabled={!canEdit} onChange={(v) => set(d.reason, 'is_enabled', v)} label={d.is_enabled ? 'Enabled' : 'Disabled'} />
                {!d.is_system && canEdit && d.id != null && (
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => {
                      if (confirm(`Delete rule "${d.label}"? Past penalties keep their reason.`)) {
                        deleteRule.mutate(d.id!);
                      }
                    }}
                    loading={deleteRule.isPending && deleteRule.variables === d.id}
                    aria-label={`Delete ${d.label} rule`}
                  >
                    <Trash2 className="h-4 w-4" />
                  </Button>
                )}
              </div>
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
        <div className="flex flex-wrap items-center justify-between gap-3">
          <Button type="button" variant="outline" onClick={() => setAddOpen(true)}>
            <Plus className="mr-1 h-4 w-4" /> Add new rule
          </Button>
          <Button type="submit" loading={save.isPending}>
            Save rules
          </Button>
        </div>
      ) : (
        <p className="text-sm text-neutral-500">You can view these rules but not change them.</p>
      )}

      <AddRuleModal
        open={addOpen}
        onClose={() => setAddOpen(false)}
        existingReasons={drafts.map((d) => d.reason)}
        onCreated={(all) => {
          setAddOpen(false);
          setDrafts(all.map(toDraft));
          qc.setQueryData(['admin-vendor-penalty-rules'], all);
          void qc.invalidateQueries({ queryKey: ['admin-vendor-penalty-rules'] });
          toast('Penalty rule added');
        }}
      />
    </form>
  );
}

function slugify(label: string): string {
  return label
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 30);
}

function AddRuleModal({
  open,
  onClose,
  existingReasons,
  onCreated,
}: {
  open: boolean;
  onClose: () => void;
  existingReasons: string[];
  onCreated: (rules: VendorPenaltyRule[]) => void;
}) {
  const [label, setLabel] = useState('');
  const [reason, setReason] = useState('');
  const [reasonTouched, setReasonTouched] = useState(false);
  const [description, setDescription] = useState('');
  const [chargeType, setChargeType] = useState<PenaltyChargeType>('fixed');
  const [amount, setAmount] = useState('50');
  const [minAmount, setMinAmount] = useState('');
  const [maxAmount, setMaxAmount] = useState('');
  const [freePerMonth, setFreePerMonth] = useState('0');
  const [appliesTo, setAppliesTo] = useState<PenaltyAppliesTo>('all');
  const [err, setErr] = useState<string | null>(null);

  const autoReason = reasonTouched ? reason : slugify(label);

  const create = useMutation({
    mutationFn: () =>
      penaltyRulesApi.create({
        reason: autoReason,
        label,
        description: description || null,
        is_enabled: true,
        charge_type: chargeType,
        amount: Number(amount),
        min_amount: chargeType === 'percent' && minAmount ? Number(minAmount) : null,
        max_amount: chargeType === 'percent' && maxAmount ? Number(maxAmount) : null,
        free_per_month: Number(freePerMonth || 0),
        applies_to: appliesTo,
      }),
    onSuccess: (rules) => {
      // Reset + hand the updated list up.
      setLabel('');
      setReason('');
      setReasonTouched(false);
      setDescription('');
      setChargeType('fixed');
      setAmount('50');
      setMinAmount('');
      setMaxAmount('');
      setFreePerMonth('0');
      setAppliesTo('all');
      setErr(null);
      onCreated(rules);
    },
    onError: (e) =>
      setErr(e instanceof ApiError && e.errors ? (Object.values(e.errors).flat()[0] ?? e.message) : e instanceof Error ? e.message : 'Create failed'),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const slug = autoReason;
    if (!label.trim()) return setErr('Give the rule a name.');
    if (!slug || slug.length < 2) return setErr('Reason slug must have at least two characters (letters, numbers, underscores).');
    if (!/^[a-z0-9_]+$/.test(slug)) return setErr('Reason slug can only contain lowercase letters, numbers and underscores.');
    if (existingReasons.includes(slug)) return setErr(`A rule with reason "${slug}" already exists.`);
    const a = Number(amount);
    if (!Number.isFinite(a) || a < 0) return setErr('Amount must be 0 or more.');
    if (chargeType === 'percent' && a > 100) return setErr('A percentage cannot be above 100.');
    if (chargeType === 'fixed' && a > 50000) return setErr('A fixed charge cannot exceed ₹50,000.');
    setErr(null);
    create.mutate();
  };

  return (
    <Modal open={open} onOpenChange={(v) => { if (!v) onClose(); }} title="Add new penalty rule">
      <form onSubmit={submit} noValidate className="space-y-3">
        <Field label="Rule name" htmlFor="new-rule-label" hint="Shown to vendors on their statement, e.g. “Late pickup”">
          <Input id="new-rule-label" value={label} onChange={(e) => setLabel(e.target.value)} placeholder="Late pickup" autoFocus />
        </Field>
        <Field label="Reason slug" htmlFor="new-rule-reason" hint="Unique code, lowercase + underscores. Auto-filled from the name.">
          <Input
            id="new-rule-reason"
            value={autoReason}
            onChange={(e) => {
              setReason(e.target.value);
              setReasonTouched(true);
            }}
            placeholder="late_pickup"
          />
        </Field>
        <Field label="Description (optional)" htmlFor="new-rule-desc">
          <Input id="new-rule-desc" value={description} onChange={(e) => setDescription(e.target.value)} placeholder="When to apply this rule" />
        </Field>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field label="Charge type" htmlFor="new-rule-type">
            <Select id="new-rule-type" value={chargeType} onChange={(e) => setChargeType(e.target.value as PenaltyChargeType)}>
              <option value="fixed">Fixed amount (₹)</option>
              <option value="percent">Percent of order value</option>
            </Select>
          </Field>
          <Field label={chargeType === 'percent' ? 'Percent (%)' : 'Amount (₹)'} htmlFor="new-rule-amount">
            <Input id="new-rule-amount" type="number" min={0} step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} />
          </Field>
          {chargeType === 'percent' && (
            <>
              <Field label="Minimum (₹)" htmlFor="new-rule-min">
                <Input id="new-rule-min" type="number" min={0} step="0.01" value={minAmount} onChange={(e) => setMinAmount(e.target.value)} />
              </Field>
              <Field label="Maximum cap (₹)" htmlFor="new-rule-max" hint="Blank or 0 = no cap">
                <Input id="new-rule-max" type="number" min={0} step="0.01" value={maxAmount} onChange={(e) => setMaxAmount(e.target.value)} />
              </Field>
            </>
          )}
          <Field label="Free per month" htmlFor="new-rule-free" hint="Grace incidents per vendor each month">
            <Input id="new-rule-free" type="number" min={0} max={100} value={freePerMonth} onChange={(e) => setFreePerMonth(e.target.value)} />
          </Field>
          <Field label="Applies to" htmlFor="new-rule-applies">
            <Select id="new-rule-applies" value={appliesTo} onChange={(e) => setAppliesTo(e.target.value as PenaltyAppliesTo)}>
              <option value="all">Food and grocery</option>
              <option value="food">Food only</option>
              <option value="grocery">Grocery only</option>
            </Select>
          </Field>
        </div>
        {err && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{err}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          <Button type="submit" loading={create.isPending}>Create rule</Button>
        </div>
      </form>
    </Modal>
  );
}
