import { useEffect, useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CopyCheck, Hourglass, Plus, X, XCircle } from 'lucide-react';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/controls';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { ApiError } from '@/lib/api';
import { formatDateTime } from '@/lib/utils';
import {
  DAY_NAMES,
  DEFAULT_SLOT,
  MAX_SLOTS,
  WEEK_ORDER,
  describeDay,
  from12h,
  normaliseWeek,
  suggestNextSlot,
  to12h,
  toPayload,
  weekProblems,
  type DayHours,
  type Period,
  type TimeSlot,
} from '@/lib/hours';
import { hoursApi, type HoursResponse } from '@/repositories/operations';

const HOURS_12 = [12, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11];
const MINUTES = [0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55];
const selectClass =
  'h-9 rounded-lg border border-ink-200 bg-white px-1.5 text-sm text-neutral-900 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-100 disabled:bg-ink-50';

/** 12-hour time picker (hour, minute, AM/PM) over a 24-hour "HH:MM" value. */
function TimePicker({
  value,
  onChange,
  disabled,
  label,
}: {
  value: string;
  onChange: (value: string) => void;
  disabled?: boolean;
  label: string;
}) {
  const { hour, minute, period } = to12h(value);
  const minutes = MINUTES.includes(minute) ? MINUTES : [...MINUTES, minute].sort((a, b) => a - b);

  return (
    <span className="inline-flex items-center gap-1" role="group" aria-label={label}>
      <select
        className={selectClass}
        value={hour}
        disabled={disabled}
        aria-label={`${label} hour`}
        onChange={(e) => onChange(from12h(Number(e.target.value), minute, period))}
      >
        {HOURS_12.map((h) => (
          <option key={h} value={h}>
            {h}
          </option>
        ))}
      </select>
      <span className="text-neutral-400">:</span>
      <select
        className={selectClass}
        value={minute}
        disabled={disabled}
        aria-label={`${label} minutes`}
        onChange={(e) => onChange(from12h(hour, Number(e.target.value), period))}
      >
        {minutes.map((m) => (
          <option key={m} value={m}>
            {String(m).padStart(2, '0')}
          </option>
        ))}
      </select>
      <select
        className={selectClass}
        value={period}
        disabled={disabled}
        aria-label={`${label} AM or PM`}
        onChange={(e) => onChange(from12h(hour, minute, e.target.value as Period))}
      >
        <option value="AM">AM</option>
        <option value="PM">PM</option>
      </select>
    </span>
  );
}

/** A schedule summary, one line per day (Monday first). */
function ScheduleSummary({ hours }: { hours: DayHours[] }) {
  const week = normaliseWeek(hours);
  return (
    <dl className="mt-2 grid gap-x-6 gap-y-1 text-xs sm:grid-cols-2">
      {WEEK_ORDER.map((day) => (
        <div key={day} className="flex gap-2">
          <dt className="w-20 shrink-0 font-medium text-neutral-700">{DAY_NAMES[day]}</dt>
          <dd className="text-neutral-600">{describeDay(week[day])}</dd>
        </div>
      ))}
    </dl>
  );
}

/**
 * Weekly operating hours for restaurants and grocery / dark stores, laid out
 * as a table: one row per day (Monday to Sunday) with a Holiday switch and up
 * to three schedules (split shifts). Saving sends the hours for admin
 * approval; customers keep seeing the approved hours until then.
 */
