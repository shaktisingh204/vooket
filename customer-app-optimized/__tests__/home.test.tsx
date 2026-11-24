import { screen } from '@testing-library/react-native';
import FoodHome from '../app/food/index';
import HomeRoute from '../app/index';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { page, restaurant } from './support/fixtures';

const homeRoutes = (restaurants: unknown[]) => ({
  'GET /app-config': {},
  'GET /discovery/home': { recommended_restaurants: [], food: {} },
  'GET /food/categories': [{ id: 1, name: 'Biryani', slug: 'biryani', image: null }],
  'GET /banners': [],
  'GET /food/restaurants': page(restaurants),
});

describe('Customer home', () => {
  it('lands the app root on the Food home', () => {
    renderScreen(<HomeRoute />);
    expect(screen.getByTestId('redirect')).toHaveTextContent('/food');
  });

  it('renders search, categories and the restaurant feed from the API', async () => {
    const api = mockApi(homeRoutes([restaurant]));
    renderScreen(<FoodHome />);

    expect(screen.getByLabelText('Search for restaurants, dishes or cuisines')).toBeOnTheScreen();
    expect(await screen.findByText('Spice Route Kitchen')).toBeOnTheScreen();
    expect(await screen.findByText('Biryani')).toBeOnTheScreen();
    expect(api.calls.map((c) => c.path)).toEqual(
      expect.arrayContaining(['/discovery/home', '/food/categories', '/food/restaurants']),
    );
    // The category rail is limited to what is served at the delivery location.
    const rail = api.calls.find((c) => c.path === '/food/categories');
    expect(rail?.query).toEqual(expect.objectContaining({ latitude: expect.any(String), longitude: expect.any(String) }));
    const feed = api.calls.find((c) => c.path === '/food/restaurants');
    expect(feed?.query).toEqual(expect.objectContaining({ page: '1', latitude: expect.any(String), longitude: expect.any(String) }));
  });

  it('does not render restaurants the API did not return', async () => {
    mockApi(homeRoutes([]));
    renderScreen(<FoodHome />);

    expect(await screen.findByLabelText('Search for restaurants, dishes or cuisines')).toBeOnTheScreen();
    expect(screen.queryByText('Spice Route Kitchen')).toBeNull();
  });
});
