import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle } from 'lucide-react';
import { penaltiesApi, penaltyRulesApi, PENALTY_REASONS } from '@/repositories/penalties';
import type { PenaltyReason } from '@/repositories/penalties';
import { ordersApi } from '@/repositories/admin';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { REASON_HINTS, REASON_LABELS, describeRule, ruleAmount } from './penalty-meta';

export interface PenaltyVendorRef {
  id: number;
  business_name: string;
  vendor_type?: string | null;
}

export interface PenaltyOrderRef {
  id: number;
  order_number: string;
  /** Order value used to estimate percent-based charges. */
  value?: number | null;
}

interface AddPenaltyModalProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  vendor: PenaltyVendorRef | null;
  /** When set the penalty is tied to this order and the order picker is hidden. */
  order?: PenaltyOrderRef | null;
  onCreated?: () => void;
  /** With no `vendor`, the admin picks one of these in the dialog. */
  vendorOptions?: PenaltyVendorRef[];
}

/** Upper bound for a single manual charge; protects against a mistyped extra zero. */
export const MAX_MANUAL_PENALTY = 50000;

function errorText(err: unknown): string {
  if (err instanceof ApiError && err.errors) return Object.values(err.errors).flat()[0] ?? err.message;
  return err instanceof Error ? err.message : 'Could not add the penalty';
}

export function AddPenaltyModal({ open, onOpenChange, vendor, order, onCreated, vendorOptions }: AddPenaltyModalProps) {
  const [pickedId, setPickedId] = useState('');
  const picked = vendor ?? vendorOptions?.find((v) => String(v.id) === pickedId) ?? null;
  const close = (next: boolean) => {
    if (!next) setPickedId('');
    onOpenChange(next);
  };

  return (
    <Modal
      open={open}
      onOpenChange={close}
      title="Add penalty"
      description={picked ? `Charge ${picked.business_name}${order ? ` for ${order.order_number}` : ''}` : 'Pick the vendor to charge'}
    >
      {!vendor && vendorOptions && (
        <Field label="Vendor" htmlFor="penalty-vendor">
          <Select id="penalty-vendor" value={pickedId} onChange={(e) => setPickedId(e.target.value)}>
            <option value="">Select a vendor</option>
            {vendorOptions.map((v) => (
              <option key={v.id} value={v.id}>
                {v.business_name}
              </option>
            ))}
          </Select>
        </Field>
      )}
      {picked && <AddPenaltyForm key={picked.id} vendor={picked} order={order ?? null} onClose={() => close(false)} onCreated={onCreated} />}
    </Modal>
  );
}

