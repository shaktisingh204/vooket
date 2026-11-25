import { act, fireEvent, screen, waitFor } from '@testing-library/react-native';
import * as Haptics from 'expo-haptics';
import FoodHome from '../app/food/index';
import { useAuthStore } from '@/features/auth/store/authStore';
import { Screen } from '@/shared/components/Screen';
import { AppHeader } from '@/shared/components/AppHeader';
import { SearchBar } from '@/shared/components/SearchBar';
import { FoodCategories, VegModeToggle } from '@/modules/food/components/food';
import { hintsFromCategories } from '@/shared/hooks/useSearchHints';
import { pickActiveOrder } from '@/shared/hooks/useActiveOrders';
import { Text } from 'react-native';
import { mockApi } from './support/mockApi';
import { router, setPathname } from './support/router';
import { renderScreen } from './support/render';
import { page, restaurant } from './support/fixtures';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const homeRoutes = (extra: Record<string, unknown> = {}) => ({
  'GET /app-config': {},
  'GET /discovery/home': { recommended_restaurants: [], food: {} },
  'GET /food/categories': [
    { id: 1, name: 'Biryani', slug: 'biryani', image: '/storage/categories/biryani.webp' },
    { id: 2, name: 'Rasagola', slug: 'rasagola', image: null },
  ],
  'GET /banners': [],
  'GET /food/restaurants': page([restaurant]),
  'GET /zone-weather': { mode: 'normal', label: 'Normal', is_active: false, message: null, eta_buffer_minutes: 0, surcharge: { food: 0, grocery: 0 }, zone_id: 1 },
  ...extra,
});

const preparing = {
  kind: 'food',
  id: 501,
  status: 'PREPARING',
  status_text: 'Preparing your order',
  title: 'Spice Route Kitchen',
  image: null,
};

