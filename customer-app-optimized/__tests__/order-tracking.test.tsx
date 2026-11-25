import { fireEvent, screen, waitFor, within } from '@testing-library/react-native';
import OrderDetailScreen from '../app/order/[id]';
import { useToastStore } from '@/shared/stores/toastStore';
import { mockApi, respond } from './support/mockApi';
import { router, setParams } from './support/router';
import { renderScreen } from './support/render';

type Routes = NonNullable<Parameters<typeof mockApi>[0]>;

function order(overrides: Record<string, unknown> = {}) {
  return {
    id: 4401,
    order_number: 'VK-4401',
    user_id: 7,
    vendor_id: 3,
    restaurant_id: 11,
    store_id: null,
    order_type: 'food',
    status: 'PLACED',
    payment_status: 'paid',
    payment_method: 'wallet',
    address_id: 12,
    delivery_address_snapshot: {
      id: 12,
      label: 'Home',
      address_line_1: '12 MG Road',
      address_line_2: null,
      city: 'New Delhi',
      state: 'Delhi',
      postal_code: '110001',
      latitude: '28.6139',
      longitude: '77.2090',
      is_default: true,
    },
    subtotal: '480.00',
    discount_amount: '0.00',
    tax_amount: '24.00',
    delivery_fee: '25.00',
    delivery_gst_percent: '18',
    delivery_gst_amount: '4.50',
    packaging_fee: '0.00',
    handling_fee: '0.00',
    platform_fee: '0.00',
    total_amount: '533.50',
    wallet_used: '533.50',
    coupon_discount: '0.00',
    coupon_code: null,
    tip_amount: '0.00',
    customer_note: 'Ring the bell',
    timing_type: 'instant',
    scheduled_at: null,
    created_at: '2026-11-19T09:00:00Z',
    items: [
      {
        id: 1,
        product_name: 'Paneer Butter Masala',
        product_image: null,
        quantity: 2,
        unit_price: '240.00',
        line_total: '480.00',
        selected_options: [],
      },
    ],
    restaurant: { id: 11, name: 'Spice Route Kitchen', logo: null },
    store: null,
    ...overrides,
  };
}

function tracking(overrides: Record<string, unknown> = {}) {
  return {
    order: { id: 4401, order_number: 'VK-4401', status: 'OUT_FOR_DELIVERY', pickup: null, dropoff: null },
    partner: { id: 9, name: 'Ravi Kumar', phone: '9000000009', vehicle_type: 'bike', vehicle_number: 'DL01AB1234' },
    location: { lat: 28.61, lng: 77.2, heading: null, speed: null, accuracy: null, recorded_at: null, is_stale: false },
    route: { polyline: null, distance_km: 1.2, duration_min: 8, status: 'ok' },
    eta: 8,
    tracking: { enabled: true, in_progress: true, source: 'polling', last_updated_at: null, location_stale: false },
    ...overrides,
  };
}

function routes(o: object, extra: Routes = {}): Routes {
  return {
    'GET /app-config': {},
    'GET /orders/4401': o,
    'GET /orders/4401/tracking': tracking({ partner: null, eta: null, tracking: { enabled: false, in_progress: false } }),
    'GET /orders/4401/preparation-instructions': { instructions: null },
    'GET /banners': [],
    ...extra,
  };
}

const toasts = () => useToastStore.getState().toasts;

