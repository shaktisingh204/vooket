import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import RegisterScreen from '../app/auth/register';
import ProfileScreen from '../app/profile';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useAppStore } from '@/shared/stores/appStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { buildOrderSteps, effectiveFoodStatus } from '@/shared/utils/orderStatus';
import { mapsAvailableFor } from '@/shared/utils/nativeMaps';
import { mockApi } from './support/mockApi';
import { router } from './support/router';
import { renderScreen } from './support/render';

const user = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const wallet = { id: 1, balance: '100.00', currency: 'INR' };

function fillRegistration() {
  fireEvent.changeText(screen.getByPlaceholderText('Aarav Sharma'), 'Asha Rao');
  fireEvent.changeText(screen.getAllByPlaceholderText('9876543210')[0], '9876543210');
  fireEvent.changeText(screen.getByPlaceholderText('At least 8 characters'), 'secret123');
  fireEvent.changeText(screen.getByPlaceholderText('Re-enter your password'), 'secret123');
}

describe('Sign-up follows the server OTP switch', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: null, isAuthenticated: false, initialized: true, otpToken: null });
  });

  it('signs up without an OTP when the server turned the switch off', async () => {
    const api = mockApi({
      'GET /app-config': { otp: { enabled: false, registration_required: false } },
      'POST /auth/register': { token: 'tkn-reg', user },
    });
    renderScreen(<RegisterScreen />);

    await waitFor(() => expect(api.calls.some((c) => c.path === '/app-config')).toBe(true));
    await waitFor(() => expect(screen.queryByPlaceholderText('6-digit code')).toBeNull());
    expect(screen.queryByText('Send OTP to verify phone')).toBeNull();

    fillRegistration();
    fireEvent.press(screen.getByText('Create account'));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/'));
    const call = api.calls.find((c) => c.path === '/auth/register');
    expect(call?.body).toEqual(
      expect.objectContaining({ name: 'Asha Rao', phone: '9876543210', password: 'secret123' }),
    );
    expect(call?.body).not.toHaveProperty('otp');
    expect(call?.body).not.toHaveProperty('otp_token');
    expect(call?.body).not.toHaveProperty('otpRequired');
    expect(useAuthStore.getState().isAuthenticated).toBe(true);
  });

  it('keeps the OTP step when the config does not say otherwise', async () => {
    const api = mockApi({ 'GET /app-config': {} });
    renderScreen(<RegisterScreen />);

    expect(await screen.findByPlaceholderText('6-digit code')).toBeOnTheScreen();
    fillRegistration();
    fireEvent.press(screen.getByText('Create account'));

    expect(api.calls.some((c) => c.path === '/auth/register')).toBe(false);
    expect(useToastStore.getState().toasts).toContainEqual(
      expect.objectContaining({ type: 'error', message: 'Verify your phone: send the OTP and enter the 6-digit code.' }),
    );
  });
});

describe('Profile', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: user as never, isAuthenticated: true, initialized: true });
  });

  it('hides the not-yet-built rows on the Rides profile', async () => {
    useAppStore.setState({ service: 'rides' });
    mockApi({ 'GET /app-config': {}, 'GET /wallet': wallet });
    renderScreen(<ProfileScreen />);

    expect(await screen.findByText('My Rewards')).toBeOnTheScreen();
    for (const label of ['Safety', 'Refer and Earn', 'Become a Captain!']) {
      expect(screen.queryByText(label)).toBeNull();
    }
    expect(screen.queryByText(/ Pass$/)).toBeNull();
  });

  it('shows the Join Vooket Gold card on the Food profile and marks notifications as read', async () => {
    useAppStore.setState({ service: 'food' });
    const api = mockApi({
      'GET /app-config': {},
      'GET /wallet': wallet,
      'GET /notifications': {
        data: [
          { id: 5, title: 'Order delivered', body: 'Enjoy!', is_read: false, created_at: '2026-11-01T10:00:00Z' },
          { id: 6, title: 'Order accepted', body: 'Cooking', is_read: false, created_at: '2026-11-01T09:00:00Z' },
        ],
      },
      'POST /notifications/5/read': { id: 5, is_read: true },
      'POST /notifications/read-all': null,
    });
    renderScreen(<ProfileScreen />);

    expect(await screen.findByText('Your profile')).toBeOnTheScreen();
    // The membership card is branded Vooket Gold (never "SuperApp Gold") and opens the Membership screen.
    expect(screen.queryByText(/SuperApp Gold/)).toBeNull();
    fireEvent.press(screen.getByText('Join Vooket Gold'));
    expect(router.push).toHaveBeenCalledWith('/membership');

    fireEvent.press(screen.getAllByText('Notifications')[0]);
    fireEvent.press(await screen.findByText('Order delivered'));
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/notifications/5/read' })),
    );

    fireEvent.press(screen.getByText('Mark all as read'));
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/notifications/read-all' })),
    );
    // Every row is read now, so the action goes away.
    await waitFor(() => expect(screen.queryByText('Mark all as read')).toBeNull());
  });
});

describe('Food order tracker', () => {
  it('walks the food steps from the real status', () => {
    const steps = buildOrderSteps('PREPARING');
    expect(steps.map((s) => s.label)).toEqual([
      'Placed', 'Accepted', 'Preparing', 'Ready', 'Partner assigned', 'Picked up', 'On the way', 'Delivered',
    ]);
    expect(steps.map((s) => s.state)).toEqual(['done', 'done', 'current', 'todo', 'todo', 'todo', 'todo', 'todo']);
  });

  it('does not tick Preparing / Ready early when a partner is assigned mid-kitchen', () => {
    expect(effectiveFoodStatus({ status: 'PARTNER_ASSIGNED' })).toBe('ACCEPTED');
    expect(effectiveFoodStatus({ status: 'PARTNER_ASSIGNED', preparing_at: '2026-11-01T10:00:00Z' })).toBe('PREPARING');
    expect(
      effectiveFoodStatus({ status: 'PARTNER_ASSIGNED', preparing_at: '2026-11-01T10:00:00Z', ready_at: '2026-11-01T10:10:00Z' }),
    ).toBe('PARTNER_ASSIGNED');
    expect(effectiveFoodStatus({ status: 'OUT_FOR_DELIVERY' })).toBe('OUT_FOR_DELIVERY');
  });
});

describe('maps availability', () => {
  it('is off on an Android build made without a Maps key', () => {
    expect(mapsAvailableFor('android', 'standalone', { googleMapsAndroid: false })).toBe(false);
    expect(mapsAvailableFor('android', 'bare', {})).toBe(false);
    expect(mapsAvailableFor('android', 'standalone', undefined)).toBe(false);
  });

  it('is on for Android builds with the key, Expo Go and iOS', () => {
    expect(mapsAvailableFor('android', 'standalone', { googleMapsAndroid: true })).toBe(true);
    expect(mapsAvailableFor('android', 'storeClient', {})).toBe(true);
    expect(mapsAvailableFor('ios', 'standalone', {})).toBe(true);
  });
});
