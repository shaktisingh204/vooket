import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import RideDetailScreen from '../app/ride/[id]';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { mockApi, respond } from './support/mockApi';
import { setParams } from './support/router';
import { renderScreen } from './support/render';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

function completedRide(overrides: Record<string, unknown> = {}) {
  return {
    id: 77,
    ride_number: 'RD-77',
    user_id: 7,
    driver_id: 5,
    vehicle_id: null,
    vehicle_type_id: 3,
    status: 'COMPLETED',
    pickup_address: 'Connaught Place',
    pickup_latitude: '28.6139',
    pickup_longitude: '77.2090',
    destination_address: 'Qutub Minar',
    destination_latitude: '28.5245',
    destination_longitude: '77.1855',
    distance_km: '6.4',
    duration_min: 18,
    base_fare: '40.00',
    distance_charge: '120.00',
    time_charge: '20.00',
    booking_fee: '5.00',
    platform_fee: '4.00',
    estimated_fare: '189.00',
    final_fare: '240.00',
    coupon_code: null,
    payment_method: 'online',
    payment_status: 'partial_paid',
    scheduled_at: null,
    driver_assigned_at: null,
    driver_arriving_at: null,
    driver_arrived_at: null,
    trip_started_at: null,
    trip_completed_at: null,
    cancelled_at: null,
    cancel_reason: null,
    created_at: '2026-11-19T10:00:00Z',
    payment_summary: { fare: 240, amount_due: 51, excess_credited: 0, payable_now: true },
    ...overrides,
  };
}

const toasts = () => useToastStore.getState().toasts;

beforeEach(() => {
  useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
  useToastStore.setState({ toasts: [] });
  setParams({ id: '77' });
});

describe('Ride payment after completion', () => {
  it('shows the amount due and pays it from the wallet', async () => {
    const paid = completedRide({ payment_status: 'PAID', payment_summary: { fare: 240, amount_due: 0, excess_credited: 0, payable_now: false } });
    const api = mockApi({
      'GET /app-config': { payments: { online_available: false } },
      'GET /rides/77': completedRide(),
      'POST /rides/77/pay': { ride: paid, amount: 51, already_paid: false },
    });
    renderScreen(<RideDetailScreen />);

    expect(await screen.findByText('Payment due')).toBeOnTheScreen();
    expect(screen.getByText('Estimated at booking')).toBeOnTheScreen();
    fireEvent.press(screen.getByLabelText('Pay ₹51.00 from wallet'));

    await waitFor(() => expect(toasts()).toContainEqual(expect.objectContaining({ message: 'Paid from your wallet.' })));
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'POST', path: '/rides/77/pay', body: { payment_method: 'wallet' } }),
    );
  });

  it('pays only the difference online, keyed by the amount due', async () => {
    const api = mockApi({
      'GET /app-config': { payments: { online_available: true } },
      'GET /rides/77': completedRide(),
      'POST /payments/initiate': {
        payment_number: 'PAY_1',
        provider_order_id: 'order_1',
        amount_paise: 5100,
        amount: 51,
        currency: 'INR',
        method: 'card',
        key_id: 'mock',
        mock: true,
      },
      'POST /payments/verify': { status: 'SUCCESS', already_processed: false, payment_number: 'PAY_1', paid_at: null },
    });
    renderScreen(<RideDetailScreen />);

    fireEvent.press(await screen.findByLabelText('Pay ₹51.00 online'));

    await waitFor(() => expect(toasts()).toContainEqual(expect.objectContaining({ message: 'Payment successful!' })));
    expect(api.calls).toContainEqual(
      expect.objectContaining({
        method: 'POST',
        path: '/payments/initiate',
        body: { payable_type: 'ride', payable_id: 77, payment_method: 'card', idempotency_key: 'ride:pay:77:5100' },
      }),
    );
  });

  it('shows the server refusal when the wallet is short', async () => {
    mockApi({
      'GET /app-config': { payments: { online_available: false } },
      'GET /rides/77': completedRide(),
      'POST /rides/77/pay': respond(422, { success: false, message: 'Your wallet balance is not enough to pay ₹51.00. Top up your wallet or pay online.' }),
    });
    renderScreen(<RideDetailScreen />);

    fireEvent.press(await screen.findByLabelText('Pay ₹51.00 from wallet'));

    await waitFor(() => expect(toasts()).toContainEqual(expect.objectContaining({ type: 'error' })));
  });

  it('shows no payment card for a paid ride and reports a wallet credit for a lower final fare', async () => {
    mockApi({
      'GET /app-config': {},
      'GET /rides/77': completedRide({
        final_fare: '150.00',
        payment_status: 'PAID',
        payment_summary: { fare: 150, amount_due: 0, excess_credited: 39, payable_now: false },
      }),
    });
    renderScreen(<RideDetailScreen />);

    expect(await screen.findByText(/credited to your wallet/)).toBeOnTheScreen();
    expect(screen.queryByText('Payment due')).toBeNull();
  });
});
