import { act, fireEvent, screen, waitFor } from '@testing-library/react-native';
import RestaurantScreen from '../app/restaurant/[id]';
import SavedRestaurantsScreen from '../app/profile/saved-restaurants';
import AllReviewsScreen from '../app/reviews/[kind]/[id]';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useCartStore } from '@/features/cart/store/cartStore';
import { useFavouritesStore } from '@/shared/stores/favouritesStore';
import { HERO_AUTOPLAY_MS } from '@/modules/food/pages/restaurant-detail';
import { mockApi, respond } from './support/mockApi';
import { router, setParams } from './support/router';
import { renderScreen } from './support/render';
import { page, product, restaurant } from './support/fixtures';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const openRestaurant = {
  ...restaurant,
  name: 'Madhura Mishtanna Ghara',
  delivering: true,
  eta_min: 23,
  eta_max: 28,
  is_favourite: false,
};

const rasagola = { ...product, id: 701, name: 'Rasagola (4 pcs)', is_veg: true, is_highly_reordered: true, reorder_label: 'Highly reordered', is_bestseller: true };
const cookies = { ...product, id: 702, name: 'Butter Cookies', is_veg: true };
const chicken = { ...product, id: 703, name: 'Chilli Chicken', is_veg: false };
const menu = [
  { id: 1, name: 'Odia Mishtanna', slug: 'odia', products: [rasagola] },
  { id: 2, name: 'Bakery', slug: 'bakery', products: [cookies] },
  { id: 3, name: 'Starters', slug: 'starters', products: [chicken] },
];

const reviews = [
  { id: 91, rating: 5, comment: 'Fresh and soft rasagola', images: ['https://cdn.example.com/r.jpg'], reviewer_name: 'Priya S.', reviewer_initials: 'PS', created_at: '2026-11-12T10:00:00Z' },
  { id: 92, rating: 2, comment: 'Arrived late', images: [], reviewer_name: 'Ravi', created_at: '2026-11-10T10:00:00Z' },
];

function routes(detail: object, extra: Record<string, unknown> = {}) {
  return {
    'GET /app-config': {},
    'GET /food/restaurants/11': detail,
    'GET /food/restaurants/11/menu': menu,
    'GET /food/restaurants/11/reviews': () => ({
      __raw: true,
      status: 200,
      body: {
        success: true,
        data: { ...page(reviews), total: 8, last_page: 3 },
        meta: { summary: { average: 4.2, count: 8, distribution: { '5': 5, '4': 1, '3': 0, '2': 1, '1': 1 } } },
      },
    }),
    'GET /cart': { cart: null, items: [] },
    'GET /orders': page([]),
    ...extra,
  } as Record<string, object>;
}

