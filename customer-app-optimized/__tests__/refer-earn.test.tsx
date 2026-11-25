import { Linking, Share } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import ReferScreen from '../app/refer';
import RegisterScreen from '../app/auth/register';
import { ReferEarnBanner } from '@/features/referral/components/ReferEarnBanner';
import { referralCodeFromUrl } from '@/features/referral/components/ReferralLinkCapture';
import { normalizeCode, pendingReferralCode, rememberReferralCode } from '@/features/referral/services/referralApi';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { mockApi, respond } from './support/mockApi';
import { renderScreen } from './support/render';
import { router, setParams } from './support/router';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

function overview(overrides: Record<string, unknown> = {}) {
  return {
    referral_code: 'ASHA01',
    share_url: 'https://new.vooket.com/?ref=ASHA01',
    app_link: 'vooket://auth/register?ref=ASHA01',
    share_message: 'Sign up with my code ASHA01 and get ₹50: https://new.vooket.com/?ref=ASHA01',
    is_active: true,
    rule: { referrer_reward: '100.00', referee_reward: '50.00', min_orders: 1, min_order_amount: '100.00', window_days: 30, apply_within_days: 7, max_rewards_per_referrer: 10, max_earnings_per_referrer: null },
    cap_reached: false,
    total_referrals: 2,
    successful_referrals: 1,
    pending_referrals: 1,
    total_earned: '100.00',
    pending_amount: '100.00',
    referrals: [
      { id: 1, friend_name: 'Ravi', status: 'credited', reward: '100.00', capped: false, joined_at: '2026-11-01T10:00:00Z', expires_at: null, rewarded_at: '2026-11-03T10:00:00Z' },
      { id: 2, friend_name: 'Meena', status: 'pending', reward: '100.00', capped: false, joined_at: '2026-11-20T10:00:00Z', expires_at: '2026-12-20T10:00:00Z', rewarded_at: null },
    ],
    referred_by: null,
    can_apply_code: false,
    ...overrides,
  };
}

