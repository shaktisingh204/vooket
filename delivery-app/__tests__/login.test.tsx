import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import Login from '../app/(auth)/login';
import Index from '../app/index';
import { useAuthStore } from '@/store/auth';
import { mockApi, respond } from './support/mockApi';
import { router } from './support/router';
import { renderScreen } from './support/render';
import { partnerProfile, partnerUser } from './support/fixtures';

const signedOut = { token: null, user: null, role: null, profile: null, profileStale: false, initialized: true };

describe('Partner login screen', () => {
  beforeEach(() => useAuthStore.setState(signedOut));

  it('sends a signed-out partner from the app root to login', () => {
    renderScreen(<Index />);
    expect(screen.getByTestId('redirect')).toHaveTextContent('/login');
  });

  it('renders role choice and the mobile OTP form', () => {
    renderScreen(<Login />);

    expect(screen.getByText('SuperBasket Partner')).toBeOnTheScreen();
    expect(screen.getByText('Delivery partner')).toBeOnTheScreen();
    expect(screen.getByText('Ride driver')).toBeOnTheScreen();
    expect(screen.getByLabelText('Mobile number')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Send OTP' })).toBeDisabled();
  });

  it('logs a partner in with mobile OTP and opens Home', async () => {
    const api = mockApi({
      'POST /auth/otp/send': { token: 'otp-session', expires_at: null },
      'POST /auth/otp/verify': { token: 'partner-token', user: partnerUser },
      'GET /delivery-partner/profile': partnerProfile(),
    });
    renderScreen(<Login />);

    fireEvent.changeText(screen.getByLabelText('Mobile number'), '98222 22222');
    fireEvent.press(screen.getByRole('button', { name: 'Send OTP' }));
    fireEvent.changeText(await screen.findByLabelText('OTP'), '123456');
    fireEvent.press(screen.getByRole('button', { name: 'Verify & log in' }));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/home'));
    expect(api.calls).toContainEqual(
      expect.objectContaining({ path: '/auth/otp/send', body: expect.objectContaining({ phone: '9822222222', role: 'delivery_partner' }) }),
    );
    expect(api.calls).toContainEqual(
      expect.objectContaining({ path: '/auth/otp/verify', body: expect.objectContaining({ otp: '123456', token: 'otp-session' }) }),
    );
    expect(useAuthStore.getState()).toEqual(expect.objectContaining({ token: 'partner-token', role: 'delivery_partner' }));
  });

  it('routes a partner awaiting approval to the status screen', async () => {
    mockApi({
      'POST /auth/login/email': { token: 'partner-token', user: partnerUser },
      'GET /delivery-partner/profile': partnerProfile({ status: 'pending', is_online: false }),
    });
    renderScreen(<Login />);

    fireEvent.press(screen.getByText('Use email & password instead'));
    fireEvent.changeText(screen.getByLabelText('Email'), 'vikram@partners.test');
    fireEvent.changeText(screen.getByLabelText('Password'), 'secret123');
    fireEvent.press(screen.getByRole('button', { name: 'Log in' }));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/status'));
  });

  it('explains when no partner account exists for the number', async () => {
    mockApi({
      'POST /auth/otp/send': respond(404, { success: false, message: 'Not found' }),
    });
    renderScreen(<Login />);

    fireEvent.changeText(screen.getByLabelText('Mobile number'), '9000000000');
    fireEvent.press(screen.getByRole('button', { name: 'Send OTP' }));

    expect(await screen.findByText('No delivery partner account for this number. Register first.')).toBeOnTheScreen();
    expect(screen.queryByLabelText('OTP')).toBeNull();
    expect(useAuthStore.getState().token).toBeNull();
  });
});
