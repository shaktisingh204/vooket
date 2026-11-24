import { screen } from '@testing-library/react-native';
import DashboardScreen from '../app/(tabs)/index';
import { useAuthStore } from '@/store/authStore';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { dashboard, vendorUser } from './support/fixtures';

describe('Zone closure banner', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: vendorUser as never, isAuthenticated: true, initialized: true, bootError: null });
  });

  it('shows the Vooket closure reason and reopen time on the home screen', async () => {
    mockApi({
      'GET /vendor/dashboard': dashboard,
      'GET /notifications/unread-count': { count: 0 },
      'GET /vendor/zone-closure': {
        closure: {
          id: 9,
          zone_id: 2,
          zone_name: 'Central',
          service: 'food',
          reason_code: 'festival',
          reason_label: 'Festival',
          reason: 'Festival',
          message: null,
          closed_at: '2026-11-24T10:00:00+00:00',
          reopens_at: '2026-11-24T18:00:00+00:00',
          reopens_at_label: 'today, 11:30 PM',
          until_further_notice: false,
          vendor_message: 'Temporarily closed by Vooket: Festival. Reopens today, 11:30 PM.',
        },
      },
    });
    renderScreen(<DashboardScreen />);

    expect(await screen.findByText('Temporarily closed by Vooket: Festival. Reopens today, 11:30 PM.')).toBeOnTheScreen();
  });

  it('shows nothing while the zone is open', async () => {
    mockApi({
      'GET /vendor/dashboard': dashboard,
      'GET /notifications/unread-count': { count: 0 },
      'GET /vendor/zone-closure': { closure: null },
    });
    renderScreen(<DashboardScreen />);

    expect(await screen.findByText('14')).toBeOnTheScreen();
    expect(screen.queryByText(/Temporarily closed by Vooket/)).toBeNull();
  });
});
