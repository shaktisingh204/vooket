import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import MembershipScreen from '../app/membership';
import { GoldStrip } from '@/features/membership/components/GoldStrip';
import { planBenefitLines, type GoldPlan, type MembershipOverview } from '@/features/membership/services/membershipApi';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { router } from './support/router';

jest.mock('expo-haptics', () => ({
  notificationAsync: jest.fn(() => Promise.resolve()),
  NotificationFeedbackType: { Success: 'success' },
}));

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

const plan: GoldPlan = {
  id: 3,
  name: 'Vooket Gold',
  description: null,
  price: 99,
  validity_days: 30,
  order_limit: 10,
  free_delivery_min_order: 49,
  discount_percent: 10,
  your_discount_percent: 10,
  max_discount_per_order: 50,
  min_order_value: 0,
  min_completed_orders: 0,
  min_rank: null,
  min_rank_name: null,
  features: [],
  available_in_your_area: true,
  included_with_your_rank: false,
  can_buy: true,
  ineligible_reason: null,
  rank_benefits: [
    { rank: 'bronze', rank_name: 'Bronze', included: false, extra_discount_percent: 0, total_discount_percent: 10, is_yours: true },
    { rank: 'silver', rank_name: 'Silver', included: false, extra_discount_percent: 2, total_discount_percent: 12, is_yours: false },
  ],
};

function overview(overrides: Partial<MembershipOverview> = {}): MembershipOverview {
  return {
    brand: 'Vooket Gold',
    rank: {
      slug: 'bronze',
      name: 'Bronze',
      is_override: false,
      stats: { completed_orders: 2, completed_rides: 0, completed_count: 2, spend: 400 },
      next: { slug: 'silver', name: 'Silver', min_completed: 5, min_spend: 1000, remaining_completed: 3, remaining_spend: 600 },
      progress_percent: 40,
    },
    rank_chart: [
      { slug: 'bronze', name: 'Bronze', color: null, min_completed: 0, min_spend: 0, benefits: ['Member prices'], is_current: true, is_reached: true, gold: [{ plan_id: 3, included: false, extra_discount_percent: 0 }] },
      { slug: 'silver', name: 'Silver', color: null, min_completed: 5, min_spend: 1000, benefits: [], is_current: false, is_reached: false, gold: [{ plan_id: 3, included: false, extra_discount_percent: 2 }] },
    ],
    plans: [plan],
    membership: null,
    upcoming: [],
    benefit: null,
    wallet_balance: 150,
    strip: null,
    ...overrides,
  };
}

describe('Vooket Gold membership screen', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    useToastStore.setState({ toasts: [] } as never);
  });

  it('shows the rank, rank chart, plan benefits and joins with the wallet', async () => {
    const api = mockApi({
      'GET /membership': overview(),
      'POST /membership/purchase': { membership: { id: 1, plan_name: 'Vooket Gold' } },
    });
    renderScreen(<MembershipScreen />);

    expect(await screen.findByText(/40% to Silver: 3 more orders and ₹600 more spend/)).toBeOnTheScreen();
    expect(screen.getAllByText('Bronze').length).toBeGreaterThanOrEqual(2); // your rank + rank chart
    expect(screen.getByText('Bronze (you)')).toBeOnTheScreen();
    expect(screen.getByText('★ +2% extra with Vooket Gold')).toBeOnTheScreen();
    expect(screen.getByText('FREE delivery on orders above ₹49')).toBeOnTheScreen();
    expect(screen.getByText('Extra 10% off on orders (up to ₹50 per order)')).toBeOnTheScreen();
    expect(screen.getByText('12% off')).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Join for ₹99'));
    await waitFor(() => expect(api.calls.some((c: { method: string; path: string }) => c.method === 'POST' && c.path === '/membership/purchase')).toBe(true));
    const post = api.calls.find((c: { method: string; path: string }) => c.method === 'POST' && c.path === '/membership/purchase');
    expect(post?.body).toEqual({ plan_id: 3, payment_method: 'wallet' });
    await waitFor(() => expect(useToastStore.getState().toasts).toContainEqual(expect.objectContaining({ message: 'Vooket Gold is active' })));
  });

  it('sends the customer to add money when the wallet is short', async () => {
    mockApi({ 'GET /membership': overview({ wallet_balance: 20 }) });
    renderScreen(<MembershipScreen />);

    expect(await screen.findByText(/add ₹79 more to join/)).toBeOnTheScreen();
    fireEvent.press(screen.getByText('Add money to wallet'));
    expect(router.push).toHaveBeenCalledWith('/wallet');
  });

  it('shows why a plan cannot be bought yet', async () => {
    mockApi({ 'GET /membership': overview({ plans: [{ ...plan, can_buy: false, ineligible_reason: 'Reach the Silver rank to unlock this plan.' }] }) });
    renderScreen(<MembershipScreen />);
    expect(await screen.findByText('Reach the Silver rank to unlock this plan.')).toBeOnTheScreen();
    expect(screen.queryByText('Join for ₹99')).toBeNull();
  });
});

describe('Home Gold strip', () => {
  it('shows only when a Gold plan runs at the location and opens the Membership screen', async () => {
    mockApi({ 'GET /membership/strip': { plan_id: 3, plan_name: 'Vooket Gold', free_delivery_min_order: 49, discount_percent: 10, text: 'FREE delivery with Gold above ₹49 at your location.' } });
    renderScreen(<GoldStrip latitude={21.49} longitude={86.93} />);
    fireEvent.press(await screen.findByText(/FREE delivery with Gold above ₹49 at your location\./));
    expect(router.push).toHaveBeenCalledWith('/membership');
  });

  it('renders nothing when no plan runs in the zone', async () => {
    const api = mockApi({ 'GET /membership/strip': null });
    renderScreen(<GoldStrip latitude={1} longitude={1} />);
    await waitFor(() => expect(api.calls.length).toBe(1));
    expect(screen.queryByText(/FREE delivery/)).toBeNull();
  });

  it('describes a plan in plain words', () => {
    expect(planBenefitLines({ ...plan, order_limit: null, max_discount_per_order: null })).toEqual([
      'FREE delivery on orders above ₹49',
      'Extra 10% off on orders',
      'Stays active for 30 days',
      'Benefits on every order',
    ]);
  });
});
