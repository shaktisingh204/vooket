import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import LoginScreen from '../app/auth/login';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { mockApi, respond } from './support/mockApi';
import { router } from './support/router';
import { renderScreen } from './support/render';

/** The segment control also reads "Sign in"; the submit button is the last one. */
const submitButton = () => screen.getAllByText('Sign in').at(-1)!;

const user = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

describe('Customer login screen', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: null, isAuthenticated: false, initialized: true });
  });

  it('renders the sign-in form', async () => {
    mockApi({ 'GET /app-config': { branding: { name: 'Vooket' } } });
    renderScreen(<LoginScreen />);

    expect(await screen.findByPlaceholderText('you@example.com or 9876543210')).toBeOnTheScreen();
    expect(screen.getByPlaceholderText('Your password')).toBeOnTheScreen();
    expect(screen.getByText('Welcome back')).toBeOnTheScreen();
    expect(screen.getAllByText('Sign in')).toHaveLength(2);
    expect(screen.getByText('Continue with phone OTP')).toBeOnTheScreen();
  });

  it('signs in with email and password against the API', async () => {
    const api = mockApi({
      'GET /app-config': {},
      'POST /auth/login/email': { token: 'tkn-1', user },
    });
    renderScreen(<LoginScreen />);

    fireEvent.changeText(await screen.findByPlaceholderText('you@example.com or 9876543210'), 'asha@example.com');
    fireEvent.changeText(screen.getByPlaceholderText('Your password'), 'secret123');
    fireEvent.press(submitButton());

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/'));
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'POST', path: '/auth/login/email', body: { email: 'asha@example.com', password: 'secret123' } }),
    );
    expect(useAuthStore.getState().isAuthenticated).toBe(true);
    expect(useAuthStore.getState().user?.name).toBe('Asha Rao');
  });

  it('stays on the screen when the API rejects the credentials', async () => {
    const api = mockApi({
      'GET /app-config': {},
      'POST /auth/login/email': respond(422, { success: false, message: 'Invalid credentials', errors: { email: ['These credentials do not match our records.'] } }),
    });
    renderScreen(<LoginScreen />);

    fireEvent.changeText(await screen.findByPlaceholderText('you@example.com or 9876543210'), 'asha@example.com');
    fireEvent.changeText(screen.getByPlaceholderText('Your password'), 'wrong-pass');
    fireEvent.press(submitButton());

    await waitFor(() => expect(api.calls.some((c) => c.path === '/auth/login/email')).toBe(true));
    await waitFor(() =>
      expect(useToastStore.getState().toasts).toContainEqual(
        expect.objectContaining({ type: 'error', message: 'These credentials do not match our records.' }),
      ),
    );
    expect(submitButton()).toBeOnTheScreen();
    expect(router.replace).not.toHaveBeenCalled();
    expect(useAuthStore.getState().isAuthenticated).toBe(false);
  });

  it('does not call the API without a password', async () => {
    const api = mockApi({ 'GET /app-config': {} });
    renderScreen(<LoginScreen />);

    fireEvent.changeText(await screen.findByPlaceholderText('you@example.com or 9876543210'), '9876543210');
    fireEvent.press(submitButton());

    expect(api.calls.filter((c) => c.path.startsWith('/auth/'))).toHaveLength(0);
    expect(useToastStore.getState().toasts).toContainEqual(expect.objectContaining({ type: 'error', message: 'Enter your password.' }));
    expect(router.replace).not.toHaveBeenCalled();
  });
});
