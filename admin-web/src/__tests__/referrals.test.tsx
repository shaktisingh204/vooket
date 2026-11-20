import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { page } from '@/test/fixtures';
import { normalizeReferralRule, normalizeReferralSummary } from '@/repositories/referrals';
import { validateReferralRule } from '@/pages/referrals';
import type { AdminUser } from '@/typings/models';

function referral(overrides: Record<string, unknown> = {}) {
  return {
    id: 71,
    status: 'approved',
    source: 'registration',
    referral_code: 'SPICE1',
    referrer: { id: 9, name: 'Ravi', display_name: 'Spice Villa', phone: '9876500000', referral_code: 'SPICE1', type: 'vendor', type_label: 'Restaurant / store' },
    referred_vendor: { id: 33, business_name: 'Curry House', vendor_type: 'restaurant', owner_name: 'Meena', status: 'approved' },
    incentive_amount: '500.00',
    qualifying_orders: 4,
    required_orders: 10,
    window_days: 60,
    created_at: '2026-11-01T10:00:00Z',
    approved_at: '2026-11-02T10:00:00Z',
    expires_at: '2027-01-01T10:00:00Z',
    completed_at: null,
    rejected_at: null,
    rejection_reason: null,
    reviewer: null,
    wallet_transaction: null,
    ...overrides,
  };
}

const summary = { total: 3, pending: 1, approved: 1, completed: 1, rejected: 0, expired: 0, total_earned: '500.00', pending_incentive: '1000.00' };

function listResponse(rows: unknown[]) {
  return respond(200, {
    success: true,
    message: 'OK',
    data: rows,
    meta: { pagination: { current_page: 1, last_page: 1, per_page: 20, total: rows.length }, summary },
  });
}

const rules = [
  { referrer_type: 'vendor', label: 'Restaurant / store', is_enabled: 1, incentive_amount: '500.00', min_delivered_orders: 10, window_days: 60 },
  { referrer_type: 'delivery_partner', label: 'Delivery partner', is_enabled: 1, incentive_amount: '500.00', min_delivered_orders: 10, window_days: 60 },
  { referrer_type: 'driver', label: 'Rider (driver)', is_enabled: 0, incentive_amount: '300.00', min_delivered_orders: 5, window_days: 30 },
];

