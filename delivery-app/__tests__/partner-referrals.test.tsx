import { Share } from 'react-native';
import { fireEvent, screen } from '@testing-library/react-native';
import PartnerReferrals from '../app/partner-referrals';
import { useAuthStore } from '@/store/auth';
import { normalisePartnerReferrals, partnerReferralProgress } from '@/lib/partnerReferrals';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { partnerProfile, partnerUser } from './support/fixtures';

const response = {
  referral_code: 'PART01',
  referrer_type: 'delivery_partner',
  can_refer: true,
  programs: [
    { referred_type: 'delivery_partner', label: 'Delivery partner', is_enabled: true, incentive_amount: '300.00', min_completed_jobs: 20, window_days: 30 },
    { referred_type: 'driver', label: 'Rider (driver)', is_enabled: true, incentive_amount: '400.00', min_completed_jobs: 25, window_days: 30 },
  ],
  summary: { total: 1, pending: 0, approved: 1, completed: 0, rejected: 0, expired: 0, total_earned: '0.00', pending_incentive: '300.00' },
  referrals: [
    { id: 9, partner_name: 'Ravi Das', referred_type: 'delivery_partner', status: 'approved', incentive_amount: '300.00', qualifying_jobs: 7, required_jobs: 20, window_days: 30, created_at: '2026-11-10T10:00:00Z' },
  ],
};

describe('Refer a partner or rider', () => {
  beforeEach(() => {
    useAuthStore.setState({ token: 't', role: 'delivery_partner', user: partnerUser, profile: partnerProfile(), profileStale: false, initialized: true });
  });

  it('shows the code, both programmes and progress, and shares an invite', async () => {
    mockApi({ 'GET /partner-referrals': response });
    const shareSpy = jest.spyOn(Share, 'share').mockResolvedValue({ action: 'sharedAction' } as never);
    renderScreen(<PartnerReferrals />);

    expect(await screen.findByText('PART01')).toBeOnTheScreen();
    expect(screen.getByText(/Earn ₹300 when a delivery partner you refer completes 20 deliveries/)).toBeOnTheScreen();
    expect(screen.getByText(/Earn ₹400 when a rider you refer completes 25 rides/)).toBeOnTheScreen();
    expect(screen.getByText('Ravi Das')).toBeOnTheScreen();
    expect(screen.getByText('7 of 20 deliveries done')).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Invite a partner'));
    expect(shareSpy).toHaveBeenCalledWith({ message: expect.stringContaining('referral code PART01') });
  });

  it('does not offer sharing before the account is approved', async () => {
    mockApi({ 'GET /partner-referrals': { ...response, referral_code: null, can_refer: false, referrals: [] } });
    renderScreen(<PartnerReferrals />);
    expect(await screen.findByText('Referrals open once your account is approved.')).toBeOnTheScreen();
    expect(screen.queryByText('Invite a partner')).toBeNull();
  });

  it('normalises missing or malformed fields safely', () => {
    const data = normalisePartnerReferrals({ referrals: [{ id: '3', referred_type: 'driver', status: 'expired', required_jobs: 10, window_days: 30 }] });
    expect(data.referral_code).toBeNull();
    expect(data.programs).toEqual([]);
    expect(partnerReferralProgress(data.referrals[0])).toBe('Did not reach 10 rides in 30 days');
  });
});
