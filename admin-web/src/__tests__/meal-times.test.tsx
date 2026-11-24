import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, fireEvent } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';
import { DEFAULT_MEAL_WINDOWS, mealWindowsError, parseMealWindows } from '@/lib/mealTimes';

const windowsSetting = {
  id: 77,
  group: 'recommendations',
  key: 'meal_time_windows',
  label: 'Meal time windows',
  help_text: 'When the Food home switches between breakfast, lunch, evening snack and dinner picks.',
  value: JSON.stringify(DEFAULT_MEAL_WINDOWS),
  type: 'json',
  is_public: false,
  options: null,
  sort_order: 10,
};

const dish = {
  id: 501,
  name: 'Chicken Kassa',
  type: 'food',
  price: '233.00',
  is_active: true,
  is_available: true,
  meal_times: ['dinner'],
  meal_times_inferred: true,
  vendor: { id: 3, business_name: 'Dalma Ghara' },
  category: { id: 2, name: 'Main Course' },
  inventory: null,
};

describe('meal time windows', () => {
  it('reads the stored windows and applies the API rules', () => {
    expect(parseMealWindows('not json')).toEqual(DEFAULT_MEAL_WINDOWS);
    expect(mealWindowsError(DEFAULT_MEAL_WINDOWS)).toBeNull();
    expect(mealWindowsError({ ...DEFAULT_MEAL_WINDOWS, lunch: { start: '10:00', end: '16:00' } })).toBe('Breakfast and Lunch overlap.');
    expect(mealWindowsError({ ...DEFAULT_MEAL_WINDOWS, snacks: { start: '16:00', end: '16:00' } })).toBe('Evening snacks: start and end must differ.');
  });
});

describe('admin meal times', () => {
  beforeEach(() => signInAs());

  it('edits the meal windows in Settings and saves them as JSON', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/app-settings': [windowsSetting],
      'PUT /admin/app-settings/77': (call: { body: unknown }) => ({ ...windowsSetting, value: (call.body as { value: string }).value }),
    });
    renderApp('/settings');

    const lunchStart = await screen.findByLabelText('Lunch starts');
    expect(screen.getByLabelText('Dinner ends')).toHaveValue('05:00');

    // An overlap is flagged right away.
    fireEvent.change(lunchStart, { target: { value: '10:00' } });
    expect(await screen.findByRole('alert')).toHaveTextContent('Breakfast and Lunch overlap.');

    fireEvent.change(screen.getByLabelText('Breakfast ends'), { target: { value: '10:00' } });
    await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());

    await userEvent.click(screen.getByRole('button', { name: /^Save/ }));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'PUT' && c.path === '/admin/app-settings/77')).toBe(true));
    const put = api.calls.find((c) => c.method === 'PUT' && c.path === '/admin/app-settings/77');
    const saved = JSON.parse((put?.body as { value: string }).value);
    expect(saved.breakfast).toEqual({ start: '05:00', end: '10:00' });
    expect(saved.lunch).toEqual({ start: '10:00', end: '16:00' });
  });

  it('sets the meal times of a food dish from the products list', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/products': page([dish]),
      'PUT /admin/products/501/meal-times': { ...dish, meal_times: ['lunch', 'dinner'], meal_times_inferred: false },
    });
    renderApp('/products');

    expect(await screen.findByText('Dinner (auto)')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Meal times' }));

    const dinner = await screen.findByRole('button', { name: 'Dinner' });
    expect(dinner).toHaveAttribute('aria-pressed', 'true');
    await userEvent.click(screen.getByRole('button', { name: 'Lunch' }));
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() =>
      expect(api.calls.find((c) => c.method === 'PUT' && c.path === '/admin/products/501/meal-times')?.body).toEqual({
        meal_times: ['lunch', 'dinner'],
      }),
    );
  });
});