describe('Customer order tracking', () => {
  beforeEach(() => setParams({ id: '4401' }));

  it('shows the order status, items, address and bill', async () => {
    mockApi(routes(order()));
    renderScreen(<OrderDetailScreen />);

    expect(await screen.findByText('Waiting for restaurant confirmation')).toBeOnTheScreen();
    expect(screen.getAllByText('Spice Route Kitchen').length).toBeGreaterThan(0);
    expect(screen.getByText('Paneer Butter Masala')).toBeOnTheScreen();
    expect(screen.getByText('12 MG Road, New Delhi, 110001')).toBeOnTheScreen();
    expect(screen.getByText('Delivery note: Ring the bell')).toBeOnTheScreen();
    expect(screen.getByText('Bill details')).toBeOnTheScreen();
  });

  it('shows the live partner, ETA and the delivery OTP while out for delivery', async () => {
    const api = mockApi(
      routes(order({ status: 'OUT_FOR_DELIVERY' }), {
        'GET /orders/4401/tracking': tracking(),
        'GET /orders/4401/delivery-otp': { otp: '482913', expires_at: '2099-01-01T00:00:00Z' },
      }),
    );
    renderScreen(<OrderDetailScreen />);

    expect(await screen.findByText('Your order is on its way')).toBeOnTheScreen();
    expect(await screen.findByText('Ravi Kumar')).toBeOnTheScreen();
    expect(screen.getByText('Arriving in ~8 min')).toBeOnTheScreen();
    expect(screen.getByLabelText('Call Ravi Kumar')).toBeOnTheScreen();
    // The OTP is shown as one box per digit, announced as a whole.
    expect(await screen.findByLabelText('Delivery OTP 482913')).toBeOnTheScreen();
    expect(screen.getAllByText('On the way').length).toBeGreaterThan(0);
    expect(api.calls.some((c) => c.path === '/orders/4401/delivery-otp')).toBe(true);
  });

  it('never asks for the delivery OTP before the order is out for delivery', async () => {
    const api = mockApi(routes(order({ status: 'PREPARING' })));
    renderScreen(<OrderDetailScreen />);

    expect(await screen.findByText('Preparing your order')).toBeOnTheScreen();
    expect(screen.queryByText('Delivery verification')).toBeNull();
    expect(api.calls.some((c) => c.path === '/orders/4401/delivery-otp')).toBe(false);
  });

  it('explains when the OTP is not ready yet instead of showing a code', async () => {
    mockApi(
      routes(order({ status: 'ARRIVED' }), {
        'GET /orders/4401/delivery-otp': respond(409, { success: false, message: 'Ask your delivery partner to request the code' }),
      }),
    );
    renderScreen(<OrderDetailScreen />);

    expect(await screen.findByText('Delivery OTP not ready yet')).toBeOnTheScreen();
  });

  it('tracks grocery picking and packing as their own steps', async () => {
    mockApi(
      routes(
        order({
          order_type: 'grocery',
          status: 'PARTNER_ASSIGNED',
          picking_at: '2026-11-19T09:05:00Z',
          packing_at: '2026-11-19T09:10:00Z',
          restaurant: null,
          restaurant_id: null,
          store_id: 21,
          store: { id: 21, name: 'FreshMart Saket', logo: null },
        }),
      ),
    );
    renderScreen(<OrderDetailScreen />);

    // A partner assigned mid-packing still reads as packing for the customer.
    expect(await screen.findByText('Packing your order')).toBeOnTheScreen();
    expect(screen.getByText('Order progress')).toBeOnTheScreen();
    for (const label of ['Placed', 'Accepted', 'Picking', 'Packing', 'Packed', 'On the way', 'Delivered']) {
      expect(screen.getByText(label)).toBeOnTheScreen();
    }
  });

  it('cancels an order the restaurant has not accepted', async () => {
    const api = mockApi(routes(order(), { 'POST /orders/4401/cancel': order({ status: 'CANCELLED' }) }));
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByText('Cancel order'));
    expect(await screen.findByText('Cancel this order?')).toBeOnTheScreen();
    const buttons = screen.getAllByText('Cancel order');
    fireEvent.press(buttons[buttons.length - 1]);

    await waitFor(() => expect(toasts()).toContainEqual(expect.objectContaining({ message: 'Order cancelled' })));
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'POST', path: '/orders/4401/cancel', body: { reason: 'Customer requested' } }),
    );
  });

  it('does not offer cancel once the restaurant is preparing the order', async () => {
    mockApi(routes(order({ status: 'PREPARING' })));
    renderScreen(<OrderDetailScreen />);

    await screen.findByText('Preparing your order');
    await waitFor(() => expect(screen.queryByText('Get help')).toBeOnTheScreen());
    expect(screen.queryByText('Cancel order')).toBeNull();
  });

  it('lets the customer rate a delivered order', async () => {
    const api = mockApi(routes(order({ status: 'DELIVERED' }), { 'POST /orders/4401/rate': null }));
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByText('Rate order'));
    fireEvent.press(await screen.findByText('Submit'));

    await waitFor(() => expect(toasts()).toContainEqual(expect.objectContaining({ message: 'Thanks for your rating!' })));
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/orders/4401/rate', body: { rating: 5 } }));
  });

  it('shows the cash pending card, tip chips and adds a tip for a cash order', async () => {
    const cod = order({ status: 'PREPARING', payment_method: 'cash_on_delivery', payment_status: 'pending', tip_allowed: true, total_amount: '533.00', updated_at: '2026-11-19T09:05:00Z' });
    const api = mockApi(
      routes(cod, {
        'POST /orders/4401/tip': { ...cod, tip_amount: '20.00', total_amount: '553.00', updated_at: '2026-11-19T09:06:00Z' },
      }),
    );
    renderScreen(<OrderDetailScreen />);

    expect(await screen.findByText('Payment of ₹533 pending')).toBeOnTheScreen();
    expect(screen.getByText('Pay the delivery partner using Cash/UPI')).toBeOnTheScreen();
    expect(screen.getByText('Finding a delivery partner for you…')).toBeOnTheScreen();
    expect(screen.getByText('Your food is being prepared')).toBeOnTheScreen();

    fireEvent.press(screen.getByLabelText('Tip ₹20'));
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/orders/4401/tip', body: { amount: 20 } })),
    );
    await waitFor(() => expect(screen.getByText('Delivery partner tip')).toBeOnTheScreen());
  });

  it('hides the tip chips once the order is prepaid', async () => {
    mockApi(routes(order({ status: 'PREPARING', tip_allowed: false })));
    renderScreen(<OrderDetailScreen />);

    await screen.findByText('Preparing your order');
    expect(screen.queryByLabelText('Tip ₹20')).toBeNull();
  });

  it('never offers to call the restaurant: help goes through support', async () => {
    mockApi(
      routes(
        order({
          status: 'PREPARING',
          restaurant: { id: 11, name: 'Spice Route Kitchen', logo: null, phone: '9811111111' },
        }),
      ),
    );
    renderScreen(<OrderDetailScreen />);

    await screen.findByText('Need help with this order?');
    expect(screen.queryByText(/9811111111/)).toBeNull();
    expect(screen.queryByText('Call store')).toBeNull();
    expect(screen.getByText('Get help')).toBeOnTheScreen();
  });

  it('keeps every bill line, with full labels', async () => {
    mockApi(
      routes(
        order({
          discount_amount: '22.00',
          coupon_code: 'SAVE22',
          extra_distance_fee: '16.00',
          weather_surcharge: '10.00',
          gold_discount: '15.00',
        }),
      ),
    );
    renderScreen(<OrderDetailScreen />);

    await screen.findByText('Bill details');
    for (const label of ['Item subtotal', 'Coupon discount (SAVE22)', 'Vooket Gold discount', 'Delivery fee', 'Extra distance charge', 'Weather surcharge', 'Total']) {
      expect(screen.getByText(label)).toBeOnTheScreen();
    }
  });

  it('shows not-found with a way back when the order is not the customer’s', async () => {
    mockApi({
      'GET /app-config': {},
      'GET /orders/4401': respond(404, { success: false, message: 'Order not found' }),
      'GET /orders/4401/tracking': respond(404, { success: false, message: 'Order not found' }),
    });
    renderScreen(<OrderDetailScreen />);

    expect(await screen.findByText('Order not found')).toBeOnTheScreen();
    fireEvent.press(screen.getByText('Back to orders'));
    expect(router.push).toHaveBeenCalledWith('/orders');
  });
});

