import { Input } from '@/components/ui/input';
import type { WeeklyHoursRow } from '@/repositories/management';

const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
/** Monday-first display order. */
const DISPLAY_ORDER = [1, 2, 3, 4, 5, 6, 0];

export function defaultWeeklyHours(open = '07:00', close = '23:00'): WeeklyHoursRow[] {
  return DISPLAY_ORDER.map((day) => ({ day, open, close, closed: false })).sort((a, b) => a.day - b.day);
}

/** A full 7-day list (missing days closed), with HH:MM times. */
export function normaliseWeeklyHours(rows: WeeklyHoursRow[] | null | undefined, fallbackOpen?: string | null, fallbackClose?: string | null): WeeklyHoursRow[] {
  if (!rows || rows.length === 0) {
    return defaultWeeklyHours((fallbackOpen ?? '').slice(0, 5) || '07:00', (fallbackClose ?? '').slice(0, 5) || '23:00');
  }
  return Array.from({ length: 7 }, (_, day) => {
    const row = rows.find((r) => Number(r.day) === day);
    if (!row) return { day, open: null, close: null, closed: true };
    return {
      day,
      open: row.open ? row.open.slice(0, 5) : null,
      close: row.close ? row.close.slice(0, 5) : null,
      closed: Boolean(row.closed),
    };
  });
}

/** Client-side check mirroring the server rules; returns the first problem or null. */
export function weeklyHoursError(rows: WeeklyHoursRow[]): string | null {
  for (const row of rows) {
    if (row.closed) continue;
    if (!row.open || !row.close) return `${DAY_NAMES[row.day]}: set both opening and closing times or mark it closed.`;
    if (row.open === row.close) return `${DAY_NAMES[row.day]}: opening and closing times must differ.`;
  }
  if (rows.every((r) => r.closed)) return 'At least one day must be open.';
  return null;
}

interface WeeklyHoursEditorProps {
  value: WeeklyHoursRow[];
  onChange: (rows: WeeklyHoursRow[]) => void;
}

/**
 * Per-weekday opening schedule. A closing time earlier than the opening time
 * is an overnight window (e.g. 18:00 → 02:00).
 */
export function WeeklyHoursEditor({ value, onChange }: WeeklyHoursEditorProps) {
  const update = (day: number, patch: Partial<WeeklyHoursRow>) =>
    onChange(value.map((row) => (row.day === day ? { ...row, ...patch } : row)));

  const copyToAll = (source: WeeklyHoursRow) =>
    onChange(value.map((row) => ({ ...row, open: source.open, close: source.close, closed: source.closed })));

  return (
    <div className="divide-y divide-ink-100 rounded-xl border border-ink-100">
      {DISPLAY_ORDER.map((day) => {
        const row = value.find((r) => r.day === day) ?? { day, open: null, close: null, closed: true };
        const overnight = !row.closed && row.open && row.close && row.close < row.open;
        return (
          <div key={day} className="flex flex-wrap items-center gap-3 px-3 py-2">
            <span className="w-24 text-sm font-medium text-neutral-800">{DAY_NAMES[day]}</span>
            <label className="flex items-center gap-1.5 text-xs text-neutral-600">
              <input
                type="checkbox"
                className="h-4 w-4 accent-brand-600"
                checked={!row.closed}
                onChange={(e) =>
                  update(day, e.target.checked ? { closed: false, open: row.open ?? '07:00', close: row.close ?? '23:00' } : { closed: true })
                }
              />
              Open
            </label>
            {row.closed ? (
              <span className="text-xs text-neutral-400">Closed all day</span>
            ) : (
              <>
                <Input
                  type="time"
                  aria-label={`${DAY_NAMES[day]} opens`}
                  className="h-9 w-28"
                  value={row.open ?? ''}
                  onChange={(e) => update(day, { open: e.target.value || null })}
                />
                <span className="text-xs text-neutral-400">to</span>
                <Input
                  type="time"
                  aria-label={`${DAY_NAMES[day]} closes`}
                  className="h-9 w-28"
                  value={row.close ?? ''}
                  onChange={(e) => update(day, { close: e.target.value || null })}
                />
                {overnight && <span className="text-xs text-amber-600">overnight</span>}
              </>
            )}
            <button type="button" className="ml-auto text-xs font-semibold text-brand-700 hover:underline" onClick={() => copyToAll(row)}>
              Copy to all days
            </button>
          </div>
        );
      })}
    </div>
  );
}
