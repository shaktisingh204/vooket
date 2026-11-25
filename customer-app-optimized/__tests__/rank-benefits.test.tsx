import { screen } from '@testing-library/react-native';
import MembershipScreen from '../app/membership';
import type { MembershipOverview } from '@/features/membership/services/membershipApi';
import { useAuthStore } from '@/features/auth/store/authStore';
import { describeRankPerks, orderRankDiscountLabel, rankDiscountLabel } from '@/shared/utils/rankDiscount';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';

jest.mock('expo-haptics', () => ({
  notificationAsync: jest.fn(() => Promise.resolve()),
  NotificationFeedbackType: { Success: 'success' },
}));

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const overview: MembershipOverview = {
  brand: 'Vooket Gold',
  rank: {
    slug: 'silver',
    name: 'Silver',
    is_override: false,
    computed_slug: 'silver',
    computed_name: 'Silver',
    stats: { completed_orders: 6, completed_rides: 0, completed_count: 6, spend: 1200 },
    next: null,
    progress_percent: null,
  },
  rank_chart: [
    {
      slug: 'silver',
      name: 'Silver',
      color: null,
      min_completed: 5,
      min_spend: 1000,
      benefits: ['Works together with coupons and Vooket Gold'],
      perks: { discount_percent: 2, max_discount: 20, free_delivery_min_order: null, priority_support: false },
      is_current: true,
      is_reached: true,
      gold: [],
    },
    {
      slug: 'platinum',
      name: 'Platinum',
      color: null,
      min_completed: 50,
      min_spend: 15000,
      benefits: [],
      perks: { discount_percent: 5, max_discount: 60, free_delivery_min_order: 299, priority_support: true },
      is_current: false,
      is_reached: false,
      gold: [],
    },
  ],
  plans: [],
  membership: null,
  upcoming: [],
  benefit: null,
  wallet_balance: 0,
  strip: null,
} as unknown as MembershipOverview;

describe('customer rank benefits', () => {
  it('names the member discount line after the rank', () => {
    expect(rankDiscountLabel({ label: 'Silver member discount' })).toBe('Silver member discount');
    expect(rankDiscountLabel({ rank_name: 'Gold' })).toBe('Gold member discount');
    expect(rankDiscountLabel(null)).toBe('Member discount');
    expect(orderRankDiscountLabel({ rank_benefit: { rank_name: 'Platinum', label: 'Platinum member discount' } })).toBe('Platinum member discount');
    expect(orderRankDiscountLabel(null)).toBe('Member discount');
  });

  it('describes rank perks in plain words', () => {
    expect(describeRankPerks({ discount_percent: 5, max_discount: 60, free_delivery_min_order: 299, priority_support: true })).toEqual([
      '5% off every order (up to ₹60)',
      'Free delivery above ₹299',
      'Priority support',
    ]);
    expect(describeRankPerks({ discount_percent: 0, max_discount: null, free_delivery_min_order: null, priority_support: false })).toEqual([]);
    expect(describeRankPerks(undefined)).toEqual([]);
  });

  it('shows each rank’s perks on the rank chart', async () => {
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    mockApi({ 'GET /membership': overview });
    renderScreen(<MembershipScreen />);

    expect(await screen.findByText('✓ 2% off every order (up to ₹20)')).toBeOnTheScreen();
    expect(screen.getByText('• Works together with coupons and Vooket Gold')).toBeOnTheScreen();
    expect(screen.getByText('✓ Free delivery above ₹299')).toBeOnTheScreen();
    expect(screen.getByText('✓ Priority support')).toBeOnTheScreen();
  });
});
