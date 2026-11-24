/**
 * Meal of the day (breakfast / lunch / evening snacks / dinner) for the Food
 * home's time-of-day surfaces: the "Picked for you" rail and the
 * "Suggested for you" meal card.
 *
 * The backend decides the meal (admin-configurable windows, India time) and
 * says when it ends (`period_ends_at`). A small clock here turns that into a
 * number that changes when the meal changes, so those queries are keyed by
 * the meal and refetch on their own: checked every minute and whenever the
 * app comes back to the foreground. Without a server end time it falls back
 * to the default windows computed locally.
 */
import { useEffect, useSyncExternalStore } from 'react';
import { AppState } from 'react-native';

export type MealPeriod = 'breakfast' | 'lunch' | 'snacks' | 'dinner';

export const MEAL_PERIODS: MealPeriod[] = ['breakfast', 'lunch', 'snacks', 'dinner'];

export const MEAL_NAMES: Record<MealPeriod, string> = {
  breakfast: 'Breakfast',
  lunch: 'Lunch',
  snacks: 'Evening snacks',
  dinner: 'Dinner',
};

/** Mirrors the backend defaults (MealTimes::DEFAULT_WINDOWS), India time. */
export const DEFAULT_MEAL_WINDOWS: Record<MealPeriod, { start: string; end: string }> = {
  breakfast: { start: '05:00', end: '11:00' },
  lunch: { start: '11:00', end: '16:00' },
  snacks: { start: '16:00', end: '19:00' },
  dinner: { start: '19:00', end: '05:00' },
};

const IST_OFFSET_MINUTES = 330;

export function asMealPeriod(value: unknown): MealPeriod | null {
  return typeof value === 'string' && (MEAL_PERIODS as string[]).includes(value) ? (value as MealPeriod) : null;
}

const toMinutes = (time: string): number => {
  const [h, m] = time.split(':').map(Number);
  return h * 60 + m;
};

/** The meal in force at `date` for the given windows (India time). */
export function mealPeriodAt(date: Date, windows = DEFAULT_MEAL_WINDOWS): MealPeriod {
  const minute = (date.getUTCHours() * 60 + date.getUTCMinutes() + IST_OFFSET_MINUTES) % 1440;
  for (const period of MEAL_PERIODS) {
    const start = toMinutes(windows[period].start);
    const end = toMinutes(windows[period].end);
    const inside = start < end ? minute >= start && minute < end : minute >= start || minute < end;
    if (inside) return period;
  }
  return 'dinner';
}

/** Rail title: the meal when the picks match it, otherwise the generic one. */
export function mealRailTitle(period: MealPeriod | null, matched: boolean, fallback = 'Picked for you'): string {
  if (!period || !matched) return fallback;
  return `Picked for ${MEAL_NAMES[period].toLowerCase()}`;
}

/* ------------------------------------------------------------------ */
/* Meal clock                                                          */
/* ------------------------------------------------------------------ */

let epoch = 0;
let endsAt: number | null = null;
let localPeriod: MealPeriod = mealPeriodAt(new Date());
const listeners = new Set<() => void>();

const notify = () => listeners.forEach((l) => l());

/** Remember when the meal the server just answered for ends. */
export function reportMealPeriodEnd(iso: string | null | undefined): void {
  if (!iso) return;
  const t = Date.parse(iso);
  if (Number.isFinite(t) && t > Date.now()) endsAt = t;
}

/**
 * Advance the clock when the meal has changed. Returns true when it did, so
 * every query keyed by {@link useMealClock} refetches.
 */
export function checkMealClock(now: number = Date.now()): boolean {
  const current = mealPeriodAt(new Date(now));
  const expired = endsAt !== null ? now >= endsAt : current !== localPeriod;
  if (!expired) return false;
  endsAt = null;
  localPeriod = current;
  epoch += 1;
  notify();
  return true;
}

export function mealClockEpoch(): number {
  return epoch;
}

/** Test helper: back to a fresh clock. */
export function resetMealClock(now: number = Date.now()): void {
  epoch = 0;
  endsAt = null;
  localPeriod = mealPeriodAt(new Date(now));
}

const subscribe = (listener: () => void) => {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
};

/** How often the clock is checked while the app is open. */
export const MEAL_CLOCK_INTERVAL_MS = 60 * 1000;

/**
 * A number that changes whenever the meal changes; put it in the query key of
 * anything that depends on the meal. Rechecked every minute and on focus.
 */
export function useMealClock(): number {
  useEffect(() => {
    checkMealClock();
    const timer = setInterval(() => checkMealClock(), MEAL_CLOCK_INTERVAL_MS);
    const sub = AppState.addEventListener('change', (state) => {
      if (state === 'active') checkMealClock();
    });
    return () => {
      clearInterval(timer);
      sub.remove();
    };
  }, []);
  return useSyncExternalStore(subscribe, mealClockEpoch, mealClockEpoch);
}
