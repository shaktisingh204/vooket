import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import CartScreen from '../app/cart';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useCartStore } from '@/features/cart/store/cartStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { mockApi, respond } from './support/mockApi';
import { router, setParams } from './support/router';
import { renderScreen } from './support/render';

type Routes = NonNullable<Parameters<typeof mockApi>[0]>;
import { address, page } from './support/fixtures';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const milk = {
  id: 801,
  name: 'Toned Milk 500ml',
  slug: 'toned-milk',
  description: null,
  price: '30.00',
  compare_at_price: '32.00',
  image: null,
  images: [],
  is_veg: true,
  is_available: true,
  product_type: 'simple',
  restaurant_id: null,
  store_id: 21,
  stock_quantity: 40,
  unit_label: '500 ml',
  option_groups: [],
};

function groceryCart(overrides: Record<string, unknown> = {}) {
  return {
    id: 91,
    user_id: 7,
    session_id: null,
    cart_type: 'grocery',
    vendor_id: 5,
    address_id: 12,
    subtotal: '90.00',
    discount: '0.00',
    tax: '0.00',
    delivery_fee: '0.00',
    delivery_gst_percent: '0',
    delivery_gst_amount: '0.00',
    packaging_fee: '0.00',
    handling_fee: '5.00',
    total: '95.00',
    coupon_code: null,
    items_count: 3,
    delivery_eta: null,
    delivery_mode: 'instant',
    items: [
      {
        id: 31,
        cart_id: 91,
        product_id: milk.id,
        product_variant_id: null,
        unit_price: '30.00',
        quantity: 3,
        line_total: '90.00',
        selected_options: null,
        selected_addons: null,
        special_instructions: null,
        product: milk,
      },
    ],
    ...overrides,
  };
}

const slot = {
  id: 61,
  vendor_id: 5,
  store_id: 21,
  slot_date: '2026-11-20',
  start_time: '18:00',
  end_time: '20:00',
  slot_timezone: 'Asia/Kolkata',
  label: '6 PM - 8 PM',
  starts_at: '2026-11-20T12:30:00Z',
  ends_at: '2026-11-20T14:30:00Z',
  lead_time_min: 60,
  max_orders: 20,
  availability: 7,
  is_active: true,
};

function routes(cart: object | null, extra: Routes = {}): Routes {
  return {
    'GET /app-config': { payments: { online_available: false } },
    'GET /cart': cart,
    'GET /addresses': [address],
    'GET /coupons': page([]),
    'GET /wallet': { id: 1, balance: '2000.00', currency: 'INR' },
    'GET /grocery/stores/21': { id: 21, name: 'FreshMart Saket' },
    'GET /grocery/delivery-slots': [slot],
    'POST /orders': { id: 5501, order_number: 'VK-5501', status: 'PLACED', total: '95.00' },
    ...extra,
  };
}

const toasts = () => useToastStore.getState().toasts;

