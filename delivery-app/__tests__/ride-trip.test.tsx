import { Alert } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import { RideJob } from '@/components/RideJob';
import { mockApi, respond } from './support/mockApi';
import { renderScreen } from './support/render';

function ride(overrides: Record<string, unknown> = {}) {
  return {
    id: 77,
    ride_number: 'RD-77',
    status: 'DRIVER_ASSIGNED',
    pickup_address: 'Connaught Place',
    pickup_latitude: '28.6139',
    pickup_longitude: '77.2090',
    destination_address: 'Qutub Minar',
    destination_latitude: '28.5245',
    destination_longitude: '77.1855',
    distance_km: '6.4',
    estimated_fare: '189.00',
    final_fare: null,
    payment_method: 'cash',
    payment_status: 'pending',
    cash_collected: false,
    cash_settled: false,
    user: { id: 7, name: 'Asha Rao', phone: '9876543210' },
    ...overrides,
  };
}

const STATUS: Record<string, string> = {
  arriving: 'DRIVER_ARRIVING',
  arrived: 'DRIVER_ARRIVED',
  in_progress: 'IN_PROGRESS',
  completed: 'COMPLETED',
};

const tripPosts = (api: ReturnType<typeof mockApi>) =>
  api.calls.filter((c) => c.method === 'POST' && c.path === '/driver/trips/77/status').map((c) => c.body.status);

