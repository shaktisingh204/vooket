import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { referralsApi } from '@/repositories/referrals';
import type { ReferralAction, VendorReferral } from '@/repositories/referrals';
import { vendorsApi } from '@/repositories/admin';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { REFERRER_WALLET_LABELS } from './referral-meta';

const errorText = (err: unknown, fallback: string): string =>
  err instanceof ApiError && err.errors ? (Object.values(err.errors).flat()[0] ?? err.message) : err instanceof Error ? err.message : fallback;

const ACTION_COPY: Record<ReferralAction, { title: string; button: string; done: string }> = {
  approve: { title: 'Approve referral', button: 'Approve', done: 'Referral approved. The qualifying window has started.' },
  reject: { title: 'Reject referral', button: 'Reject referral', done: 'Referral rejected.' },
  complete: { title: 'Complete referral and pay incentive', button: 'Complete and pay', done: 'Referral completed. The incentive was credited.' },
};

interface ReviewReferralModalProps {
  referral: VendorReferral | null;
  action: ReferralAction | null;
  onClose: () => void;
}

/** Approve / reject / complete one referral. Complete credits the referrer's wallet. */
export function ReviewReferralModal({ referral, action, onClose }: ReviewReferralModalProps) {
  return (
    <Modal
      open={referral !== null && action !== null}
      onOpenChange={(open) => !open && onClose()}
      title={action ? ACTION_COPY[action].title : ''}
      description={referral ? `${referral.referred_vendor?.business_name ?? 'Vendor'} · referred by ${referral.referrer.display_name ?? referral.referrer.name ?? 'unknown'}` : undefined}
    >
      {referral && action && <ReviewForm key={`${referral.id}-${action}`} referral={referral} action={action} onClose={onClose} />}
    </Modal>
  );
}

function ReviewForm({ referral, action, onClose }: { referral: VendorReferral; action: ReferralAction; onClose: () => void }) {
  const qc = useQueryClient();
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);

  const review = useMutation({
    mutationFn: () => referralsApi.review(referral.id, action, action === 'reject' ? reason.trim() : undefined),
    onSuccess: () => {
      toast(ACTION_COPY[action].done);
      void qc.invalidateQueries({ queryKey: ['admin-referrals'] });
      onClose();
    },
    onError: (err) => setError(errorText(err, 'Could not update the referral')),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (action === 'reject' && reason.trim().length < 3) {
      setError('Enter a reason (at least 3 characters).');
      return;
    }
    setError(null);
    review.mutate();
  };

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <p className="rounded-lg bg-ink-50 px-3 py-2 text-xs text-neutral-600">
        {action === 'approve' &&
          `The ${referral.window_days}-day window starts now. The referral completes automatically after ${referral.required_orders} delivered orders.`}
        {action === 'reject' && 'A rejected referral earns nothing. You can approve it again later if needed.'}
        {action === 'complete' &&
          (referral.incentive_amount > 0
            ? `${formatCurrency(referral.incentive_amount)} will be credited to the referrer's ${REFERRER_WALLET_LABELS[referral.referrer.type]} now (${referral.qualifying_orders} of ${referral.required_orders} qualifying orders so far). This cannot be undone.`
            : 'This referral has no incentive amount, so nothing is credited.')}
      </p>
      {action === 'reject' && (
        <Field label="Reason" required htmlFor="referral-reject-reason" hint="Shown to the referrer.">
          <Textarea id="referral-reject-reason" rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} autoFocus />
        </Field>
      )}
      {error && (
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {error}
        </p>
      )}
      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={onClose}>
          Cancel
        </Button>
        <Button type="submit" variant={action === 'reject' ? 'danger' : 'success'} loading={review.isPending}>
          {ACTION_COPY[action].button}
        </Button>
      </div>
    </form>
  );
}

/** Attach a referral code to an existing vendor (e.g. the code was given over the phone). */
export function AddReferralModal({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
  return (
    <Modal open={open} onOpenChange={onOpenChange} title="Add referral" description="Record who referred an existing restaurant or store.">
      {open && <AddReferralForm onClose={() => onOpenChange(false)} />}
    </Modal>
  );
}

function AddReferralForm({ onClose }: { onClose: () => void }) {
  const qc = useQueryClient();
  const [vendorId, setVendorId] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);

  const vendors = useQuery({
    queryKey: ['admin-vendors-for-referrals'],
    queryFn: () => vendorsApi.list({ per_page: 500 }),
    staleTime: 5 * 60_000,
  });

  const create = useMutation({
    mutationFn: () => referralsApi.create(Number(vendorId), code),
    onSuccess: () => {
      toast('Referral recorded');
      void qc.invalidateQueries({ queryKey: ['admin-referrals'] });
      onClose();
    },
    onError: (err) => setError(errorText(err, 'Could not record the referral')),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!vendorId) {
      setError('Choose the referred restaurant or store.');
      return;
    }
    if (!code.trim()) {
      setError('Enter the referral code.');
      return;
    }
    setError(null);
    create.mutate();
  };

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <Field label="Referred restaurant / store" required htmlFor="referral-vendor">
        <Select id="referral-vendor" value={vendorId} onChange={(e) => setVendorId(e.target.value)}>
          <option value="">{vendors.isLoading ? 'Loading…' : 'Select a vendor'}</option>
          {(vendors.data?.data ?? []).map((v) => (
            <option key={v.id} value={v.id}>
              {v.business_name}
            </option>
          ))}
        </Select>
      </Field>
      <Field label="Referral code" required htmlFor="referral-code" hint="The code of the vendor, delivery partner or rider who referred them.">
        <Input id="referral-code" value={code} maxLength={20} autoComplete="off" onChange={(e) => setCode(e.target.value)} />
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
        <Button type="submit" loading={create.isPending}>
          Record referral
        </Button>
      </div>
    </form>
  );
}
