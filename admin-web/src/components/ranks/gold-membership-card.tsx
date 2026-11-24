import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Crown } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Field, Input, Select, Textarea } from '@/components/ui/input';
import { Modal } from '@/components/ui/modal';
import { Skeleton } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { describePlan, membershipPlansApi, membershipsApi, rupees, type CustomerMembership } from '@/repositories/memberships';

const formatDate = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : '—');

/**
 * Vooket Gold on the customer page: the membership in force, earlier ones,
 * and admin "Give Gold" / "End membership" actions (each needs a reason and
 * lands in the customer History tab).
 */
export function GoldMembershipCard({ customerId, canGrant, canCancel }: { customerId: number; canGrant: boolean; canCancel: boolean }) {
  const [dialog, setDialog] = useState<'grant' | CustomerMembership | null>(null);
  const { data, isLoading } = useQuery({
    queryKey: ['admin-memberships', 'user', customerId],
    queryFn: () => membershipsApi.list({ user_id: customerId }),
  });

  const rows = data?.data ?? [];
  const now = Date.now();
  const current = rows.find((m) => m.status === 'active' && m.starts_at && m.expires_at && Date.parse(m.starts_at) <= now && Date.parse(m.expires_at) > now) ?? null;
  const others = rows.filter((m) => m !== current).slice(0, 5);

  return (
    <Card className="mb-4">
      <div className="mb-3 flex items-center justify-between gap-2">
        <p className="flex items-center gap-1.5 text-sm font-semibold text-neutral-900">
          <Crown className="h-4 w-4 text-amber-500" /> Vooket Gold
        </p>
        {canGrant && <Button size="sm" variant="outline" onClick={() => setDialog('grant')}>Give Gold</Button>}
      </div>
      {isLoading ? (
        <Skeleton rows={2} />
      ) : current ? (
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="text-sm text-neutral-700">
            <p className="font-medium">
              {current.plan_name} <Badge tone="success">Active</Badge>
            </p>
            <p className="text-xs text-neutral-500">
              Ends {formatDate(current.expires_at)} ({current.days_left} days left) · orders used {current.orders_used}
              {current.order_limit ? ` of ${current.order_limit}` : ''} ·{' '}
              {current.source === 'admin' ? `given by ${current.granted_by?.name ?? 'an admin'}` : `paid ${rupees(current.amount_paid)} from wallet`}
            </p>
          </div>
          {canCancel && <Button size="sm" variant="outline" onClick={() => setDialog(current)}>End membership</Button>}
        </div>
      ) : (
        <p className="text-sm text-neutral-500">Not a Gold member.</p>
      )}
      {others.length > 0 && (
        <ul className="mt-3 space-y-1 border-t border-ink-100 pt-3 text-xs text-neutral-500">
          {others.map((m) => (
            <li key={m.id}>
              {m.plan_name} · {formatDate(m.starts_at)} to {formatDate(m.expires_at)} · {m.status === 'cancelled' ? `ended early (${m.cancel_reason ?? 'no reason'})` : Date.parse(m.starts_at ?? '') > now ? 'starts later' : 'finished'}
            </li>
          ))}
        </ul>
      )}
      {dialog === 'grant' && <GrantGoldModal customerId={customerId} onClose={() => setDialog(null)} />}
      {dialog !== null && dialog !== 'grant' && <CancelGoldModal customerId={customerId} membership={dialog} onClose={() => setDialog(null)} />}
    </Card>
  );
}

function useRefresh(customerId: number) {
  const qc = useQueryClient();
  return () => {
    void qc.invalidateQueries({ queryKey: ['admin-memberships'] });
    void qc.invalidateQueries({ queryKey: ['admin-customer-history', customerId] });
    void qc.invalidateQueries({ queryKey: ['admin-membership-plans'] });
  };
}

function GrantGoldModal({ customerId, onClose }: { customerId: number; onClose: () => void }) {
  const refresh = useRefresh(customerId);
  const plans = useQuery({ queryKey: ['admin-membership-plans'], queryFn: membershipPlansApi.list });
  const [planId, setPlanId] = useState('');
  const [days, setDays] = useState('');
  const [reason, setReason] = useState('');
  const selected = plans.data?.find((p) => String(p.id) === planId);

  const mutation = useMutation({
    mutationFn: () => membershipsApi.grant({ user_id: customerId, plan_id: Number(planId), days: days ? Number(days) : null, reason: reason.trim() }),
    onSuccess: () => {
      toast('Gold membership activated');
      refresh();
      onClose();
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Action failed', 'error'),
  });

  const valid = Boolean(planId) && reason.trim().length >= 5 && (days === '' || Number(days) >= 1);

  return (
    <Modal open onOpenChange={(o) => { if (!o) onClose(); }} title="Give Vooket Gold" description="Activate Gold for this customer without payment. If they already have Gold, this starts when the current one ends.">
      <form onSubmit={(e) => { e.preventDefault(); if (valid) mutation.mutate(); }} className="space-y-3">
        <Field label="Plan" required>
          <Select value={planId} onChange={(e) => setPlanId(e.target.value)}>
            <option value="">Choose a plan</option>
            {(plans.data ?? []).map((p) => (
              <option key={p.id} value={p.id}>{p.name}{p.is_active ? '' : ' (off)'}</option>
            ))}
          </Select>
        </Field>
        {selected && <p className="text-xs text-neutral-500">{describePlan(selected)}</p>}
        <Field label="Days" hint={selected ? `Leave blank to use the plan's ${selected.validity_days} days.` : 'Leave blank to use the plan validity.'}>
          <Input type="number" min="1" step="1" value={days} onChange={(e) => setDays(e.target.value)} />
        </Field>
        <Field label="Reason" required hint="Saved in the customer account history with your name and the time.">
          <Textarea rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} placeholder="Why is Gold being given?" />
        </Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          <Button type="submit" loading={mutation.isPending} disabled={!valid || mutation.isPending}>Activate Gold</Button>
        </div>
      </form>
    </Modal>
  );
}

function CancelGoldModal({ customerId, membership, onClose }: { customerId: number; membership: CustomerMembership; onClose: () => void }) {
  const refresh = useRefresh(customerId);
  const [reason, setReason] = useState('');
  const mutation = useMutation({
    mutationFn: () => membershipsApi.cancel(membership.id, reason.trim()),
    onSuccess: () => {
      toast('Gold membership ended');
      refresh();
      onClose();
    },
    onError: (err) => toast(err instanceof Error ? err.message : 'Action failed', 'error'),
  });

  return (
    <Modal
      open
      onOpenChange={(o) => { if (!o) onClose(); }}
      title="End Gold membership"
      description={
        membership.source === 'wallet'
          ? `Gold benefits stop now. The ${rupees(membership.amount_paid)} paid is not refunded automatically; use Adjust wallet if a refund is due.`
          : 'Gold benefits stop now.'
      }
    >
      <form onSubmit={(e) => { e.preventDefault(); if (reason.trim().length >= 5) mutation.mutate(); }} className="space-y-3">
        <Field label="Reason" required hint="Saved in the customer account history with your name and the time.">
          <Textarea rows={3} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
        </Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>Keep membership</Button>
          <Button type="submit" variant="danger" loading={mutation.isPending} disabled={reason.trim().length < 5 || mutation.isPending}>End membership</Button>
        </div>
      </form>
    </Modal>
  );
}