describe('Restaurant page: veg chips, bookmark, tabs, reorder badge, reviews', () => {
  beforeEach(() => {
    setParams({ id: '11' });
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    useCartStore.setState({ foodSchedule: null });
    useFavouritesStore.setState({ restaurantIds: [], pendingGuestIds: [], ownerId: null });
  });

  it('shows only the Veg chip for a pure-veg restaurant', async () => {
    mockApi(routes({ ...openRestaurant, is_pure_veg: true }));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText('Pure Veg')).toBeOnTheScreen();
    expect(screen.getAllByLabelText('Veg').length).toBeGreaterThan(0);
    expect(screen.queryByRole('button', { name: 'Non-veg' })).toBeNull();
  });

  it('keeps both veg chips for a mixed menu', async () => {
    mockApi(routes({ ...openRestaurant, is_pure_veg: false, is_veg: false }));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText('Chilli Chicken')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Non-veg' })).toBeOnTheScreen();
  });

  it('saves the restaurant to the account with the bookmark and removes it again', async () => {
    const api = mockApi(
      routes(openRestaurant, {
        'POST /food/restaurants/11/favourite': { restaurant_id: 11, is_favourite: true },
        'DELETE /food/restaurants/11/favourite': { restaurant_id: 11, is_favourite: false },
      }),
    );
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByLabelText('Save Madhura Mishtanna Ghara'));
    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/food/restaurants/11/favourite')).toBe(true));
    expect(useFavouritesStore.getState().restaurantIds).toEqual([11]);

    fireEvent.press(screen.getByLabelText('Remove Madhura Mishtanna Ghara from saved restaurants'));
    await waitFor(() => expect(api.calls.some((c) => c.method === 'DELETE' && c.path === '/food/restaurants/11/favourite')).toBe(true));
    expect(useFavouritesStore.getState().restaurantIds).toEqual([]);
  });

  it('rolls the bookmark back when the server refuses it', async () => {
    mockApi(routes(openRestaurant, { 'POST /food/restaurants/11/favourite': respond(500, { success: false, message: 'Server error' }) }));
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByLabelText('Save Madhura Mishtanna Ghara'));
    await waitFor(() => expect(useFavouritesStore.getState().restaurantIds).toEqual([]));
  });

  it('shows the server favourite state on the bookmark', async () => {
    mockApi(routes({ ...openRestaurant, is_favourite: true }));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByLabelText('Remove Madhura Mishtanna Ghara from saved restaurants')).toBeOnTheScreen();
  });

  it('marks highly reordered dishes with the badge and keeps Bestseller', async () => {
    mockApi(routes(openRestaurant));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByTestId('highly-reordered-701')).toBeOnTheScreen();
    expect(screen.queryByTestId('highly-reordered-702')).toBeNull();
    expect(screen.getByText('Bestseller')).toBeOnTheScreen();
  });

  it('lists a menu tab per section and highlights the tapped one', async () => {
    mockApi(routes(openRestaurant));
    renderScreen(<RestaurantScreen />);

    const selected = (label: string) => screen.getByLabelText(label).props.accessibilityState?.selected;
    await screen.findByLabelText('Jump to Odia Mishtanna');
    expect(selected('Jump to Odia Mishtanna')).toBe(true);
    expect(screen.getByLabelText('Jump to Bakery')).toBeOnTheScreen();
    fireEvent.press(screen.getByLabelText('Jump to Starters'));
    await waitFor(() => expect(selected('Jump to Starters')).toBe(true));
    expect(selected('Jump to Odia Mishtanna')).toBe(false);
  });

  it('shows the latest customer reviews at the bottom with a link to all of them', async () => {
    const api = mockApi(routes(openRestaurant));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText('Ratings & reviews')).toBeOnTheScreen();
    expect(await screen.findByText('Fresh and soft rasagola')).toBeOnTheScreen();
    expect(screen.getByText('PS')).toBeOnTheScreen();
    expect(screen.getByText('R')).toBeOnTheScreen();
    expect(screen.getByText('12 Nov 2026')).toBeOnTheScreen();
    expect(screen.getByText(/Restaurants cannot edit or remove them/)).toBeOnTheScreen();
    expect(api.calls.find((c) => c.path === '/food/restaurants/11/reviews')?.query).toEqual(expect.objectContaining({ per_page: '3' }));

    fireEvent.press(screen.getByLabelText('See all 8 reviews'));
    expect(router.push).toHaveBeenCalledWith(
      expect.objectContaining({ pathname: '/reviews/[kind]/[id]', params: expect.objectContaining({ kind: 'restaurant', id: '11' }) }),
    );
  });

  it('says there are no reviews yet instead of hiding the section', async () => {
    mockApi(routes(openRestaurant, { 'GET /food/restaurants/11/reviews': page([]) }));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText(/No reviews yet/)).toBeOnTheScreen();
  });

  it('slides the header photos on by itself', async () => {
    mockApi(routes({ ...openRestaurant, photos: ['https://cdn.example.com/a.jpg', 'https://cdn.example.com/b.jpg', 'https://cdn.example.com/c.jpg'] }));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByLabelText('Photo 1 of 3')).toBeOnTheScreen();
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, HERO_AUTOPLAY_MS + 300));
    });
    expect(screen.getByLabelText('Photo 2 of 3')).toBeOnTheScreen();
  }, 15000);
});

