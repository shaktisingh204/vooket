import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mealTimesLabel, normalizeMealTimes, toggleMealTime } from './mealTimes.ts';

test('meal chips keep known meals in the order of the day', () => {
  assert.deepEqual(normalizeMealTimes(['dinner', 'brunch', 'breakfast', 'dinner']), ['breakfast', 'dinner']);
  assert.deepEqual(normalizeMealTimes(null), []);
});

test('toggling a chip adds or removes that meal', () => {
  assert.deepEqual(toggleMealTime(['dinner'], 'lunch'), ['lunch', 'dinner']);
  assert.deepEqual(toggleMealTime(['lunch', 'dinner'], 'lunch'), ['dinner']);
});

test('the label names each meal', () => {
  assert.equal(mealTimesLabel(['snacks', 'breakfast']), 'Breakfast, Evening snacks');
  assert.equal(mealTimesLabel([]), '');
});
