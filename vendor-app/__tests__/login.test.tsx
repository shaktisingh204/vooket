import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import LoginScreen from '../app/login';
import { useAuthStore } from '@/store/authStore';
import { setToken } from '@/lib/tokenStorage';
import { mockApi, respond } from './support/mockApi';
import { renderScreen } from './support/render';
import { vendorUser } from './support/fixtures';

describe('Vendor login screen', () => {
  beforeEach(async () => {
    await setToken(null);
    useAuthStore.setState({ user: null, isAuthenticated: false, initialized: true, bootError: null });
  });

  it('renders the email sign-in form with sign-in disabled until filled', () => {
    mockApi({});
    renderScreen(<LoginScreen />);

    expect(screen.getByText('Store Partner')).toBeOnTheScreen();
    expect(screen.getByLabelText('Email')).toBeOnTheScreen();
    expect(screen.getByLabelText('Password')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Sign in' })).toBeDisabled();
  });

  it('signs a store owner in and loads the vendor profile', async () => {
    const api = mockApi({
      'POST /auth/login/email': { token: 'vendor-token', user: vendorUser },
      'GET /vendor/me': vendorUser,
      'POST /push-tokens': {},
    });
    renderScreen(<LoginScreen />);

    fireEvent.changeText(screen.getByLabelText('Email'), 'ravi@spiceroute.test');
    fireEvent.changeText(screen.getByLabelText('Password'), 'secret123');
    fireEvent.press(screen.getByRole('button', { name: 'Sign in' }));

    await waitFor(() => expect(useAuthStore.getState().isAuthenticated).toBe(true));
    expect(useAuthStore.getState().user?.vendor?.business_name).toBe('Spice Route Kitchen');
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'POST', path: '/auth/login/email', body: { email: 'ravi@spiceroute.test', password: 'secret123' } }),
    );
  });

  it('rejects an account that is not linked to a store', async () => {
    mockApi({
      'POST /auth/login/email': { token: 'customer-token', user: { ...vendorUser, vendor: null } },
      'GET /vendor/me': { ...vendorUser, vendor: null },
    });
    renderScreen(<LoginScreen />);

    fireEvent.changeText(screen.getByLabelText('Email'), 'customer@example.com');
    fireEvent.changeText(screen.getByLabelText('Password'), 'secret123');
    fireEvent.press(screen.getByRole('button', { name: 'Sign in' }));

    expect(await screen.findByText('This account is not linked to a store.')).toBeOnTheScreen();
    expect(useAuthStore.getState().isAuthenticated).toBe(false);
  });

  it('shows the server error for wrong credentials', async () => {
    mockApi({
      'POST /auth/login/email': respond(422, { success: false, message: 'Invalid credentials', errors: { email: ['These credentials do not match our records.'] } }),
    });
    renderScreen(<LoginScreen />);

    fireEvent.changeText(screen.getByLabelText('Email'), 'ravi@spiceroute.test');
    fireEvent.changeText(screen.getByLabelText('Password'), 'nope');
    fireEvent.press(screen.getByRole('button', { name: 'Sign in' }));

    expect(await screen.findByText('These credentials do not match our records.')).toBeOnTheScreen();
    expect(useAuthStore.getState().isAuthenticated).toBe(false);
  });
});