export function HoursEditor({ readOnly = false }: { readOnly?: boolean }) {
  const queryClient = useQueryClient();
  const hoursQ = useQuery({ queryKey: ['vendor-hours'], queryFn: hoursApi.get });
  const [rows, setRows] = useState<DayHours[]>([]);
  const [dirty, setDirty] = useState(false);
  const [showErrors, setShowErrors] = useState(false);

  const pending = hoursQ.data?.pending_change ?? null;
  const rejected = hoursQ.data?.last_rejected_change ?? null;
  const maxSlots = hoursQ.data?.max_slots_per_day ?? MAX_SLOTS;

  // Start from the requested hours while a change is pending, so the vendor
  // edits what they last asked for rather than the older approved schedule.
  useEffect(() => {
    if (!hoursQ.data || dirty) return;
    setRows(normaliseWeek(hoursQ.data.pending_change?.requested.hours ?? hoursQ.data.hours));
  }, [hoursQ.data, dirty]);

  const problems = useMemo(() => weekProblems(rows), [rows]);

  const save = useMutation({
    mutationFn: () => hoursApi.save(toPayload(rows)),
    onSuccess: (payload) => {
      queryClient.setQueryData<HoursResponse>(['vendor-hours'], payload.data);
      setDirty(false);
      setShowErrors(false);
      toast(payload.data?.pending_change ? 'Hours sent for admin approval' : payload.message || 'Your hours are unchanged');
    },
    onError: (e) => toast(e instanceof ApiError ? e.message : 'Could not save hours', 'error'),
  });

  const update = (day: number, change: (row: DayHours) => DayHours) => {
    setDirty(true);
    setRows((current) => current.map((r) => (r.day === day ? change(r) : r)));
  };

  const setHoliday = (day: number, holiday: boolean) =>
    update(day, (r) => {
      const slots = r.slots && r.slots.length > 0 ? r.slots : [{ ...DEFAULT_SLOT }];
      return { ...r, closed: holiday, slots, open: slots[0].open, close: slots[0].close };
    });

  const setSlot = (day: number, index: number, patch: Partial<TimeSlot>) =>
    update(day, (r) => {
      const slots = (r.slots ?? []).map((s, i) => (i === index ? { ...s, ...patch } : s));
      return { ...r, slots, open: slots[0]?.open ?? null, close: slots[0]?.close ?? null };
    });

  const addSlot = (day: number) =>
    update(day, (r) => {
      const slots = r.slots ?? [];
      return { ...r, closed: false, slots: [...slots, suggestNextSlot(slots)] };
    });

  const removeSlot = (day: number, index: number) =>
    update(day, (r) => {
      const slots = (r.slots ?? []).filter((_, i) => i !== index);
      return { ...r, slots, closed: slots.length === 0, open: slots[0]?.open ?? null, close: slots[0]?.close ?? null };
    });

  const applyToAll = (day: number) => {
    const source = rows.find((r) => r.day === day);
    if (!source) return;
    setDirty(true);
    setRows((current) =>
      current.map((r) => ({ ...r, closed: source.closed, slots: (source.slots ?? []).map((s) => ({ ...s })), open: source.open, close: source.close }))
    );
    toast(`${DAY_NAMES[day]}'s hours copied to every day`);
  };

  const submit = () => {
    if (Object.keys(problems).length > 0) {
      setShowErrors(true);
      toast('Please fix the highlighted days', 'error');
      return;
    }
    save.mutate();
  };

  const discard = () => {
    setDirty(false);
    setShowErrors(false);
  };

  if (hoursQ.isLoading) return <Skeleton className="py-6" rows={4} />;
  if (hoursQ.isError) return <ErrorState onRetry={() => void hoursQ.refetch()} />;

  return (
    <Card>
      <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 className="font-bold text-neutral-900">Operating hours</h2>
          <p className="max-w-2xl text-xs text-neutral-500">
            Add up to {maxSlots} time slots a day, for example if you close in the afternoon. Turn on Holiday for a day you stay
            closed. A closing time earlier than the opening time runs past midnight. Changes apply after admin approval.
          </p>
        </div>
        {!readOnly && (
          <div className="flex items-center gap-2">
            {dirty && (
              <Button size="sm" variant="ghost" onClick={discard} disabled={save.isPending}>
                Discard
              </Button>
            )}
            <Button size="sm" loading={save.isPending} disabled={!dirty} onClick={submit}>
              Submit for approval
            </Button>
          </div>
        )}
      </div>

      {pending && (
        <div className="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">
          <p className="flex items-center gap-2 font-semibold">
            <Hourglass className="h-4 w-4" /> Pending admin approval
          </p>
          <p className="mt-0.5 text-xs text-amber-800">
            Sent {pending.submitted_at ? formatDateTime(pending.submitted_at) : 'recently'}. Customers see your current hours until
            an admin approves these:
          </p>
          <ScheduleSummary hours={pending.requested.hours ?? []} />
        </div>
      )}

      {!pending && rejected && (
        <div className="mb-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800" role="status">
          <p className="flex items-center gap-2 font-semibold">
            <XCircle className="h-4 w-4" /> Your last change was not approved
          </p>
          {rejected.review_note && <p className="mt-0.5 text-xs">Reason: {rejected.review_note}</p>}
        </div>
      )}

      <div className="-mx-6 overflow-x-auto px-6">
        <table className="w-full min-w-[760px] text-sm">
          <thead>
            <tr className="border-b border-ink-100 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500">
              <th className="py-2 pr-3">Day</th>
              <th className="py-2 pr-3">Holiday</th>
              {Array.from({ length: maxSlots }, (_, i) => (
                <th key={i} className="py-2 pr-3">
                  Schedule {i + 1}
                </th>
              ))}
              {!readOnly && <th className="py-2" aria-label="Actions" />}
            </tr>
          </thead>
          <tbody className="divide-y divide-ink-100">
            {WEEK_ORDER.map((day) => {
              const row = rows.find((r) => r.day === day);
              if (!row) return null;
              const slots = row.closed ? [] : row.slots ?? [];
              const problem = showErrors ? problems[day] : undefined;
              return (
                <tr key={day} className={problem ? 'bg-red-50/40' : undefined}>
                  <td className="py-3 pr-3 align-top font-medium text-neutral-800">
                    {DAY_NAMES[day]}
                    {problem && <span className="mt-1 block max-w-[10rem] text-xs font-normal text-red-600">{problem}</span>}
                  </td>
                  <td className="py-3 pr-3 align-top">
                    <Switch
                      checked={row.closed}
                      disabled={readOnly}
                      onChange={(holiday) => setHoliday(day, holiday)}
                      label={row.closed ? 'Yes' : 'No'}
                    />
                  </td>
                  {Array.from({ length: maxSlots }, (_, index) => {
                    const slot = slots[index];
                    if (row.closed) {
                      return (
                        <td key={index} className="py-3 pr-3 align-top text-xs text-neutral-400">
                          {index === 0 ? 'Closed all day' : ''}
                        </td>
                      );
                    }
                    if (!slot) {
                      return (
                        <td key={index} className="py-3 pr-3 align-top">
                          {!readOnly && index === slots.length && (
                            <Button size="sm" variant="outline" onClick={() => addSlot(day)}>
                              <Plus className="h-3.5 w-3.5" /> Add time
                            </Button>
                          )}
                        </td>
                      );
                    }
                    return (
                      <td key={index} className="py-3 pr-3 align-top">
                        <div className="flex flex-col gap-1.5">
                          <TimePicker
                            label={`${DAY_NAMES[day]} schedule ${index + 1} opens`}
                            value={slot.open}
                            disabled={readOnly}
                            onChange={(open) => setSlot(day, index, { open })}
                          />
                          <TimePicker
                            label={`${DAY_NAMES[day]} schedule ${index + 1} closes`}
                            value={slot.close}
                            disabled={readOnly}
                            onChange={(close) => setSlot(day, index, { close })}
                          />
                          {!readOnly && slots.length > 1 && (
                            <button
                              type="button"
                              className="inline-flex w-fit items-center gap-1 text-xs text-neutral-500 hover:text-red-600"
                              onClick={() => removeSlot(day, index)}
                            >
                              <X className="h-3 w-3" /> Remove
                            </button>
                          )}
                        </div>
                      </td>
                    );
                  })}
                  {!readOnly && (
                    <td className="py-3 align-top">
                      <Button size="sm" variant="ghost" onClick={() => applyToAll(day)} title={`Use ${DAY_NAMES[day]}'s hours for every day`}>
                        <CopyCheck className="h-3.5 w-3.5" /> Apply to all days
                      </Button>
                    </td>
                  )}
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>

      {!pending && !dirty && (
        <p className="mt-3 text-xs text-neutral-400">These are your approved hours. Customers see them now.</p>
      )}
    </Card>
  );
}
