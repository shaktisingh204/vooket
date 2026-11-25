import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { partnerPenaltiesApi, partnerPenaltyReasonsApi, reasonAmount, PARTY_LABELS } from '@/repositories/partner-penalties';
import type { PartnerPenalty, PartyType } from '@/repositories/partner-penalties';
import { ordersApi } from '@/repositories/admin';
import { ridesAdminApi } from '@/repositories/ops';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatCurrency } from '@/lib/utils';

export interface PenaltyPartyRef {
  type: PartyType;
  id: number;
  name: string;
}

/** Upper bound for one manual charge; guards against a mistyped extra zero. */
export const MAX_PARTNER_PENALTY = 50000;

function errorText(err: unknown, fallback: string): string {
  if (err instanceof ApiError && err.errors) return Object.values(err.errors).flat()[0] ?? err.message;
  return err instanceof Error ? err.message : fallback;
}

const invalidate = (qc: ReturnType<typeof useQueryClient>) => void qc.invalidateQueries({ queryKey: ['admin-partner-penalties'] });

interface ApplyProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Fixed partner (detail page); otherwise the admin picks from `options`. */
  party: PenaltyPartyRef | null;
  options?: PenaltyPartyRef[];
  onApplied?: () => void;
}

export function ApplyPartnerPenaltyModal({ open, onOpenChange, party, options, onApplied }: ApplyProps) {
  const [pickedId, setPickedId] = useState('');
  const picked = party ?? options?.find((o) => String(o.id) === pickedId) ?? null;
  const close = (next: boolean) => {
    if (!next) setPickedId('');
    onOpenChange(next);
  };

  return (
    <Modal open={open} onOpenChange={close} title="Apply penalty" description={picked ? `${PARTY_LABELS[picked.type]}: ${picked.name}` : 'Pick the partner to penalise'}>
      {!party && options && (
        <Field label="Partner" htmlFor="pp-party">
          <Select id="pp-party" value={pickedId} onChange={(e) => setPickedId(e.target.value)}>
            <option value="">Select a partner</option>
            {options.map((o) => (
              <option key={o.id} value={o.id}>
                {o.name}
              </option>
            ))}
          </Select>
        </Field>
      )}
      {picked && <ApplyForm key={`${picked.type}-${picked.id}`} party={picked} onClose={() => close(false)} onApplied={onApplied} />}
    </Modal>
  );
}

