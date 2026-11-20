import { Share } from 'react-native';
import { fireEvent, screen } from '@testing-library/react-native';
import Referrals from '../app/referrals';
import { useAuthStore } from '@/store/auth';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { partnerProfile, partnerUser } from './support/fixtures';

const response = {
  referral_code: 'PART01',
  referrer_type: 'delivery_partner',
  can_refer: true,
  register_url: 'https://vendor.vooket.test/register?ref=PART01',
  program: { is_enabled: true, incentive_amount: '500.00', min_delivered_orders: 10, window_days: 60 },
  summary: { total: 1, pending: 0, approved: 1, completed: 0, rejected: 0, expired: 0, total_earned: '0.00', pending_incentive: '500.00' },
  referrals: [
    { id: 4, restaurant_name: 'Curry House', status: 'approved', incentive_amount: '500.00', qualifying_orders: 3, required_orders: 10, window_days: 60, created_at: '2026-11-10T10:00:00Z' },
  ],
};

describe('Refer a restaurant (delivery partner / rider)', () => {
  beforeEach(() => {
    useAuthStore.setState({ token: 't', role: 'delivery_partner', user: partnerUser, profile: partnerProfile(), profileStale: false, initialized: true });
  });

  it('shows the code, progress and earnings and shares an invite', async () => {
    mockApi({ 'GET /restaurant-referrals': response });
    const shareSpy = jest.spyOn(Share, 'share').mockResolvedValue({ action: 'sharedAction' } as never);
    renderScreen(<Referrals />);

    expect(await screen.findByText('PART01')).toBeOnTheScreen();
    expect(screen.getByText(/Earn ₹500 for every restaurant/)).toBeOnTheScreen();
    expect(screen.getByText('Curry House')).toBeOnTheScreen();
    expect(screen.getByText('3 of 10 orders delivered')).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Share invite'));
    expect(shareSpy).toHaveBeenCalledWith({ message: expect.stringContaining('referral code PART01') });
    expect(shareSpy).toHaveBeenCalledWith({ message: expect.stringContaining('https://vendor.vooket.test/register?ref=PART01') });
  });

  it('shares the code without a link when the server has no portal URL', async () => {
    mockApi({ 'GET /restaurant-referrals': { ...response, register_url: null } });
    const shareSpy = jest.spyOn(Share, 'share').mockResolvedValue({ action: 'sharedAction' } as never);
    renderScreen(<Referrals />);

    fireEvent.press(await screen.findByText('Share invite'));
    expect(shareSpy).toHaveBeenLastCalledWith({
      message: 'List your restaurant or store on Vooket and enter my referral code PART01 when you register.',
    });
  });

  it('does not offer sharing before the account is approved', async () => {
    mockApi({ 'GET /restaurant-referrals': { ...response, referral_code: null, can_refer: false, program: null, referrals: [] } });
    renderScreen(<Referrals />);
    expect(await screen.findByText('Referrals open once your account is approved.')).toBeOnTheScreen();
    expect(screen.queryByText('Share invite')).toBeNull();
  });
});