describe('Refer & earn', () => {
  beforeEach(async () => {
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true, otpToken: null });
    useToastStore.setState({ toasts: [] } as never);
    await AsyncStorage.clear();
  });

  it('shows the code, how it works and each friend with the reward status', async () => {
    mockApi({ 'GET /referral': overview() });
    renderScreen(<ReferScreen />);

    expect(await screen.findByText('ASHA01')).toBeOnTheScreen();
    expect(screen.getByText('Invite friends, earn ₹100 each')).toBeOnTheScreen();
    expect(screen.getByText('How it works')).toBeOnTheScreen();
    expect(screen.getByText(/You get ₹100 and your friend gets ₹50/)).toBeOnTheScreen();
    expect(screen.getByText(/up to 10 friends/)).toBeOnTheScreen();
    expect(screen.getByText('Ravi')).toBeOnTheScreen();
    expect(screen.getByText('Credited')).toBeOnTheScreen();
    expect(screen.getByText('Meena')).toBeOnTheScreen();
    expect(screen.getAllByText('Pending')).toHaveLength(2); // the stat tile and Meena's pill
  });

  it('shares the invite on WhatsApp and through the share sheet', async () => {
    mockApi({ 'GET /referral': overview() });
    const canOpen = jest.spyOn(Linking, 'canOpenURL').mockResolvedValue(true);
    const open = jest.spyOn(Linking, 'openURL').mockResolvedValue(true);
    const share = jest.spyOn(Share, 'share').mockResolvedValue({ action: 'sharedAction' } as never);
    renderScreen(<ReferScreen />);

    fireEvent.press(await screen.findByLabelText('Share on WhatsApp'));
    await waitFor(() => expect(open).toHaveBeenCalledWith(expect.stringContaining('whatsapp://send?text=')));
    expect(open.mock.calls[0][0]).toContain(encodeURIComponent('https://new.vooket.com/?ref=ASHA01'));

    fireEvent.press(screen.getByText('Copy link'));
    expect(share).toHaveBeenCalledWith(expect.objectContaining({ url: 'https://new.vooket.com/?ref=ASHA01' }));

    canOpen.mockRestore();
    open.mockRestore();
    share.mockRestore();
  });

  it('lets a new customer apply a friend\'s code', async () => {
    const api = mockApi({
      'GET /referral': overview({ can_apply_code: true, referrals: [], total_referrals: 0 }),
      'POST /referral/apply': { status: 'pending', reward: '50.00', referrer_name: 'Ravi' },
    });
    renderScreen(<ReferScreen />);

    fireEvent.changeText(await screen.findByLabelText("Friend's referral code"), 'ravi22');
    fireEvent.press(screen.getByText('Apply'));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/referral/apply')).toBe(true));
    const call = api.calls.find((c) => c.path === '/referral/apply');
    expect(call?.body.referral_code).toBe('RAVI22');
    expect(call?.body.device_id).toMatch(/^app-/);
    await waitFor(() =>
      expect(useToastStore.getState().toasts).toContainEqual(expect.objectContaining({ message: 'Code applied. You get ₹50 after your first order.' })),
    );
  });

  it('shows the server reason when a code cannot be applied', async () => {
    mockApi({
      'GET /referral': overview({ can_apply_code: true }),
      'POST /referral/apply': respond(422, { success: false, message: 'Invalid', errors: { referral_code: ['You cannot use your own referral code.'] } }),
    });
    renderScreen(<ReferScreen />);

    fireEvent.changeText(await screen.findByLabelText("Friend's referral code"), 'ASHA01');
    fireEvent.press(screen.getByText('Apply'));
    await waitFor(() =>
      expect(useToastStore.getState().toasts).toContainEqual(expect.objectContaining({ type: 'error', message: 'You cannot use your own referral code.' })),
    );
  });

  it('banner shows the live reward and opens the screen', async () => {
    mockApi({ 'GET /referral': overview() });
    renderScreen(<ReferEarnBanner />);

    fireEvent.press(await screen.findByText('Refer & earn ₹100'));
    expect(router.push).toHaveBeenCalledWith('/refer');
  });

  it('pre-fills sign-up from a referral link and sends the code with the device id', async () => {
    setParams({ ref: 'asha01' });
    useAuthStore.setState({ user: null, isAuthenticated: false, initialized: true, otpToken: null });
    const api = mockApi({
      'GET /app-config': { otp: { enabled: false, registration_required: false } },
      'GET /referral/code/ASHA01': { valid: true, is_active: true, referrer_name: 'Asha', referee_reward: '50.00', min_order_amount: '100.00' },
      'POST /auth/register': { token: 'tkn-reg', user: customer },
    });
    renderScreen(<RegisterScreen />);

    expect(await screen.findByDisplayValue('ASHA01')).toBeOnTheScreen();
    expect(await screen.findByText('Asha invited you. Get ₹50 after your first order.')).toBeOnTheScreen();
    expect(await pendingReferralCode()).toBe('ASHA01');

    fireEvent.changeText(screen.getByPlaceholderText('Aarav Sharma'), 'Ravi Das');
    fireEvent.changeText(screen.getByPlaceholderText('9876543210'), '9123456780');
    fireEvent.changeText(screen.getByPlaceholderText('At least 8 characters'), 'secret123');
    fireEvent.changeText(screen.getByPlaceholderText('Re-enter your password'), 'secret123');
    fireEvent.press(screen.getByText('Create account'));

    await waitFor(() => expect(api.calls.some((c) => c.path === '/auth/register')).toBe(true));
    const call = api.calls.find((c) => c.path === '/auth/register');
    expect(call?.body.referral_code).toBe('ASHA01');
    expect(call?.body.device_id).toMatch(/^app-/);
    await waitFor(async () => expect(await pendingReferralCode()).toBeNull());
  });

  it('reads and normalises codes from links', async () => {
    expect(referralCodeFromUrl('vooket://auth/register?ref=asha01')).toBe('asha01');
    expect(referralCodeFromUrl('vooket://food')).toBeNull();
    expect(normalizeCode(' as-ha 01 ')).toBe('ASHA01');
    await rememberReferralCode('');
    expect(await pendingReferralCode()).toBeNull();
  });
});
