import { act, fireEvent, renderHook, screen, waitFor } from '@testing-library/react-native';
import * as ExpoLocation from 'expo-location';
import { HelpSheet } from '../src/features/support/components/HelpSheet';
import { FeaturedRestaurantCard } from '../src/modules/food/components/restaurant/FeaturedRestaurantCard';
import { useFavouritesStore } from '../src/shared/stores/favouritesStore';
import { useAuthStore } from '../src/features/auth/store/authStore';
import {
  LIVE_LOCATION_INTERVAL_MS,
  isLiveOrderStatus,
  isLiveRideStatus,
  useShareLiveLocation,
} from '../src/shared/hooks/useShareLiveLocation';
import { useLiveLocationStore } from '../src/shared/stores/liveLocationStore';
import { LiveLocationSharing } from '../src/shared/components/LiveLocationSharing';
import SettingsScreen from '../src/features/profile/pages/settings';
import type { Restaurant } from '../src/shared/types/catalog';
import { mockApi, respond } from './support/mockApi';
import { router } from './support/router';
import { renderScreen } from './support/render';
import { restaurant } from './support/fixtures';

jest.mock('expo-location', () => ({
  Accuracy: { Balanced: 3 },
  getForegroundPermissionsAsync: jest.fn(),
  requestForegroundPermissionsAsync: jest.fn(),
  watchPositionAsync: jest.fn(),
  hasServicesEnabledAsync: jest.fn(async () => true),
  getCurrentPositionAsync: jest.fn(),
}));

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };
const asRestaurant = (r: Record<string, unknown>) => r as unknown as Restaurant;

function signedOut() {
  useAuthStore.setState({ user: null, isAuthenticated: false, initialized: true });
}

describe('Help sheet (guest)', () => {
  beforeEach(signedOut);

  it('sends a guest to login with a redirect back to the AI assistant', () => {
    renderScreen(<HelpSheet visible onClose={jest.fn()} context="food" />);
    fireEvent.press(screen.getByLabelText('Chat with AI assistant (instant)'));
    expect(router.push).toHaveBeenCalledWith(`/auth/login?redirect=${encodeURIComponent('/assistant?context=food')}`);
  });

  it('opens Help & support directly, which also serves guests', () => {
    renderScreen(<HelpSheet visible onClose={jest.fn()} />);
    fireEvent.press(screen.getByLabelText('Talk to a human'));
    expect(router.push).toHaveBeenCalledWith('/profile/help');
  });
});

describe('Saved restaurants follow the account', () => {
  beforeEach(() => {
    signedOut();
    useFavouritesStore.setState({ restaurantIds: [], pendingGuestIds: [], ownerId: null, touchedIds: [] });
  });

  it('loads the saved list as soon as the customer signs in', async () => {
    const api = mockApi({ 'GET /food/favourites/ids': { restaurant_ids: [21, 34] } });
    act(() => useAuthStore.setState({ user: customer as never, isAuthenticated: true }));
    await waitFor(() => expect(useFavouritesStore.getState().restaurantIds).toEqual([21, 34]));
    expect(api.calls.some((c) => c.path === '/food/favourites/ids')).toBe(true);
  });

  it('marks a listing card saved from the signed-in feed', async () => {
    mockApi({ 'GET /food/favourites/ids': { restaurant_ids: [] } });
    act(() => useAuthStore.setState({ user: customer as never, isAuthenticated: true }));
    await waitFor(() => expect(useFavouritesStore.getState().ownerId).toBe(7));

    renderScreen(<FeaturedRestaurantCard restaurant={asRestaurant({ ...restaurant, id: 21, name: 'Open Tandoor', photos: [], is_favourite: true })} />);

    await waitFor(() => expect(useFavouritesStore.getState().restaurantIds).toEqual([21]));
    expect(screen.getByLabelText('Remove Open Tandoor from favourites')).toBeOnTheScreen();
  });

  it('never lets a feed row undo a tap made on this device, or a guest bookmark not yet uploaded', () => {
    act(() => useAuthStore.setState({ user: customer as never, isAuthenticated: true }));
    useFavouritesStore.setState({ restaurantIds: [5, 9], pendingGuestIds: [9], ownerId: 7, touchedIds: [5] });

    useFavouritesStore.getState().reconcileFromFeed(5, false);
    useFavouritesStore.getState().reconcileFromFeed(9, false);
    useFavouritesStore.getState().reconcileFromFeed(12, true);

    expect(useFavouritesStore.getState().restaurantIds).toEqual([12, 5, 9]);
  });

  it('ignores the feed flag for a guest', () => {
    useFavouritesStore.getState().reconcileFromFeed(12, true);
    expect(useFavouritesStore.getState().restaurantIds).toEqual([]);
  });
});

