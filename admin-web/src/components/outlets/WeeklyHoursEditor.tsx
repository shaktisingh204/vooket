import { Input } from '@/components/ui/input';
import type { WeeklyHoursRow, WeeklyHoursSlot } from '@/repositories/management';

const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
/** Monday-first display order. */
const DISPLAY_ORDER = [1, 2, 3, 4, 5, 6, 0];
/** Most time slots (split shifts) a day can have; matches the server. */
export const MAX_SLOTS_PER_DAY = 3;

const toMinutes = (time: string) => {
  const [h, m] = time.split(':').map(Number);
  return h * 60 + m;
};
const toClock = (total: number) => {
  const clamped = Math.max(0, Math.min(total, 23 * 60 + 59));
  return `${String(Math.floor(clamped / 60)).padStart(2, '0')}:${String(clamped % 60).padStart(2, '0')}`;
};

/** A day row with `open` / `close` mirroring its first slot. */
function withSlots(row: WeeklyHoursRow, slots: WeeklyHoursSlot[]): WeeklyHoursRow {
  return { ...row, slots, open: slots[0]?.open ?? null, close: slots[0]?.close ?? null };
}

/** The slots of a stored or edited row: its `slots`, else the single open / close pair. */
export function slotsOf(row: Pick<WeeklyHoursRow, 'open' | 'close' | 'closed' | 'slots'>): WeeklyHoursSlot[] {
  if (row.closed) return [];
  if (row.slots && row.slots.length > 0) {
    return row.slots.map((s) => ({ open: (s.open ?? '').slice(0, 5), close: (s.close ?? '').slice(0, 5) }));
  }
  return row.open && row.close ? [{ open: row.open.slice(0, 5), close: row.close.slice(0, 5) }] : [];
}

export function defaultWeeklyHours(open = '07:00', close = '23:00'): WeeklyHoursRow[] {
  return DISPLAY_ORDER.map((day) => ({ day, open, close, closed: false, slots: [{ open, close }] })).sort((a, b) => a.day - b.day);
}

/** A full 7-day list (missing days closed), with HH:MM times and every slot kept. */
export function normaliseWeeklyHours(rows: WeeklyHoursRow[] | null | undefined, fallbackOpen?: string | null, fallbackClose?: string | null): WeeklyHoursRow[] {
  if (!rows || rows.length === 0) {
    return defaultWeeklyHours((fallbackOpen ?? '').slice(0, 5) || '07:00', (fallbackClose ?? '').slice(0, 5) || '23:00');
  }
  return Array.from({ length: 7 }, (_, day) => {
    const row = rows.find((r) => Number(r.day) === day);
    if (!row) return { day, open: null, close: null, closed: true, slots: [] };
    const closed = Boolean(row.closed);
    const slots = slotsOf({ ...row, closed });
    return withSlots({ day, open: null, close: null, closed: closed || slots.length === 0 }, slots);
  });
}

/** Whether any two slots of a day overlap (an overnight slot runs on past midnight). */
function slotsOverlap(slots: WeeklyHoursSlot[]): boolean {
  const ranges = slots
    .map((s) => {
      const open = toMinutes(s.open);
      const close = toMinutes(s.close);
      return [open, close <= open ? close + 1440 : close] as const;
    })
    .sort((a, b) => a[0] - b[0]);
  return ranges.some((range, i) => i > 0 && range[0] < ranges[i - 1][1]);
}

/** Client-side check mirroring the server rules; returns the first problem or null. */
export function weeklyHoursError(rows: WeeklyHoursRow[]): string | null {
  for (const row of rows) {
    if (row.closed) continue;
    const slots = row.slots && row.slots.length > 0 ? row.slots : [{ open: row.open ?? '', close: row.close ?? '' }];
    if (slots.length > MAX_SLOTS_PER_DAY) return `${DAY_NAMES[row.day]}: at most ${MAX_SLOTS_PER_DAY} time slots a day.`;
    for (const slot of slots) {
      if (!slot.open || !slot.close) return `${DAY_NAMES[row.day]}: set both opening and closing times or mark it closed.`;
      if (slot.open === slot.close) return `${DAY_NAMES[row.day]}: opening and closing times must differ.`;
    }
    if (slotsOverlap(slots)) return `${DAY_NAMES[row.day]}: the time slots must not overlap.`;
  }
  if (rows.every((r) => r.closed)) return 'At least one day must be open.';
  return null;
}

/** Request rows: closed days carry no times, open days their sorted slots. */
export function weeklyHoursPayload(rows: WeeklyHoursRow[]): WeeklyHoursRow[] {
  return rows.map((row) => {
    if (row.closed) return { day: row.day, open: null, close: null, closed: true, slots: [] };
    const slots = [...slotsOf(row)].sort((a, b) => a.open.localeCompare(b.open));
    return withSlots({ day: row.day, open: null, close: null, closed: false }, slots);
  });
}

