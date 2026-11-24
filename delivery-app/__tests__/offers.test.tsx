import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import Home from '../app/(tabs)/home';
import { useAuthStore } from '@/store/auth';
import { mockApi, respond } from './support/mockApi';
import { renderScreen } from './support/render';
import { deliveryOrder, dispatchOffer, earningsToday, partnerProfile, partnerUser } from './support/fixtures';

type Routes = NonNullable<Parameters<typeof mockApi>[0]>;

function signIn(role: 'delivery_partner' | 'driver' = 'delivery_partner') {
  useAuthStore.setState({
    token: 'partner-token',
    user: partnerUser as never,
    role,
    profile: partnerProfile({ is_online: true }) as never,
    profileStale: false,
    initialized: true,
  });
}

function partnerRoutes(extra: Routes = {}): Routes {
  return {
    'GET /notifications/unread-count': { count: 0 },
    'GET /delivery-partner/earnings': earningsToday,
    'GET /delivery-partner/active-job': null,
    'GET /delivery-partner/incoming-orders': [dispatchOffer],
    ...extra,
  };
}

const codOffer = {
  ...dispatchOffer,
  id: 56,
  distance_km: '3.25',
  meta: { service_label: 'Grocery order', estimated_partner_earning: '62.50', trip: { mode: 'extend', current_stops: 1, max_stops: 3 } },
  order: deliveryOrder({ order_type: 'grocery', payment_method: 'cash_on_delivery', payment_status: 'pending', total_amount: '412.00' }),
};

describe('Partner delivery offers', () => {
  beforeEach(() => signIn());

  it('shows the earning, route, distance and cash to collect for a COD offer', async () => {
    mockApi(partnerRoutes({ 'GET /delivery-partner/incoming-orders': [codOffer] }));
    renderScreen(<Home />);

    expect(await screen.findByText('New delivery')).toBeOnTheScreen();
    expect(screen.getByText('Grocery order · #VK-4401')).toBeOnTheScreen();
    expect(screen.getByText('₹62.5')).toBeOnTheScreen();
    expect(screen.getByText('Spice Route Kitchen, Connaught Place')).toBeOnTheScreen();
    expect(screen.getByText('3.3 km')).toBeOnTheScreen();
    expect(screen.getByText('₹412')).toBeOnTheScreen();
    expect(screen.getByText('Adds a stop to your current trip (1/3)')).toBeOnTheScreen();
  });

  it('does not ask for cash on a prepaid offer', async () => {
    mockApi(partnerRoutes());
    renderScreen(<Home />);

    expect(await screen.findByText('New delivery')).toBeOnTheScreen();
    expect(screen.queryByText('Cash to collect')).toBeNull();
  });

  it('rejects an offer and closes it', async () => {
    const api = mockApi(partnerRoutes({ 'POST /delivery-partner/orders/55/reject': null }));
    renderScreen(<Home />);

    fireEvent.press(await screen.findByRole('button', { name: 'Reject' }));

    // Closing the offer takes ~0.9 s even on an idle machine, so the default
    // 1 s waitFor flakes when the suite runs alongside other work.
    await waitFor(() => expect(screen.queryByText('New delivery')).toBeNull(), { timeout: 4000 });
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/delivery-partner/orders/55/reject' }));
    expect(api.calls.some((c) => c.path.endsWith('/accept'))).toBe(false);
  });

  it('keeps the offer open when the reject call fails', async () => {
    mockApi(partnerRoutes({ 'POST /delivery-partner/orders/55/reject': respond(500, { success: false, message: 'Server error' }) }));
    renderScreen(<Home />);

    fireEvent.press(await screen.findByRole('button', { name: 'Reject' }));

    expect(await screen.findByText('Server error')).toBeOnTheScreen();
    expect(screen.getByText('New delivery')).toBeOnTheScreen();
  });

  it('will not accept an offer whose window has closed', async () => {
    const api = mockApi(
      partnerRoutes({ 'GET /delivery-partner/incoming-orders': [{ ...dispatchOffer, expires_at: '2020-01-01T00:00:00Z' }] }),
    );
    renderScreen(<Home />);

    expect(await screen.findByText('0s')).toBeOnTheScreen();
    const accept = screen.getByRole('button', { name: 'Accept' });
    expect(accept).toBeDisabled();
    fireEvent.press(accept);
    expect(api.calls.some((c) => c.path.endsWith('/accept'))).toBe(false);
  });

  it('does not poll offers while offline', async () => {
    useAuthStore.setState({ profile: partnerProfile({ is_online: false }) as never });
    const api = mockApi(partnerRoutes());
    renderScreen(<Home />);

    expect(await screen.findByText('You are offline')).toBeOnTheScreen();
    await waitFor(() => expect(api.calls.some((c) => c.path === '/delivery-partner/active-job')).toBe(true));
    expect(api.calls.some((c) => c.path === '/delivery-partner/incoming-orders')).toBe(false);
    expect(screen.queryByText('New delivery')).toBeNull();
  });
});