describe('Customer live location while an order is active', () => {
  const location = ExpoLocation as jest.Mocked<typeof ExpoLocation>;
  let onPosition: ((p: unknown) => void) | null;
  const remove = jest.fn();
  const fix = (latitude: number, longitude: number) => ({ coords: { latitude, longitude, accuracy: 12 }, timestamp: Date.now() });

  beforeEach(() => {
    onPosition = null;
    remove.mockClear();
    location.watchPositionAsync.mockReset();
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    useLiveLocationStore.setState({ userId: 7, loaded: true, consent: true, enabled: true, stoppedScopes: [] });
    location.getForegroundPermissionsAsync.mockResolvedValue({ granted: true, canAskAgain: true } as never);
    location.requestForegroundPermissionsAsync.mockResolvedValue({ granted: true, canAskAgain: true } as never);
    location.watchPositionAsync.mockImplementation((async (_opts: unknown, cb: (p: unknown) => void) => {
      onPosition = cb;
      return { remove };
    }) as never);
  });

  it('knows which order and ride statuses are live', () => {
    expect(isLiveOrderStatus('preparing')).toBe(true);
    expect(isLiveOrderStatus('DELIVERED')).toBe(false);
    expect(isLiveOrderStatus(undefined)).toBe(false);
    expect(isLiveRideStatus('DRIVER_ARRIVING')).toBe(true);
    expect(isLiveRideStatus('COMPLETED')).toBe(false);
  });

  it('reports the position at most every interval and stops when the server refuses', async () => {
    const now = jest.spyOn(Date, 'now');
    let t = 1_000_000;
    now.mockImplementation(() => t);
    let refuse = false;
    const api = mockApi({
      'POST /customer/location': () => (refuse ? respond(409, { success: false, message: 'No active order', errors: { reason: 'no_active_order' } }) : { recorded_at: 'now' }),
    });

    const { unmount } = renderHook(() => useShareLiveLocation(true));
    await waitFor(() => expect(onPosition).not.toBeNull());

    act(() => onPosition!(fix(20.33, 85.84)));
    act(() => onPosition!(fix(20.34, 85.85)));
    const posts = () => api.calls.filter((c) => c.path === '/customer/location');
    await waitFor(() => expect(posts()).toHaveLength(1));
    expect(posts()[0].body).toEqual({ latitude: 20.33, longitude: 85.84, accuracy: 12 });

    t += LIVE_LOCATION_INTERVAL_MS;
    refuse = true;
    act(() => onPosition!(fix(20.35, 85.86)));
    await waitFor(() => expect(remove).toHaveBeenCalled());

    t += LIVE_LOCATION_INTERVAL_MS;
    act(() => onPosition!(fix(20.36, 85.87)));
    expect(posts()).toHaveLength(2);

    unmount();
    now.mockRestore();
  });

  it('does nothing without an active order or without location permission', async () => {
    renderHook(() => useShareLiveLocation(false));
    location.getForegroundPermissionsAsync.mockResolvedValue({ granted: false, canAskAgain: false } as never);
    renderHook(() => useShareLiveLocation(true));
    await act(async () => undefined);
    expect(location.watchPositionAsync).not.toHaveBeenCalled();
  });
});

