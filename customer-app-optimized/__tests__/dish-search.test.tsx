import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import SearchRoute from '../app/search';
import { useAuthStore } from '@/features/auth/store/authStore';
import { mockApi } from './support/mockApi';
import { router, setParams } from './support/router';
import { renderScreen } from './support/render';
import { foodCart, product, restaurant } from './support/fixtures';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const dish = {
  ...product,
  vendor_id: restaurant.vendor_id,
  type: 'food',
  variation_options: [],
  restaurant: {
    id: restaurant.id,
    vendor_id: restaurant.vendor_id,
    name: restaurant.name,
    slug: restaurant.slug,
    logo: null,
    cover_image: null,
    cuisine_type: restaurant.cuisine_type,
    is_open: true,
    is_open_now: true,
    delivery_eta: { status: 'estimated', min_minutes: 25, max_minutes: 30 },
  },
};

const serviceable = { is_serviceable: true, reason: null, service: 'food', zone_id: 1 };

function searchRoutes(dishes: unknown[], serviceability: Record<string, unknown> = serviceable) {
  return {
    'GET /app-config': {},
    'GET /cart': { cart: null, items: [] },
    'GET /discovery/search': {
      __raw: true,
      status: 200,
      body: {
        success: true,
        message: '',
        data: { restaurants: [], dishes, stores: [], products: [], categories: [] },
        meta: { serviceability, grocery_serviceability: null },
      },
    },
    'POST /cart/items': { cart: foodCart(), items: foodCart().items },
  };
}

describe('Food dish search', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    setParams({ type: 'food', q: 'paneer' });
  });

  it('shows matching dishes with their restaurant for the delivery location', async () => {
    const api = mockApi(searchRoutes([dish]));
    renderScreen(<SearchRoute />);

    expect(await screen.findByText('Dishes')).toBeOnTheScreen();
    expect(screen.getByText('Paneer Butter Masala')).toBeOnTheScreen();
    expect(screen.getByText('Spice Route Kitchen · 25–30 min')).toBeOnTheScreen();

    const request = api.calls.find((c) => c.path === '/discovery/search');
    expect(request?.query).toEqual(
      expect.objectContaining({ query: 'paneer', type: 'food', latitude: expect.any(String), longitude: expect.any(String) }),
    );
  });

  it('adds a dish straight to the food cart', async () => {
    const api = mockApi(searchRoutes([dish]));
    renderScreen(<SearchRoute />);

    await screen.findByText('Paneer Butter Masala');
    fireEvent.press(screen.getByLabelText('Add to cart'));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/cart/items')).toBe(true));
    const add = api.calls.find((c) => c.method === 'POST' && c.path === '/cart/items');
    expect(add?.body).toEqual(expect.objectContaining({ product_id: product.id, quantity: 1, cart_type: 'food' }));
  });

  it('opens the restaurant from the dish card', async () => {
    mockApi(searchRoutes([dish]));
    renderScreen(<SearchRoute />);

    fireEvent.press(await screen.findByLabelText('Open Spice Route Kitchen'));
    expect(router.push).toHaveBeenCalledWith('/restaurant/11');
  });

  it('does not offer add-to-cart while the restaurant is closed', async () => {
    mockApi(searchRoutes([{ ...dish, restaurant: { ...dish.restaurant, is_open_now: false } }]));
    renderScreen(<SearchRoute />);

    expect(await screen.findByText('Closed now')).toBeOnTheScreen();
    expect(screen.queryByLabelText('Add to cart')).toBeNull();
  });

  it('shows the unavailable-location state instead of dishes when the location is not served', async () => {
    mockApi(searchRoutes([], { is_serviceable: false, reason: 'OUTSIDE_SERVICE_AREA', service: 'food' }));
    renderScreen(<SearchRoute />);

    expect(await screen.findByText("We're not serving your location yet")).toBeOnTheScreen();
    expect(screen.queryByText('Dishes')).toBeNull();
  });
});
