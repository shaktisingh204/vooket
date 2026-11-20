import React from 'react';
import { Share } from 'react-native';
import { fireEvent, screen } from '@testing-library/react-native';
import ReferralsScreen from '../app/referrals';
import { useAuthStore } from '@/store/authStore';
import { normaliseReferrals, referralProgress } from '@/lib/referrals';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { vendorUser } from './support/fixtures';

const response = {
  referral_code: 'SPICE1',
  referrer_type: 'vendor',
  can_refer: true,
  register_url: 'https://vendor.vooket.test/register?ref=SPICE1',
  program: { is_enabled: true, incentive_amount: '500.00', min_delivered_orders: 10, window_days: 60 },
  summary: { total: 2, pending: 1, approved: 0, completed: 1, rejected: 0, expired: 0, total_earned: '500.00', pending_incentive: '500.00' },
  referrals: [
    { id: 2, restaurant_name: 'Dosa Corner', status: 'pending', incentive_amount: '500.00', qualifying_orders: 0, required_orders: 10, window_days: 60, created_at: '2026-11-10T10:00:00Z' },
    { id: 1, restaurant_name: 'Curry House', status: 'completed', incentive_amount: '500.00', qualifying_orders: 10, required_orders: 10, window_days: 60, created_at: '2026-10-01T10:00:00Z', completed_at: '2026-11-01T10:00:00Z' },
  ],
};

describe('Refer a restaurant', () => {
  beforeEach(() => useAuthStore.setState({ user: vendorUser as never, isAuthenticated: true, initialized: true, bootError: null }));

  it('shows the code, the reward terms, earnings and each referral, and shares an invite', async () => {
    mockApi({ 'GET /restaurant-referrals': response });
    const shareSpy = jest.spyOn(Share, 'share').mockResolvedValue({ action: 'sharedAction' } as never);
    renderScreen(<ReferralsScreen />);

    expect(await screen.findByText('SPICE1')).toBeOnTheScreen();
    expect(screen.getByText(/Earn ₹500.00 for every restaurant/)).toBeOnTheScreen();
    expect(screen.getByText('Curry House')).toBeOnTheScreen();
    expect(screen.getByText('Waiting for approval')).toBeOnTheScreen();
    expect(screen.getByText('Reward credited to your wallet')).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Share invite'));
    expect(shareSpy).toHaveBeenCalledWith({ message: expect.stringContaining('referral code SPICE1') });
    expect(shareSpy).toHaveBeenCalledWith({ message: expect.stringContaining('https://vendor.vooket.test/register?ref=SPICE1') });
  });

  it('shares the code without a link when the server has no portal URL', async () => {
    mockApi({ 'GET /restaurant-referrals': { ...response, register_url: null } });
    const shareSpy = jest.spyOn(Share, 'share').mockResolvedValue({ action: 'sharedAction' } as never);
    renderScreen(<ReferralsScreen />);

    fireEvent.press(await screen.findByText('Share invite'));
    expect(shareSpy).toHaveBeenLastCalledWith({
      message: 'List your restaurant or store on Vooket and enter my referral code SPICE1 when you register.',
    });
  });

  it('explains when the vendor cannot refer yet', async () => {
    mockApi({ 'GET /restaurant-referrals': { ...response, referral_code: null, can_refer: false, program: null, referrals: [] } });
    renderScreen(<ReferralsScreen />);
    expect(await screen.findByText('Referrals open once your business is approved.')).toBeOnTheScreen();
    expect(screen.queryByText('Share invite')).toBeNull();
  });

  it('normalises decimals and describes progress', () => {
    const data = normaliseReferrals(response);
    expect(data.summary.total_earned).toBe(500);
    expect(data.register_url).toBe('https://vendor.vooket.test/register?ref=SPICE1');
    expect(normaliseReferrals({ ...response, register_url: 'javascript:alert(1)' }).register_url).toBeNull();
    expect(referralProgress({ ...data.referrals[0]!, status: 'approved', qualifying_orders: 4 })).toBe('4 of 10 orders delivered');
    expect(referralProgress({ ...data.referrals[0]!, status: 'rejected', rejection_reason: 'Duplicate' })).toBe('Not approved: Duplicate');
  });
});
