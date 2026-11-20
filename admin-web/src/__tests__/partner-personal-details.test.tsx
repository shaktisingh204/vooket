import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { formatRating } from '@/components/people/personal-details-card';
import type { AdminUser } from '@/typings/models';

const personal = {
  partner_code: 'RIDER-000007',
  name: 'Ravi Kumar',
  mobile: '+91 9876543210',
  email: 'ravi@example.com',
  profile_photo_url: 'http://api.test/storage/avatars/ravi.jpg',
  address: '12 MG Road',
  city: 'Balasore',
  state: 'Odisha',
  pincode: '756001',
  full_address: '12 MG Road, Balasore, Odisha, 756001',
  rating: 4.62,
  rating_count: 37,
  has_password: true,
};

const driver = {
  id: 7,
  user_id: 70,
  status: 'approved',
  is_online: false,
  is_verified: true,
  vehicle_number: 'OD01AB1234',
  rating: '4.62',
  rating_count: 37,
  created_at: '2026-01-10T10:00:00Z',
  user: { id: 70, name: 'Ravi Kumar', phone: '9876543210', email: 'ravi@example.com' },
  documents: [],
  recent_rides: [],
  personal_details: personal,
};

const partner = {
  id: 9,
  user_id: 90,
  status: 'approved',
  is_online: false,
  service_type: 'food',
  created_at: '2026-01-10T10:00:00Z',
  user: { id: 90, name: 'Asha Das', phone: '9876500000', email: null },
  documents: [],
  recent_deliveries: [],
  personal_details: { ...personal, partner_code: 'DP-000009', name: 'Asha Das', email: null, profile_photo_url: null, full_address: null, rating: 0, rating_count: 0, has_password: false },
};

const restricted = (permissions: string[]) =>
  ({ ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Ops', slug: 'operations_admin' }], permissions }) as unknown as AdminUser;

describe('formatRating', () => {
  it('shows average and count, or a no-ratings label', () => {
    expect(formatRating(4.62, 37)).toBe('4.6 ★ (37 ratings)');
    expect(formatRating('5.00', 1)).toBe('5.0 ★ (1 rating)');
    expect(formatRating(4.5, 0)).toBe('No ratings yet');
    expect(formatRating(null, null)).toBe('No ratings yet');
  });
});

describe('rider personal details', () => {
  beforeEach(() => signInAs());

  it('shows every personal detail and never the password', async () => {
    mockApi({ 'GET /admin/drivers/7': driver });
    renderApp('/riders/7');

    expect(await screen.findByText('Personal details')).toBeInTheDocument();
    expect(screen.getAllByText('RIDER-000007').length).toBeGreaterThan(0);
    expect(screen.getByText('+91 9876543210')).toBeInTheDocument();
    expect(screen.getByText('12 MG Road, Balasore, Odisha, 756001')).toBeInTheDocument();
    expect(screen.getByText('4.6 ★ (37 ratings)')).toBeInTheDocument();
    expect(screen.getByText('•••••••• (hidden)')).toBeInTheDocument();
    expect(screen.getByRole('img', { name: 'Ravi Kumar' })).toHaveAttribute('src', personal.profile_photo_url);
  });

  it('sets a temporary password after confirmation and shows it once', async () => {
    const api = mockApi({
      'GET /admin/drivers/7': driver,
      'POST /admin/drivers/7/temporary-password': { temporary_password: 'Tmp8xYz12345' },
    });
    renderApp('/riders/7');

    await userEvent.click(await screen.findByRole('button', { name: /Set temporary password/ }));
    const confirm = await screen.findByRole('dialog', { name: 'Set a temporary password?' });
    expect(api.calls.some((c) => c.path.endsWith('/temporary-password'))).toBe(false);
    await userEvent.click(within(confirm).getByRole('button', { name: 'Set password' }));

    const shown = await screen.findByRole('dialog', { name: 'Temporary password' });
    expect(within(shown).getByText('Tmp8xYz12345')).toBeInTheDocument();
    expect(api.calls.filter((c) => c.method === 'POST' && c.path === '/admin/drivers/7/temporary-password')).toHaveLength(1);

    await userEvent.click(within(shown).getByRole('button', { name: 'Done' }));
    await waitFor(() => expect(screen.queryByText('Tmp8xYz12345')).not.toBeInTheDocument());
  });

  it('sends a reset link and surfaces API errors', async () => {
    const api = mockApi({
      'GET /admin/drivers/7': driver,
      'POST /admin/drivers/7/password-reset': respond(503, { success: false, message: 'Password reset email service is currently unavailable.' }),
    });
    renderApp('/riders/7');

    await userEvent.click(await screen.findByRole('button', { name: /Send password reset/ }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Send link' }));

    expect(await screen.findByText(/currently unavailable/)).toBeInTheDocument();
    expect(api.calls.filter((c) => c.path === '/admin/drivers/7/password-reset')).toHaveLength(1);
  });

  it('hides password actions from admins without the update permission', async () => {
    signInAs(restricted(['drivers.view']));
    mockApi({ 'GET /admin/drivers/7': driver });
    renderApp('/riders/7');

    expect(await screen.findByText('Personal details')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Set temporary password/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Send password reset/ })).not.toBeInTheDocument();
  });
});

describe('delivery partner personal details', () => {
  beforeEach(() => signInAs());

  it('uses the same card; reset link is disabled without an email', async () => {
    mockApi({ 'GET /admin/delivery-partners/9': partner });
    renderApp('/delivery-partners/9');

    expect(await screen.findByText('Personal details')).toBeInTheDocument();
    expect(screen.getAllByText('DP-000009').length).toBeGreaterThan(0);
    expect(screen.getByText('No ratings yet')).toBeInTheDocument();
    expect(screen.getByText('Not set (signs in with OTP)')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Send password reset/ })).toBeDisabled();
  });
});
