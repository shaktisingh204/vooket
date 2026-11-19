import { Alert } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import { RideJob } from '@/components/RideJob';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';

function ride(overrides: Record<string, unknown> = {}) {
  return {
    id: 78,
    ride_number: 'RD-78',
    status: 'IN_PROGRESS',
    pickup_address: 'Connaught Place',
    pickup_latitude: '28.6139',
    pickup_longitude: '77.2090',
    destination_address: 'Qutub Minar',
    destination_latitude: '28.5245',
    destination_longitude: '77.1855',
    distance_km: '6.4',
    estimated_fare: '189.00',
    final_fare: null,
    payment_method: 'online',
    payment_status: 'PENDING',
    cash_collected: false,
    cash_settled: false,
    user: { id: 7, name: 'Asha Rao', phone: '9876543210' },
    ...overrides,
  };
}

function paymentState(overrides: Record<string, unknown> = {}) {
  return {
    amount: 189,
    collected_at: null,
    settlement: 'pending',
    settled_at: null,
    required: 189,
    available: 0,
    shortfall: 0,
    wallet_balance: 0,
    fare: 189,
    amount_due: 189,
    ...overrides,
  };
}

const tripPosts = (api: ReturnType<typeof mockApi>) =>
  api.calls.filter((c) => c.method === 'POST' && c.path === '/driver/trips/78/status').map((c) => c.body.status);

describe('Driver ride payment', () => {
  let alert: jest.SpyInstance;
  beforeEach(() => {
    alert = jest.spyOn(Alert, 'alert').mockImplementation(() => undefined);
  });
  afterEach(() => alert.mockRestore());

  it('lets the driver complete an unpaid online trip so the rider pays in the app', async () => {
    const api = mockApi({
      'POST /driver/trips/78/status': ride({ status: 'COMPLETED', final_fare: '189.00' }),
    });
    renderScreen(<RideJob ride={ride({ payment: paymentState() }) as never} onChanged={jest.fn()} />);

    expect(screen.getByText(/Not paid online yet/)).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Cash ₹189 collected' })).toBeOnTheScreen();
    fireEvent.press(screen.getByRole('button', { name: 'Complete trip' }));

    await waitFor(() => expect(alert).toHaveBeenCalledWith('Trip completed', 'Fare ₹189'));
    expect(tripPosts(api)).toEqual(['completed']);
  });

  it('can take cash instead for an unpaid online trip', async () => {
    const api = mockApi({
      'POST /driver/rides/78/cash-collect': {
        ride: ride({ payment_method: 'cash', payment_status: 'PAID', cash_collected: true }),
        payment: paymentState({ amount_due: 0 }),
      },
    });
    renderScreen(<RideJob ride={ride({ payment: paymentState() }) as never} onChanged={jest.fn()} />);

    fireEvent.press(screen.getByRole('button', { name: 'Cash ₹189 collected' }));

    expect(await screen.findByRole('button', { name: 'Settle cash from wallet' })).toBeOnTheScreen();
    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/driver/rides/78/cash-collect', body: { method: 'cash' } }));
  });

  it('asks for the fare difference when the final fare exceeds the cash collected', async () => {
    const api = mockApi({
      'POST /driver/rides/78/cash-collect': {
        ride: ride({ payment_method: 'cash', payment_status: 'PAID', cash_collected: true, cash_settled: false, final_fare: '240.00' }),
        payment: paymentState({ amount: 51, required: 51, fare: 240, amount_due: 0 }),
      },
    });
    const collected = ride({
      payment_method: 'cash',
      payment_status: 'PAID',
      final_fare: '240.00',
      cash_collected: true,
      cash_settled: true,
      payment: paymentState({ settlement: 'settled', fare: 240, amount_due: 51 }),
    });
    renderScreen(<RideJob ride={collected as never} onChanged={jest.fn()} />);

    expect(screen.getByText('Collect ₹51 more cash')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Complete trip' })).toBeDisabled();
    fireEvent.press(screen.getByRole('button', { name: 'Extra cash ₹51 collected' }));

    expect(await screen.findByRole('button', { name: 'Settle cash from wallet' })).toBeOnTheScreen();
    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/driver/rides/78/cash-collect' }));
    expect(screen.getByRole('button', { name: 'Complete trip' })).toBeDisabled();
  });
});