describe('Live location sharing consent', () => {
  const location = ExpoLocation as jest.Mocked<typeof ExpoLocation>;
  const remove = jest.fn();
  let onPosition: ((p: unknown) => void) | null;

  beforeEach(() => {
    onPosition = null;
    remove.mockClear();
    location.watchPositionAsync.mockReset();
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
    useLiveLocationStore.setState({ userId: null, loaded: false, consent: null, enabled: false, stoppedScopes: [] });
    location.getForegroundPermissionsAsync.mockResolvedValue({ granted: true, canAskAgain: true } as never);
    location.watchPositionAsync.mockImplementation((async (_opts: unknown, cb: (p: unknown) => void) => {
      onPosition = cb;
      return { remove };
    }) as never);
  });

  it('asks first and sends nothing until the customer taps Allow', async () => {
    let consent: boolean | null = null;
    const api = mockApi({
      'GET /customer/location/consent': () => ({ consent, consented_at: null, enabled: true }),
      'PUT /customer/location/consent': ({ body }: { body: { allow: boolean } }) => {
        consent = body.allow;
        return { consent, consented_at: 'now', enabled: true };
      },
      'POST /customer/location': { recorded_at: 'now' },
    });

    renderScreen(<LiveLocationSharing active kind="order" id={12} />);

    expect(
      await screen.findByText(
        'Share your live location with your delivery partner while this order is active, so they can find you. Sharing stops automatically when it ends.'
      )
    ).toBeOnTheScreen();
    expect(location.watchPositionAsync).not.toHaveBeenCalled();
    expect(api.calls.some((c) => c.path === '/customer/location')).toBe(false);

    fireEvent.press(screen.getByLabelText('Allow'));

    await waitFor(() => expect(onPosition).not.toBeNull());
    expect(api.calls.find((c) => c.method === 'PUT')?.body).toEqual({ allow: true });
    expect(await screen.findByText('Sharing live location')).toBeOnTheScreen();

    act(() => onPosition!({ coords: { latitude: 20.33, longitude: 85.84, accuracy: 9 }, timestamp: Date.now() }));
    await waitFor(() => expect(api.calls.filter((c) => c.path === '/customer/location' && c.method === 'POST')).toHaveLength(1));
  });

  it('remembers "Not now" on the account and never starts tracking', async () => {
    const api = mockApi({
      'GET /customer/location/consent': { consent: null, consented_at: null, enabled: true },
      'PUT /customer/location/consent': { consent: false, consented_at: 'now', enabled: true },
    });

    renderScreen(<LiveLocationSharing active kind="ride" id={5} />);
    expect(await screen.findByText(/with your driver while this ride is active/)).toBeOnTheScreen();

    fireEvent.press(screen.getByLabelText('Not now'));

    await waitFor(() => expect(useLiveLocationStore.getState().consent).toBe(false));
    expect(api.calls.find((c) => c.method === 'PUT')?.body).toEqual({ allow: false });
    await act(async () => undefined);
    expect(location.watchPositionAsync).not.toHaveBeenCalled();
  });

  it('does not ask again once answered, and Stop ends sharing for this order', async () => {
    const api = mockApi({
      'GET /customer/location/consent': { consent: true, consented_at: 'then', enabled: true },
      'DELETE /customer/location': null,
    });

    renderScreen(<LiveLocationSharing active kind="order" id={12} />);
    expect(await screen.findByText('Sharing live location')).toBeOnTheScreen();
    expect(screen.queryByText('Share your live location?')).toBeNull();

    fireEvent.press(screen.getByLabelText('Stop sharing live location'));

    await waitFor(() => expect(remove).toHaveBeenCalled());
    expect(screen.queryByText('Sharing live location')).toBeNull();
    await waitFor(() => expect(api.calls.some((c) => c.method === 'DELETE' && c.path === '/customer/location')).toBe(true));
    expect(useLiveLocationStore.getState().isStopped('order:12')).toBe(true);
  });

  it('never asks when the feature is switched off on the server', async () => {
    mockApi({ 'GET /customer/location/consent': { consent: null, consented_at: null, enabled: false } });

    renderScreen(<LiveLocationSharing active kind="order" id={12} />);
    await waitFor(() => expect(useLiveLocationStore.getState().loaded).toBe(true));
    expect(screen.queryByText('Share your live location?')).toBeNull();
    expect(location.watchPositionAsync).not.toHaveBeenCalled();
  });

  it('lets the customer change the choice in Settings', async () => {
    const api = mockApi({
      'GET /customer/location/consent': { consent: false, consented_at: 'then', enabled: true },
      'PUT /customer/location/consent': { consent: true, consented_at: 'now', enabled: true },
    });

    renderScreen(<SettingsScreen />);
    const toggle = await screen.findByLabelText('Share live location during deliveries');
    expect(toggle.props.value).toBe(false);

    fireEvent(toggle, 'valueChange', true);

    await waitFor(() => expect(api.calls.find((c) => c.method === 'PUT')?.body).toEqual({ allow: true }));
    await waitFor(() => expect(useLiveLocationStore.getState().consent).toBe(true));
  });
});
