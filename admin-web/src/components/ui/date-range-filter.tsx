import { X } from 'lucide-react';

export interface DateRange {
  from: string;
  to: string;
}

const iso = (d: Date) => {
  const local = new Date(d.getTime() - d.getTimezoneOffset() * 60000);
  return local.toISOString().slice(0, 10);
};

function preset(days: number): DateRange {
  const to = new Date();
  const from = new Date();
  from.setDate(from.getDate() - (days - 1));
  return { from: iso(from), to: iso(to) };
}

const PRESETS: { label: string; range: () => DateRange }[] = [
  { label: 'Today', range: () => preset(1) },
  { label: '7 days', range: () => preset(7) },
  { label: '30 days', range: () => preset(30) },
];

/** Inclusive created-at date range with quick presets. Empty strings mean "no bound". */
export function DateRangeFilter({ from, to, onChange }: DateRange & { onChange: (range: DateRange) => void }) {
  const active = from !== '' || to !== '';
  return (
    <div className="flex flex-wrap items-center gap-2">
      <input
        type="date"
        aria-label="From date"
        className="h-10 rounded-lg border border-ink-200 bg-white px-2 text-sm"
        value={from}
        max={to || undefined}
        onChange={(e) => onChange({ from: e.target.value, to })}
      />
      <span className="text-xs text-neutral-400">to</span>
      <input
        type="date"
        aria-label="To date"
        className="h-10 rounded-lg border border-ink-200 bg-white px-2 text-sm"
        value={to}
        min={from || undefined}
        onChange={(e) => onChange({ from, to: e.target.value })}
      />
      <div className="flex gap-1">
        {PRESETS.map((p) => (
          <button
            key={p.label}
            type="button"
            className="h-8 rounded-lg border border-ink-200 bg-white px-2 text-xs font-medium text-neutral-600 hover:bg-ink-50"
            onClick={() => onChange(p.range())}
          >
            {p.label}
          </button>
        ))}
        {active && (
          <button
            type="button"
            aria-label="Clear dates"
            className="flex h-8 w-8 items-center justify-center rounded-lg text-neutral-500 hover:bg-ink-50"
            onClick={() => onChange({ from: '', to: '' })}
          >
            <X className="h-4 w-4" />
          </button>
        )}
      </div>
    </div>
  );
}
