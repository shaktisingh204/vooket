import * as Haptics from 'expo-haptics';
import { fireEvent, screen, waitFor, within } from '@testing-library/react-native';
import RestaurantScreen from '../app/restaurant/[id]';
import CartScreen from '../app/cart';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useCartStore } from '@/features/cart/store/cartStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { normalizeScheduleSlots, closedBannerText, type DetailRestaurant } from '@/modules/food/components/restaurant-detail/model';
import { mockApi, respond } from './support/mockApi';
import { router, setParams } from './support/router';
import { renderScreen } from './support/render';
import { address, foodCart, page, product, restaurant } from './support/fixtures';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const slots = [
  { value: '2026-11-20T17:00:00+05:30', date: '2026-11-20', day_label: 'Tomorrow', time_label: '5:00 PM', label: 'Tomorrow, 5:00 PM' },
  { value: '2026-11-20T17:30:00+05:30', date: '2026-11-20', day_label: 'Tomorrow', time_label: '5:30 PM', label: 'Tomorrow, 5:30 PM' },
];

const closedRestaurant = {
  ...restaurant,
  is_open_now: false,
  opens_at_label: 'opens at 4:30PM, tomorrow',
  delivering: false,
  locality: 'Soro Locality',
  distance_km: 1.9,
  rating: '3.8',
  rating_count_label: 'By 100+',
  is_pure_veg: true,
  supports_scheduling: true,
  schedule_slots: slots,
  notify_subscribed: false,
};

const openRestaurant = {
  ...restaurant,
  locality: 'Balasore Locality',
  distance_km: 2,
  eta_min: 15,
  eta_max: 20,
  rating_count_label: 'By 6K+',
  closes_in_minutes: 25,
  closing_soon: true,
  delivering: true,
  best_offer_label: 'Flat ₹150 OFF above ₹349',
  offers_count: 2,
  offers: [
    { title: 'Flat ₹150 OFF above ₹349', description: 'On orders above ₹349', code: 'FLAT150' },
    { title: 'Free delivery above ₹499', description: null, code: null },
  ],
  feature_chips: ['On-time preparation', 'Frequently reordered'],
  supports_scheduling: true,
  schedule_slots: slots,
};

const sundae = {
  ...product,
  id: 601,
  name: 'Chocolate Truffle Sundae',
  description: 'Our delicious truffle cake pairs well with smooth vanilla ice cream.',
  price: '139.50',
  compare_at_price: '279.00',
  discount_percent: 50,
  is_veg: true,
  is_highly_reordered: true,
  reorder_ratio: 0.7,
  coupon_eligible: false,
};
const chicken = { ...product, id: 602, name: 'Chilli Chicken', is_veg: false, is_spicy: true, price: '220.00' };
const menu = [{ id: 1, name: 'Desserts', slug: 'desserts', products: [sundae] }, { id: 2, name: 'Starters', slug: 'starters', products: [chicken] }];

function routes(detail: object, extra: Record<string, object> = {}) {
  return {
    'GET /app-config': {},
    'GET /food/restaurants/11': detail,
    'GET /food/restaurants/11/menu': menu,
    'GET /food/restaurants/11/reviews': page([]),
    'GET /cart': { cart: null, items: [] },
    'GET /orders': page([]),
    ...extra,
  };
}

