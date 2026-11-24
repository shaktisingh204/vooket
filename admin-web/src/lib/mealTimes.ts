/**
 * Meals a food dish fits on the customer Food home's time-of-day rail, and
 * the admin-configurable windows (Settings > recommendations) that decide
 * which meal is "now" (24-hour India time; a window ending before it starts
 * runs past midnight).
 */
export type MealTime = 'breakfast' | 'lunch' | 'snacks' | 'dinner';

export const MEAL_TIME_OPTIONS: { value: MealTime; label: string }[] = [
  { value: 'breakfast', label: 'Breakfast' },
  { value: 'lunch', label: 'Lunch' },
  { value: 'snacks', label: 'Evening snacks' },
  { value: 'dinner', label: 'Dinner' },
];

const ORDER: MealTime[] = MEAL_TIME_OPTIONS.map((o) => o.value);

/** Known meals only, unique, in the order of the day. */
export function normalizeMealTimes(value: unknown): MealTime[] {
  if (!Array.isArray(value)) return [];
  return ORDER.filter((meal) => value.includes(meal));
}

export function toggleMealTime(current: MealTime[], meal: MealTime): MealTime[] {
  return current.includes(meal) ? current.filter((m) => m !== meal) : normalizeMealTimes([...current, meal]);
}

export function mealTimesLabel(value: unknown): string {
  const meals = normalizeMealTimes(value);
  return MEAL_TIME_OPTIONS.filter((o) => meals.includes(o.value))
    .map((o) => o.label)
    .join(', ');
}

export type MealWindows = Record<MealTime, { start: string; end: string }>;

/** Mirrors the backend defaults (MealTimes::DEFAULT_WINDOWS). */
export const DEFAULT_MEAL_WINDOWS: MealWindows = {
  breakfast: { start: '05:00', end: '11:00' },
  lunch: { start: '11:00', end: '16:00' },
  snacks: { start: '16:00', end: '19:00' },
  dinner: { start: '19:00', end: '05:00' },
};

/** Read the stored setting value; anything unreadable falls back to the defaults. */
export function parseMealWindows(value: string | null | undefined): MealWindows {
  try {
    const raw = JSON.parse(value ?? '') as Partial<Record<MealTime, { start?: unknown; end?: unknown }>>;
    const out = { ...DEFAULT_MEAL_WINDOWS };
    for (const meal of ORDER) {
      const w = raw?.[meal];
      if (w && typeof w.start === 'string' && typeof w.end === 'string') out[meal] = { start: w.start, end: w.end };
    }
    return out;
  } catch {
    return { ...DEFAULT_MEAL_WINDOWS };
  }
}

const toMinutes = (time: string): number | null => {
  const m = /^([01]?\d|2[0-3]):([0-5]\d)$/.exec(time.trim());
  return m ? Number(m[1]) * 60 + Number(m[2]) : null;
};

/**
 * Same rules the API enforces: valid HH:MM, start differs from end, and no
 * minute belongs to two meals. Returns the first problem, or null.
 */
export function mealWindowsError(windows: MealWindows): string | null {
  const owner = new Map<number, MealTime>();
  for (const option of MEAL_TIME_OPTIONS) {
    const start = toMinutes(windows[option.value].start);
    const end = toMinutes(windows[option.value].end);
    if (start === null || end === null) return `${option.label}: use 24-hour HH:MM times.`;
    if (start === end) return `${option.label}: start and end must differ.`;
    const length = (end - start + 1440) % 1440;
    for (let i = 0; i < length; i++) {
      const minute = (start + i) % 1440;
      const other = owner.get(minute);
      if (other) {
        const otherLabel = MEAL_TIME_OPTIONS.find((o) => o.value === other)?.label ?? other;
        return `${otherLabel} and ${option.label} overlap.`;
      }
      owner.set(minute, option.value);
    }
  }
  return null;
}
