import { useState } from 'react';
import type { FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus } from 'lucide-react';
import { partnerPenaltyReasonsApi } from '@/repositories/partner-penalties';
import type { PartnerPenaltyReason, ReasonAppliesTo, ReasonChargeType, ReasonPayload } from '@/repositories/partner-penalties';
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
import { canEditPartnerPenaltyReasons } from '@/components/partner-penalties/partner-penalties-table';

/** Editable copy of a reason: numbers as strings so fields may be blank while typing. */
export type ReasonDraft = {
  label: string;
  applies_to: ReasonAppliesTo;
  charge_type: ReasonChargeType;
  amount: string;
  min_amount: string;
  max_amount: string;
  is_enabled: boolean;
  requires_note: boolean;
  auto_apply: boolean;
};

const APPLIES_LABELS: Record<ReasonAppliesTo, string> = { all: 'Partners and riders', delivery_partner: 'Delivery partners', driver: 'Riders' };

const TRIGGER_HINTS: Record<string, string> = {
  rejected_after_accept: 'Automatic: a rider releases a ride after accepting it.',
  offline_with_active_order: 'The apps do not let a partner go offline with an active job today, so this never fires automatically yet.',
};

const toDraft = (r: PartnerPenaltyReason): ReasonDraft => ({
  label: r.label,
  applies_to: r.applies_to,
  charge_type: r.charge_type,
  amount: String(r.amount ?? 0),
  min_amount: r.min_amount != null ? String(r.min_amount) : '',
  max_amount: r.max_amount != null ? String(r.max_amount) : '',
  is_enabled: r.is_enabled,
  requires_note: r.requires_note,
  auto_apply: r.auto_apply,
});

const emptyDraft: ReasonDraft = { label: '', applies_to: 'all', charge_type: 'fixed', amount: '', min_amount: '', max_amount: '', is_enabled: true, requires_note: false, auto_apply: false };

const numOrNull = (v: string): number | null => (v.trim() === '' ? null : Number(v));

/** Validate a reason draft; returns a message or null. Exported for unit tests. */
export function validateReasonDraft(d: ReasonDraft): string | null {
  if (d.label.trim().length < 3) return 'Name the reason (at least 3 characters).';
  const amount = Number(d.amount);
  if (d.amount.trim() === '' || !Number.isFinite(amount) || amount < 0) return 'Default amount must be 0 or more (0 = admin enters it each time).';
  if (d.charge_type === 'percent' && amount > 100) return 'A percentage cannot be above 100.';
  if (d.charge_type === 'fixed' && amount > 50000) return 'A fixed amount cannot exceed ₹50,000.';
  const min = numOrNull(d.min_amount);
  const max = numOrNull(d.max_amount);
  if (min != null && (!Number.isFinite(min) || min < 0)) return 'Minimum must be 0 or more.';
  if (max != null && (!Number.isFinite(max) || max < 0)) return 'Maximum must be 0 or more.';
  if (min != null && max != null && min > 0 && max > 0 && min > max) return 'The minimum cannot be more than the maximum.';
  return null;
}

const toPayload = (d: ReasonDraft, withAuto: boolean): ReasonPayload => ({
  label: d.label.trim(),
  applies_to: d.applies_to,
  charge_type: d.charge_type,
  amount: Number(d.amount),
  min_amount: d.charge_type === 'percent' ? numOrNull(d.min_amount) : null,
  max_amount: d.charge_type === 'percent' ? numOrNull(d.max_amount) : null,
  is_enabled: d.is_enabled,
  requires_note: d.requires_note,
  ...(withAuto ? { auto_apply: d.auto_apply } : {}),
});

const errorText = (err: unknown) =>
  err instanceof ApiError && err.errors ? (Object.values(err.errors).flat()[0] ?? err.message) : err instanceof Error ? err.message : 'Could not save';

export function PartnerPenaltyReasonsPage() {
  const profile = useAuthStore((s) => s.profile);
  const canEdit = canEditPartnerPenaltyReasons(profile);
  const qc = useQueryClient();
  const [adding, setAdding] = useState(false);
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['admin-partner-penalty-reasons'], queryFn: () => partnerPenaltyReasonsApi.list() });

  const auto = useMutation({
    mutationFn: (enabled: boolean) => partnerPenaltyReasonsApi.setAuto(enabled),
    onSuccess: (next) => {
      qc.setQueryData(['admin-partner-penalty-reasons'], next);
      toast(next.auto_penalties_enabled ? 'Automatic penalties switched on' : 'Automatic penalties switched off');
    },
    onError: (err) => toast(errorText(err), 'error'),
  });

  return (
    <>
      <PageHeader
        title="Partner penalty reasons"
        description="Reasons an admin can pick when penalising a delivery partner or rider, with the default amount. Switch a reason off to stop using it; past penalties keep their reason."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Button asChild variant="outline" size="sm">
              <Link to="/partner-penalties">Partner penalties</Link>
            </Button>
            {canEdit && (
              <Button size="sm" onClick={() => setAdding(true)}>
                <Plus className="h-3.5 w-3.5" /> Add reason
              </Button>
            )}
          </div>
        }
      />

      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <div className="space-y-4">
          <Card>
            <Switch
              checked={data.auto_penalties_enabled}
              disabled={!canEdit || auto.isPending}
              onChange={(next) => auto.mutate(next)}
              ariaLabel="Automatic penalties"
              label={data.auto_penalties_enabled ? 'Automatic penalties are on' : 'Automatic penalties are off'}
            />
            <p className="mt-2 text-xs text-neutral-500">
              When on, reasons marked “Apply automatically” are charged without an admin, only where the app has a reliable signal. Off by default.
            </p>
          </Card>

          {adding && <ReasonCard key="new" draftInit={emptyDraft} canEdit={canEdit} onDone={() => setAdding(false)} />}
          {data.reasons.map((r) => (
            <ReasonCard key={r.id} reason={r} draftInit={toDraft(r)} canEdit={canEdit} />
          ))}
        </div>
      )}
    </>
  );
}

