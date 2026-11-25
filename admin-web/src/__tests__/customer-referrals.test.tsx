import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { page } from '@/test/fixtures';
import { normalizeCustomerRule } from '@/repositories/customer-referrals';
import type { AdminUser } from '@/typings/models';

function referral(overrides: Record<string, unknown> = {}) {
  return {
    id: 51,
    status: 'pending',
    source: 'signup',
    referral_code: 'ASHA01',
    referrer: { id: 9, name: 'Asha Rao', phone: '9000001001' },
    referee: { id: 77, name: 'Ravi Das', phone: '9000001099' },
    referrer_reward: '100.00',
    referee_reward: '50.00',
    referrer_capped: false,
    required_orders: 1,
    min_order_amount: '100.00',
    qualifying_order_id: null,
    device_id: 'dev-1',
    signup_ip: '10.0.0.1',
    rejection_reason: null,
    created_at: '2026-12-01T10:00:00Z',
    expires_at: '2026-12-31T10:00:00Z',
    rewarded_at: null,
    ...overrides,
  };
}

const summary = { total: 1, pending: 1, rewarded: 0, expired: 0, rejected: 0, referrer_paid: '0.00', referee_paid: '0.00' };

const list = (rows: unknown[]) =>
  respond(200, { success: true, message: 'OK', data: rows, meta: { pagination: { current_page: 1, last_page: 1, per_page: 20, total: rows.length }, summary } });

const rule = {
  is_active: true,
  referrer_reward: '100.00',
  referee_reward: '50.00',
  min_orders_for_reward: 1,
  min_order_amount_threshold: '100.00',
  window_days: 30,
  apply_within_days: 7,
  max_rewards_per_referrer: null,
  max_earnings_per_referrer: null,
};

const restricted = (permissions: string[]) => ({ ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Ops', slug: 'operations_admin' }], permissions }) as unknown as AdminUser;

describe('Customer Refer & Earn admin', () => {
  beforeEach(() => signInAs());

  it('lists referred customers with rewards and rewards one manually', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals/customers': list([referral()]),
      'POST /admin/referrals/customers/51/review': () => referral({ status: 'rewarded' }),
    });
    renderApp('/customer-referrals');

    expect(await screen.findByText('Ravi Das')).toBeInTheDocument();
    expect(screen.getByText('Asha Rao')).toBeInTheDocument();
    expect(within(screen.getByTestId('customer-referrals-total')).getByText('1')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Reward now' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/admin/referrals/customers/51/review', body: { action: 'reward' } })),
    );
  });

  it('shows why a blocked referral was rejected and restores it', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals/customers': list([referral({ status: 'rejected', rejection_reason: "The referred customer signed up on the referrer's device." })]),
      'POST /admin/referrals/customers/51/review': referral(),
    });
    renderApp('/customer-referrals');

    expect(await screen.findByText(/signed up on the referrer's device/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Reward now' })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Restore' }));
    await waitFor(() => expect(api.calls).toContainEqual(expect.objectContaining({ path: '/admin/referrals/customers/51/review', body: { action: 'restore' } })));
  });

  it('edits rewards, expiry and caps and blocks invalid input', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals/customers': list([]),
      'GET /admin/referrals/customers/rules': rule,
      'PUT /admin/referrals/customers/rules': (c: ApiCall) => c.body,
    });
    renderApp('/customer-referrals');
    await userEvent.click(await screen.findByRole('tab', { name: 'Rewards & rules' }));

    const window = await screen.findByLabelText(/Reward expires after/);
    await userEvent.clear(window);
    await userEvent.type(window, '0');
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/at least 1 day/);
    expect(api.calls.some((c) => c.method === 'PUT')).toBe(false);

    await userEvent.clear(window);
    await userEvent.type(window, '45');
    await userEvent.clear(screen.getByLabelText(/Referrer reward/));
    await userEvent.type(screen.getByLabelText(/Referrer reward/), '150');
    await userEvent.type(screen.getByLabelText(/Max rewarded friends/), '20');
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }));
    await waitFor(() =>
      expect(api.calls.find((c) => c.method === 'PUT')?.body).toEqual({
        is_active: true,
        referrer_reward: 150,
        referee_reward: 50,
        min_orders_for_reward: 1,
        min_order_amount_threshold: 100,
        window_days: 45,
        apply_within_days: 7,
        max_rewards_per_referrer: 20,
        max_earnings_per_referrer: null,
      }),
    );
  });

  it('hides review actions and rule editing from view-only admins', async () => {
    signInAs(restricted(['referrals.view']));
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/referrals/customers': list([referral()]),
      'GET /admin/referrals/customers/rules': rule,
    });
    renderApp('/customer-referrals');
    await screen.findByText('Ravi Das');
    expect(screen.queryByRole('button', { name: 'Reward now' })).toBeNull();
    await userEvent.click(screen.getByRole('tab', { name: 'Rewards & rules' }));
    expect(await screen.findByText('You can view these rules but not change them.')).toBeInTheDocument();
  });

  it('normalises decimals and empty caps', () => {
    expect(normalizeCustomerRule({ ...rule, is_active: '1', max_earnings_per_referrer: '500.00' })).toEqual({
      is_active: true,
      referrer_reward: 100,
      referee_reward: 50,
      min_orders_for_reward: 1,
      min_order_amount_threshold: 100,
      window_days: 30,
      apply_within_days: 7,
      max_rewards_per_referrer: null,
      max_earnings_per_referrer: 500,
    });
  });
});
