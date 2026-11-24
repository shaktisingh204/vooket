/**
 * Meal of the day (breakfast / lunch / evening snacks / dinner) for the Food
 * home's time-of-day picks. Mirrors the customer app's
 * `features/ai/mealPeriod.ts`.
 *
 * The backend decides the meal from the admin-configured windows (India
 * time) and says when it ends (`period_ends_at`). The clock below turns that
 * into a number that changes when the meal changes, so the picks query is
 * keyed by the meal and refetches by itself: checked every minute and when
 * the tab regains focus. Without a server end time it falls back to the
 * default windows computed locally.
 */
import { useEffect, useSyncExternalStore } from 'react';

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

/** Section title: the meal when the picks match it, otherwise the generic one. */
export function mealRailTitle(period: MealPeriod | null, matched: boolean): string {
  if (!period || !matched) return 'Picked for you';
  return `Picked for ${MEAL_NAMES[period].toLowerCase()}`;
}

let epoch = 0;
let endsAt: number | null = null;
let localPeriod: MealPeriod = mealPeriodAt(new Date());
const listeners = new Set<() => void>();

/** Remember when the meal the server just answered for ends. */
export function reportMealPeriodEnd(iso: string | null | undefined): void {
  if (!iso) return;
  const t = Date.parse(iso);
  if (Number.isFinite(t) && t > Date.now()) endsAt = t;
}

/** Advance the clock when the meal has changed; true when it did. */
export function checkMealClock(now: number = Date.now()): boolean {
  const current = mealPeriodAt(new Date(now));
  const expired = endsAt !== null ? now >= endsAt : current !== localPeriod;
  if (!expired) return false;
  endsAt = null;
  localPeriod = current;
  epoch += 1;
  listeners.forEach((l) => l());
  return true;
}

const subscribe = (listener: () => void) => {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
};

const getEpoch = () => epoch;

/**
 * A number that changes whenever the meal changes; put it in the query key of
 * anything that depends on the meal. Rechecked every minute and on focus.
 */
export function useMealClock(): number {
  useEffect(() => {
    const check = () => {
      checkMealClock();
    };
    const onVisibility = () => {
      if (document.visibilityState === 'visible') check();
    };
    check();
    const timer = window.setInterval(check, 60 * 1000);
    window.addEventListener('focus', check);
    document.addEventListener('visibilitychange', onVisibility);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener('focus', check);
      document.removeEventListener('visibilitychange', onVisibility);
    };
  }, []);
  return useSyncExternalStore(subscribe, getEpoch, getEpoch);
}