describe('Saved restaurants', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    useFavouritesStore.setState({ restaurantIds: [], pendingGuestIds: [], ownerId: null });
  });

  it("lists the account's saved restaurants and uploads this device's guest bookmarks", async () => {
    useFavouritesStore.setState({ restaurantIds: [55], pendingGuestIds: [55] });
    const api = mockApi({
      'GET /app-config': {},
      'GET /food/favourites/ids': { restaurant_ids: [11] },
      'POST /food/restaurants/55/favourite': { restaurant_id: 55, is_favourite: true },
      'GET /food/favourites': page([
        { ...openRestaurant, id: 55, name: 'Dalma Ghara', is_favourite: true },
        { ...openRestaurant, is_favourite: true },
      ]),
      'GET /food/restaurants/11/menu': [],
      'GET /food/restaurants/55/menu': [],
    });
    renderScreen(<SavedRestaurantsScreen />);

    expect(await screen.findByText('Madhura Mishtanna Ghara')).toBeOnTheScreen();
    expect(screen.getByText('Dalma Ghara')).toBeOnTheScreen();
    expect(api.calls.some((c) => c.method === 'POST' && c.path === '/food/restaurants/55/favourite')).toBe(true);
    expect(useFavouritesStore.getState().restaurantIds.sort()).toEqual([11, 55]);
  });

  it('keeps an un-save from another device instead of re-saving the local copy', async () => {
    // Saved here earlier while signed in, then un-saved in the other app.
    useFavouritesStore.setState({ restaurantIds: [55], ownerId: customer.id });
    const api = mockApi({ 'GET /app-config': {}, 'GET /food/favourites/ids': { restaurant_ids: [] }, 'GET /food/favourites': page([]) });
    renderScreen(<SavedRestaurantsScreen />);

    expect(await screen.findByText('No saved restaurants yet')).toBeOnTheScreen();
    await waitFor(() => expect(useFavouritesStore.getState().restaurantIds).toEqual([]));
    expect(api.calls.some((c) => c.method === 'POST')).toBe(false);
  });

  it("never carries one account's bookmarks over to the next on this device", async () => {
    useFavouritesStore.setState({ restaurantIds: [55, 11], ownerId: customer.id });
    // Signing out (or a 401) forgets them.
    useAuthStore.setState({ user: null, isAuthenticated: false });
    expect(useFavouritesStore.getState().restaurantIds).toEqual([]);

    // A list left by another account is dropped, not uploaded.
    useFavouritesStore.setState({ restaurantIds: [55], ownerId: 999 });
    useAuthStore.setState({ user: customer as never, isAuthenticated: true });
    const api = mockApi({ 'GET /app-config': {}, 'GET /food/favourites/ids': { restaurant_ids: [] }, 'GET /food/favourites': page([]) });
    await useFavouritesStore.getState().syncFromServer();

    expect(useFavouritesStore.getState().restaurantIds).toEqual([]);
    expect(api.calls.some((c) => c.method === 'POST')).toBe(false);
  });

  it('remembers only bookmarks made as a guest for upload', () => {
    useAuthStore.setState({ user: null, isAuthenticated: false });
    useFavouritesStore.setState({ restaurantIds: [], pendingGuestIds: [], ownerId: null });
    const { toggleRestaurant } = useFavouritesStore.getState();
    toggleRestaurant(55);
    toggleRestaurant(11);
    toggleRestaurant(11);

    expect(useFavouritesStore.getState().pendingGuestIds).toEqual([55]);
  });

  it('shows an empty state with no saved restaurants', async () => {
    mockApi({ 'GET /app-config': {}, 'GET /food/favourites/ids': { restaurant_ids: [] }, 'GET /food/favourites': page([]) });
    renderScreen(<SavedRestaurantsScreen />);

    expect(await screen.findByText('No saved restaurants yet')).toBeOnTheScreen();
  });
});

describe('All reviews', () => {
  it('shows the rating breakdown and every review', async () => {
    setParams({ kind: 'restaurant', id: '11', name: 'Madhura Mishtanna Ghara' });
    mockApi(routes(openRestaurant));
    renderScreen(<AllReviewsScreen />);

    expect(await screen.findByText('Arrived late')).toBeOnTheScreen();
    expect(screen.getByText('Fresh and soft rasagola')).toBeOnTheScreen();
    expect(screen.getByText('4.2')).toBeOnTheScreen();
    expect(screen.getByLabelText('5 star: 5')).toBeOnTheScreen();
    expect(screen.getByLabelText('1 star: 1')).toBeOnTheScreen();
  });
});
