import { useEffect, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Copy, Plus, Trash2 } from 'lucide-react';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { Switch } from '@/components/ui/controls';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { customersApi, type CustomerLevel, type CustomerLevelTier } from '@/repositories/customers';

export const MIN_REASON_LENGTH = 5;

function errorMessage(err: unknown): string {
  return err instanceof Error ? err.message : 'Action failed';
}

/** Invalidate everything that shows this customer. */
function useCustomerRefresh(customerId: number) {
  const qc = useQueryClient();
  return () => {
    void qc.invalidateQueries({ queryKey: ['admin-user', customerId] });
    void qc.invalidateQueries({ queryKey: ['admin-users'] });
    void qc.invalidateQueries({ queryKey: ['admin-customer-history', customerId] });
  };
}

/** Reason textarea shared by every customer change (mandatory unless `optional`). */
function ReasonField({ value, onChange, optional, hint }: { value: string; onChange: (v: string) => void; optional?: boolean; hint?: ReactNode }) {
  return (
    <Field label="Reason" required={!optional} hint={hint ?? 'Saved in the customer account history with your name and the time.'}>
      <Textarea rows={3} maxLength={500} value={value} onChange={(e) => onChange(e.target.value)} placeholder="Why is this change being made?" />
    </Field>
  );
}

function reasonOk(reason: string): boolean {
  return reason.trim().length >= MIN_REASON_LENGTH;
}

interface ModalBaseProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  customerId: number;
}

