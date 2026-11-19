import { Alert } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import Home from '../app/(tabs)/home';
import { useAuthStore } from '@/store/auth';
import { mockApi, respond } from './support/mockApi';
import { renderScreen } from './support/render';
import { deliveryOrder, dispatchOffer, earningsToday, partnerProfile, partnerUser } from './support/fixtures';

function signIn(online = true) {
  useAuthStore.setState({
    token: 'partner-token',
    user: partnerUser as never,
    role: 'delivery_partner',
    profile: partnerProfile({ is_online: online }) as never,
    profileStale: false,
    initialized: true,
  });
}

const base = {
  'GET /notifications/unread-count': { count: 0 },
  'GET /delivery-partner/earnings': earningsToday,
};

describe('Partner home', () => {
  it('renders the dashboard: status, today earnings and the idle state', async () => {
    signIn(true);
    mockApi({ ...base, 'GET /delivery-partner/active-job': null, 'GET /delivery-partner/incoming-orders': [] });
    renderScreen(<Home />);

    expect(screen.getByText('Hi Vikram')).toBeOnTheScreen();
    expect(screen.getByText('You are online')).toBeOnTheScreen();
    expect(await screen.findByText('Waiting for offers')).toBeOnTheScreen();
    expect(await screen.findByText('₹320')).toBeOnTheScreen();
    expect(screen.getByText('88')).toBeOnTheScreen();
  });

  it('goes online through the availability endpoint', async () => {
    signIn(false);
    const api = mockApi({
      ...base,
      'GET /delivery-partner/active-job': null,
      'GET /delivery-partner/incoming-orders': [],
      'POST /delivery-partner/availability': { is_online: true },
    });
    renderScreen(<Home />);
    expect(screen.getByText('You are offline')).toBeOnTheScreen();

    fireEvent(screen.getByRole('switch'), 'valueChange', true);

    expect(await screen.findByText('You are online')).toBeOnTheScreen();
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/delivery-partner/availability' }));
  });

  it('shows an incoming offer and accepts it into the active job', async () => {
    signIn(true);
    let accepted = false;
    const api = mockApi({
      ...base,
      'GET /delivery-partner/active-job': () => (accepted ? deliveryOrder() : null),
      'GET /delivery-partner/incoming-orders': () => (accepted ? [] : [dispatchOffer]),
      'POST /delivery-partner/orders/55/accept': () => {
        accepted = true;
        return { ...dispatchOffer, status: 'accepted' };
      },
      'POST /delivery-partner/orders/4401/status': ({ body }) => deliveryOrder({ status: String(body.status).toUpperCase() }),
    });
    renderScreen(<Home />);

    expect(await screen.findByText('New delivery')).toBeOnTheScreen();
    expect(screen.getByText('Food order · #VK-4401')).toBeOnTheScreen();
    expect(screen.getByText('₹48')).toBeOnTheScreen();

    fireEvent.press(screen.getByRole('button', { name: 'Accept' }));

    expect(await screen.findByText('Active delivery')).toBeOnTheScreen();
    expect(screen.queryByText('New delivery')).toBeNull();
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/delivery-partner/orders/55/accept' }));

    // Active job: confirm pickup moves the order on.
    fireEvent.press(screen.getByRole('button', { name: 'Confirm pickup' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'POST', path: '/delivery-partner/orders/4401/status', body: { status: 'picked_up' } }),
      ),
    );
    expect(await screen.findByRole('button', { name: 'Start delivery' })).toBeOnTheScreen();
  });

  it('keeps the offer open with an error when it was already taken', async () => {
    signIn(true);
    mockApi({
      ...base,
      'GET /delivery-partner/active-job': null,
      'GET /delivery-partner/incoming-orders': [dispatchOffer],
      'POST /delivery-partner/orders/55/accept': respond(409, { success: false, message: 'This order was already accepted by another partner.' }),
    });
    renderScreen(<Home />);

    fireEvent.press(await screen.findByRole('button', { name: 'Accept' }));

    expect(await screen.findByText('This order was already accepted by another partner.')).toBeOnTheScreen();
    expect(screen.queryByText('Active delivery')).toBeNull();
  });

  it('blocks pickup until the vendor marks the order ready', async () => {
    signIn(true);
    const api = mockApi({
      ...base,
      'GET /delivery-partner/active-job': deliveryOrder({ ready_for_pickup: false }),
      'GET /delivery-partner/incoming-orders': [],
    });
    renderScreen(<Home />);

    const card = await screen.findByText('Active delivery');
    expect(card).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Waiting for order to be ready' })).toBeDisabled();
    expect(screen.queryByRole('button', { name: 'Confirm pickup' })).toBeNull();
    expect(api.calls.some((c) => c.path.endsWith('/status'))).toBe(false);
  });

  it('alerts when going online is refused', async () => {
    signIn(false);
    const alert = jest.spyOn(Alert, 'alert').mockImplementation(() => undefined);
    mockApi({
      ...base,
      'GET /delivery-partner/active-job': null,
      'POST /delivery-partner/availability': respond(422, { success: false, message: 'Upload your documents before going online.' }),
    });
    renderScreen(<Home />);

    fireEvent(screen.getByRole('switch'), 'valueChange', true);

    await waitFor(() => expect(alert).toHaveBeenCalledWith('Could not change status', 'Upload your documents before going online.'));
    expect(screen.getByText('You are offline')).toBeOnTheScreen();
    alert.mockRestore();
  });
});