describe('Customer grocery cart', () => {
  beforeEach(() => {
    setParams({ type: 'grocery' });
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    useCartStore.getState().resetGroceryDelivery();
    useCartStore.getState().clearDeliveryNote('grocery');
  });

  it('asks for the grocery cart and lists its lines with the store', async () => {
    const api = mockApi(routes(groceryCart()));
    renderScreen(<CartScreen />);

    expect(await screen.findByText('Toned Milk 500ml')).toBeOnTheScreen();
    expect(screen.getByText('500 ml')).toBeOnTheScreen();
    expect(await screen.findByText('FreshMart Saket')).toBeOnTheScreen();
    expect(screen.getAllByText('Shipment of 3 items').length).toBeGreaterThan(0);
    const get = api.calls.find((c) => c.path === '/cart');
    expect(get?.query).toEqual({ type: 'grocery' });
  });

  it('shows the grocery empty state with a way back to the stores', async () => {
    mockApi(routes(null));
    renderScreen(<CartScreen />);

    expect(await screen.findByText('Add groceries from a store to get started.')).toBeOnTheScreen();
    fireEvent.press(screen.getByText('Browse stores'));
    expect(router.replace).toHaveBeenCalledWith('/stores');
  });

  it('changes a line quantity and removes a line through the cart API', async () => {
    const api = mockApi(
      routes(groceryCart(), {
        'PUT /cart/items/31': groceryCart(),
        'DELETE /cart/items/31': groceryCart({ items: [], items_count: 0 }),
      }),
    );
    renderScreen(<CartScreen />);

    await screen.findByText('Toned Milk 500ml');
    fireEvent.press(screen.getByLabelText('Increase quantity'));
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'PUT', path: '/cart/items/31', body: { quantity: 4 } })),
    );

    fireEvent.press(screen.getByLabelText('Remove Toned Milk 500ml'));
    await waitFor(() => expect(api.calls).toContainEqual(expect.objectContaining({ method: 'DELETE', path: '/cart/items/31' })));
  });

  it('places an ASAP wallet order for the grocery cart', async () => {
    const api = mockApi(routes(groceryCart()));
    renderScreen(<CartScreen />);

    await screen.findByText('Toned Milk 500ml');
    fireEvent.press(screen.getByLabelText('Place Order'));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/order-confirmation/5501'));
    const order = api.calls.find((c) => c.method === 'POST' && c.path === '/orders');
    expect(order?.body).toEqual(
      expect.objectContaining({ order_type: 'grocery', address_id: 12, payment_method: 'wallet', idempotency_key: expect.any(String) }),
    );
    expect(order?.body).not.toHaveProperty('delivery_slot_id');
  });

  it('requires a slot for scheduled delivery, then books the chosen slot with cash', async () => {
    const api = mockApi(routes(groceryCart(), { 'POST /cart/delivery-address': groceryCart({ delivery_mode: 'scheduled' }) }));
    renderScreen(<CartScreen />);

    await screen.findByText('Toned Milk 500ml');
    await screen.findByText('Pick a date and time');
    fireEvent.press(screen.getByText('Schedule delivery'));

    // Re-priced for a booked slot.
    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          method: 'POST',
          path: '/cart/delivery-address',
          body: { address_id: 12, cart_type: 'grocery', delivery_mode: 'scheduled' },
        }),
      ),
    );

    // No slot yet: the button is disabled and nothing is ordered.
    fireEvent.press(screen.getByLabelText('Place Order'));
    expect(api.calls.some((c) => c.path === '/orders')).toBe(false);

    fireEvent.press(await screen.findByText('6 PM - 8 PM'));
    fireEvent.press(screen.getByLabelText('Choose payment method'));
    fireEvent.press(await screen.findByText('Cash on delivery'));
    fireEvent.press(screen.getByLabelText('Place Order'));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/order-confirmation/5501'));
    const order = api.calls.find((c) => c.method === 'POST' && c.path === '/orders');
    expect(order?.body).toEqual(
      expect.objectContaining({ order_type: 'grocery', payment_method: 'cash_on_delivery', delivery_slot_id: 61 }),
    );
  });

  it('refuses a wallet order the balance cannot cover', async () => {
    const api = mockApi(routes(groceryCart(), { 'GET /wallet': { id: 1, balance: '20.00', currency: 'INR' } }));
    renderScreen(<CartScreen />);

    await screen.findByText('Toned Milk 500ml');
    fireEvent.press(screen.getByLabelText('Choose payment method'));
    await screen.findByText(/^Balance ₹20(\.00)?$/);
    fireEvent.press(screen.getByText(/^Balance ₹20(\.00)?$/));
    fireEvent.press(screen.getByLabelText('Place Order'));

    await waitFor(() =>
      expect(toasts()).toContainEqual(expect.objectContaining({ type: 'error', message: expect.stringContaining('Not enough wallet balance') })),
    );
    expect(api.calls.some((c) => c.path === '/orders')).toBe(false);
  });

  it('keeps the customer on the cart when the server rejects the order', async () => {
    mockApi(
      routes(groceryCart(), {
        'POST /orders': respond(422, { success: false, message: 'Toned Milk 500ml is out of stock' }),
      }),
    );
    renderScreen(<CartScreen />);

    await screen.findByText('Toned Milk 500ml');
    fireEvent.press(screen.getByLabelText('Place Order'));

    await waitFor(() =>
      expect(toasts()).toContainEqual(expect.objectContaining({ type: 'error', message: 'Toned Milk 500ml is out of stock' })),
    );
    expect(router.replace).not.toHaveBeenCalled();
  });

  it('asks for an address before an order can be placed', async () => {
    const api = mockApi(routes(groceryCart({ address_id: null }), { 'GET /addresses': [] }));
    renderScreen(<CartScreen />);

    expect(await screen.findByText('Choose address at next step')).toBeOnTheScreen();
    expect(screen.queryByLabelText('Place Order')).toBeNull();
    expect(api.calls.some((c) => c.path === '/orders')).toBe(false);
  });
});
