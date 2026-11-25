import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Field, Select, Textarea } from '@/components/ui/input';
import { Modal } from '@/components/ui/modal';
import { toast } from '@/components/ui/toast';
import { ranksApi, type DriverRank } from '@/repositories/memberships';

/** Rank read off any driver row the admin API returns. */
export function driverRankOf(row: unknown): DriverRank | null {
  return ((row as { rank?: DriverRank | null } | null)?.rank ?? null) as DriverRank | null;
}

/** Rider rank chip; marks an admin-pinned rank. */
export function DriverRankBadge({ rank }: { rank?: DriverRank | null }) {
  if (!rank?.slug) return <Badge tone="neutral">Unranked</Badge>;
  return (
    <span className="inline-flex items-center gap-1.5">
      {rank.color && <span aria-hidden className="h-2.5 w-2.5 rounded-full" style={{ backgroundColor: rank.color }} />}
      <Badge tone="info">
        {rank.name ?? rank.slug}
        {rank.is_override && <span title="Set by an admin" aria-label="set by an admin">*</span>}
      </Badge>
    </span>
  );
}

const pct = (value: number | null | undefined) => (value == null ? '—' : `${value}%`);

/** Rank card for the driver detail page, with the admin override dialog. */
export function DriverRankCard({
  driverId,
  rank,
  options,
  canEdit,
}: {
  driverId: number;
  rank: DriverRank | null;
  options: { slug: string; name: string }[];
  canEdit: boolean;
}) {
  const [open, setOpen] = useState(false);
  const stats = rank?.stats;

  return (
    <Card>
      <div className="mb-2 flex items-center justify-between">
        <p className="text-sm font-semibold text-neutral-900">Rider rank</p>
        {canEdit && options.length > 0 && (
          <Button size="sm" variant="outline" onClick={() => setOpen(true)}>Change</Button>
        )}
      </div>
      <div className="mb-2"><DriverRankBadge rank={rank} /></div>
      {rank?.is_override && <p className="text-xs text-neutral-500">Set by an admin · computed rank: {rank.computed_name ?? 'Unranked'}</p>}
      {stats && (
        <p className="text-xs text-neutral-500">
          {stats.rides} rides · rating {stats.rating ? stats.rating.toFixed(1) : '—'} ({stats.rating_count}) · acceptance {pct(stats.acceptance_percent)} ·
          cancellation {pct(stats.cancellation_percent)}
        </p>
      )}
      {rank && (rank.incentive_percent > 0 || rank.dispatch_priority > 0) && (
        <p className="mt-1 text-xs text-neutral-500">
          Benefits: {rank.incentive_percent > 0 ? `+${rank.incentive_percent}% on every ride earning` : ''}
          {rank.incentive_percent > 0 && rank.dispatch_priority > 0 ? ' · ' : ''}
          {rank.dispatch_priority > 0 ? `dispatch priority ${rank.dispatch_priority}` : ''}
        </p>
      )}
      {rank?.benefits?.length ? <p className="mt-1 text-xs text-neutral-500">{rank.benefits.join(' · ')}</p> : null}
      {rank?.next && (
        <p className="mt-1 text-xs text-neutral-400">
          Next: {rank.next.name} — {rank.next.remaining_rides} more rides, rating {rank.next.min_rating}+, acceptance {rank.next.min_acceptance_percent}%+,
          cancellation at most {rank.next.max_cancellation_percent}%
        </p>
      )}
      {open && <DriverRankOverrideModal driverId={driverId} rank={rank} options={options} onClose={() => setOpen(false)} />}
    </Card>
  );
}

function DriverRankOverrideModal({
  driverId,
  rank,
  options,
  onClose,
}: {
  driverId: number;
  rank: DriverRank | null;
  options: { slug: string; name: string }[];
  onClose: () => void;
}) {
  const qc = useQueryClient();
  const [value, setValue] = useState(rank?.is_override ? rank.slug ?? '' : '');
  const [reason, setReason] = useState('');
  const mutation = useMutation({
    mutationFn: () => ranksApi.overrideDriver(driverId, value || null, reason.trim()),
    onSuccess: () => {
      toast('Driver rank updated');
      void qc.invalidateQueries({ queryKey: ['admin-driver', driverId] });
      void qc.invalidateQueries({ queryKey: ['admin-drivers'] });
      onClose();
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Action failed', 'error'),
  });

  return (
    <Modal open onOpenChange={(o) => { if (!o) onClose(); }} title="Change rider rank" description="Pin a rank on this driver, or go back to the rank worked out from their rides.">
      <form onSubmit={(e) => { e.preventDefault(); if (reason.trim().length >= 5) mutation.mutate(); }} className="space-y-3">
        <Field label="Rank">
          <Select value={value} onChange={(e) => setValue(e.target.value)}>
            <option value="">Computed from rides ({rank?.computed_name ?? 'Unranked'})</option>
            {options.map((o) => <option key={o.slug} value={o.slug}>{o.name}</option>)}
          </Select>
        </Field>
        <Field label="Reason" required hint="Saved in the audit log with your name and the time.">
          <Textarea rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Why is this change being made?" />
        </Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          <Button type="submit" loading={mutation.isPending} disabled={reason.trim().length < 5 || mutation.isPending}>Save rank</Button>
        </div>
      </form>
    </Modal>
  );
}
