/**
 * Weekly opening hours helpers (backend: WeeklyOperatingHours).
 *
 * Times travel as 24-hour "HH:MM" strings; the screens show and pick them in
 * 12-hour AM/PM form. A day is either a holiday (closed all day) or has up to
 * three time slots (split shifts). A closing time earlier than the opening
 * time runs past midnight.
 */

export interface TimeSlot {
  open: string;
  close: string;
}

/** One weekday's hours. day: 0 = Sunday … 6 = Saturday. */
export interface DayHours {
  day: number;
  open: string | null;
  close: string | null;
  closed: boolean;
  slots?: TimeSlot[];
}

export type Period = 'AM' | 'PM';

export const MAX_SLOTS = 3;

export const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

/** Display order: Monday first, Sunday last. */
export const WEEK_ORDER = [1, 2, 3, 4, 5, 6, 0];

export const DEFAULT_SLOT: TimeSlot = { open: '09:00', close: '22:00' };

const HHMM = /^([01]\d|2[0-3]):([0-5]\d)$/;

export function isTime(value: string | null | undefined): value is string {
  return typeof value === 'string' && HHMM.test(value);
}

/** "18:30" → { hour: 6, minute: 30, period: 'PM' } */
export function to12h(time: string): { hour: number; minute: number; period: Period } {
  const [h, m] = time.split(':').map(Number);
  const period: Period = h >= 12 ? 'PM' : 'AM';
  const hour = h % 12 === 0 ? 12 : h % 12;
  return { hour, minute: m, period };
}

/** (6, 30, 'PM') → "18:30" */
export function from12h(hour: number, minute: number, period: Period): string {
  const h = (hour % 12) + (period === 'PM' ? 12 : 0);
  return `${String(h).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
}

/** "18:30" → "6:30 PM" */
export function formatTime12(time: string | null | undefined): string {
  if (!isTime(time?.slice(0, 5))) return '';
  const { hour, minute, period } = to12h(time!.slice(0, 5));
  return `${hour}:${String(minute).padStart(2, '0')} ${period}`;
}

/** The time slots of a day (sorted by opening time), from `slots` or the older single open/close pair. */
export function slotsOf(row: DayHours): TimeSlot[] {
  if (row.closed) return [];
  if (row.slots && row.slots.length > 0) {
    return row.slots
      .map((s) => ({ open: s.open.slice(0, 5), close: s.close.slice(0, 5) }))
      .sort((a, b) => a.open.localeCompare(b.open));
  }
  if (row.open && row.close) return [{ open: row.open.slice(0, 5), close: row.close.slice(0, 5) }];
  return [];
}

/** Exactly one row per day (0..6) with a `slots` list; missing days are holidays. */
export function normaliseWeek(rows: DayHours[] | undefined | null): DayHours[] {
  return [0, 1, 2, 3, 4, 5, 6].map((day) => {
    const row = rows?.find((r) => Number(r.day) === day);
    const slots = row ? slotsOf(row) : [];
    return withSlots(day, slots);
  });
}

export function withSlots(day: number, slots: TimeSlot[]): DayHours {
  return { day, closed: slots.length === 0, slots, open: slots[0]?.open ?? null, close: slots[0]?.close ?? null };
}

/** "Holiday" or "11:00 AM – 3:00 PM, 6:00 PM – 11:00 PM" */
export function describeDay(row: DayHours): string {
  const slots = slotsOf(row);
  if (slots.length === 0) return 'Holiday';
  return slots.map((s) => `${formatTime12(s.open)} – ${formatTime12(s.close)}`).join(', ');
}

function minutes(time: string): number {
  const [h, m] = time.split(':').map(Number);
  return h * 60 + m;
}

function clock(total: number): string {
  return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
}

/**
 * A sensible next slot for a day: an hour after the last slot closes (never
 * overlapping it), three hours long, ending by 11:59 PM.
 */
export function suggestNextSlot(slots: TimeSlot[]): TimeSlot {
  if (slots.length === 0) return { ...DEFAULT_SLOT };
  const sorted = [...slots].sort((a, b) => a.open.localeCompare(b.open));
  const last = sorted[sorted.length - 1];
  const lastOpen = minutes(last.open);
  const lastClose = minutes(last.close);

  if (lastClose <= lastOpen) {
    // The last slot already runs past midnight: suggest a slot before the first one.
    const end = Math.max(minutes(sorted[0].open) - 60, lastClose + 60);
    return { open: clock(Math.max(end - 180, lastClose)), close: clock(end) };
  }

  // An hour's break after the last slot when the day allows it, otherwise straight after.
  const begin = lastClose + 60 <= 22 * 60 ? lastClose + 60 : lastClose;
  return { open: clock(begin), close: clock(Math.min(begin + 180, 23 * 60 + 59)) };
}

/** Why a day's slots cannot be saved, or null when they are fine. */
export function slotProblem(slots: TimeSlot[]): string | null {
  if (slots.length > MAX_SLOTS) return `A day can have at most ${MAX_SLOTS} time slots.`;
  for (const slot of slots) {
    if (!isTime(slot.open) || !isTime(slot.close)) return 'Choose an opening and closing time.';
    if (slot.open === slot.close) return 'Opening and closing times must be different.';
  }
  const ranges = slots
    .map((s) => {
      const open = minutes(s.open);
      const close = minutes(s.close);
      return [open, close <= open ? close + 1440 : close] as const;
    })
    .sort((a, b) => a[0] - b[0]);
  for (let i = 1; i < ranges.length; i++) {
    if (ranges[i][0] < ranges[i - 1][1]) return 'Time slots overlap. Make each slot start after the previous one ends.';
  }
  return null;
}

/** Problems keyed by day, empty when the whole week can be saved. */
export function weekProblems(rows: DayHours[]): Record<number, string> {
  const problems: Record<number, string> = {};
  for (const row of rows) {
    if (row.closed) continue;
    const slots = row.slots ?? [];
    if (slots.length === 0) {
      problems[row.day] = 'Add a time slot or mark the day as a holiday.';
      continue;
    }
    const problem = slotProblem(slots);
    if (problem) problems[row.day] = problem;
  }
  return problems;
}

/** Request body rows for PUT /vendor/hours. */
export function toPayload(rows: DayHours[]): Array<{ day: number; closed: boolean; slots: TimeSlot[] }> {
  return rows.map((r) => ({
    day: r.day,
    closed: r.closed,
    slots: r.closed ? [] : [...(r.slots ?? [])].sort((a, b) => a.open.localeCompare(b.open)),
  }));
}