const restricted = (permissions: string[]) => ({ ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Ops', slug: 'operations_admin' }], permissions }) as unknown as AdminUser;

describe('referral helpers', () => {
  it('normalises decimals and flags from the API', () => {
    expect(normalizeReferralSummary(summary)).toEqual(expect.objectContaining({ total: 3, total_earned: 500, pending_incentive: 1000 }));
    expect(normalizeReferralRule(rules[2]!)).toEqual(expect.objectContaining({ referrer_type: 'driver', is_enabled: false, incentive_amount: 300 }));
  });

  it('validates rule drafts', () => {
    const ok = { referrer_type: 'vendor' as const, is_enabled: true, incentive_amount: '0', min_delivered_orders: '10', window_days: '60' };
    expect(validateReferralRule(ok)).toBeNull();
    expect(validateReferralRule({ ...ok, incentive_amount: '-1' })).toMatch(/incentive/);
    expect(validateReferralRule({ ...ok, min_delivered_orders: '0' })).toMatch(/delivered orders/);
    expect(validateReferralRule({ ...ok, window_days: '1000' })).toMatch(/window/);
  });
});

describe('Restaurant referrals page', () => {
  beforeEach(() => signInAs());

  it('shows who referred which restaurant with totals, and completes a referral', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals': listResponse([referral(), referral({ id: 72, status: 'pending', referred_vendor: { id: 34, business_name: 'Dosa Corner', vendor_type: 'restaurant', owner_name: 'X', status: 'pending' } })]),
      'POST /admin/referrals/71/review': (c: ApiCall) => referral({ status: (c.body as { action: string }).action === 'complete' ? 'completed' : 'approved' }),
    });
    renderApp('/referrals');

    expect(await screen.findByRole('heading', { name: 'Restaurant referrals' })).toBeInTheDocument();
    const row = (await screen.findByRole('link', { name: 'Curry House' })).closest('tr')!;
    expect(within(row).getByText('Spice Villa')).toBeInTheDocument();
    expect(within(row).getByText('SPICE1')).toBeInTheDocument();
    expect(within(row).getByText('₹500')).toBeInTheDocument();
    expect(within(row).getByText(/4 \/ 10 orders/)).toBeInTheDocument();
    expect(screen.getByText('Commission paid')).toBeInTheDocument();

    const pendingRow = screen.getByRole('link', { name: 'Dosa Corner' }).closest('tr')!;
    expect(within(pendingRow).getByRole('button', { name: 'Approve' })).toBeInTheDocument();
    expect(within(pendingRow).queryByRole('button', { name: 'Complete' })).toBeNull();

    await userEvent.click(within(row).getByRole('button', { name: 'Complete' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Complete and pay' }));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/admin/referrals/71/review')).toBe(true));
    expect(api.calls.find((c) => c.method === 'POST' && c.path === '/admin/referrals/71/review')!.body).toEqual({ action: 'complete' });
  });

  it('requires a reason before rejecting', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/referrals': listResponse([referral()]) });
    renderApp('/referrals');
    const row = (await screen.findByRole('link', { name: 'Curry House' })).closest('tr')!;
    await userEvent.click(within(row).getByRole('button', { name: 'Reject' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Reject referral' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Enter a reason');
    expect(api.calls.some((c) => c.method === 'POST' && c.path.startsWith('/admin/referrals'))).toBe(false);
  });

  it('hides review actions without the approve permission', async () => {
    signInAs(restricted(['referrals.view']));
    mockApi({ 'GET /admin/orders': page([]), 'GET /admin/referrals': listResponse([referral()]) });
    renderApp('/referrals');
    const row = (await screen.findByRole('link', { name: 'Curry House' })).closest('tr')!;
    expect(within(row).queryByRole('button', { name: 'Complete' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Add referral' })).toBeNull();
  });

  it('lists total commission earned per referrer', async () => {
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals': listResponse([]),
      'GET /admin/referrals/referrers': respond(200, {
        success: true,
        data: [{ referrer: referral().referrer, total_referrals: 3, completed_referrals: 1, open_referrals: 2, rejected_referrals: 0, total_earned: '500.00', pending_incentive: '1000.00', last_referral_at: null }],
        meta: { pagination: { current_page: 1, last_page: 1, per_page: 20, total: 1 } },
      }),
    });
    renderApp('/referrals');
    await userEvent.click(await screen.findByRole('tab', { name: 'By referrer' }));
    const row = (await screen.findByText('Spice Villa')).closest('tr')!;
    expect(within(row).getByText('₹500')).toBeInTheDocument();
    expect(within(row).getByText('₹1,000')).toBeInTheDocument();
  });

  it('saves the rules for every referrer type', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals': listResponse([]),
      'GET /admin/referrals/rules': rules,
      'PUT /admin/referrals/rules': (c: ApiCall) => (c.body as { rules: unknown[] }).rules,
    });
    renderApp('/referrals');
    await userEvent.click(await screen.findByRole('tab', { name: 'Rules & incentives' }));
    const partner = await screen.findByRole('group', { name: 'Delivery partner referral rule' });
    await userEvent.clear(within(partner).getByLabelText('Incentive (₹)'));
    await userEvent.type(within(partner).getByLabelText('Incentive (₹)'), '750');
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'PUT')).toBe(true));
    const body = api.calls.find((c) => c.method === 'PUT')!.body as { rules: Record<string, unknown>[] };
    expect(body.rules).toEqual([
      { referrer_type: 'vendor', is_enabled: true, incentive_amount: 500, min_delivered_orders: 10, window_days: 60 },
      { referrer_type: 'delivery_partner', is_enabled: true, incentive_amount: 750, min_delivered_orders: 10, window_days: 60 },
      { referrer_type: 'driver', is_enabled: false, incentive_amount: 300, min_delivered_orders: 5, window_days: 30 },
    ]);
  });
});
