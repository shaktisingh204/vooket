import React from 'react';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import RegisterScreen from '../app/register';
import ProfileScreen from '../app/profile';
import { useAuthStore } from '@/store/authStore';
import { setToken } from '@/lib/tokenStorage';
import {
  EMPTY_GEOGRAPHY,
  GEOGRAPHY_REQUIRED_MESSAGE,
  geoServiceFor,
  geographyError,
  geographyPayload,
  pickDistrict,
  pickState,
  pickZone,
} from '@/lib/geography';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { vendorUser } from './support/fixtures';

jest.mock('expo-image-picker', () => ({
  requestCameraPermissionsAsync: jest.fn(() => Promise.resolve({ granted: true })),
  requestMediaLibraryPermissionsAsync: jest.fn(() => Promise.resolve({ granted: true })),
  launchCameraAsync: jest.fn(() => Promise.resolve({ canceled: true })),
  launchImageLibraryAsync: jest.fn(() => Promise.resolve({ canceled: true })),
}));

const soro = { id: 12, name: 'Soro', city: 'Soro', state_id: 1, district_id: 7, food_enabled: true, grocery_enabled: true };
const bhadrakTown = { id: 30, name: 'Bhadrak Town', city: 'Bhadrak', state_id: 1, district_id: 9, food_enabled: true, grocery_enabled: false };

const geoRoutes = {
  'GET /geo/states': [{ id: 1, name: 'Odisha', code: 'OD' }],
  'GET /geo/districts': [
    { id: 7, state_id: 1, name: 'Baleswar' },
    { id: 9, state_id: 1, name: 'Bhadrak' },
  ],
  'GET /geo/zones': ({ query }: { query: URLSearchParams }) => (query.get('district_id') === '9' ? [bhadrakTown] : [soro]),
};

describe('State -> District -> Zone rules', () => {
  it('clears the levels below a changed level and lets the zone fill in its district and state', () => {
    const picked = pickZone(pickDistrict(pickState(EMPTY_GEOGRAPHY, 1), 7), soro);
    expect(picked).toEqual({ state_id: 1, district_id: 7, zone_id: 12 });
    expect(pickState(picked, 1)).toBe(picked);
    expect(pickState(picked, 2)).toEqual({ state_id: 2, district_id: null, zone_id: null });
    expect(pickDistrict(picked, 9)).toEqual({ state_id: 1, district_id: 9, zone_id: null });
    // A zone from another district wins: the three levels always agree.
    expect(pickZone(picked, bhadrakTown)).toEqual({ state_id: 1, district_id: 9, zone_id: 30 });
  });

  it('requires a zone and sends only the levels that were picked', () => {
    expect(geographyError(EMPTY_GEOGRAPHY)).toBe(GEOGRAPHY_REQUIRED_MESSAGE);
    expect(geographyError({ state_id: 1, district_id: 7, zone_id: null })).toBe(GEOGRAPHY_REQUIRED_MESSAGE);
    expect(geographyError({ state_id: 1, district_id: 7, zone_id: 12 })).toBeNull();
    expect(geographyPayload({ state_id: 1, district_id: null, zone_id: null })).toEqual({ state_id: 1 });
    expect(geoServiceFor('restaurant')).toBe('food');
    expect(geoServiceFor('grocery')).toBe('grocery');
  });
});

describe('Register your store: location', () => {
  beforeEach(async () => {
    await setToken(null);
    useAuthStore.setState({ user: null, isAuthenticated: false, initialized: true, bootError: null });
  });

  it('never offers a dark store and lists only zones running the store service', async () => {
    const api = mockApi(geoRoutes);
    renderScreen(<RegisterScreen />);

    expect(screen.getByText('Food restaurant')).toBeOnTheScreen();
    expect(screen.getByText('Grocery store')).toBeOnTheScreen();
    expect(screen.queryByText(/dark store/i)).toBeNull();

    fireEvent.press(screen.getByText('Grocery store'));
    fireEvent.press(screen.getByRole('button', { name: 'State' }));
    fireEvent.press(await screen.findByRole('button', { name: 'State: Odisha' }));
    fireEvent.press(await screen.findByRole('button', { name: 'District: Baleswar' }));
    expect(await screen.findByRole('button', { name: 'Zone: Soro' })).toBeOnTheScreen();

    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/geo/districts', query: { state_id: '1' } }));
    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/geo/zones', query: { district_id: '7', service: 'grocery' } }));
  });

  it('clears the zone when the business type changes', async () => {
    const api = mockApi({
      ...geoRoutes,
      // Soro runs food only here: it is not offered to a grocery store.
      'GET /geo/zones': ({ query }: { query: URLSearchParams }) => (query.get('service') === 'grocery' ? [] : [soro]),
    });
    renderScreen(<RegisterScreen />);

    fireEvent.press(screen.getByRole('button', { name: 'State' }));
    fireEvent.press(await screen.findByRole('button', { name: 'State: Odisha' }));
    fireEvent.press(await screen.findByRole('button', { name: 'District: Baleswar' }));
    fireEvent.press(await screen.findByRole('button', { name: 'Zone: Soro' }));
    expect(screen.getByText('Soro')).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Grocery store'));
    await waitFor(() => expect(screen.queryByText('Soro')).toBeNull());
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ path: '/geo/zones', query: { district_id: '7', service: 'grocery' } })),
    );

    fireEvent.press(screen.getByRole('button', { name: 'Submit application' }));
    expect(screen.getByText(GEOGRAPHY_REQUIRED_MESSAGE)).toBeOnTheScreen();
    expect(api.calls.find((c) => c.path === '/auth/vendor/register')).toBeUndefined();
  });

  it('blocks submit until a zone is picked', async () => {
    const api = mockApi(geoRoutes);
    renderScreen(<RegisterScreen />);
    fireEvent.press(screen.getByRole('button', { name: 'State' }));
    await screen.findByRole('button', { name: 'State: Odisha' });

    fireEvent.press(screen.getByRole('button', { name: 'Submit application' }));
    expect(screen.getByText(GEOGRAPHY_REQUIRED_MESSAGE)).toBeOnTheScreen();
    expect(api.calls.find((c) => c.path === '/auth/vendor/register')).toBeUndefined();
  });
});

