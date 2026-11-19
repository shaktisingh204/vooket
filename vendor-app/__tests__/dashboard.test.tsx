import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import DashboardScreen from '../app/(tabs)/index';
import { useAuthStore } from '@/store/authStore';
import { mockApi, respond } from './support/mockApi';
import { router } from './support/router';
import { renderScreen } from './support/render';
import { dashboard, vendorUser } from './support/fixtures';

describe('Vendor dashboard', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: vendorUser as never, isAuthenticated: true, initialized: true, bootError: null });
  });

  it('renders store status, counters and recent orders from the API', async () => {
    const api = mockApi({ 'GET /vendor/dashboard': dashboard, 'GET /notifications/unread-count': { count: 0 } });
    renderScreen(<DashboardScreen />);

    expect(screen.getByText('Spice Route Kitchen')).toBeOnTheScreen();
    expect(screen.getByText('Store is open')).toBeOnTheScreen();
    expect(await screen.findByText('14')).toBeOnTheScreen();
    expect(screen.getByText('₹5320.50')).toBeOnTheScreen();
    expect(screen.getByText('#VK-701')).toBeOnTheScreen();
    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/vendor/dashboard', query: { days: '1' } }));

    fireEvent.press(screen.getByText('#VK-701'));
    expect(router.push).toHaveBeenCalledWith('/order/701');
  });

  it('toggles the store closed through the status endpoint', async () => {
    const api = mockApi({
      'GET /vendor/dashboard': dashboard,
      'GET /notifications/unread-count': { count: 0 },
      'PATCH /vendor/status': { is_open: false },
      'GET /vendor/me': vendorUser,
    });
    renderScreen(<DashboardScreen />);
    await screen.findByText('14');

    fireEvent(screen.getByLabelText('Store open'), 'valueChange', false);

    expect(await screen.findByText('Store is closed')).toBeOnTheScreen();
    await waitFor(() => expect(api.calls).toContainEqual(expect.objectContaining({ method: 'PATCH', path: '/vendor/status', body: { is_open: false } })));
  });

  it('reverts the toggle and shows the error when the API refuses', async () => {
    mockApi({
      'GET /vendor/dashboard': dashboard,
      'GET /notifications/unread-count': { count: 0 },
      'PATCH /vendor/status': respond(403, { success: false, message: 'Only the store owner can change status.' }),
    });
    renderScreen(<DashboardScreen />);
    await screen.findByText('14');

    fireEvent(screen.getByLabelText('Store open'), 'valueChange', false);

    expect(await screen.findByText('Only the store owner can change status.')).toBeOnTheScreen();
    expect(screen.getByText('Store is open')).toBeOnTheScreen();
  });
});