export function PaymentPermissionsModal({
  open,
  onOpenChange,
  customerId,
  codEnabled,
  onlineEnabled,
}: ModalBaseProps & { codEnabled: boolean; onlineEnabled: boolean }) {
  const refresh = useCustomerRefresh(customerId);
  const [cod, setCod] = useState(codEnabled);
  const [online, setOnline] = useState(onlineEnabled);
  const [reason, setReason] = useState('');

  useEffect(() => {
    if (open) {
      setCod(codEnabled);
      setOnline(onlineEnabled);
      setReason('');
    }
  }, [open, codEnabled, onlineEnabled]);

  const changed = cod !== codEnabled || online !== onlineEnabled;
  const mutation = useMutation({
    mutationFn: () =>
      customersApi.setPaymentPermissions(customerId, {
        ...(cod !== codEnabled ? { cod_enabled: cod } : {}),
        ...(online !== onlineEnabled ? { online_enabled: online } : {}),
        reason: reason.trim(),
      }),
    onSuccess: () => {
      toast('Payment permissions updated');
      refresh();
      onOpenChange(false);
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (changed && reasonOk(reason)) mutation.mutate();
  };

  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Payment permissions" description="Choose which payment methods this customer may use.">
      <form onSubmit={submit} className="space-y-4">
        <div className="space-y-3 rounded-xl border border-ink-100 p-4">
          <Switch label="Cash on delivery (COD) and cash rides" checked={cod} onChange={setCod} />
          <Switch label="Online payment" checked={online} onChange={setOnline} />
        </div>
        <ReasonField value={reason} onChange={setReason} />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={mutation.isPending} disabled={!changed || !reasonOk(reason) || mutation.isPending}>
            Save
          </Button>
        </div>
      </form>
    </Modal>
  );
}

export function LevelOverrideModal({
  open,
  onOpenChange,
  customerId,
  level,
  options,
}: ModalBaseProps & { level?: CustomerLevel | null; options?: { slug: string; name: string }[] }) {
  const refresh = useCustomerRefresh(customerId);
  const current = level?.is_override ? (level.slug ?? '') : '';
  const [slug, setSlug] = useState(current);
  const [reason, setReason] = useState('');
  // The detail payload carries the choices; the settings endpoint (needs
  // settings.view) is only a fallback.
  const tiers = useQuery({ queryKey: ['admin-customer-level-tiers'], queryFn: customersApi.levelTiers, enabled: open && !options });
  const choices = options ?? tiers.data ?? [];

  useEffect(() => {
    if (open) {
      setSlug(current);
      setReason('');
    }
  }, [open, current]);

  const mutation = useMutation({
    mutationFn: () => customersApi.setLevel(customerId, slug === '' ? null : slug, reason.trim()),
    onSuccess: () => {
      toast('Customer level updated');
      refresh();
      onOpenChange(false);
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Customer level" description={`Computed from activity: ${level?.computed_name ?? 'Unranked'}`}>
      <form
        onSubmit={(e) => {
          e.preventDefault();
          if (slug !== current && reasonOk(reason)) mutation.mutate();
        }}
        className="space-y-4"
      >
        <Field label="Level">
          <Select value={slug} onChange={(e) => setSlug(e.target.value)} aria-label="Level">
            <option value="">Automatic (computed from activity)</option>
            {choices.map((tier) => (
              <option key={tier.slug} value={tier.slug}>{tier.name}</option>
            ))}
          </Select>
        </Field>
        <ReasonField value={reason} onChange={setReason} />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={mutation.isPending} disabled={slug === current || !reasonOk(reason) || mutation.isPending}>
            Save
          </Button>
        </div>
      </form>
    </Modal>
  );
}

export function EditNameModal({ open, onOpenChange, customerId, name }: ModalBaseProps & { name: string }) {
  const refresh = useCustomerRefresh(customerId);
  const [value, setValue] = useState(name);
  const [reason, setReason] = useState('');

  useEffect(() => {
    if (open) {
      setValue(name);
      setReason('');
    }
  }, [open, name]);

  const valid = value.trim() !== '' && value.trim() !== name && reasonOk(reason);
  const mutation = useMutation({
    mutationFn: () => customersApi.updateProfile(customerId, { name: value.trim(), reason: reason.trim() }),
    onSuccess: () => {
      toast('Customer name updated');
      refresh();
      onOpenChange(false);
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Edit customer name" description="Email and mobile change only through the customer's own verified sign-in.">
      <form onSubmit={(e) => { e.preventDefault(); if (valid) mutation.mutate(); }} className="space-y-4">
        <Field label="Customer name" required>
          <Input value={value} maxLength={255} onChange={(e) => setValue(e.target.value)} />
        </Field>
        <ReasonField value={reason} onChange={setReason} />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={mutation.isPending} disabled={!valid || mutation.isPending}>Save</Button>
        </div>
      </form>
    </Modal>
  );
}

export function WalletAdjustModal({ open, onOpenChange, customerId }: ModalBaseProps) {
  const refresh = useCustomerRefresh(customerId);
  const [amount, setAmount] = useState('');
  const [type, setType] = useState<'credit' | 'debit'>('credit');
  const [reason, setReason] = useState('');
  // One key per opened form so a double submit never books twice.
  const [idempotencyKey, setIdempotencyKey] = useState('');

  useEffect(() => {
    if (open) {
      setAmount('');
      setType('credit');
      setReason('');
      setIdempotencyKey(`adm-${customerId}-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`);
    }
  }, [open, customerId]);

  const numeric = Number(amount);
  const valid = Number.isFinite(numeric) && numeric > 0 && reasonOk(reason);
  const mutation = useMutation({
    mutationFn: () =>
      customersApi.adjustWallet(customerId, { amount: Math.round(numeric * 100) / 100, type, note: reason.trim().slice(0, 255), idempotency_key: idempotencyKey }),
    onSuccess: () => {
      toast('Wallet adjusted');
      refresh();
      onOpenChange(false);
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Adjust wallet" description="Credit or debit the customer's wallet.">
      <form onSubmit={(e) => { e.preventDefault(); if (valid) mutation.mutate(); }} className="space-y-4">
        <div className="grid grid-cols-2 gap-3">
          <Field label="Type">
            <Select value={type} onChange={(e) => setType(e.target.value as 'credit' | 'debit')} aria-label="Type">
              <option value="credit">Credit</option>
              <option value="debit">Debit</option>
            </Select>
          </Field>
          <Field label="Amount (₹)" required>
            <Input type="number" inputMode="decimal" min="0.01" step="0.01" value={amount} onChange={(e) => setAmount(e.target.value)} />
          </Field>
        </div>
        <ReasonField value={reason} onChange={setReason} />
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" loading={mutation.isPending} disabled={!valid || mutation.isPending}>Adjust</Button>
        </div>
      </form>
    </Modal>
  );
}

export function TemporaryPasswordModal({ open, onOpenChange, customerId }: ModalBaseProps) {
  const refresh = useCustomerRefresh(customerId);
  const [reason, setReason] = useState('');
  const [password, setPassword] = useState<string | null>(null);

  useEffect(() => {
    if (open) {
      setReason('');
      setPassword(null);
    }
  }, [open]);

  const mutation = useMutation({
    mutationFn: () => customersApi.setTemporaryPassword(customerId, reason.trim()),
    onSuccess: (data) => {
      setPassword(data?.temporary_password ?? null);
      refresh();
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  return (
    <Modal
      open={open}
      onOpenChange={(next) => {
        // Forget the password as soon as the dialog closes.
        if (!next) setPassword(null);
        onOpenChange(next);
      }}
      title="Set temporary password"
      description="A new password is generated and the customer is signed out of every device."
    >
      {password ? (
        <div className="space-y-4">
          <p className="text-sm text-neutral-700">Share this password with the customer through a verified channel. It is shown only once.</p>
          <div className="flex items-center gap-2 rounded-xl border border-ink-200 bg-ink-50 px-4 py-3">
            <code className="flex-1 select-all break-all font-mono text-base font-semibold text-neutral-900" data-testid="temporary-password">{password}</code>
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => {
                void navigator.clipboard?.writeText(password).then(() => toast('Copied'));
              }}
            >
              <Copy className="h-3.5 w-3.5" /> Copy
            </Button>
          </div>
          <div className="flex justify-end">
            <Button type="button" onClick={() => { setPassword(null); onOpenChange(false); }}>Done</Button>
          </div>
        </div>
      ) : (
        <form onSubmit={(e) => { e.preventDefault(); if (reasonOk(reason)) mutation.mutate(); }} className="space-y-4">
          <ReasonField value={reason} onChange={setReason} />
          <div className="flex justify-end gap-2">
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
            <Button type="submit" variant="danger" loading={mutation.isPending} disabled={!reasonOk(reason) || mutation.isPending}>
              Generate password
            </Button>
          </div>
        </form>
      )}
    </Modal>
  );
}

/** Validation for the tier editor; mirrors the backend rules. Returns an error or null. */
export function validateTiers(tiers: CustomerLevelTier[]): string | null {
  if (tiers.length === 0) return 'Add at least one level.';
  if (tiers.length > 10) return 'At most 10 levels.';
  const slugs = new Set<string>();
  for (let i = 0; i < tiers.length; i++) {
    const tier = tiers[i];
    if (!/^[a-z0-9_]+$/.test(tier.slug)) return `Level ${i + 1}: the key may use lowercase letters, digits and _ only.`;
    if (slugs.has(tier.slug)) return `Level ${i + 1}: the key "${tier.slug}" is used twice.`;
    slugs.add(tier.slug);
    if (tier.name.trim() === '') return `Level ${i + 1}: enter a name.`;
    const completed = Number(tier.min_completed);
    const spend = Number(tier.min_spend);
    if (!Number.isInteger(completed) || completed < 0) return `${tier.name}: completed orders/rides must be a whole number of 0 or more.`;
    if (!Number.isFinite(spend) || spend < 0) return `${tier.name}: spend must be 0 or more.`;
    if (i > 0) {
      const prev = tiers[i - 1];
      if (completed < Number(prev.min_completed) || spend < Number(prev.min_spend)) {
        return `${tier.name} must need at least as much as ${prev.name}.`;
      }
    }
  }
  return null;
}

export function LevelTiersModal({ open, onOpenChange, canEdit }: { open: boolean; onOpenChange: (open: boolean) => void; canEdit: boolean }) {
  const qc = useQueryClient();
  const { data, isLoading, isError, refetch } = useQuery({ queryKey: ['admin-customer-level-tiers'], queryFn: customersApi.levelTiers, enabled: open });
  const [draft, setDraft] = useState<CustomerLevelTier[]>([]);

  useEffect(() => {
    if (open && data) {
      setDraft(data.map((t) => ({ slug: t.slug, name: t.name, min_completed: Number(t.min_completed), min_spend: Number(t.min_spend) })));
    }
  }, [open, data]);

  const error = validateTiers(draft);
  const mutation = useMutation({
    mutationFn: () => customersApi.saveLevelTiers(draft),
    onSuccess: () => {
      toast('Customer levels saved');
      void qc.invalidateQueries({ queryKey: ['admin-customer-level-tiers'] });
      void qc.invalidateQueries({ queryKey: ['admin-users'] });
      void qc.invalidateQueries({ queryKey: ['admin-user'] });
      onOpenChange(false);
    },
    onError: (err) => toast(errorMessage(err), 'error'),
  });

  const update = (index: number, patch: Partial<CustomerLevelTier>) =>
    setDraft((rows) => rows.map((row, i) => (i === index ? { ...row, ...patch } : row)));

  return (
    <Modal
      open={open}
      onOpenChange={onOpenChange}
      wide
      title="Customer levels"
      description="A customer reaches a level when both their completed orders + rides and their total spend meet its thresholds. List levels from lowest to highest."
    >
      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <form onSubmit={(e) => { e.preventDefault(); if (!error && canEdit) mutation.mutate(); }} className="space-y-3">
          <div className="hidden grid-cols-[1fr_1fr_1fr_1fr_auto] gap-2 px-1 text-xs font-medium text-neutral-400 sm:grid">
            <span>Name</span>
            <span>Key</span>
            <span>Min. completed</span>
            <span>Min. spend (₹)</span>
            <span className="w-8" />
          </div>
          {draft.map((tier, index) => (
            <div key={index} className="grid grid-cols-2 gap-2 sm:grid-cols-[1fr_1fr_1fr_1fr_auto]">
              <Input aria-label={`Level ${index + 1} name`} value={tier.name} disabled={!canEdit} onChange={(e) => update(index, { name: e.target.value })} />
              <Input aria-label={`Level ${index + 1} key`} value={tier.slug} disabled={!canEdit} onChange={(e) => update(index, { slug: e.target.value.toLowerCase() })} />
              <Input aria-label={`Level ${index + 1} minimum completed`} type="number" min="0" step="1" value={tier.min_completed} disabled={!canEdit} onChange={(e) => update(index, { min_completed: Number(e.target.value) })} />
              <Input aria-label={`Level ${index + 1} minimum spend`} type="number" min="0" step="0.01" value={tier.min_spend} disabled={!canEdit} onChange={(e) => update(index, { min_spend: e.target.value })} />
              {canEdit ? (
                <Button type="button" variant="ghost" size="sm" aria-label={`Remove ${tier.name || 'level'}`} onClick={() => setDraft((rows) => rows.filter((_, i) => i !== index))}>
                  <Trash2 className="h-3.5 w-3.5" />
                </Button>
              ) : (
                <span className="w-8" />
              )}
            </div>
          ))}
          {canEdit && draft.length < 10 && (
            <Button type="button" variant="outline" size="sm" onClick={() => setDraft((rows) => [...rows, { slug: '', name: '', min_completed: Number(rows[rows.length - 1]?.min_completed ?? 0), min_spend: Number(rows[rows.length - 1]?.min_spend ?? 0) }])}>
              <Plus className="h-3.5 w-3.5" /> Add level
            </Button>
          )}
          {error && canEdit && <p className="text-sm text-red-600" role="alert">{error}</p>}
          <div className="flex justify-end gap-2 pt-2">
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>Close</Button>
            {canEdit && (
              <Button type="submit" loading={mutation.isPending} disabled={Boolean(error) || mutation.isPending}>Save levels</Button>
            )}
          </div>
        </form>
      )}
    </Modal>
  );
}