describe('Restaurant page', () => {
  beforeEach(() => {
    setParams({ id: '11' });
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    useCartStore.setState({ foodSchedule: null });
  });

  it('shows a closed restaurant with the closed banner and collapsed sections', async () => {
    mockApi(routes(closedRestaurant));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText('CLOSED RIGHT NOW')).toBeOnTheScreen();
    expect(screen.getByText('This restaurant opens for food delivery at 4:30PM, tomorrow')).toBeOnTheScreen();
    expect(screen.getByText('Pure Veg')).toBeOnTheScreen();
    expect(screen.getByText('By 100+')).toBeOnTheScreen();
    expect(screen.getByText('1.9 km · Soro Locality')).toBeOnTheScreen();
    expect(screen.getByText('Schedule your order')).toBeOnTheScreen();

    // Closed: sections are collapsed until tapped.
    await screen.findByLabelText('Desserts');
    expect(screen.queryByText('Chocolate Truffle Sundae')).toBeNull();
    fireEvent.press(screen.getByLabelText('Desserts'));
    expect(await screen.findByText('Chocolate Truffle Sundae')).toBeOnTheScreen();

    expect(screen.getByText('Notify me')).toBeOnTheScreen();
    expect(screen.getByText('Schedule for later')).toBeOnTheScreen();
  });

  it('subscribes to the open alert with Notify me', async () => {
    const api = mockApi(routes(closedRestaurant, { 'POST /food/restaurants/11/notify-when-open': { subscribed: true } }));
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByText('Notify me'));
    expect(await screen.findByText('You will be notified')).toBeOnTheScreen();
    expect(api.calls.some((c) => c.method === 'POST' && c.path === '/food/restaurants/11/notify-when-open')).toBe(true);
  });

  it('unsubscribes when already subscribed', async () => {
    const api = mockApi(
      routes({ ...closedRestaurant, notify_subscribed: true }, { 'DELETE /food/restaurants/11/notify-when-open': { subscribed: false } }),
    );
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByText('You will be notified'));
    expect(await screen.findByText('Notify me')).toBeOnTheScreen();
    expect(api.calls.some((c) => c.method === 'DELETE' && c.path === '/food/restaurants/11/notify-when-open')).toBe(true);
  });

  it('rolls the alert back when the server refuses it', async () => {
    mockApi(
      routes(closedRestaurant, {
        'POST /food/restaurants/11/notify-when-open': respond(422, { success: false, message: 'Restaurant is already open' }),
      }),
    );
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByText('Notify me'));
    await waitFor(() =>
      expect(useToastStore.getState().toasts).toContainEqual(expect.objectContaining({ type: 'error' })),
    );
    expect(screen.getByText('Notify me')).toBeOnTheScreen();
    expect(screen.queryByText('You will be notified')).toBeNull();
  });

  it('sends a signed-out customer to sign in instead of subscribing', async () => {
    useAuthStore.setState({ user: null, isAuthenticated: false });
    const api = mockApi(routes(closedRestaurant));
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByText('Notify me'));
    expect(router.push).toHaveBeenCalledWith(expect.objectContaining({ pathname: '/auth/login' }));
    expect(api.calls.some((c) => c.path.endsWith('/notify-when-open'))).toBe(false);
  });

  it('schedules the order for a chosen slot', async () => {
    mockApi(routes(closedRestaurant));
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByText('Schedule for later'));
    fireEvent.press(await screen.findByLabelText('Tomorrow 5:30 PM'));
    fireEvent.press(screen.getByText('Schedule for Tomorrow, 5:30 PM'));

    await waitFor(() =>
      expect(useCartStore.getState().foodSchedule).toEqual({
        restaurantId: 11,
        scheduledFor: '2026-11-20T17:30:00+05:30',
        label: 'Tomorrow, 5:30 PM',
      }),
    );
    expect(await screen.findByText('Scheduled for Tomorrow, 5:30 PM')).toBeOnTheScreen();
  });

  it('adds a dish to the cart with the chosen slot', async () => {
    useCartStore.setState({
      foodSchedule: { restaurantId: 11, scheduledFor: '2026-11-20T17:00:00+05:30', label: 'Tomorrow, 5:00 PM' },
    });
    const api = mockApi(routes(closedRestaurant, { 'POST /cart/items': foodCart() }));
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByLabelText('Desserts'));
    await screen.findByText('Chocolate Truffle Sundae');
    fireEvent.press(screen.getAllByLabelText('Add to cart')[0]);

    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/cart/items')).toBe(true));
    const add = api.calls.find((c) => c.method === 'POST' && c.path === '/cart/items');
    expect(add?.body).toEqual(expect.objectContaining({ product_id: 601, scheduled_for: '2026-11-20T17:00:00+05:30' }));
  });

  it('opens the slot picker instead of adding when the closed restaurant has no slot yet', async () => {
    const api = mockApi(routes(closedRestaurant, { 'POST /cart/items': foodCart() }));
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByLabelText('Desserts'));
    await screen.findByText('Chocolate Truffle Sundae');
    fireEvent.press(screen.getByTestId('guarded-add-601'));

    expect(await screen.findByLabelText('Tomorrow 5:00 PM')).toBeOnTheScreen();
    expect(api.calls.some((c) => c.method === 'POST' && c.path === '/cart/items')).toBe(false);
    // The slots are re-read so an expired one is not offered.
    await waitFor(() =>
      expect(api.calls.filter((c) => c.method === 'GET' && c.path === '/food/restaurants/11').length).toBeGreaterThan(1),
    );
  });

  it('shows the server wording of a slot already booked on the cart', async () => {
    const base = foodCart({ scheduled_for: '2026-11-20T12:00:00.000000Z', scheduled_for_label: 'Tomorrow, 5:30 PM' });
    const booked = { ...base, items: base.items.map((i) => ({ ...i, product: { ...i.product, restaurant_id: 11 } })) };
    const api = mockApi(routes(closedRestaurant, { 'GET /cart': { cart: booked, items: booked.items }, 'POST /cart/items': booked }));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText('Scheduled for Tomorrow, 5:30 PM')).toBeOnTheScreen();
    // A booked cart takes more dishes: ADD is a real add again.
    fireEvent.press(await screen.findByLabelText('Desserts'));
    await screen.findByText('Chocolate Truffle Sundae');
    expect(screen.queryByTestId('guarded-add-601')).toBeNull();
    expect(api.calls.some((c) => c.method === 'POST' && c.path === '/cart/items')).toBe(false);
  });

  it('does not attach a slot booked at another restaurant', async () => {
    useCartStore.setState({
      foodSchedule: { restaurantId: 99, scheduledFor: '2026-11-20T17:00:00+05:30', label: 'Tomorrow, 5:00 PM' },
    });
    const api = mockApi(routes(openRestaurant, { 'POST /cart/items': foodCart() }));
    renderScreen(<RestaurantScreen />);

    await screen.findAllByText('Chocolate Truffle Sundae');
    fireEvent.press(screen.getAllByLabelText('Add to cart')[0]);

    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/cart/items')).toBe(true));
    const add = api.calls.find((c) => c.method === 'POST' && c.path === '/cart/items');
    expect(add?.body).not.toHaveProperty('scheduled_for');
  });

  it('books the slot on a cart that already holds this restaurant, and rolls back on refusal', async () => {
    const cartWithItems = foodCart();
    const api = mockApi(
      routes(closedRestaurant, {
        'GET /cart': { cart: cartWithItems, items: cartWithItems.items },
        'POST /cart/schedule': respond(422, { success: false, message: 'That delivery slot is no longer available.' }),
      }),
    );
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByText('Schedule for later'));
    fireEvent.press(await screen.findByLabelText('Tomorrow 5:00 PM'));
    fireEvent.press(screen.getByText('Schedule for Tomorrow, 5:00 PM'));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/cart/schedule')).toBe(true));
    expect(api.calls.find((c) => c.path === '/cart/schedule')?.body).toEqual({
      cart_type: 'food',
      scheduled_for: '2026-11-20T17:00:00+05:30',
    });
    await waitFor(() =>
      expect(useToastStore.getState().toasts).toContainEqual(
        expect.objectContaining({ type: 'error', message: 'That delivery slot is no longer available.' }),
      ),
    );
    expect(useCartStore.getState().foodSchedule).toBeNull();
  });

  it('renders an open restaurant: ETA, chips, closing soon, offers and dish details', async () => {
    mockApi(routes(openRestaurant));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText('CLOSING SOON')).toBeOnTheScreen();
    expect(screen.getByText('Hurry up! Restaurant closes in 25 minutes')).toBeOnTheScreen();
    expect(screen.getByText('15-20 mins')).toBeOnTheScreen();
    expect(screen.getByText('On-time preparation')).toBeOnTheScreen();
    expect(screen.getByText('Flat ₹150 OFF above ₹349')).toBeOnTheScreen();
    expect(screen.queryByText('Notify me')).toBeNull();

    // Offers open the "Offers (n)" sheet with each code.
    fireEvent.press(screen.getByText('2 offers'));
    expect(await screen.findByText('Offers (2)')).toBeOnTheScreen();
    expect(screen.getByText('FLAT150')).toBeOnTheScreen();
    fireEvent.press(screen.getByLabelText('Close sheet'));
    await waitFor(() => expect(screen.queryByText('Offers (2)')).toBeNull());

    // Dish row details (sections start expanded while open). The discounted
    // sundae is listed twice: in the pinned deals section and in Desserts.
    expect(await screen.findAllByText('Chocolate Truffle Sundae')).toHaveLength(2);
    // The two reorder bar captions plus the "Highly reordered" filter chip.
    expect(screen.getAllByText('Highly reordered')).toHaveLength(3);
    expect(screen.getAllByText('50% OFF')).toHaveLength(2);
    expect(screen.getAllByText('₹279')).toHaveLength(2);
    // Whole rupees only (client rule): 139.50 is shown as ₹139.
    expect(screen.getAllByText('₹139')).toHaveLength(2);
    expect(screen.queryByText('₹139.50')).toBeNull();
    expect(screen.getAllByText('NOT ELIGIBLE FOR COUPONS')).toHaveLength(2);
    expect(screen.getByLabelText('Items @ 50% OFF')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Spicy' })).toBeOnTheScreen();
    // Every dish has an ADD control, with or without a photo.
    expect(screen.getAllByLabelText('Add to cart').length).toBeGreaterThanOrEqual(2);
  });

  it('pins a deals section above the menu with a link to the coupon details', async () => {
    mockApi(routes(openRestaurant));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByLabelText('Items at 50% off')).toBeOnTheScreen();
    // Only discounted dishes are pinned: the full-price chicken is listed once.
    expect(screen.getAllByText('Chilli Chicken')).toHaveLength(1);
    expect(screen.queryByText('Offers (2)')).toBeNull();

    fireEvent.press(screen.getByLabelText('View coupon details'));
    expect(await screen.findByText('Offers (2)')).toBeOnTheScreen();
    fireEvent.press(screen.getByLabelText('Close sheet'));
    await waitFor(() => expect(screen.queryByText('Offers (2)')).toBeNull());

    // The menu index lists the deals section too.
    fireEvent.press(screen.getByLabelText('Browse menu sections'));
    expect(await screen.findByLabelText('Items at 50% off, 1 items')).toBeOnTheScreen();
  });

  it('shows no deals section when no dish is discounted', async () => {
    mockApi(routes(openRestaurant, { 'GET /food/restaurants/11/menu': [{ id: 2, name: 'Starters', slug: 'starters', products: [chicken] }] }));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText('Chilli Chicken')).toBeOnTheScreen();
    expect(screen.queryByText(/Items at .*% off/)).toBeNull();
    expect(screen.queryByLabelText('View coupon details')).toBeNull();
  });

  it('filters the menu with the Veg chip', async () => {
    mockApi(routes(openRestaurant));
    renderScreen(<RestaurantScreen />);

    expect(await screen.findByText('Chilli Chicken')).toBeOnTheScreen();
    (Haptics.impactAsync as jest.Mock).mockClear();
    fireEvent.press(screen.getAllByLabelText('Veg')[0]);
    // The menu chips tap-vibrate like the Menu button (client item D6).
    expect(Haptics.impactAsync).toHaveBeenCalledWith(Haptics.ImpactFeedbackStyle.Light);
    await waitFor(() => expect(screen.queryByText('Chilli Chicken')).toBeNull());
    // Narrowed: the pinned deals section steps aside, the dish shows once.
    expect(screen.getAllByText('Chocolate Truffle Sundae')).toHaveLength(1);
    expect(screen.queryByLabelText('Items at 50% off')).toBeNull();
    expect(screen.getByText('Filters (1)')).toBeOnTheScreen();
  });

  it('jumps to a section from the Menu button', async () => {
    mockApi(routes(openRestaurant));
    renderScreen(<RestaurantScreen />);

    fireEvent.press(await screen.findByLabelText('Browse menu sections'));
    const row = await screen.findByLabelText('Starters, 1 items');
    expect(within(row).getByText('1')).toBeOnTheScreen();
    fireEvent.press(row);
    await waitFor(() => expect(screen.queryByLabelText('Starters, 1 items')).toBeNull());
  });
});