describe('Business profile: service area', () => {
  // Still onboarding: a live (approved) store cannot move itself.
  const owner = { ...vendorUser, vendor: { ...vendorUser.vendor, status: 'pending', state_id: 1, district_id: 7, zone_id: 12 } };

  beforeEach(async () => {
    await setToken('token');
    useAuthStore.setState({ user: owner as never, isAuthenticated: true, initialized: true, bootError: null });
  });

  it('shows the saved zone and sends a new State -> District -> Zone only when it changed', async () => {
    const api = mockApi({
      ...geoRoutes,
      'GET /vendor/me': owner,
      'PUT /vendor/profile': owner.vendor,
    });
    renderScreen(<ProfileScreen />);

    expect(await screen.findByText('Soro')).toBeOnTheScreen();

    fireEvent.press(screen.getByRole('button', { name: 'District' }));
    fireEvent.press(await screen.findByRole('button', { name: 'District: Bhadrak' }));
    fireEvent.press(await screen.findByRole('button', { name: 'Zone: Bhadrak Town' }));
    fireEvent.press(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(api.calls.find((c) => c.method === 'PUT' && c.path === '/vendor/profile')).toBeDefined());
    const update = api.calls.find((c) => c.method === 'PUT' && c.path === '/vendor/profile');
    expect(update?.body).toMatchObject({ state_id: 1, district_id: 9, zone_id: 30 });
  });

  it('also locks the zone of a suspended store', async () => {
    const suspended = { ...owner, vendor: { ...owner.vendor, status: 'suspended', approved_at: '2026-10-01T00:00:00Z' } };
    mockApi({ ...geoRoutes, 'GET /vendor/me': suspended, 'PUT /vendor/profile': suspended.vendor });
    useAuthStore.setState({ user: suspended as never });
    renderScreen(<ProfileScreen />);

    expect(await screen.findByText('Soro')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'District' })).toBeDisabled();
  });

  it('locks the zone of a live store and never sends it', async () => {
    const live = { ...owner, vendor: { ...owner.vendor, status: 'approved' } };
    const api = mockApi({ ...geoRoutes, 'GET /vendor/me': live, 'PUT /vendor/profile': live.vendor });
    useAuthStore.setState({ user: live as never });
    renderScreen(<ProfileScreen />);

    expect(await screen.findByText('Soro')).toBeOnTheScreen();
    expect(screen.getByText(/To move it to another zone, contact Vooket support/)).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'District' })).toBeDisabled();
    fireEvent.press(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(api.calls.find((c) => c.method === 'PUT' && c.path === '/vendor/profile')).toBeDefined());
    const update = api.calls.find((c) => c.method === 'PUT' && c.path === '/vendor/profile');
    expect(update?.body).not.toHaveProperty('zone_id');
  });

  it('leaves the location out when the owner did not touch it', async () => {
    const api = mockApi({ ...geoRoutes, 'GET /vendor/me': owner, 'PUT /vendor/profile': owner.vendor });
    renderScreen(<ProfileScreen />);

    expect(await screen.findByText('Soro')).toBeOnTheScreen();
    fireEvent.press(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(api.calls.find((c) => c.method === 'PUT' && c.path === '/vendor/profile')).toBeDefined());
    const update = api.calls.find((c) => c.method === 'PUT' && c.path === '/vendor/profile');
    expect(update?.body).not.toHaveProperty('zone_id');
  });
});