function AddPenaltyForm({
  vendor,
  order,
  onClose,
  onCreated,
}: {
  vendor: PenaltyVendorRef;
  order: PenaltyOrderRef | null;
  onClose: () => void;
  onCreated?: () => void;
}) {
  const qc = useQueryClient();
  const [reason, setReason] = useState<PenaltyReason>('out_of_stock');
  const [orderId, setOrderId] = useState(order ? String(order.id) : '');
  const [amountInput, setAmountInput] = useState('');
  const [amountTouched, setAmountTouched] = useState(false);
  const [description, setDescription] = useState('');
  const [error, setError] = useState<string | null>(null);

  const rules = useQuery({ queryKey: ['admin-vendor-penalty-rules'], queryFn: () => penaltyRulesApi.list(), staleTime: 60_000 });

  const vendorOrders = useQuery({
    queryKey: ['admin-penalty-vendor-orders', vendor.id],
    queryFn: () => ordersApi.list({ vendor_id: vendor.id, per_page: 50 }),
    enabled: !order,
  });

  const pickedOrder =
    order ??
    (orderId
      ? (() => {
          const o = vendorOrders.data?.data.find((row) => String(row.id) === orderId);
          return o ? { id: o.id, order_number: o.order_number, value: Number(o.subtotal ?? o.total_amount) || null } : null;
        })()
      : null);

  const rule = rules.data?.find((r) => r.reason === reason);
  const suggested = ruleAmount(rule, pickedOrder?.value ?? null);
  // Follow the rule until the admin types their own amount.
  const amount = amountTouched ? amountInput : suggested != null ? String(suggested) : '';

  const vendorService = vendor.vendor_type === 'grocery' ? 'grocery' : vendor.vendor_type === 'restaurant' ? 'food' : null;
  const outsideScope = rule && vendorService && rule.applies_to !== 'all' && rule.applies_to !== vendorService;

  const create = useMutation({
    mutationFn: () =>
      penaltiesApi.create(vendor.id, {
        reason,
        amount: Number(amount),
        description: description.trim(),
        order_id: pickedOrder?.id ?? (orderId ? Number(orderId) : null),
      }),
    onSuccess: () => {
      toast(`Penalty of ${formatCurrency(amount)} added to ${vendor.business_name}`);
      void qc.invalidateQueries({ queryKey: ['admin-vendor-penalties'] });
      void qc.invalidateQueries({ queryKey: ['admin-reports'] });
      onCreated?.();
      onClose();
    },
    onError: (err) => setError(errorText(err)),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const value = Number(amount);
    if (amount.trim() === '' || !Number.isFinite(value) || value <= 0) {
      setError('Enter a penalty amount greater than ₹0.');
      return;
    }
    if (value > MAX_MANUAL_PENALTY) {
      setError(`A single penalty cannot exceed ${formatCurrency(MAX_MANUAL_PENALTY)}.`);
      return;
    }
    if (!/^\d+(\.\d{1,2})?$/.test(amount.trim())) {
      setError('Use at most two decimal places.');
      return;
    }
    if (description.trim().length < 3) {
      setError('Describe what happened (at least 3 characters). The vendor sees this.');
      return;
    }
    setError(null);
    create.mutate();
  };

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <Field label="Reason" required htmlFor="penalty-reason" hint={REASON_HINTS[reason]}>
        <Select
          id="penalty-reason"
          value={reason}
          onChange={(e) => {
            setReason(e.target.value as PenaltyReason);
            setAmountTouched(false);
          }}
        >
          {PENALTY_REASONS.map((r) => (
            <option key={r} value={r}>
              {REASON_LABELS[r]}
            </option>
          ))}
        </Select>
      </Field>

      {!order && (
        <Field label="Order (optional)" htmlFor="penalty-order" hint="Link the order this penalty is for. Only one penalty is allowed per order.">
          <Select
            id="penalty-order"
            value={orderId}
            onChange={(e) => {
              setOrderId(e.target.value);
              setAmountTouched(false);
            }}
          >
            <option value="">No specific order</option>
            {(vendorOrders.data?.data ?? []).map((o) => (
              <option key={o.id} value={o.id}>
                {o.order_number} · {o.status} · {formatCurrency(o.total_amount)}
              </option>
            ))}
          </Select>
        </Field>
      )}

      <Field
        label="Amount (₹)"
        required
        htmlFor="penalty-amount"
        hint={rule ? `Policy: ${describeRule(rule)}` : rules.isLoading ? 'Loading policy…' : undefined}
      >
        <Input
          id="penalty-amount"
          type="number"
          inputMode="decimal"
          min={0}
          max={MAX_MANUAL_PENALTY}
          step="0.01"
          value={amount}
          onChange={(e) => {
            setAmountTouched(true);
            setAmountInput(e.target.value);
          }}
          placeholder={reason === 'other' ? 'Enter amount' : undefined}
        />
      </Field>

      {(rule && !rule.is_enabled) || outsideScope ? (
        <p className="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
          <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
          {outsideScope
            ? `This rule applies to ${rule?.applies_to} vendors only. A manual charge is still allowed.`
            : 'Automatic charges for this reason are switched off. A manual charge is still allowed.'}
        </p>
      ) : null}

      <Field label="Description" required htmlFor="penalty-description" hint="Shown to the vendor with the charge and kept in the audit log.">
        <Textarea
          id="penalty-description"
          rows={3}
          maxLength={500}
          value={description}
          onChange={(e) => setDescription(e.target.value)}
          placeholder="e.g. Rejected order saying paneer tikka was out of stock"
        />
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
        <Button type="submit" variant="danger" loading={create.isPending}>
          Add penalty
        </Button>
      </div>
    </form>
  );
}
