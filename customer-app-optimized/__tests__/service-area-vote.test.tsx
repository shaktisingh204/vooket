import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import { ServiceabilityNotice } from '../src/shared/components/ServiceabilityNotice';
import { GroceryServiceabilityNotice } from '../src/shared/components/GroceryServiceabilityNotice';
import { useAppStore } from '../src/shared/stores/appStore';
import { voteDigits } from '../src/shared/repositories/serviceAreas';
import { FALLBACK_BRANDING, setBranding } from '../src/shared/utils/branding';
import type { Serviceability } from '../src/shared/types/api';
import { renderScreen } from './support/render';

// eslint-disable-next-line @typescript-eslint/no-require-imports
const { mockApi, respond } = require('./support/mockApi');

const outside: Serviceability = {
  is_serviceable: false,
  reason: 'OUTSIDE_SERVICE_AREA',
  service: 'food',
  zone_id: null,
  zone_name: null,
  search_radius_km: null,
};

const area = {
  key: 'pin:751001',
  label: 'Saheed Nagar (751001)',
  locality: 'Saheed Nagar',
  district: 'Khordha',
  state: 'Odisha',
  pincode: '751001',
  source: 'pincode',
};

const zones = {
  zones: [
    {
      id: 1,
      name: 'Balasore Central',
      city: 'Balasore',
      state: 'Odisha',
      services: { food: true, grocery: true, ride: true },
      center: { latitude: 21.49, longitude: 86.93 },
      radius_km: 6,
      polygon: [],
    },
  ],
  version: 1,
};

beforeEach(() => {
  // Branding is cached at module scope; start each test from the defaults.
  setBranding(FALLBACK_BRANDING);
  useAppStore.setState({ location: { latitude: 20.2961, longitude: 85.8245, address: 'Bhubaneswar' } as never });
});

describe('unserved-area vote screen', () => {
  it('shows the Vooket screen with the vote count, then thanks the voter and disables the button', async () => {
    const api = mockApi({
      'GET /app-config': {},
      'GET /service-areas/zones': zones,
      'GET /service-area-votes': { area, votes: 11, has_voted: false, is_served: false },
      'POST /service-area-votes': respond(201, {
        success: true,
        message: "Thanks! You've voted for Saheed Nagar (751001)",
        data: { area, votes: 12, has_voted: true, is_served: false, already_voted: false },
      }),
    });

    renderScreen(<ServiceabilityNotice serviceability={outside} showVote />);

    expect(await screen.findByText('Made in India')).toBeOnTheScreen();
    expect(screen.getByText('Crafted in Odisha')).toBeOnTheScreen();
    expect(screen.getByText('Service available')).toBeOnTheScreen();
    expect(screen.getByText('Service not available')).toBeOnTheScreen();
    expect(screen.getByText('Vote now to bring Vooket to your area quickly!')).toBeOnTheScreen();
    expect(await screen.findByLabelText('11 votes so far')).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Add your vote now'));

    expect(await screen.findByText("Thanks! You've voted for Saheed Nagar (751001)")).toBeOnTheScreen();
    expect(screen.getByLabelText('12 votes so far')).toBeOnTheScreen();
    expect(screen.getByText('Vote added')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: /Vote added/ })).toBeDisabled();

    const post = api.calls.find((c: { method: string; path: string }) => c.method === 'POST' && c.path === '/service-area-votes');
    expect(post.body).toEqual({ latitude: 20.2961, longitude: 85.8245, service: 'food' });
    const headers = api.fetch.mock.calls.find(([url]: [string]) => String(url).includes('/service-area-votes'))[1].headers;
    expect(headers['X-Device-Id']).toBeTruthy();
  });

  it('already-voted customers see the thanks state straight away', async () => {
    mockApi({
      'GET /app-config': {},
      'GET /service-areas/zones': zones,
      'GET /service-area-votes': { area, votes: 3, has_voted: true, is_served: false },
    });

    renderScreen(<GroceryServiceabilityNotice serviceability={{ ...outside, service: 'grocery' }} showVote />);

    expect(await screen.findByText("Thanks! You've voted for Saheed Nagar (751001)")).toBeOnTheScreen();
    await waitFor(() => expect(screen.getByRole('button', { name: /Vote added/ })).toBeDisabled());
  });

  it('shows the configured brand logo next to the wordmark and uses the brand name in the copy', async () => {
    mockApi({
      'GET /app-config': { branding: { name: 'Vooket Express', logo: 'https://cdn.example.com/logo.png' } },
      'GET /service-areas/zones': zones,
      'GET /service-area-votes': { area, votes: 2, has_voted: false, is_served: false },
    });

    renderScreen(<ServiceabilityNotice serviceability={outside} showVote />);

    expect(await screen.findByTestId('unserved-brand-logo')).toBeOnTheScreen();
    expect(screen.getByLabelText('Vooket Express logo')).toBeOnTheScreen();
    expect(screen.getByRole('header', { name: 'Vooket Express' })).toBeOnTheScreen();
    expect(screen.getByText('Vote now to bring Vooket Express to your area quickly!')).toBeOnTheScreen();
  });

  it('falls back to the wordmark alone when no logo is configured', async () => {
    mockApi({
      'GET /app-config': {},
      'GET /service-areas/zones': zones,
      'GET /service-area-votes': { area, votes: 2, has_voted: false, is_served: false },
    });

    renderScreen(<ServiceabilityNotice serviceability={outside} showVote />);

    expect(await screen.findByText('Made in India')).toBeOnTheScreen();
    expect(screen.queryByTestId('unserved-brand-logo')).toBeNull();
  });

  it('keeps the plain empty state off the home (and inside a zone with the service off)', () => {
    mockApi({ 'GET /app-config': {} });

    renderScreen(<ServiceabilityNotice serviceability={outside} />);
    expect(screen.getByText("We're not serving your location yet")).toBeOnTheScreen();
    expect(screen.queryByText('Made in India')).toBeNull();
  });

  it('pads the vote counter to four digit boxes', () => {
    expect(voteDigits(11)).toEqual(['0', '0', '1', '1']);
    expect(voteDigits(0)).toEqual(['0', '0', '0', '0']);
    expect(voteDigits(12345)).toEqual(['1', '2', '3', '4', '5']);
  });
});