describe('Bill details payment badge', () => {
  beforeEach(() => setParams({ id: '4401' }));

  it.each([
    ['a cancelled cash order that was never paid', { status: 'CANCELLED', payment_method: 'cash_on_delivery', payment_status: 'pending' }, 'Not charged'],
    ['a rejected unpaid order', { status: 'REJECTED', payment_method: 'cash_on_delivery', payment_status: 'pending' }, 'Not charged'],
    ['a cancelled paid order with its refund pending', { status: 'CANCELLED', payment_method: 'online', payment_status: 'paid', refund_status: 'pending', refund_amount: '533.50' }, 'Refund in progress'],
    ['a cancelled order that was refunded', { status: 'CANCELLED', payment_method: 'online', payment_status: 'REFUNDED', refund_status: 'completed', refund_amount: '533.50' }, 'Refunded'],
    ['a live cash order', { status: 'PREPARING', payment_method: 'cash_on_delivery', payment_status: 'pending' }, 'pending'],
    ['a live paid order', { status: 'PREPARING', payment_status: 'partial_paid' }, 'partial paid'],
  ])('labels %s', async (_name, overrides, label) => {
    mockApi(routes(order(overrides)));
    renderScreen(<OrderDetailScreen />);

    const badge = await screen.findByTestId('bill-payment-badge');
    expect(within(badge).getByText(label)).toBeOnTheScreen();
  });
});
