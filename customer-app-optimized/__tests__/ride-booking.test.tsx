import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import RidesScreen from '../app/rides/index';
import RideConfirmPickupScreen from '../app/rides/confirm-pickup';
import RideDetailScreen from '../app/ride/[id]';
import { useRidesDraftStore } from '@/modules/rides';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { mockApi, respond } from './support/mockApi';
import { router, setParams } from './support/router';
import { renderScreen } from './support/render';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const bike = { id: 1, name: 'Bike', code: 'bike', icon: null, description: null, capacity: 1, ac: false, is_active: true, sort_order: 1 };
const mini = { id: 3, name: 'Mini', code: 'mini', icon: null, description: null, capacity: 4, ac: true, is_active: true, sort_order: 3 };

function estimate(vt: typeof bike, fare: string, extra: Record<string, unknown> = {}) {
  return {
    vehicle_type: vt,
    distance_km: 6.4,
    duration_min: 18,
    base_fare: '20.00',
    distance_charge: '40.00',
    time_charge: '10.00',
    booking_fee: '5.00',
    platform_fee: '2.00',
    tax_amount: '0.00',
    estimated_fare: fare,
    fare_rule_id: 1,
    ...extra,
  };
}

const pickup = { latitude: 28.6139, longitude: 77.209, label: 'Connaught Place' };
const drop = { latitude: 28.5245, longitude: 77.1855, label: 'Qutub Minar' };

const routeData = { polyline: null, distance_km: 6.4, duration_min: 18 };

function bookingRoutes(extra: Record<string, unknown> = {}) {
  return {
    'GET /app-config': { payments: { online_available: false } },
    'POST /rides/route': routeData,
    'POST /rides/estimate': [estimate(bike, '77.00'), estimate(mini, '189.00')],
    'GET /rides/nearby-drivers': [
      { id: 1, vehicle_type_id: 1, latitude: 28.61, longitude: 77.2, eta_min: 3 },
      { id: 2, vehicle_type_id: 3, latitude: 28.61, longitude: 77.2, eta_min: 6 },
    ],
    'GET /rides/promos': [],
    'GET /banners': [],
    'GET /addresses': [],
    'GET /wallet': { id: 1, balance: '50.00', currency: 'INR' },
    ...extra,
  };
}

function ride(overrides: Record<string, unknown> = {}) {
  return {
    id: 77,
    ride_number: 'RD-77',
    user_id: 7,
    driver_id: null,
    vehicle_id: null,
    vehicle_type_id: 3,
    status: 'REQUESTING',
    pickup_address: 'Connaught Place',
    pickup_latitude: '28.6139',
    pickup_longitude: '77.2090',
    destination_address: 'Qutub Minar',
    destination_latitude: '28.5245',
    destination_longitude: '77.1855',
    distance_km: '6.4',
    duration_min: 18,
    base_fare: '40.00',
    distance_charge: '120.00',
    time_charge: '20.00',
    booking_fee: '5.00',
    platform_fee: '4.00',
    estimated_fare: '189.00',
    final_fare: null,
    coupon_code: null,
    payment_method: 'cash',
    payment_status: 'pending',
    scheduled_at: null,
    driver_assigned_at: null,
    driver_arriving_at: null,
    driver_arrived_at: null,
    trip_started_at: null,
    trip_completed_at: null,
    cancelled_at: null,
    cancel_reason: null,
    created_at: '2026-11-19T09:00:00Z',
    vehicle_type: mini,
    ...overrides,
  };
}

const toasts = () => useToastStore.getState().toasts;
const bookCall = (api: ReturnType<typeof mockApi>) => api.calls.find((c) => c.method === 'POST' && c.path === '/rides');

beforeEach(() => {
  useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
  useRidesDraftStore.getState().reset();
});

describe('Ride booking: choose a ride', () => {
  it('prices every vehicle for the route, preselects the cheapest and books the one picked', async () => {
    useRidesDraftStore.setState({ pickup, drop });
    const api = mockApi(bookingRoutes());
    renderScreen(<RidesScreen />);

    expect(await screen.findByText('Book Bike')).toBeOnTheScreen();
    expect(screen.getByText('Cheapest')).toBeOnTheScreen();
    expect(screen.getByText('Mini')).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Mini'));
    fireEvent.press(await screen.findByText('Book Mini'));

    expect(router.push).toHaveBeenCalledWith('/rides/confirm-pickup');
    expect(useRidesDraftStore.getState().selectedVehicle?.id).toBe(3);
    const priced = api.calls.find((c) => c.path === '/rides/estimate');
    expect(priced?.body).toEqual({
      pickup_latitude: pickup.latitude,
      pickup_longitude: pickup.longitude,
      destination_latitude: drop.latitude,
      destination_longitude: drop.longitude,
    });
  });

  it('does not offer booking before a destination is chosen', async () => {
    useRidesDraftStore.setState({ pickup });
    const api = mockApi(bookingRoutes());
    renderScreen(<RidesScreen />);

    expect((await screen.findAllByText('Where do you want to go?')).length).toBeGreaterThan(0);
    expect(screen.queryByText(/^Book /)).toBeNull();
    expect(api.calls.some((c) => c.path === '/rides/estimate')).toBe(false);
  });
});

