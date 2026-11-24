/**
 * Meals a dish fits on the customer Food home's time-of-day rail
 * ("Picked for breakfast", "Picked for lunch", ...). A dish with none picked
 * is tagged automatically from its name by the server.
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

/** Toggle one meal chip. */
export function toggleMealTime(current: MealTime[], meal: MealTime): MealTime[] {
  return current.includes(meal) ? current.filter((m) => m !== meal) : normalizeMealTimes([...current, meal]);
}

/** "Breakfast, Lunch" for a list; empty when none. */
export function mealTimesLabel(value: unknown): string {
  const meals = normalizeMealTimes(value);
  return MEAL_TIME_OPTIONS.filter((o) => meals.includes(o.value))
    .map((o) => o.label)
    .join(', ');
}
