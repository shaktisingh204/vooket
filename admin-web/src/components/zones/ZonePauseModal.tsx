import { useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { PauseCircle, PlayCircle } from 'lucide-react';
import { zonesApi } from '@/repositories/admin';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Input, Select, Textarea } from '@/components/ui/input';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { cn } from '@/lib/utils';
import type { AdminZone, AdminZoneClosure, ZoneClosureService } from '@/typings/models';

export const CLOSURE_SERVICE_LABELS: Record<ZoneClosureService, string> = {
  food: 'Food',
  grocery: 'Grocery',
  ride: 'Ride',
  all: 'All services',
};

/** First field error of an API validation failure, else the message. */
export function apiErrorMessage(err: unknown, fallback: string): string {
  if (err instanceof ApiError && err.errors) {
    const first = Object.values(err.errors).flat()[0];
    if (first) return String(first);
  }
  return err instanceof Error ? err.message : fallback;
}

function formatDateTime(value: string | null): string {
  if (!value) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleString(undefined, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
}

/** `datetime-local` value for "now + hours" in the admin's own timezone. */
function localInputValue(hoursFromNow: number): string {
  const date = new Date(Date.now() + hoursFromNow * 3600 * 1000);
  date.setSeconds(0, 0);
  const offset = date.getTimezoneOffset() * 60 * 1000;
  return new Date(date.getTime() - offset).toISOString().slice(0, 16);
}

/**
 * Status chip for the Service zones grid: one amber chip per paused service.
 */
export function ZoneClosureChips({ closures }: { closures?: AdminZoneClosure[] }) {
  if (!closures || closures.length === 0) return null;
  return (
    <div className="mt-1 flex flex-wrap gap-1">
      {closures.map((closure) => (
        <Badge
          key={closure.id}
          tone="warning"
          className="normal-case"
        >
          <PauseCircle className="h-3 w-3" />
          {CLOSURE_SERVICE_LABELS[closure.service]} paused
          <span className="font-normal">
            · {closure.until_further_notice ? 'until further notice' : `till ${formatDateTime(closure.reopens_at)}`}
          </span>
        </Badge>
      ))}
    </div>
  );
}

/**
 * "Pause service" dialog for one zone: pause Food / Grocery / Ride / all with a
 * preset reason, optional message and a planned reopen time (or until further
 * notice), reopen an active pause early, and read the zone's pause log.
 */
export function ZonePauseModal({
  zone,
  open,
  onOpenChange,
}: {
  zone: AdminZone | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  const qc = useQueryClient();
  const [service, setService] = useState<ZoneClosureService>('food');
  const [reasonCode, setReasonCode] = useState('');
  const [message, setMessage] = useState('');
  const [untilFurtherNotice, setUntilFurtherNotice] = useState(false);
  const [reopensAt, setReopensAt] = useState(() => localInputValue(4));

  useEffect(() => {
    if (!open) return;
    setService('food');
    setReasonCode('');
    setMessage('');
    setUntilFurtherNotice(false);
    setReopensAt(localInputValue(4));
  }, [open, zone?.id]);

  const reasonsQuery = useQuery({
    queryKey: ['admin-zone-closure-reasons'],
    queryFn: () => zonesApi.closures.reasons(),
    enabled: open,
    staleTime: 60 * 1000,
  });
  const reasons = reasonsQuery.data?.reasons ?? [];

  const historyQuery = useQuery({
    queryKey: ['admin-zone-closures', zone?.id],
    queryFn: () => zonesApi.closures.list(zone!.id, { per_page: 10 }),
    enabled: open && !!zone,
  });

  const active = useMemo(
    () => (historyQuery.data?.data ?? zone?.active_closures ?? []).filter((c) => c.is_active),
    [historyQuery.data, zone]
  );
  const past = useMemo(() => (historyQuery.data?.data ?? []).filter((c) => !c.is_active), [historyQuery.data]);

  const refresh = () => {
    void qc.invalidateQueries({ queryKey: ['admin-zones'] });
    void qc.invalidateQueries({ queryKey: ['admin-zone-closures', zone?.id] });
  };

  const pauseMutation = useMutation({
    mutationFn: () =>
      zonesApi.closures.pause(zone!.id, {
        service,
        reason_code: reasonCode,
        message: message.trim() || null,
        until_further_notice: untilFurtherNotice,
        reopens_at: untilFurtherNotice || !reopensAt ? null : new Date(reopensAt).toISOString(),
      }),
    onSuccess: () => {
      toast(`${CLOSURE_SERVICE_LABELS[service]} paused in ${zone?.name ?? 'zone'}`);
      setReasonCode('');
      setMessage('');
      refresh();
    },
    onError: (err) => toast(apiErrorMessage(err, 'Could not pause the service'), 'error'),
  });

  const reopenMutation = useMutation({
    mutationFn: (closure: AdminZoneClosure) => zonesApi.closures.reopen(zone!.id, closure.id),
    onSuccess: (_data, closure) => {
      toast(`${CLOSURE_SERVICE_LABELS[closure.service]} reopened`);
      refresh();
    },
    onError: (err) => toast(apiErrorMessage(err, 'Could not reopen the service'), 'error'),
  });

  const isOther = reasonCode === 'other';
  const canPause =
    !!zone &&
    reasonCode !== '' &&
    (!isOther || message.trim() !== '') &&
    (untilFurtherNotice || reopensAt !== '') &&
    !pauseMutation.isPending;

  const selectedReason = reasons.find((r) => r.code === reasonCode);
  const previewReason = isOther ? message.trim() || 'your message' : selectedReason?.label ?? 'reason';
  const previewTime = untilFurtherNotice ? ': until further notice' : ` ${formatDateTime(reopensAt ? new Date(reopensAt).toISOString() : null)}`;

  return (
    <Modal
      open={open}
      onOpenChange={onOpenChange}
      wide
      title={zone ? `Pause service · ${zone.name}` : 'Pause service'}
      description="Temporarily stop orders, rides and new dispatch in this zone, for example during riots, festivals or bad weather."
    >
      {active.length > 0 && (
        <div className="mb-5 space-y-2">
          <p className="text-xs font-semibold uppercase tracking-wider text-neutral-400">Paused now</p>
          {active.map((closure) => (
            <div
              key={closure.id}
              className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 p-3"
            >
              <div className="min-w-0">
                <p className="text-sm font-semibold text-neutral-900">
                  {CLOSURE_SERVICE_LABELS[closure.service]} · {closure.reason}
                </p>
                <p className="text-xs text-neutral-600">
                  {closure.until_further_notice
                    ? 'Until further notice'
                    : `Reopens ${formatDateTime(closure.reopens_at)}`}
                  {' · '}Paused {formatDateTime(closure.closed_at)}
                  {closure.closed_by_name ? ` by ${closure.closed_by_name}` : ''}
                </p>
                {closure.message && closure.reason_code !== 'other' && (
                  <p className="mt-0.5 text-xs text-neutral-500">“{closure.message}”</p>
                )}
              </div>
              <Button
                size="sm"
                variant="success"
                disabled={reopenMutation.isPending}
                onClick={() => {
                  if (window.confirm(`Reopen ${CLOSURE_SERVICE_LABELS[closure.service]} in ${zone?.name} now?`)) {
                    reopenMutation.mutate(closure);
                  }
                }}
              >
                <PlayCircle className="h-4 w-4" /> Reopen now
              </Button>
            </div>
          ))}
        </div>
      )}

      <div className="grid gap-4 sm:grid-cols-2">
        <div>
          <label className="mb-1.5 block text-sm font-medium text-neutral-700">Service</label>
          <Select value={service} onChange={(e) => setService(e.target.value as ZoneClosureService)}>
            {(Object.keys(CLOSURE_SERVICE_LABELS) as ZoneClosureService[]).map((key) => (
              <option key={key} value={key}>
                {CLOSURE_SERVICE_LABELS[key]}
              </option>
            ))}
          </Select>
        </div>
        <div>
          <label className="mb-1.5 block text-sm font-medium text-neutral-700">
            Reason<span className="text-red-500"> *</span>
          </label>
          <Select value={reasonCode} onChange={(e) => setReasonCode(e.target.value)} disabled={reasonsQuery.isLoading}>
            <option value="">{reasonsQuery.isLoading ? 'Loading…' : 'Choose a reason'}</option>
            {reasons.map((reason) => (
              <option key={reason.code} value={reason.code}>
                {reason.label}
              </option>
            ))}
          </Select>
        </div>
        <div className="sm:col-span-2">
          <label className="mb-1.5 block text-sm font-medium text-neutral-700">
            {isOther ? (
              <>
                Reason shown to customers<span className="text-red-500"> *</span>
              </>
            ) : (
              'Message (optional)'
            )}
          </label>
          <Textarea
            rows={2}
            maxLength={500}
            value={message}
            onChange={(e) => setMessage(e.target.value)}
            placeholder={isOther ? 'e.g. Road closed for VIP visit' : 'Extra details for customers and vendors'}
          />
        </div>
        <div>
          <label className="mb-1.5 block text-sm font-medium text-neutral-700">Planned reopen time</label>
          <Input
            type="datetime-local"
            value={reopensAt}
            disabled={untilFurtherNotice}
            onChange={(e) => setReopensAt(e.target.value)}
          />
        </div>
        <div className="flex items-end">
          <label
            className={cn(
              'flex w-full cursor-pointer items-center justify-between gap-3 rounded-xl border p-2.5',
              untilFurtherNotice ? 'border-amber-400 bg-amber-50' : 'border-ink-100'
            )}
          >
            <span className="text-sm font-medium text-neutral-800">Until further notice</span>
            <input
              type="checkbox"
              checked={untilFurtherNotice}
              onChange={(e) => setUntilFurtherNotice(e.target.checked)}
            />
          </label>
        </div>
      </div>

      <p className="mt-4 rounded-xl bg-ink-50 p-3 text-xs text-neutral-600">
        Customers in this zone will see: “Temporarily unavailable in your area: {previewReason}. Expected back
        {previewTime}.”
      </p>

      <div className="mt-5 flex justify-end gap-2">
        <Button variant="ghost" size="sm" onClick={() => onOpenChange(false)}>
          Close
        </Button>
        <Button size="sm" variant="danger" disabled={!canPause} onClick={() => pauseMutation.mutate()}>
          <PauseCircle className="h-4 w-4" /> {pauseMutation.isPending ? 'Pausing…' : 'Pause service'}
        </Button>
      </div>

      <div className="mt-6 border-t border-ink-100 pt-4">
        <p className="mb-2 text-xs font-semibold uppercase tracking-wider text-neutral-400">Pause history</p>
        {historyQuery.isLoading ? (
          <p className="text-xs text-neutral-400">Loading…</p>
        ) : past.length === 0 ? (
          <p className="text-xs text-neutral-400">No earlier pauses in this zone.</p>
        ) : (
          <ul className="space-y-2">
            {past.map((closure) => (
              <li key={closure.id} className="rounded-lg border border-ink-100 p-2.5 text-xs text-neutral-600">
                <p className="font-medium text-neutral-800">
                  {CLOSURE_SERVICE_LABELS[closure.service]} · {closure.reason}
                </p>
                <p>
                  Paused {formatDateTime(closure.closed_at)}
                  {closure.closed_by_name ? ` by ${closure.closed_by_name}` : ''} · Reopened{' '}
                  {formatDateTime(closure.reopened_at ?? closure.reopens_at)}
                  {closure.reopen_type === 'scheduled'
                    ? ' (automatically)'
                    : closure.reopened_by_name
                      ? ` by ${closure.reopened_by_name}`
                      : ''}
                </p>
              </li>
            ))}
          </ul>
        )}
      </div>
    </Modal>
  );
}