afterEach(() => {
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

describe('Home bottom navigation', () => {
  it('shows the Food / Grocery / Rides switcher on a home route', () => {
    setPathname('/food');
    mockApi(homeRoutes());
    renderScreen(
      <Screen header={null}>
        <Text>Body</Text>
      </Screen>,
    );
    expect(screen.getByText('Food')).toBeOnTheScreen();
  });

  it('hides the switcher on inner screens even when a screen asks for it', () => {
    setPathname('/orders');
    mockApi(homeRoutes());
    renderScreen(
      <Screen header={null} bottomNav>
        <Text>Body</Text>
      </Screen>,
    );
    expect(screen.queryByText('Food')).toBeNull();
  });
});

describe('Active order tracking card', () => {
  it('floats a Track order card above the home navigation for a live order', async () => {
    setPathname('/food');
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    const api = mockApi(homeRoutes({ 'GET /active-orders': { orders: [preparing], ride: null } }));
    renderScreen(<FoodHome />);

    expect(await screen.findByText('Preparing your order')).toBeOnTheScreen();
    expect(screen.getByText('Track order')).toBeOnTheScreen();
    fireEvent.press(screen.getByTestId('active-order-card'));
    expect(router.push).toHaveBeenCalledWith('/order/501');
    expect(api.calls.map((c) => c.path)).toContain('/active-orders');
  });

  it('never asks for live orders as a guest', async () => {
    setPathname('/food');
    const api = mockApi(homeRoutes());
    renderScreen(<FoodHome />);
    expect(await screen.findByText('Spice Route Kitchen')).toBeOnTheScreen();
    expect(api.calls.map((c) => c.path)).not.toContain('/active-orders');
    expect(screen.queryByTestId('active-order-card')).toBeNull();
  });

  it('prefers the live record of the home it is shown on', () => {
    const ride = { ...preparing, kind: 'ride' as const, id: 9, status_text: 'Driver arriving', title: 'Ride to Airport' };
    const data = { orders: [preparing as never], ride: ride as never };
    expect(pickActiveOrder(data, 'rides')).toEqual({ card: ride, more: 1 });
    expect(pickActiveOrder(data, 'food')?.card.id).toBe(501);
    expect(pickActiveOrder({ orders: [], ride: null }, 'food')).toBeNull();
  });
});

describe('Weather banner', () => {
  it('shows the zone weather message on the Food home', async () => {
    setPathname('/food');
    mockApi(
      homeRoutes({
        'GET /zone-weather': {
          mode: 'rain',
          label: 'Rain',
          is_active: true,
          message: "It's raining in your area — deliveries may take longer.",
          eta_buffer_minutes: 10,
          surcharge: { food: 20, grocery: 20 },
          zone_id: 1,
        },
      }),
    );
    renderScreen(<FoodHome />);
    expect(await screen.findByText("It's raining in your area — deliveries may take longer.")).toBeOnTheScreen();
    expect(screen.getByText('Up to 10 min extra.')).toBeOnTheScreen();
  });

  it('shows nothing in normal weather', async () => {
    setPathname('/food');
    mockApi(homeRoutes());
    renderScreen(<FoodHome />);
    expect(await screen.findByText('Spice Route Kitchen')).toBeOnTheScreen();
    expect(screen.queryByTestId('weather-banner')).toBeNull();
  });
});

describe('Help in the home header', () => {
  it('offers the AI assistant and a human', () => {
    setPathname('/food');
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    mockApi(homeRoutes());
    renderScreen(<AppHeader variant="themed" />);

    fireEvent.press(screen.getByLabelText('Help'));
    expect(screen.getByText('Chat with AI assistant (instant)')).toBeOnTheScreen();
    expect(screen.getByText('Talk to a human')).toBeOnTheScreen();

    fireEvent.press(screen.getByLabelText('Chat with AI assistant (instant)'));
    expect(router.push).toHaveBeenCalledWith('/assistant?context=food');

    fireEvent.press(screen.getByLabelText('Help'));
    fireEvent.press(screen.getByLabelText('Talk to a human'));
    expect(router.push).toHaveBeenCalledWith('/profile/help');
  });
});

describe('Animated search placeholder', () => {
  it('cycles real category names one after another', async () => {
    jest.useFakeTimers();
    try {
      setPathname('/food');
      mockApi(homeRoutes());
      renderScreen(<SearchBar variant="food" />);

      expect(await screen.findByText('"biryani"')).toBeOnTheScreen();
      expect(screen.getByLabelText('Search for restaurants, dishes or cuisines')).toBeOnTheScreen();
      await act(async () => {
        jest.advanceTimersByTime(3000);
      });
      await waitFor(() => expect(screen.getAllByText('"rasagola"').length).toBeGreaterThan(0));
    } finally {
      jest.useRealTimers();
    }
  });

  it('builds words from categories and tops up a short list', () => {
    const words = hintsFromCategories(
      [{ id: 1, name: 'Biryani', children: [{ id: 2, name: 'Veg Biryani' }] }] as never,
      ['pizza', 'dosa', 'momos'],
    );
    expect(words.slice(0, 2)).toEqual(['biryani', 'veg biryani']);
    expect(words.length).toBe(4);
  });
});

describe('Category strip', () => {
  it('shows a tinted fallback instead of a grey box for a category without an image', () => {
    renderScreen(
      <FoodCategories
        categories={[{ id: 2, name: 'Rasagola', slug: 'rasagola', image: null } as never]}
        selectedId={null}
        onSelect={jest.fn()}
      />,
    );
    expect(screen.getByTestId('category-fallback')).toBeOnTheScreen();
    expect(screen.getByText('R')).toBeOnTheScreen();
  });
});

describe('Haptics', () => {
  it('vibrates lightly when Veg mode is toggled', () => {
    const onChange = jest.fn();
    renderScreen(<VegModeToggle enabled={false} onChange={onChange} />);
    fireEvent.press(screen.getByRole('switch'));
    expect(Haptics.impactAsync).toHaveBeenCalledWith(Haptics.ImpactFeedbackStyle.Light);
    expect(onChange).toHaveBeenCalledWith(true);
  });
});