describe('Ride booking: confirm pickup', () => {
  beforeEach(() => {
    useRidesDraftStore.setState({ pickup, drop, selectedVehicle: mini });
  });

  it('books the ride with cash and opens the live ride', async () => {
    const api = mockApi(bookingRoutes({ 'POST /rides': ride() }));
    renderScreen(<RideConfirmPickupScreen />);

    expect(await screen.findByText(/^₹189(\.00)?$/)).toBeOnTheScreen();
    expect(screen.getByText('6.4 km · ~18 min')).toBeOnTheScreen();
    fireEvent.press(screen.getByTestId('confirm-pickup'));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/ride/77'));
    expect(bookCall(api)?.body).toEqual(
      expect.objectContaining({
        vehicle_type_id: 3,
        pickup_address: 'Connaught Place',
        destination_address: 'Qutub Minar',
        payment_method: 'cash',
        idempotency_key: expect.any(String),
      }),
    );
    expect(bookCall(api)?.body).not.toHaveProperty('coupon_code');
    expect(toasts()).toContainEqual(expect.objectContaining({ message: 'Ride requested — finding a driver' }));
  });

  it('refuses a wallet ride the balance cannot cover', async () => {
    const api = mockApi(bookingRoutes());
    renderScreen(<RideConfirmPickupScreen />);

    await screen.findByText(/^₹189(\.00)?$/);
    fireEvent.press(await screen.findByText(/^Balance ₹50(\.00)?$/));
    fireEvent.press(screen.getByTestId('confirm-pickup'));

    expect(await screen.findByText(/wallet balance is lower than the estimated fare/)).toBeOnTheScreen();
    expect(bookCall(api)).toBeUndefined();
  });

  it('will not book an online ride while online payment is off', async () => {
    const api = mockApi(bookingRoutes({ 'POST /rides': ride() }));
    renderScreen(<RideConfirmPickupScreen />);

    await screen.findByText(/^₹189(\.00)?$/);
    fireEvent.press(screen.getByText('Online'));
    expect(toasts()).toContainEqual(expect.objectContaining({ type: 'error' }));
    fireEvent.press(screen.getByTestId('confirm-pickup'));

    await waitFor(() => expect(router.replace).toHaveBeenCalled());
    // Still cash: the disabled method was never selected.
    expect(bookCall(api)?.body).toEqual(expect.objectContaining({ payment_method: 'cash' }));
  });

  it('switches off cash after repeated cancellations and books with another method', async () => {
    const message = 'Cash on delivery is disabled after 2 cancellations — pay online';
    const api = mockApi(
      bookingRoutes({
        'POST /rides': ride(),
        'GET /wallet': { id: 1, balance: '500.00', currency: 'INR' },
        'GET /profile/payment-permissions': {
          cod_enabled: false,
          online_enabled: true,
          cod_disabled_reason: 'cancellation_limit',
          cod_message: message,
          cancellation_threshold: 2,
        },
      }),
    );
    renderScreen(<RideConfirmPickupScreen />);

    await screen.findByText(/^₹189(\.00)?$/);
    expect(await screen.findByTestId('cash-disabled-notice')).toHaveTextContent(message);
    fireEvent.press(screen.getByText('Cash'));
    expect(toasts()).toContainEqual(expect.objectContaining({ type: 'error', message }));

    fireEvent.press(screen.getByTestId('confirm-pickup'));
    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/ride/77'));
    expect(bookCall(api)?.body).toEqual(expect.objectContaining({ payment_method: 'wallet' }));
  });

  it('redeems a coupon only after the server accepts it for the quote', async () => {
    const api = mockApi(
      bookingRoutes({
        'POST /rides': ride({ coupon_code: 'RIDE50' }),
        'POST /rides/estimate': ({ body }: { body: Record<string, unknown> }) =>
          body.coupon_code === 'RIDE50'
            ? [estimate(mini, '139.00', { coupon: { code: 'RIDE50', applied: true, discount: 50, message: null } })]
            : body.coupon_code
              ? [estimate(mini, '189.00', { coupon: { code: body.coupon_code, applied: false, discount: 0, message: 'Coupon expired' } })]
              : [estimate(mini, '189.00')],
      }),
    );
    renderScreen(<RideConfirmPickupScreen />);

    await screen.findByText(/^₹189(\.00)?$/);
    fireEvent.changeText(screen.getByPlaceholderText('Enter coupon code'), 'old10');
    fireEvent.press(screen.getByText('Apply'));
    expect(await screen.findByText('Coupon expired')).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Remove'));
    fireEvent.changeText(await screen.findByPlaceholderText('Enter coupon code'), 'ride50');
    fireEvent.press(screen.getByText('Apply'));
    expect(await screen.findByText(/^Applied · ₹50(\.00)? off this ride$/)).toBeOnTheScreen();

    fireEvent.press(screen.getByTestId('confirm-pickup'));
    await waitFor(() => expect(bookCall(api)).toBeDefined());
    expect(bookCall(api)?.body).toEqual(expect.objectContaining({ coupon_code: 'RIDE50' }));
  });

  it('shows the server’s refusal and stays on the screen', async () => {
    mockApi(bookingRoutes({ 'POST /rides': respond(422, { success: false, message: 'You already have an active ride' }) }));
    renderScreen(<RideConfirmPickupScreen />);

    await screen.findByText(/^₹189(\.00)?$/);
    fireEvent.press(screen.getByTestId('confirm-pickup'));

    expect(await screen.findByText('You already have an active ride')).toBeOnTheScreen();
    expect(router.replace).not.toHaveBeenCalledWith(expect.stringMatching(/^\/ride\//));
  });

  it('sends an incomplete draft back to the rides home without booking', async () => {
    useRidesDraftStore.getState().reset();
    const api = mockApi(bookingRoutes());
    renderScreen(<RideConfirmPickupScreen />);

    expect(router.replace).toHaveBeenCalledWith('/rides');
    // The (mocked) router does not unmount the screen; it must still refuse to book.
    await screen.findByText(/^Balance ₹50(\.00)?$/);
    fireEvent.press(screen.getByTestId('confirm-pickup'));
    expect(bookCall(api)).toBeUndefined();
    expect(api.calls.some((c) => c.path === '/rides/estimate')).toBe(false);
  });
});

describe('Ride booking: live ride', () => {
  beforeEach(() => setParams({ id: '77' }));

  it('shows the driver search and lets the customer cancel', async () => {
    const api = mockApi({ 'GET /app-config': {}, 'GET /rides/77': ride(), 'POST /rides/77/cancel': ride({ status: 'CANCELLED' }) });
    renderScreen(<RideDetailScreen />);

    expect(await screen.findByText('Searching for a driver…')).toBeOnTheScreen();
    fireEvent.press(screen.getByText('Cancel ride'));

    await waitFor(() => expect(toasts()).toContainEqual(expect.objectContaining({ message: 'Ride cancelled' })));
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'POST', path: '/rides/77/cancel', body: { reason: 'Customer cancelled' } }),
    );
  });

  it('shows the assigned driver and the trip OTP to share', async () => {
    mockApi({
      'GET /app-config': {},
      'GET /rides/77': ride({
        status: 'DRIVER_ARRIVING',
        driver_id: 5,
        otp: '4821',
        otp_verified: false,
        driver: { id: 5, name: 'Suresh Yadav', phone: '9000000005', vehicle_number: 'DL3CAB1234', rating: 4.8 },
      }),
      'GET /rides/77/tracking': { eta: 4, route: { polyline: null } },
    });
    renderScreen(<RideDetailScreen />);

    expect(await screen.findByText('Suresh Yadav')).toBeOnTheScreen();
    expect(screen.getByText('Trip OTP')).toBeOnTheScreen();
    expect(screen.getByText('4821')).toBeOnTheScreen();
    expect(screen.getByLabelText('Call driver')).toBeOnTheScreen();
    expect(screen.getByText('Cancel ride')).toBeOnTheScreen();
  });

  it('hides the OTP and cancel once the trip has started', async () => {
    mockApi({
      'GET /app-config': {},
      'GET /rides/77': ride({
        status: 'IN_PROGRESS',
        otp: '4821',
        otp_verified: true,
        driver: { id: 5, name: 'Suresh Yadav', phone: null, vehicle_number: 'DL3CAB1234' },
      }),
      'GET /rides/77/tracking': { eta: 12, route: { polyline: null } },
    });
    renderScreen(<RideDetailScreen />);

    expect(await screen.findByText('Suresh Yadav')).toBeOnTheScreen();
    expect(screen.queryByText('4821')).toBeNull();
    expect(screen.queryByText('Cancel ride')).toBeNull();
  });

  it('offers receipt and rating once the trip is completed', async () => {
    const api = mockApi({
      'GET /app-config': {},
      'GET /rides/77': ride({ status: 'COMPLETED', final_fare: '201.00', payment_status: 'paid' }),
      'POST /rides/77/rate': null,
    });
    renderScreen(<RideDetailScreen />);

    expect(await screen.findByText('Final fare')).toBeOnTheScreen();
    fireEvent.press(screen.getByText('Rate driver'));
    fireEvent.press(await screen.findByText('Submit'));

    await waitFor(() => expect(toasts()).toContainEqual(expect.objectContaining({ message: 'Thanks for rating your driver!' })));
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/rides/77/rate', body: { rating: 5 } }));
  });
});