describe('Driver ride requests', () => {
  beforeEach(() => signIn('driver'));

  const rideRequest = {
    id: 91,
    ride_id: 77,
    status: 'pending',
    expires_at: null,
    distance_km: '1.4',
    estimated_earning: { earning: '160.00' },
    ride: {
      id: 77,
      ride_number: 'RD-77',
      status: 'REQUESTING',
      pickup_address: 'Connaught Place',
      destination_address: 'Qutub Minar',
      distance_km: '6.4',
      duration_min: 18,
      estimated_fare: '189.00',
      payment_method: 'cash',
      vehicle_type: { id: 3, name: 'Mini' },
    },
  };

  const activeRide = {
    id: 77,
    ride_number: 'RD-77',
    status: 'DRIVER_ASSIGNED',
    pickup_address: 'Connaught Place',
    destination_address: 'Qutub Minar',
    estimated_fare: '189.00',
    payment_method: 'cash',
    payment_status: 'pending',
    user: { id: 7, name: 'Asha Rao', phone: '9876543210' },
  };

  it('shows the net earning and fare, then accepts into the active ride', async () => {
    let accepted = false;
    const api = mockApi({
      'GET /notifications/unread-count': { count: 0 },
      'GET /driver/earnings': { today: 0, this_week: 0, total_trips: 12 },
      'GET /driver/trips/active': () => (accepted ? activeRide : null),
      'GET /driver/incoming-requests': () => (accepted ? [] : [rideRequest]),
      'POST /driver/requests/91/accept': () => {
        accepted = true;
        return activeRide;
      },
    });
    renderScreen(<Home />);

    expect(await screen.findByText('New ride request')).toBeOnTheScreen();
    expect(screen.getByText('Ride · Mini · #RD-77')).toBeOnTheScreen();
    expect(screen.getByText('₹160')).toBeOnTheScreen();
    expect(screen.getByText('Your estimated earning · fare ₹189')).toBeOnTheScreen();
    expect(screen.getByText('~18 min')).toBeOnTheScreen();
    expect(screen.getByText('1.4 km to pickup')).toBeOnTheScreen();

    fireEvent.press(screen.getByRole('button', { name: 'Accept' }));

    expect(await screen.findByText('Active ride')).toBeOnTheScreen();
    expect(screen.queryByText('New ride request')).toBeNull();
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/driver/requests/91/accept' }));
  });

  it('shows why a ride request could not be accepted', async () => {
    mockApi({
      'GET /notifications/unread-count': { count: 0 },
      'GET /driver/earnings': { today: 0, this_week: 0, total_trips: 12 },
      'GET /driver/trips/active': null,
      'GET /driver/incoming-requests': [rideRequest],
      'POST /driver/requests/91/accept': respond(409, { success: false, message: 'The rider cancelled this request.' }),
    });
    renderScreen(<Home />);

    fireEvent.press(await screen.findByRole('button', { name: 'Accept' }));

    expect(await screen.findByText('The rider cancelled this request.')).toBeOnTheScreen();
    expect(screen.queryByText('Active ride')).toBeNull();
  });
});
