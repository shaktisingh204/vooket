import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { Copy, KeyRound, Mail, Star } from 'lucide-react';
import { settingsApi, type PartnerAccountKind } from '@/repositories/admin';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Avatar } from '@/components/ui/avatar';
import { Modal } from '@/components/ui/modal';
import { toast } from '@/components/ui/toast';
import { InfoGrid } from '@/components/people/history';
import type { PartnerPersonalDetails } from '@/typings/models';

interface Props {
  kind: PartnerAccountKind;
  partnerId: number;
  details: PartnerPersonalDetails | null | undefined;
  /** Fallbacks for an older API response without `personal_details`. */
  fallbackName?: string | null;
  canManagePassword: boolean;
}

export function formatRating(rating: number | string | null | undefined, count: number | null | undefined): string {
  const value = Number(rating ?? 0);
  if (!count || !Number.isFinite(value) || value <= 0) return 'No ratings yet';
  return `${value.toFixed(1)} ★ (${count} ${count === 1 ? 'rating' : 'ratings'})`;
}

/**
 * Personal details of a rider / delivery partner: name, mobile, id, photo,
 * address, email and rating. The password is never shown — admins can only
 * email a reset link or issue a one-time temporary password (both audited).
 */
export function PersonalDetailsCard({ kind, partnerId, details, fallbackName, canManagePassword }: Props) {
  const [confirming, setConfirming] = useState<'reset' | 'temporary' | null>(null);
  const [temporaryPassword, setTemporaryPassword] = useState<string | null>(null);
  const label = kind === 'driver' ? 'Rider' : 'Partner';
  const name = details?.name ?? fallbackName ?? `${label} #${partnerId}`;

  const resetLink = useMutation({
    mutationFn: () => settingsApi.sendPartnerPasswordReset(kind, partnerId),
    onSuccess: (data) => {
      setConfirming(null);
      toast(`Password reset link sent to ${data.email}`);
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not send the reset link', 'error'),
  });

  const temporary = useMutation({
    mutationFn: () => settingsApi.setPartnerTemporaryPassword(kind, partnerId),
    onSuccess: (data) => {
      setConfirming(null);
      setTemporaryPassword(data.temporary_password);
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Could not set a temporary password', 'error'),
  });

  const copy = async () => {
    if (!temporaryPassword) return;
    try {
      await navigator.clipboard.writeText(temporaryPassword);
      toast('Copied');
    } catch {
      toast('Copy failed — select the password and copy it manually', 'error');
    }
  };

  return (
    <Card className="mb-4">
      <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div className="flex items-center gap-3">
          <Avatar name={name} src={details?.profile_photo_url ?? null} />
          <div>
            <p className="text-sm font-semibold text-neutral-900">Personal details</p>
            <p className="text-xs text-neutral-500">{details?.partner_code ?? `#${partnerId}`}</p>
          </div>
        </div>
        {canManagePassword && (
          <div className="flex flex-wrap gap-2">
            <Button
              size="sm"
              variant="outline"
              disabled={!details?.email || resetLink.isPending}
              title={details?.email ? undefined : 'No email address on this account'}
              onClick={() => setConfirming('reset')}
            >
              <Mail className="h-3.5 w-3.5" /> Send password reset
            </Button>
            <Button size="sm" variant="outline" disabled={temporary.isPending} onClick={() => setConfirming('temporary')}>
              <KeyRound className="h-3.5 w-3.5" /> Set temporary password
            </Button>
          </div>
        )}
      </div>

      <InfoGrid
        rows={[
          [`${label} name`, name],
          ['Mobile number', details?.mobile ?? '—'],
          [`${label} ID`, details?.partner_code ?? `#${partnerId}`],
          ['Email ID', details?.email ?? '—'],
          ['Address', details?.full_address ?? '—'],
          [
            'Rating',
            <span key="r" className="inline-flex items-center gap-1">
              <Star className="h-3.5 w-3.5 text-amber-500" />
              {formatRating(details?.rating, details?.rating_count)}
            </span>,
          ],
          ['Password', details?.has_password === false ? 'Not set (signs in with OTP)' : '•••••••• (hidden)'],
        ]}
      />

      <Modal
        open={confirming !== null}
        onOpenChange={(open) => {
          if (!open) setConfirming(null);
        }}
        title={confirming === 'reset' ? 'Send password reset link?' : 'Set a temporary password?'}
        description="This action is recorded in the audit log."
      >
        <p className="mb-4 text-sm text-neutral-600">
          {confirming === 'reset'
            ? `A reset link will be emailed to ${details?.email ?? 'the account email'}. The current password keeps working until it is changed.`
            : `${name}'s current password stops working and they are signed out of every device. You will see the new password once.`}
        </p>
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={() => setConfirming(null)}>
            Cancel
          </Button>
          <Button
            loading={resetLink.isPending || temporary.isPending}
            onClick={() => (confirming === 'reset' ? resetLink.mutate() : temporary.mutate())}
          >
            {confirming === 'reset' ? 'Send link' : 'Set password'}
          </Button>
        </div>
      </Modal>

      <Modal
        open={temporaryPassword !== null}
        onOpenChange={(open) => {
          if (!open) setTemporaryPassword(null);
        }}
        title="Temporary password"
        description="Share it with the account holder securely. It will not be shown again."
      >
        <div className="mb-4 flex items-center gap-2 rounded-xl bg-neutral-100 px-4 py-3">
          <code className="flex-1 select-all break-all font-mono text-base font-semibold text-neutral-900">{temporaryPassword}</code>
          <Button size="sm" variant="ghost" onClick={() => void copy()} aria-label="Copy password">
            <Copy className="h-3.5 w-3.5" />
          </Button>
        </div>
        <div className="flex justify-end">
          <Button onClick={() => setTemporaryPassword(null)}>Done</Button>
        </div>
      </Modal>
    </Card>
  );
}
