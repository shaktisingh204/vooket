import { fireEvent, screen } from '@testing-library/react-native';
import Earnings from '../app/(tabs)/earnings';
import { destination } from '../app/notifications';
import { useAuthStore } from '@/store/auth';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { resetRouter, setParams } from './support/router';
import { partnerProfile, partnerUser } from './support/fixtures';

const penalties = {
  penalties: [
    {
      id: 2,
      penalty_number: 'PPN_2',
      reason: 'no_uniform',
      reason_label: 'Not wearing uniform / no delivery bag',
      description: 'No bag at pickup',
      amount: '20.00',
      status: 'waived',
      source: 'admin',
      order_id: null,
      order_number: null,
      ride_id: null,
      ride_number: null,
      waived_reason: 'Bag was in the vehicle',
      waived_at: '2026-11-24T12:00:00Z',
      recovered_amount: '0.00',
      outstanding_amount: '0.00',
      created_at: '2026-11-24T10:00:00Z',
    },
    {
      id: 1,
      penalty_number: 'PPN_1',
      reason: 'late_delivery',
      reason_label: 'Late delivery',
      description: 'Delivered 40 minutes late',
      amount: '30.00',
      status: 'applied',
      source: 'admin',
      order_id: 4401,
      order_number: 'VK-4401',
      ride_id: null,
      ride_number: null,
      waived_reason: null,
      waived_at: null,
      recovered_amount: '10.00',
      outstanding_amount: '20.00',
      created_at: '2026-11-23T10:00:00Z',
    },
  ],
  summary: { applied_count: 1, applied_amount: 30, waived_count: 1, waived_amount: 20 },
};

describe('Penalties (delivery partner / rider)', () => {
  beforeEach(() => {
    resetRouter();
    useAuthStore.setState({ token: 't', role: 'delivery_partner', user: partnerUser, profile: partnerProfile(), profileStale: false, initialized: true });
  });

  it('opens the Penalties view from a penalty notification and lists reason, amount, status and order', async () => {
    setParams({ view: 'penalties' });
    const api = mockApi({ 'GET /delivery-partner/penalties': penalties });
    renderScreen(<Earnings />);

    expect(await screen.findByText('Late delivery')).toBeOnTheScreen();
    expect(screen.getByText('1 · ₹30')).toBeOnTheScreen();
    expect(screen.getByText('- ₹30')).toBeOnTheScreen();
    expect(screen.getByText('Order #VK-4401')).toBeOnTheScreen();
    expect(screen.getByText('₹20 will come off your next earnings.')).toBeOnTheScreen();
    expect(screen.getByText('Applied')).toBeOnTheScreen();
    expect(screen.getAllByText('Waived')).toHaveLength(2); // the summary row and the badge
    expect(screen.getByText('Waived: Bag was in the vehicle')).toBeOnTheScreen();
    expect(api.calls.some((c) => c.path === '/delivery-partner/penalties')).toBe(true);
  });

  it('switches from earnings to penalties and uses the rider endpoint for a driver', async () => {
    useAuthStore.setState({ role: 'driver' });
    const api = mockApi({
      'GET /driver/earnings': { today: 0, this_week: 0, this_month: 0, total: 0 },
      'GET /driver/earnings/rides': [],
      'GET /driver/penalties': { penalties: [], summary: { applied_count: 0, applied_amount: 0, waived_count: 0, waived_amount: 0 } },
    });
    renderScreen(<Earnings />);

    fireEvent.press(await screen.findByText('Penalties'));
    expect(await screen.findByText('No penalties. Keep it up!')).toBeOnTheScreen();
    expect(api.calls.some((c) => c.path === '/driver/penalties')).toBe(true);
    expect(api.calls.some((c) => c.path === '/delivery-partner/penalties')).toBe(false);
  });

  it('routes penalty notifications to the Penalties view', () => {
    const base = { id: 1, title: 'Penalty', is_read: false };
    expect(destination({ ...base, data: { event: 'partner.penalty_applied', screen: 'penalties' } })).toEqual({ pathname: '/earnings', params: { view: 'penalties' } });
    expect(destination({ ...base, data: { event: 'driver.penalty_waived' } })).toEqual({ pathname: '/earnings', params: { view: 'penalties' } });
    expect(destination({ ...base, data: { event: 'partner.offer_new' } })).toBe('/home');
  });
});