function ReasonCard({ reason, draftInit, canEdit, onDone }: { reason?: PartnerPenaltyReason; draftInit: ReasonDraft; canEdit: boolean; onDone?: () => void }) {
  const qc = useQueryClient();
  const [draft, setDraft] = useState<ReasonDraft>(draftInit);
  const [error, setError] = useState<string | null>(null);
  const set = <K extends keyof ReasonDraft>(key: K, value: ReasonDraft[K]) => setDraft((d) => ({ ...d, [key]: value }));
  const isNew = !reason;
  const name = isNew ? 'New reason' : reason.label;
  const idBase = `reason-${reason?.id ?? 'new'}`;

  const save = useMutation({
    mutationFn: () => (isNew ? partnerPenaltyReasonsApi.create(toPayload(draft, false)) : partnerPenaltyReasonsApi.update(reason.id, toPayload(draft, Boolean(reason.auto_trigger)))),
    onSuccess: () => {
      toast(isNew ? 'Penalty reason added' : 'Penalty reason saved');
      void qc.invalidateQueries({ queryKey: ['admin-partner-penalty-reasons'] });
      onDone?.();
    },
    onError: (err) => setError(errorText(err)),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const problem = validateReasonDraft(draft);
    if (problem) return setError(problem);
    setError(null);
    save.mutate();
  };

  return (
    <Card>
      <form role="group" aria-label={`${name} reason`} onSubmit={submit} noValidate className="space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div className="flex items-center gap-2">
            <p className="font-semibold text-neutral-900">{name}</p>
            {reason && !reason.is_enabled && <Badge tone="slate">Off</Badge>}
            {reason?.auto_trigger && <Badge tone="info">Has automatic trigger</Badge>}
          </div>
          <Switch checked={draft.is_enabled} disabled={!canEdit} onChange={(v) => set('is_enabled', v)} ariaLabel={`${name} enabled`} label={draft.is_enabled ? 'In use' : 'Switched off'} />
        </div>
        {reason?.auto_trigger && <p className="text-xs text-neutral-500">{TRIGGER_HINTS[reason.auto_trigger] ?? reason.auto_trigger}</p>}
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <Field label="Name" htmlFor={`${idBase}-label`} className="sm:col-span-2">
            <Input id={`${idBase}-label`} value={draft.label} disabled={!canEdit} maxLength={120} onChange={(e) => set('label', e.target.value)} />
          </Field>
          <Field label="Applies to" htmlFor={`${idBase}-applies`}>
            <Select id={`${idBase}-applies`} value={draft.applies_to} disabled={!canEdit} onChange={(e) => set('applies_to', e.target.value as ReasonAppliesTo)}>
              {(Object.keys(APPLIES_LABELS) as ReasonAppliesTo[]).map((k) => (
                <option key={k} value={k}>
                  {APPLIES_LABELS[k]}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Charge" htmlFor={`${idBase}-type`}>
            <Select id={`${idBase}-type`} value={draft.charge_type} disabled={!canEdit} onChange={(e) => set('charge_type', e.target.value as ReasonChargeType)}>
              <option value="fixed">Fixed ₹</option>
              <option value="percent">% of job earning</option>
            </Select>
          </Field>
          <Field label={draft.charge_type === 'percent' ? 'Percent (%)' : 'Default amount (₹)'} htmlFor={`${idBase}-amount`} hint="0 = admin enters it each time">
            <Input id={`${idBase}-amount`} type="number" min={0} step="0.01" value={draft.amount} disabled={!canEdit} onChange={(e) => set('amount', e.target.value)} />
          </Field>
          {draft.charge_type === 'percent' && (
            <>
              <Field label="Minimum (₹)" htmlFor={`${idBase}-min`}>
                <Input id={`${idBase}-min`} type="number" min={0} step="0.01" value={draft.min_amount} disabled={!canEdit} onChange={(e) => set('min_amount', e.target.value)} />
              </Field>
              <Field label="Maximum (₹)" htmlFor={`${idBase}-max`}>
                <Input id={`${idBase}-max`} type="number" min={0} step="0.01" value={draft.max_amount} disabled={!canEdit} onChange={(e) => set('max_amount', e.target.value)} />
              </Field>
            </>
          )}
        </div>
        <div className="flex flex-wrap items-center gap-6">
          <Switch checked={draft.requires_note} disabled={!canEdit} onChange={(v) => set('requires_note', v)} ariaLabel={`${name} needs a note`} label="Admin must describe the issue" />
          {reason?.auto_trigger && (
            <Switch checked={draft.auto_apply} disabled={!canEdit} onChange={(v) => set('auto_apply', v)} ariaLabel={`${name} apply automatically`} label="Apply automatically" />
          )}
        </div>
        {error && (
          <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
            {error}
          </p>
        )}
        {canEdit && (
          <div className="flex justify-end gap-2">
            {isNew && (
              <Button type="button" variant="outline" size="sm" onClick={onDone}>
                Cancel
              </Button>
            )}
            <Button type="submit" size="sm" loading={save.isPending}>
              {isNew ? 'Add reason' : 'Save'}
            </Button>
          </div>
        )}
      </form>
    </Card>
  );
}