describe('Scheduled food order in the cart', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
  });

  it('shows the slot and places the order with scheduled_for', async () => {
    useCartStore.setState({
      foodSchedule: { restaurantId: 11, scheduledFor: '2026-11-20T17:30:00+05:30', label: 'Tomorrow, 5:30 PM' },
    });
    const api = mockApi({
      'GET /app-config': { payments: { online_available: false } },
      'GET /cart': { cart: foodCart(), items: foodCart().items },
      'GET /food/restaurants/11': restaurant,
      'GET /food/restaurants/11/menu': [],
      'GET /coupons': page([]),
      'GET /addresses': [address],
      'GET /wallet': { id: 1, balance: '2000.00', currency: 'INR' },
      'POST /orders': { id: 4402, order_number: 'VK-4402', status: 'SCHEDULED', total: '533.50' },
    });
    renderScreen(<CartScreen />);

    expect(await screen.findByText('Scheduled for Tomorrow, 5:30 PM')).toBeOnTheScreen();
    await screen.findByText(/₹2,000/);
    fireEvent.press(screen.getByLabelText('Place Order'));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/order-confirmation/4402'));
    const order = api.calls.find((c) => c.method === 'POST' && c.path === '/orders');
    expect(order?.body).toEqual(expect.objectContaining({ scheduled_for: '2026-11-20T17:30:00+05:30' }));
    expect(useCartStore.getState().foodSchedule).toBeNull();
  });

  it("shows the cart's own booked slot and clears it on the server with Deliver now", async () => {
    useCartStore.setState({ foodSchedule: null });
    const booked = foodCart({ scheduled_for: '2026-11-20T17:30:00+05:30' });
    const api = mockApi({
      'GET /app-config': { payments: { online_available: false } },
      'GET /cart': { cart: booked, items: booked.items },
      'GET /food/restaurants/11': restaurant,
      'GET /food/restaurants/11/menu': [],
      'GET /coupons': page([]),
      'GET /addresses': [address],
      'GET /wallet': { id: 1, balance: '2000.00', currency: 'INR' },
      'POST /cart/schedule': foodCart({ scheduled_for: null }),
    });
    renderScreen(<CartScreen />);

    expect(await screen.findByText(/^Scheduled for /)).toBeOnTheScreen();
    fireEvent.press(screen.getByText('Deliver now'));
    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/cart/schedule')).toBe(true));
    expect(api.calls.find((c) => c.path === '/cart/schedule')?.body).toEqual({ cart_type: 'food', scheduled_for: null });
  });

  it('places an instant order without scheduled_for once the slot is dropped', async () => {
    useCartStore.setState({
      foodSchedule: { restaurantId: 11, scheduledFor: '2026-11-20T17:30:00+05:30', label: 'Tomorrow, 5:30 PM' },
    });
    const api = mockApi({
      'GET /app-config': { payments: { online_available: false } },
      'GET /cart': { cart: foodCart(), items: foodCart().items },
      'GET /food/restaurants/11': restaurant,
      'GET /food/restaurants/11/menu': [],
      'GET /coupons': page([]),
      'GET /addresses': [address],
      'GET /wallet': { id: 1, balance: '2000.00', currency: 'INR' },
      'POST /orders': { id: 4403, order_number: 'VK-4403', status: 'PLACED', total: '533.50' },
    });
    renderScreen(<CartScreen />);

    fireEvent.press(await screen.findByText('Deliver now'));
    expect(screen.queryByText('Scheduled for Tomorrow, 5:30 PM')).toBeNull();
    await screen.findByText(/₹2,000/);
    fireEvent.press(screen.getByLabelText('Place Order'));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/order-confirmation/4403'));
    const order = api.calls.find((c) => c.method === 'POST' && c.path === '/orders');
    expect(order?.body).not.toHaveProperty('scheduled_for');
  });
});

describe('Restaurant page model', () => {
  it('normalises server slot shapes and ignores junk', () => {
    const now = new Date('2026-11-19T10:00:00');
    expect(normalizeScheduleSlots(slots, now).map((s) => s.label)).toEqual(['Tomorrow, 5:00 PM', 'Tomorrow, 5:30 PM']);
    expect(normalizeScheduleSlots([{ date: '2026-11-20', slots: ['2026-11-20T18:00:00'] }], now)).toHaveLength(1);
    expect(normalizeScheduleSlots([null, 42, 'not a date', { foo: 'bar' }], now)).toEqual([]);
    expect(normalizeScheduleSlots(undefined, now)).toEqual([]);
  });

  it('words the closed banner from the opening label', () => {
    const base = closedRestaurant as unknown as DetailRestaurant;
    expect(closedBannerText(base)).toBe('This restaurant opens for food delivery at 4:30PM, tomorrow');
    expect(closedBannerText({ ...base, opens_at_label: null, opens_at: null })).toBe('This restaurant is not taking orders right now.');
  });
});