/** A sensible next slot after the day's last one (an hour's break when it fits). */
function nextSlot(slots: WeeklyHoursSlot[]): WeeklyHoursSlot {
  if (slots.length === 0) return { open: '07:00', close: '23:00' };
  const last = [...slots].sort((a, b) => a.open.localeCompare(b.open))[slots.length - 1];
  const lastClose = toMinutes(last.close);
  if (lastClose <= toMinutes(last.open)) return { open: toClock(lastClose + 60), close: toClock(lastClose + 240) };
  const begin = lastClose + 60 <= 22 * 60 ? lastClose + 60 : lastClose;
  return { open: toClock(begin), close: toClock(begin + 180) };
}

interface WeeklyHoursEditorProps {
  value: WeeklyHoursRow[];
  onChange: (rows: WeeklyHoursRow[]) => void;
}

/**
 * Per-weekday opening schedule with up to three time slots a day (split
 * shifts, as the vendor panel saves them). A closing time earlier than the
 * opening time is an overnight window (e.g. 18:00 → 02:00).
 */
export function WeeklyHoursEditor({ value, onChange }: WeeklyHoursEditorProps) {
  const update = (day: number, change: (row: WeeklyHoursRow) => WeeklyHoursRow) =>
    onChange(value.map((row) => (row.day === day ? change(row) : row)));

  const setSlot = (day: number, index: number, patch: Partial<WeeklyHoursSlot>) =>
    update(day, (row) => withSlots(row, slotsOf(row).map((s, i) => (i === index ? { ...s, ...patch } : s))));

  const addSlot = (day: number) => update(day, (row) => withSlots({ ...row, closed: false }, [...slotsOf(row), nextSlot(slotsOf(row))]));

  const removeSlot = (day: number, index: number) =>
    update(day, (row) => {
      const slots = slotsOf(row).filter((_, i) => i !== index);
      return withSlots({ ...row, closed: slots.length === 0 }, slots);
    });

  const setOpen = (day: number, open: boolean) =>
    update(day, (row) => {
      if (!open) return { ...row, closed: true };
      const kept = row.slots && row.slots.length > 0 ? slotsOf({ ...row, closed: false }) : [];
      return withSlots({ ...row, closed: false }, kept.length > 0 ? kept : [{ open: row.open ?? '07:00', close: row.close ?? '23:00' }]);
    });

  const copyToAll = (source: WeeklyHoursRow) => {
    const slots = slotsOf(source);
    onChange(value.map((row) => withSlots({ ...row, closed: source.closed }, slots.map((s) => ({ ...s })))));
  };

  return (
    <div className="divide-y divide-ink-100 rounded-xl border border-ink-100">
      {DISPLAY_ORDER.map((day) => {
        const row = value.find((r) => r.day === day) ?? { day, open: null, close: null, closed: true };
        const slots = slotsOf(row);
        return (
          <div key={day} className="flex flex-wrap items-start gap-3 px-3 py-2">
            <span className="w-24 pt-2 text-sm font-medium text-neutral-800">{DAY_NAMES[day]}</span>
            <label className="flex items-center gap-1.5 pt-2 text-xs text-neutral-600">
              <input
                type="checkbox"
                className="h-4 w-4 accent-brand-600"
                checked={!row.closed}
                onChange={(e) => setOpen(day, e.target.checked)}
              />
              Open
            </label>
            {row.closed ? (
              <span className="pt-2 text-xs text-neutral-400">Closed all day</span>
            ) : (
              <div className="flex flex-col gap-1.5">
                {slots.map((slot, index) => {
                  const overnight = slot.open && slot.close && slot.close < slot.open;
                  const label = slots.length > 1 ? `${DAY_NAMES[day]} slot ${index + 1}` : DAY_NAMES[day];
                  return (
                    <div key={index} className="flex flex-wrap items-center gap-2">
                      <Input
                        type="time"
                        aria-label={`${label} opens`}
                        className="h-9 w-28"
                        value={slot.open}
                        onChange={(e) => setSlot(day, index, { open: e.target.value })}
                      />
                      <span className="text-xs text-neutral-400">to</span>
                      <Input
                        type="time"
                        aria-label={`${label} closes`}
                        className="h-9 w-28"
                        value={slot.close}
                        onChange={(e) => setSlot(day, index, { close: e.target.value })}
                      />
                      {overnight && <span className="text-xs text-amber-600">overnight</span>}
                      {slots.length > 1 && (
                        <button
                          type="button"
                          aria-label={`Remove ${label}`}
                          className="text-xs font-semibold text-red-600 hover:underline"
                          onClick={() => removeSlot(day, index)}
                        >
                          Remove
                        </button>
                      )}
                    </div>
                  );
                })}
                {slots.length < MAX_SLOTS_PER_DAY && (
                  <button
                    type="button"
                    aria-label={`Add a time slot on ${DAY_NAMES[day]}`}
                    className="self-start text-xs font-semibold text-brand-700 hover:underline"
                    onClick={() => addSlot(day)}
                  >
                    + Add time slot
                  </button>
                )}
              </div>
            )}
            <button type="button" className="ml-auto pt-2 text-xs font-semibold text-brand-700 hover:underline" onClick={() => copyToAll(row)}>
              Copy to all days
            </button>
          </div>
        );
      })}
    </div>
  );
}