function ApplyForm({ party, onClose, onApplied }: { party: PenaltyPartyRef; onClose: () => void; onApplied?: () => void }) {
  const qc = useQueryClient();
  const [reasonId, setReasonId] = useState('');
  const [jobId, setJobId] = useState('');
  const [amountInput, setAmountInput] = useState('');
  const [amountTouched, setAmountTouched] = useState(false);
  const [note, setNote] = useState('');
  const [error, setError] = useState<string | null>(null);
  const isDriver = party.type === 'driver';

  const reasons = useQuery({ queryKey: ['admin-partner-penalty-reasons'], queryFn: () => partnerPenaltyReasonsApi.list(), staleTime: 60_000 });
  const usable = (reasons.data?.reasons ?? []).filter((r) => r.is_enabled && (r.applies_to === 'all' || r.applies_to === party.type));
  const reason = usable.find((r) => String(r.id) === reasonId);

  const orders = useQuery({
    queryKey: ['admin-partner-penalty-orders', party.id],
    queryFn: () => ordersApi.list({ delivery_partner_id: party.id, per_page: 30 }),
    enabled: !isDriver,
  });
  const rides = useQuery({
    queryKey: ['admin-partner-penalty-rides', party.id],
    queryFn: () => ridesAdminApi.list({ driver_id: party.id, per_page: 30 }),
    enabled: isDriver,
  });
  const jobs = isDriver
    ? (rides.data?.data ?? []).map((r) => ({ id: r.id, label: `${r.ride_number} · ${r.status}` }))
    : (orders.data?.data ?? []).map((o) => ({ id: o.id, label: `${o.order_number} · ${o.status} · ${formatCurrency(o.total_amount)}` }));

  const suggested = reasonAmount(reason);
  const amount = amountTouched ? amountInput : suggested != null ? String(suggested) : '';
  const percentNeedsJob = reason?.charge_type === 'percent' && !jobId;

  const apply = useMutation({
    mutationFn: () =>
      partnerPenaltiesApi.apply(party.type, party.id, {
        reason_id: Number(reasonId),
        // A percent reason with a linked job is measured by the server on the job earning.
        amount: amount.trim() === '' ? null : Number(amount),
        description: note.trim(),
        order_id: !isDriver && jobId ? Number(jobId) : null,
        ride_id: isDriver && jobId ? Number(jobId) : null,
      }),
    onSuccess: (penalty) => {
      toast(`Penalty of ${formatCurrency(penalty.amount)} applied to ${party.name}`);
      invalidate(qc);
      onApplied?.();
      onClose();
    },
    onError: (err) => setError(errorText(err, 'Could not apply the penalty')),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!reason) return setError('Choose a reason.');
    const value = Number(amount);
    if (amount.trim() !== '' && (!Number.isFinite(value) || value <= 0)) return setError('Enter a penalty amount greater than ₹0.');
    if (amount.trim() !== '' && value > MAX_PARTNER_PENALTY) return setError(`A single penalty cannot exceed ${formatCurrency(MAX_PARTNER_PENALTY)}.`);
    if (amount.trim() === '' && !(reason.charge_type === 'percent' && jobId)) return setError('Enter the penalty amount.');
    if (reason.requires_note && note.trim().length < 3) return setError('Describe the issue (at least 3 characters). The partner sees this.');
    setError(null);
    apply.mutate();
  };

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <Field label="Reason" required htmlFor="pp-reason" hint={reason?.text}>
        <Select
          id="pp-reason"
          value={reasonId}
          onChange={(e) => {
            setReasonId(e.target.value);
            setAmountTouched(false);
          }}
        >
          <option value="">{reasons.isLoading ? 'Loading reasons…' : 'Select a reason'}</option>
          {usable.map((r) => (
            <option key={r.id} value={r.id}>
              {r.label}
            </option>
          ))}
        </Select>
      </Field>

      <Field label={isDriver ? 'Ride (optional)' : 'Order (optional)'} htmlFor="pp-job" hint="Link the job this penalty is for. The partner sees it.">
        <Select id="pp-job" value={jobId} onChange={(e) => setJobId(e.target.value)}>
          <option value="">{isDriver ? 'No specific ride' : 'No specific order'}</option>
          {jobs.map((j) => (
            <option key={j.id} value={j.id}>
              {j.label}
            </option>
          ))}
        </Select>
      </Field>

      <Field
        label="Amount (₹)"
        htmlFor="pp-amount"
        required={!percentNeedsJob && reason?.charge_type !== 'percent'}
        hint={reason?.charge_type === 'percent' ? 'Leave blank to charge the reason’s % of the job earning.' : undefined}
      >
        <Input
          id="pp-amount"
          type="number"
          inputMode="decimal"
          min={0}
          max={MAX_PARTNER_PENALTY}
          step="0.01"
          value={amount}
          onChange={(e) => {
            setAmountTouched(true);
            setAmountInput(e.target.value);
          }}
          placeholder="Enter amount"
        />
      </Field>

      <Field label="Note" required={Boolean(reason?.requires_note)} htmlFor="pp-note" hint="Shown to the partner with the penalty and kept in the audit log.">
        <Textarea id="pp-note" rows={3} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} placeholder="e.g. Customer reported the food bag was open" />
      </Field>

      {error && (
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {error}
        </p>
      )}

      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button type="submit" variant="danger" loading={apply.isPending}>
          Apply penalty
        </Button>
      </div>
    </form>
  );
}

export function WaivePartnerPenaltyModal({ penalty, onClose }: { penalty: PartnerPenalty | null; onClose: () => void }) {
  return (
    <Modal
      open={penalty !== null}
      onOpenChange={(open) => !open && onClose()}
      title="Waive penalty"
      description={penalty ? `${penalty.reason_label} · ${formatCurrency(penalty.amount)} · ${penalty.party_name ?? PARTY_LABELS[penalty.party_type]}` : undefined}
    >
      {penalty && <WaiveForm penalty={penalty} onClose={onClose} />}
    </Modal>
  );
}

function WaiveForm({ penalty, onClose }: { penalty: PartnerPenalty; onClose: () => void }) {
  const qc = useQueryClient();
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);

  const waive = useMutation({
    mutationFn: () => partnerPenaltiesApi.waive(penalty.id, reason.trim()),
    onSuccess: () => {
      toast('Penalty waived. Anything already deducted is credited back.');
      invalidate(qc);
      onClose();
    },
    onError: (err) => setError(errorText(err, 'Could not waive the penalty')),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (reason.trim().length < 3) return setError('Enter a reason for the waiver (at least 3 characters).');
    setError(null);
    waive.mutate();
  };

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <p className="rounded-lg bg-ink-50 px-3 py-2 text-xs text-neutral-600">
        {penalty.recovered_amount > 0
          ? `${formatCurrency(penalty.recovered_amount)} was already deducted from the wallet and will be credited back.`
          : 'Nothing has been deducted yet, so it simply stops being collected.'}
      </p>
      <Field label="Waiver reason" required htmlFor="pp-waive-reason" hint="Recorded in the audit log and shown to the partner.">
        <Textarea id="pp-waive-reason" rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="e.g. Restaurant delayed the order" autoFocus />
      </Field>
      {error && (
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {error}
        </p>
      )}
      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button type="submit" variant="success" loading={waive.isPending}>
          Waive penalty
        </Button>
      </div>
    </form>
  );
}
