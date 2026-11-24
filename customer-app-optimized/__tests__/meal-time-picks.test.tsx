import { act, screen } from '@testing-library/react-native';
import { AiRecommendedRail, AiSuggestionCards } from '@/features/ai';
import { useAuthStore } from '@/features/auth/store/authStore';
import {
  checkMealClock,
  mealClockEpoch,
  mealPeriodAt,
  mealRailTitle,
  reportMealPeriodEnd,
  resetMealClock,
} from '@/features/ai/mealPeriod';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { product } from './support/fixtures';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

/** India time on 16 Nov 2026 as a Date. */
const ist = (hhmm: string) => new Date(`2026-11-16T${hhmm}:00+05:30`);

const dish = (id: number, name: string) => ({ ...product, id, name, type: 'food' });

describe('meal of the day', () => {
  it('follows the default windows with dinner wrapping past midnight', () => {
    expect(mealPeriodAt(ist('04:59'))).toBe('dinner');
    expect(mealPeriodAt(ist('05:00'))).toBe('breakfast');
    expect(mealPeriodAt(ist('11:00'))).toBe('lunch');
    expect(mealPeriodAt(ist('16:00'))).toBe('snacks');
    expect(mealPeriodAt(ist('19:00'))).toBe('dinner');
    expect(mealPeriodAt(ist('00:30'))).toBe('dinner');
  });

  it('names the meal only when the picks match it', () => {
    expect(mealRailTitle('lunch', true)).toBe('Picked for lunch');
    expect(mealRailTitle('snacks', true)).toBe('Picked for evening snacks');
    expect(mealRailTitle('lunch', false)).toBe('Picked for you');
  });

  it('moves the clock on when the server-reported meal ends', () => {
    const now = ist('10:58').getTime();
    resetMealClock(now);
    reportMealPeriodEnd(new Date(Date.now() + 60_000).toISOString());
    const start = mealClockEpoch();

    expect(checkMealClock(Date.now())).toBe(false);
    expect(checkMealClock(Date.now() + 61_000)).toBe(true);
    expect(mealClockEpoch()).toBe(start + 1);
  });
});

describe('Food home time-of-day surfaces', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
  });

  afterAll(() => {
    useAuthStore.setState({ user: null, isAuthenticated: false });
  });

  it('titles the rail with the meal and its picks, and refetches when the meal changes', async () => {
    let period = 'breakfast';
    const api = mockApi({
      'GET /ai/recommendations': () => ({
        items: period === 'breakfast' ? [dish(1, 'Idli Sambar'), dish(2, 'Masala Dosa'), dish(3, 'Poha')] : [dish(4, 'Veg Thali')],
        reason: 'Based on your orders and activity',
        label: period === 'breakfast' ? 'Breakfast picks for right now' : 'Lunch picks for right now',
        meal_period: period,
        matched_meal: true,
        period_ends_at: new Date(Date.now() + 60 * 60 * 1000).toISOString(),
      }),
    });

    renderScreen(<AiRecommendedRail vertical="food" title="Picked for you" />);

    expect(await screen.findByText('PICKED FOR BREAKFAST')).toBeTruthy();
    expect(screen.getByText('Breakfast picks for right now')).toBeTruthy();
    expect(screen.getByTestId('meal-icon-breakfast')).toBeTruthy();
    expect(screen.queryByText('Veg Thali')).toBeNull();

    // 11:00 arrives: the meal clock moves on and the rail is fetched again.
    period = 'lunch';
    await act(async () => {
      checkMealClock(Date.now() + 2 * 60 * 60 * 1000);
    });

    expect(await screen.findByText('PICKED FOR LUNCH')).toBeTruthy();
    expect(screen.getByText('Lunch picks for right now')).toBeTruthy();
    expect(screen.getByTestId('meal-icon-lunch')).toBeTruthy();
    expect(api.calls.filter((c) => c.path === '/ai/recommendations')).toHaveLength(2);
  });

  it('says "Popular near you" when too few dishes fit the meal', async () => {
    mockApi({
      'GET /ai/recommendations': {
        items: [dish(5, 'Samosa'), dish(6, 'Chicken Biryani')],
        reason: 'Evening snack picks',
        label: 'Popular near you',
        meal_period: 'snacks',
        matched_meal: false,
        period_ends_at: null,
      },
    });

    renderScreen(<AiRecommendedRail vertical="food" title="Picked for you" />);

    expect(await screen.findByText('PICKED FOR YOU')).toBeTruthy();
    expect(screen.getByText('Popular near you')).toBeTruthy();
    expect(screen.queryByTestId('meal-icon-snacks')).toBeNull();
  });

  it('shows the meal icon on the "Suggested for you" meal card', async () => {
    mockApi({
      'GET /ai/suggestions': [
        {
          type: 'meal_time',
          title: 'Dinner time',
          body: 'Dinner picks for right now',
          meal_period: 'dinner',
          matched_meal: true,
          items: [dish(7, 'Butter Naan')],
          action: { type: 'browse', vertical: 'food' },
        },
      ],
    });

    renderScreen(<AiSuggestionCards context="food" />);

    expect(await screen.findByText('Dinner time')).toBeTruthy();
    expect(screen.getByText('Dinner picks for right now')).toBeTruthy();
    expect(screen.getByTestId('meal-icon-dinner')).toBeTruthy();
  });
});