describe('Driver ride trip', () => {
  let alert: jest.SpyInstance;
  beforeEach(() => {
    alert = jest.spyOn(Alert, 'alert').mockImplementation(() => undefined);
  });
  afterEach(() => alert.mockRestore());

  it('heads to pickup and marks arrival, passing through "arriving"', async () => {
    const onChanged = jest.fn();
    const api = mockApi({ 'POST /driver/trips/77/status': ({ body }) => ride({ status: STATUS[body.status] }) });
    renderScreen(<RideJob ride={ride() as never} onChanged={onChanged} />);

    expect(screen.getByText('#RD-77')).toBeOnTheScreen();
    expect(screen.getByText('Collect ₹189 cash')).toBeOnTheScreen();
    fireEvent.press(screen.getByRole('button', { name: 'Arrived at pickup' }));

    expect(await screen.findByLabelText('Ride OTP from customer')).toBeOnTheScreen();
    expect(tripPosts(api)).toEqual(['arriving', 'arrived']);
    expect(onChanged).toHaveBeenCalled();
  });

  it('starts the trip only with the rider’s OTP', async () => {
    const api = mockApi({
      'POST /driver/rides/77/verify-customer-otp': ride({ status: 'IN_PROGRESS', otp_verified: true }),
    });
    renderScreen(<RideJob ride={ride({ status: 'DRIVER_ARRIVED' }) as never} onChanged={jest.fn()} />);

    expect(screen.getByRole('button', { name: 'Verify OTP & start trip' })).toBeDisabled();
    fireEvent.changeText(screen.getByLabelText('Ride OTP from customer'), '4a8b2c1');
    expect(screen.getByLabelText('Ride OTP from customer')).toHaveDisplayValue('4821');
    fireEvent.press(screen.getByRole('button', { name: 'Verify OTP & start trip' }));

    expect(await screen.findByRole('button', { name: 'Navigate to drop' })).toBeOnTheScreen();
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'POST', path: '/driver/rides/77/verify-customer-otp', body: { otp: '4821' } }),
    );
    expect(tripPosts(api)).toEqual([]);
  });

  it('nudges the trip to in-progress when verification leaves it at arrived', async () => {
    const api = mockApi({
      'POST /driver/rides/77/verify-customer-otp': ride({ status: 'DRIVER_ARRIVED', otp_verified: true }),
      'POST /driver/trips/77/status': ({ body }) => ride({ status: STATUS[body.status] }),
    });
    renderScreen(<RideJob ride={ride({ status: 'DRIVER_ARRIVED' }) as never} onChanged={jest.fn()} />);

    fireEvent.changeText(screen.getByLabelText('Ride OTP from customer'), '4821');
    fireEvent.press(screen.getByRole('button', { name: 'Verify OTP & start trip' }));

    expect(await screen.findByRole('button', { name: 'Navigate to drop' })).toBeOnTheScreen();
    expect(tripPosts(api)).toEqual(['in_progress']);
  });

  it('keeps the trip at pickup when the OTP is wrong', async () => {
    const api = mockApi({
      'POST /driver/rides/77/verify-customer-otp': respond(422, { success: false, message: 'Invalid ride OTP.' }),
    });
    renderScreen(<RideJob ride={ride({ status: 'DRIVER_ARRIVED' }) as never} onChanged={jest.fn()} />);

    fireEvent.changeText(screen.getByLabelText('Ride OTP from customer'), '0000');
    fireEvent.press(screen.getByRole('button', { name: 'Verify OTP & start trip' }));

    expect(await screen.findByText('Invalid ride OTP.')).toBeOnTheScreen();
    expect(screen.getByLabelText('Ride OTP from customer')).toBeOnTheScreen();
    expect(screen.queryByRole('button', { name: 'Complete trip' })).toBeNull();
    expect(tripPosts(api)).toEqual([]);
  });

  it('collects and settles cash before a cash trip can be completed', async () => {
    let settled = false;
    const api = mockApi({
      'POST /driver/rides/77/cash-collect': {
        ride: ride({ status: 'IN_PROGRESS', cash_collected: true, payment_status: 'paid' }),
        payment: { amount: 189, collected_at: 'now', settlement: 'pending', settled_at: null, required: 189, available: 0, shortfall: 189, wallet_balance: 0 },
      },
      'POST /driver/rides/77/cash-settle': () => {
        const wasSettled = settled;
        settled = true;
        return wasSettled
          ? {
              ride: ride({ status: 'IN_PROGRESS', cash_collected: true, cash_settled: true, payment_status: 'paid' }),
              payment: { amount: 189, collected_at: 'now', settlement: 'settled', settled_at: 'now', required: 189, available: 189, shortfall: 0, wallet_balance: 189 },
              settled: true,
            }
          : {
              ride: ride({ status: 'IN_PROGRESS', cash_collected: true, payment_status: 'paid' }),
              payment: { amount: 189, collected_at: 'now', settlement: 'pending', settled_at: null, required: 189, available: 0, shortfall: 189, wallet_balance: 0 },
              settled: false,
            };
      },
      'POST /driver/trips/77/status': ride({ status: 'COMPLETED', final_fare: '201.00', cash_collected: true, cash_settled: true, payment_status: 'paid' }),
    });
    renderScreen(<RideJob ride={ride({ status: 'IN_PROGRESS' }) as never} onChanged={jest.fn()} />);

    expect(screen.getByRole('button', { name: 'Complete trip' })).toBeDisabled();
    expect(screen.getByText('Collect and settle the fare before completing.')).toBeOnTheScreen();

    fireEvent.press(screen.getByRole('button', { name: 'Cash ₹189 collected' }));
    expect(await screen.findByRole('button', { name: 'Settle cash from wallet' })).toBeOnTheScreen();
    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/driver/rides/77/cash-collect', body: { method: 'cash' } }));
    expect(screen.getByRole('button', { name: 'Complete trip' })).toBeDisabled();

    fireEvent.press(screen.getByRole('button', { name: 'Settle cash from wallet' }));
    expect(await screen.findByText(/Wallet balance is short/)).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Complete trip' })).toBeDisabled();

    fireEvent.press(screen.getByRole('button', { name: 'Settle cash from wallet' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Complete trip' })).toBeEnabled());

    fireEvent.press(screen.getByRole('button', { name: 'Complete trip' }));
    await waitFor(() => expect(alert).toHaveBeenCalledWith('Trip completed', 'Fare ₹201'));
    expect(tripPosts(api)).toEqual(['completed']);
  });

  it('completes a wallet trip without any cash step', async () => {
    const api = mockApi({ 'POST /driver/trips/77/status': ride({ status: 'COMPLETED', payment_method: 'wallet', final_fare: '189.00' }) });
    renderScreen(<RideJob ride={ride({ status: 'IN_PROGRESS', payment_method: 'wallet' }) as never} onChanged={jest.fn()} />);

    expect(screen.getByText('Fare ₹189')).toBeOnTheScreen();
    expect(screen.queryByRole('button', { name: /collected/ })).toBeNull();
    fireEvent.press(screen.getByRole('button', { name: 'Complete trip' }));

    await waitFor(() => expect(alert).toHaveBeenCalledWith('Trip completed', 'Fare ₹189'));
    expect(tripPosts(api)).toEqual(['completed']);
  });

  it('reloads the ride when completing is refused', async () => {
    const onChanged = jest.fn();
    mockApi({
      'POST /driver/trips/77/status': respond(409, { success: false, message: 'Wallet balance too low; collect cash instead.' }),
    });
    renderScreen(<RideJob ride={ride({ status: 'IN_PROGRESS', payment_method: 'wallet' }) as never} onChanged={onChanged} />);

    fireEvent.press(screen.getByRole('button', { name: 'Complete trip' }));

    expect(await screen.findByText('Wallet balance too low; collect cash instead.')).toBeOnTheScreen();
    expect(onChanged).toHaveBeenCalled();
    expect(alert).not.toHaveBeenCalled();
  });

  it('shows the server ETA the rider sees', () => {
    mockApi({});
    renderScreen(
      <RideJob
        ride={ride({ status: 'IN_PROGRESS', live_eta: { minutes: 12, distance_km: 5.1, stage: 'to_destination', source: 'google', arrives_at: null } }) as never}
        onChanged={jest.fn()}
      />,
    );
    expect(screen.getByText('ETA')).toBeOnTheScreen();
    expect(screen.getByText('12 min to drop · 5.1 km')).toBeOnTheScreen();
  });

  it('shows Arrived once the driver is at the pickup', () => {
    mockApi({});
    renderScreen(
      <RideJob
        ride={ride({ status: 'DRIVER_ARRIVED', live_eta: { minutes: 0, distance_km: null, stage: 'to_pickup', source: 'arrived', arrives_at: null } }) as never}
        onChanged={jest.fn()}
      />,
    );
    expect(screen.getByText('Arrived')).toBeOnTheScreen();
  });
});
