import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { penaltiesApi } from '@/repositories/penalties';
import type { VendorPenalty } from '@/repositories/penalties';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Field, Textarea } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatCurrency } from '@/lib/utils';
import { REASON_LABELS } from './penalty-meta';

interface WaivePenaltyModalProps {
  penalty: VendorPenalty | null;
  onClose: () => void;
}

/** Waive an applied penalty. The amount is never edited: the backend posts a reversing entry. */
export function WaivePenaltyModal({ penalty, onClose }: WaivePenaltyModalProps) {
  return (
    <Modal
      open={penalty !== null}
      onOpenChange={(open) => !open && onClose()}
      title="Waive penalty"
      description={penalty ? `${REASON_LABELS[penalty.reason]} · ${formatCurrency(penalty.amount)} · ${penalty.vendor?.business_name ?? `Vendor #${penalty.vendor_id}`}` : undefined}
    >
      {penalty && <WaiveForm penalty={penalty} onClose={onClose} />}
    </Modal>
  );
}

function WaiveForm({ penalty, onClose }: { penalty: VendorPenalty; onClose: () => void }) {
  const qc = useQueryClient();
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);

  const waive = useMutation({
    mutationFn: () => penaltiesApi.waive(penalty.id, reason.trim()),
    onSuccess: () => {
      toast('Penalty waived. The vendor is credited back.');
      void qc.invalidateQueries({ queryKey: ['admin-vendor-penalties'] });
      void qc.invalidateQueries({ queryKey: ['admin-reports'] });
      onClose();
    },
    onError: (err) =>
      setError(err instanceof ApiError && err.errors ? (Object.values(err.errors).flat()[0] ?? err.message) : err instanceof Error ? err.message : 'Could not waive the penalty'),
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (reason.trim().length < 3) {
      setError('Enter a reason for the waiver (at least 3 characters).');
      return;
    }
    setError(null);
    waive.mutate();
  };

  return (
    <form className="space-y-4" onSubmit={submit} noValidate>
      <p className="rounded-lg bg-ink-50 px-3 py-2 text-xs text-neutral-600">
        {penalty.settlement_id
          ? 'This penalty was already deducted in a settlement. Waiving it credits the amount back on the next settlement.'
          : 'This penalty has not been settled yet, so it will simply not be deducted.'}
      </p>
      <Field label="Waiver reason" required htmlFor="waive-reason" hint="Recorded in the audit log and shown to the vendor.">
        <Textarea
          id="waive-reason"
          rows={3}
          maxLength={500}
          value={reason}
          onChange={(e) => setReason(e.target.value)}
          placeholder="e.g. Outage on our side; vendor could not accept orders"
          autoFocus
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
        <Button type="submit" variant="success" loading={waive.isPending}>
          Waive penalty
        </Button>
      </div>
    </form>
  );
}
