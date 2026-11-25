import { screen } from '@testing-library/react-native';
import Home from '../app/(tabs)/home';
import Profile from '../app/(tabs)/profile';
import { nextRankNeeds } from '@/components/RankCard';
import { nextDriverRankNeeds } from '@/components/DriverRankCard';
import { useAuthStore } from '@/store/auth';
import type { DriverRank, PartnerRank } from '@/api/types';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { earningsToday, partnerProfile, partnerUser } from './support/fixtures';

function signIn(role: 'delivery_partner' | 'driver' = 'delivery_partner') {
  useAuthStore.setState({
    token: 'partner-token',
    user: partnerUser as never,
    role,
    profile: partnerProfile({ is_online: true }) as never,
    profileStale: false,
    initialized: true,
  });
}

const groceryPause = {
  id: 4,
  zone_id: 2,
  zone_name: 'Central',
  service: 'grocery',
  reason: 'Heavy rain',
  until_further_notice: false,
  reopens_at_label: 'today, 6:00 PM',
  partner_message: 'Grocery deliveries paused in your zone by Vooket: Heavy rain. You will not get new jobs here until today, 6:00 PM.',
};

const rank: PartnerRank = {
  rank: {
    slug: 'starter',
    name: 'Starter',
    incentive_percent: 0,
    dispatch_priority: 0,
    benefits: ['Weekly payouts'],
    stats: { deliveries: 12, rating: 4.2, rating_count: 9, timed_deliveries: 10, on_time_deliveries: 8, on_time_percent: 80 },
    next: { slug: 'pro', name: 'Pro', min_deliveries: 50, min_rating: 4.5, min_on_time_percent: 85, remaining_deliveries: 38 },
  },
  on_time_minutes: 30,
  tiers: [],
};

describe('Zone pause notice', () => {
  it('tells a partner why no offers arrive while their zone is paused', async () => {
    signIn();
    const api = mockApi({
      'GET /notifications/unread-count': { count: 0 },
      'GET /delivery-partner/earnings': earningsToday,
      'GET /delivery-partner/active-job': null,
      'GET /delivery-partner/incoming-orders': [],
      'GET /delivery-partner/zone-closure': { closure: groceryPause, closures: [groceryPause], paused_services: ['grocery'] },
    });
    renderScreen(<Home />);

    expect(await screen.findByText('Service paused in your zone')).toBeOnTheScreen();
    expect(screen.getByText(groceryPause.partner_message)).toBeOnTheScreen();
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'GET', path: '/delivery-partner/zone-closure' }));
  });

  it('asks the driver endpoint for a ride driver and stays hidden while open', async () => {
    signIn('driver');
    const api = mockApi({
      'GET /notifications/unread-count': { count: 0 },
      'GET /driver/earnings': earningsToday,
      'GET /driver/trips/active': null,
      'GET /driver/incoming-requests': [],
      'GET /driver/zone-closure': { closure: null, closures: [], paused_services: [] },
    });
    renderScreen(<Home />);

    expect(await screen.findByText('You are online')).toBeOnTheScreen();
    await screen.findByText('Today');
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'GET', path: '/driver/zone-closure' }));
    expect(screen.queryByText('Service paused in your zone')).toBeNull();
  });
});

describe('Partner rank', () => {
  it('shows the current rank, its benefits and what the next rank needs', async () => {
    signIn();
    mockApi({ 'GET /delivery-partner/rank': rank });
    renderScreen(<Profile />);

    expect(await screen.findByText('Your rank')).toBeOnTheScreen();
    expect(screen.getByText('Starter')).toBeOnTheScreen();
    expect(screen.getByText('80%')).toBeOnTheScreen();
    expect(screen.getByText('• Weekly payouts')).toBeOnTheScreen();
    expect(screen.getByText('Next: Pro')).toBeOnTheScreen();
    expect(screen.getByText('Needs 38 more deliveries, rating 4.5, 85% on time')).toBeOnTheScreen();
  });

  it('lists only the thresholds still missing', () => {
    expect(nextRankNeeds({ ...rank.rank, stats: { ...rank.rank.stats, rating: 4.6, on_time_percent: 90 } })).toEqual(['38 more deliveries']);
    expect(nextRankNeeds({ ...rank.rank, next: null })).toEqual([]);
  });
});

const driverRank: DriverRank = {
  rank: {
    slug: 'starter',
    name: 'Starter',
    color: null,
    incentive_percent: 0,
    dispatch_priority: 0,
    benefits: ['Standard ride earnings'],
    stats: {
      rides: 40,
      rating: 4.4,
      rating_count: 25,
      answered_requests: 50,
      accepted_requests: 40,
      released_rides: 6,
      acceptance_percent: 80,
      cancellation_percent: 15,
    },
    next: { slug: 'pro', name: 'Pro', min_rides: 100, min_rating: 4.3, min_acceptance_percent: 70, max_cancellation_percent: 10, remaining_rides: 60 },
  },
  tiers: [],
};

describe('Rider rank', () => {
  it('shows a ride driver their rank, stats and what the next rank needs', async () => {
    signIn('driver');
    mockApi({ 'GET /driver/rank': driverRank });
    renderScreen(<Profile />);

    expect(await screen.findByText('Your rider rank')).toBeOnTheScreen();
    expect(screen.getByText('Starter')).toBeOnTheScreen();
    expect(screen.getByText('80%')).toBeOnTheScreen();
    expect(screen.getByText('15%')).toBeOnTheScreen();
    expect(screen.getByText('• Standard ride earnings')).toBeOnTheScreen();
    expect(screen.getByText('Next: Pro')).toBeOnTheScreen();
    expect(screen.getByText('Needs 60 more rides, cancellations at most 10%')).toBeOnTheScreen();
    expect(screen.queryByText('Your rank')).toBeNull();
  });

  it('lists only the rider thresholds still missing', () => {
    expect(nextDriverRankNeeds({ ...driverRank.rank, stats: { ...driverRank.rank.stats, cancellation_percent: 5, acceptance_percent: 50 } })).toEqual([
      '60 more rides',
      '70% acceptance',
    ]);
    expect(nextDriverRankNeeds({ ...driverRank.rank, next: null })).toEqual([]);
  });
});
