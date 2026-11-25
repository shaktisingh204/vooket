import { describe, expect, it, beforeEach } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';
import { canOpenRoute } from '@/lib/permissions';
import type { AdminUser } from '@/typings/models';

const areas = [
  {
    area_key: 'pin:751001',
    area_label: 'Saheed Nagar (751001)',
    locality: 'Saheed Nagar',
    district: 'Khordha',
    state: 'Odisha',
    pincode: '751001',
    votes: 11,
    unique_voters: 10,
    signed_in_voters: 4,
    latitude: 20.2961,
    longitude: 85.8245,
    first_vote_at: '2026-11-20 10:00:00',
    last_vote_at: '2026-11-25 09:30:00',
    services: { food: 6, grocery: 2, ride: 0, all: 3 },
  },
  {
    area_key: 'grid:20.45:85.85',
    area_label: 'Area near 20.48, 85.88',
    locality: null,
    district: null,
    state: null,
    pincode: null,
    votes: 2,
    unique_voters: 2,
    signed_in_voters: 0,
    latitude: 20.46,
    longitude: 85.88,
    first_vote_at: '2026-11-24 10:00:00',
    last_vote_at: '2026-11-24 10:00:00',
    services: { food: 0, grocery: 0, ride: 2, all: 0 },
  },
];

const list = respond(200, {
  success: true,
  message: 'OK',
  data: areas,
  meta: { pagination: { current_page: 1, last_page: 1, per_page: 25, total: 2 }, summary: { total_votes: 13, areas: 2 } },
});

const base = {
  'GET /admin/orders': page([]),
  'GET /config/maps': { public_key: null },
  'GET /admin/area-requests': list,
  'GET /admin/area-requests/filters': { states: ['Odisha'], districts: ['Khordha'] },
};

describe('Admin area requests', () => {
  beforeEach(() => signInAs());

  it('ranks requested areas with votes, voters and services wanted', async () => {
    const api = mockApi(base);
    renderApp('/area-requests');

    expect(await screen.findByRole('heading', { name: 'Area requests' })).toBeInTheDocument();
    const top = (await screen.findByText('Saheed Nagar (751001)')).closest('tr')!;
    expect(within(top).getByText('11')).toBeInTheDocument();
    expect(within(top).getByText('Khordha · Odisha · 751001')).toBeInTheDocument();
    expect(within(top).getByText('4 signed in')).toBeInTheDocument();
    expect(within(top).getByText('Food')).toBeInTheDocument();
    expect(screen.getByText('13')).toBeInTheDocument();

    await userEvent.selectOptions(screen.getByLabelText('Filter by state'), 'Odisha');
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ path: '/admin/area-requests', query: expect.objectContaining({ state: 'Odisha' }) })),
    );
  });

  it('"Create zone here" opens the new-zone form centred on the area', async () => {
    mockApi({
      ...base,
      'GET /admin/zones': page([]),
      'GET /admin/geo/states': [],
      'GET /admin/geo/districts': [],
    });
    renderApp('/area-requests');

    await userEvent.click(await screen.findByRole('button', { name: 'Create zone at Saheed Nagar (751001)' }));

    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText('New service zone')).toBeInTheDocument();
    expect(within(dialog).getByPlaceholderText('e.g. Jaipur Central')).toHaveValue('Saheed Nagar');
    await userEvent.click(within(dialog).getByRole('button', { name: 'coverage' }));
    expect(within(dialog).getByDisplayValue('20.296100')).toBeInTheDocument();
    expect(within(dialog).getByDisplayValue('85.824500')).toBeInTheDocument();
  });

  it('is hidden without the area_requests.view permission', () => {
    const restricted = { id: 9, name: 'Ops', roles: [{ id: 3, name: 'Ops', slug: 'ops' }], permissions: ['zones.view'] } as unknown as AdminUser;
    expect(canOpenRoute(restricted, '/area-requests')).toBe(false);
    expect(canOpenRoute({ ...restricted, permissions: ['area_requests.view'] } as unknown as AdminUser, '/area-requests')).toBe(true);
  });
});
