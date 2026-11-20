import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { page } from '@/test/fixtures';
import { normalizeFleetRule } from '@/repositories/partner-referrals';
import type { AdminUser } from '@/typings/models';

function referral(overrides: Record<string, unknown> = {}) {
  return {
    id: 81,
    status: 'pending',
    source: 'registration',
    referral_code: 'RIDE01',
    referrer: { id: 9, name: 'Sanjay Patra', phone: '9000002001', referral_code: 'RIDE01', type: 'delivery_partner', type_label: 'Delivery partner' },
    referred: { type: 'delivery_partner', type_label: 'Delivery partner', profile_id: 40, user_id: 77, name: 'Ravi Das', phone: '9000002099', status: 'pending' },
    incentive_amount: '300.00',
    qualifying_jobs: 0,
    required_jobs: 20,
    window_days: 30,
    created_at: '2026-11-10T10:00:00Z',
    approved_at: null,
    expires_at: null,
    completed_at: null,
    rejection_reason: null,
    ...overrides,
  };
}

const summary = { total: 1, pending: 1, approved: 0, completed: 0, rejected: 0, expired: 0, total_earned: '0.00', pending_incentive: '300.00' };

const list = (rows: unknown[]) =>
  respond(200, { success: true, message: 'OK', data: rows, meta: { pagination: { current_page: 1, last_page: 1, per_page: 20, total: rows.length }, summary } });

const rules = [
  { referred_type: 'delivery_partner', label: 'Delivery partner', is_enabled: true, incentive_amount: '300.00', min_completed_jobs: 20, window_days: 30 },
  { referred_type: 'driver', label: 'Rider (driver)', is_enabled: true, incentive_amount: '300.00', min_completed_jobs: 20, window_days: 30 },
];

const restricted = (permissions: string[]) => ({ ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Ops', slug: 'operations_admin' }], permissions }) as unknown as AdminUser;

describe('Partner & rider referrals', () => {
  beforeEach(() => signInAs());

  it('lists referrals with commission totals and approves one', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals/fleet': list([referral()]),
      'POST /admin/referrals/fleet/81/review': (c: ApiCall) => referral({ status: (c.body as { action: string }).action === 'approve' ? 'approved' : 'pending' }),
    });
    renderApp('/partner-referrals');

    expect(await screen.findByText('Ravi Das')).toBeInTheDocument();
    expect(screen.getByText('Sanjay Patra')).toBeInTheDocument();
    expect(screen.getByText('0 / 20 deliveries')).toBeInTheDocument();
    expect(within(screen.getByTestId('partner-referrals-total')).getByText('1')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Approve' }));
    await waitFor(() => expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/admin/referrals/fleet/81/review', body: { action: 'approve' } })));
  });

  it('requires a reason to reject', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals/fleet': list([referral()]),
      'POST /admin/referrals/fleet/81/review': referral({ status: 'rejected', rejection_reason: 'Duplicate account' }),
    });
    renderApp('/partner-referrals');

    await userEvent.click(await screen.findByRole('button', { name: 'Reject' }));
    const dialog = await screen.findByRole('dialog', { name: 'Reject referral' });
    expect(within(dialog).getByRole('button', { name: 'Reject referral' })).toBeDisabled();
    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'Duplicate account');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Reject referral' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ path: '/admin/referrals/fleet/81/review', body: { action: 'reject', reason: 'Duplicate account' } })),
    );
  });

  it('edits the incentive rules and blocks invalid input', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals/fleet': list([]),
      'GET /admin/referrals/fleet/rules': rules,
      'PUT /admin/referrals/fleet/rules': (c: ApiCall) => (c.body as { rules: unknown[] }).rules,
    });
    renderApp('/partner-referrals');
    await userEvent.click(await screen.findByRole('tab', { name: 'Rules & incentives' }));

    const rider = await screen.findByRole('group', { name: 'Rider (driver) referral rule' });
    await userEvent.clear(within(rider).getByLabelText(/Required rides/));
    await userEvent.type(within(rider).getByLabelText(/Required rides/), '0');
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/at least 1 rides/);
    expect(api.calls.some((c) => c.method === 'PUT')).toBe(false);

    await userEvent.clear(within(rider).getByLabelText(/Required rides/));
    await userEvent.type(within(rider).getByLabelText(/Required rides/), '25');
    await userEvent.clear(within(rider).getByLabelText(/Incentive/));
    await userEvent.type(within(rider).getByLabelText(/Incentive/), '400');
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }));
    await waitFor(() =>
      expect(api.calls.find((c) => c.method === 'PUT')?.body).toEqual({
        rules: [
          { referred_type: 'delivery_partner', is_enabled: true, incentive_amount: 300, min_completed_jobs: 20, window_days: 30 },
          { referred_type: 'driver', is_enabled: true, incentive_amount: 400, min_completed_jobs: 25, window_days: 30 },
        ],
      }),
    );
  });

  it('hides review actions from view-only admins', async () => {
    signInAs(restricted(['referrals.view']));
    mockApi({ 'GET /admin/orders': page([]), 'GET /admin/referrals/fleet': list([referral()]) });
    renderApp('/partner-referrals');
    await screen.findByText('Ravi Das');
    expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Link referral/ })).toBeNull();
  });

  it('normalises rule flags and decimals', () => {
    expect(normalizeFleetRule({ referred_type: 'driver', is_enabled: '1', incentive_amount: '250.50', min_completed_jobs: '10', window_days: 15 })).toEqual({
      referred_type: 'driver',
      label: undefined,
      is_enabled: true,
      incentive_amount: 250.5,
      min_completed_jobs: 10,
      window_days: 15,
    });
  });
});
