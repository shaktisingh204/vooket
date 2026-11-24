import { Linking } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import { DeliveryJob } from '@/components/DeliveryJob';
import { RideJob } from '@/components/RideJob';
import { distanceKm, formatDistanceAway, formatUpdatedAgo } from '@/lib/geo';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { deliveryOrder } from './support/fixtures';

// The partner's own position comes from the mocked currentPosition() in
// support/setup.js (28.6139, 77.209); this point is ~1.1 km north of it.
const live = (minutesAgo = 2) => ({
  latitude: 28.6239,
  longitude: 77.209,
  accuracy: 12,
  updated_at: new Date(Date.now() - minutesAgo * 60_000).toISOString(),
  age_seconds: minutesAgo * 60,
});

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
    estimated_fare: '189.00',
    payment_method: 'cash',
    payment_status: 'pending',
    user: { id: 7, name: 'Asha Rao', phone: '9876543210' },
    ...overrides,
  };
}

describe('Customer live location on the active job', () => {
  let openURL: jest.SpyInstance;
  let canOpenURL: jest.SpyInstance;
  beforeEach(() => {
    mockApi({});
    openURL = jest.spyOn(Linking, 'openURL').mockResolvedValue(true);
    canOpenURL = jest.spyOn(Linking, 'canOpenURL').mockResolvedValue(false);
  });
  afterEach(() => {
    openURL.mockRestore();
    canOpenURL.mockRestore();
  });

  it('shows distance, freshness and navigates to the customer coordinates', async () => {
    renderScreen(
      <DeliveryJob job={deliveryOrder({ status: 'OUT_FOR_DELIVERY', customer_live_location: live(3) }) as never} onChanged={jest.fn()} />,
    );

    expect(screen.getByText('Customer live location')).toBeOnTheScreen();
    expect(await screen.findByText('1.1 km away · updated 3 min ago')).toBeOnTheScreen();

    fireEvent.press(screen.getByRole('button', { name: 'Navigate to customer live location' }));
    await waitFor(() => expect(openURL).toHaveBeenCalled());
    expect(openURL.mock.calls[0][0]).toContain('destination=28.6239,77.209');
    // The delivery address is still one tap away.
    expect(screen.getByRole('button', { name: 'Navigate to customer' })).toBeOnTheScreen();
  });

  it('falls back to the delivery address when the customer is not sharing', () => {
    renderScreen(<DeliveryJob job={deliveryOrder({ status: 'PICKED_UP', customer_live_location: null }) as never} onChanged={jest.fn()} />);

    expect(screen.queryByTestId('customer-live-location')).toBeNull();
    expect(screen.getByText('Customer live location not shared. Using the delivery address.')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Navigate to customer' })).toBeOnTheScreen();
  });

  it('does not show the customer location while heading to the store', () => {
    renderScreen(
      <DeliveryJob job={deliveryOrder({ status: 'PARTNER_ASSIGNED', customer_live_location: live() }) as never} onChanged={jest.fn()} />,
    );
    expect(screen.queryByTestId('customer-live-location')).toBeNull();
  });

  it('shows the rider live location to the driver before pickup', async () => {
    renderScreen(<RideJob ride={ride({ customer_live_location: live(0) }) as never} onChanged={jest.fn()} />);

    expect(screen.getByText('Rider live location')).toBeOnTheScreen();
    expect(await screen.findByText('1.1 km away · updated just now')).toBeOnTheScreen();
    fireEvent.press(screen.getByRole('button', { name: 'Navigate to rider live location' }));
    await waitFor(() => expect(openURL).toHaveBeenCalled());
    expect(openURL.mock.calls[0][0]).toContain('destination=28.6239,77.209');
  });

  it('falls back to the pickup point without a rider location', () => {
    renderScreen(<RideJob ride={ride() as never} onChanged={jest.fn()} />);
    expect(screen.getByText('Rider live location not shared. Using the pickup point.')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Navigate to pickup' })).toBeOnTheScreen();
  });

  it('hides the rider location once the trip has started', () => {
    renderScreen(<RideJob ride={ride({ status: 'IN_PROGRESS', customer_live_location: live() }) as never} onChanged={jest.fn()} />);
    expect(screen.queryByTestId('customer-live-location')).toBeNull();
    expect(screen.queryByText(/Rider live location/)).toBeNull();
  });
});

describe('geo helpers', () => {
  it('formats distance and freshness', () => {
    expect(distanceKm({ lat: 28.6139, lng: 77.209 }, { lat: 28.6239, lng: 77.209 })).toBeCloseTo(1.11, 1);
    expect(formatDistanceAway(0.347)).toBe('350 m away');
    expect(formatDistanceAway(2.44)).toBe('2.4 km away');
    expect(formatDistanceAway(14.6)).toBe('15 km away');
    const now = Date.parse('2026-11-24T10:00:00Z');
    expect(formatUpdatedAgo('2026-11-24T09:59:30Z', now)).toBe('updated just now');
    expect(formatUpdatedAgo('2026-11-24T09:53:00Z', now)).toBe('updated 7 min ago');
    expect(formatUpdatedAgo(null, now)).toBe('');
  });
});
