import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { page } from '@/test/fixtures';
import { validateTiers } from '@/components/customers/customer-actions';
import { describeChange } from '@/components/customers/customer-history';
import type { AdminUser } from '@/typings/models';

const level = {
  slug: 'silver',
  name: 'Silver',
  is_override: false,
  computed_slug: 'silver',
  computed_name: 'Silver',
  stats: { completed_orders: 4, completed_rides: 2, completed_count: 6, spend: 1450 },
  next: { slug: 'gold', name: 'Gold', min_completed: 20, min_spend: 5000, remaining_completed: 14, remaining_spend: 3550 },
};

const customer = {
  id: 42,
  customer_id: 42,
  name: 'Asha Rao',
  email: 'asha@example.test',
  phone: '9876543210',
  country_code: '+91',
  avatar: 'https://cdn.example.test/asha.png',
  profile_photo: 'https://cdn.example.test/asha.png',
  is_active: true,
  banned_at: null,
  created_at: '2026-10-01T10:00:00Z',
  has_password: true,
  cod_enabled: false,
  online_enabled: true,
  wallet_balance: 320.5,
  customer_level: level,
  orders_count: 4,
  roles: [],
  summary: { orders_count: 4, delivered_orders: 4, cancelled_orders: 0, total_spent: 1000, rides_count: 2, completed_rides: 2, ride_spend: 450, wallet_balance: 320.5 },
  recent_orders: [],
  recent_rides: [],
};

const historyRow = {
  id: 7,
  user_id: 42,
  event: 'payment_permission_changed',
  actor_type: 'admin',
  actor_id: 1,
  actor_name: 'Priya Staff',
  actor_role: 'support_admin',
  reason: 'Repeated fake COD orders',
  old_values: { cod_enabled: true },
  new_values: { cod_enabled: false },
  meta: null,
  created_at: '2026-11-20T09:30:00Z',
};

const restricted = (permissions: string[]) =>
  ({ ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Support', slug: 'support_admin' }], permissions }) as unknown as AdminUser;

describe('customer helpers', () => {
  it('describes a permission change in words', () => {
    expect(describeChange(historyRow)).toEqual(['COD: Enabled → Disabled']);
    expect(describeChange({ old_values: null, new_values: { amount: 150, type: 'credit' } })).toEqual(['Amount: 150', 'Type: credit']);
  });

  it('validates level thresholds like the backend', () => {
    const ok = [
      { slug: 'bronze', name: 'Bronze', min_completed: 0, min_spend: 0 },
      { slug: 'silver', name: 'Silver', min_completed: 5, min_spend: 1000 },
    ];
    expect(validateTiers(ok)).toBeNull();
    expect(validateTiers([])).toMatch(/at least one/);
    expect(validateTiers([ok[1]!, ok[0]!])).toMatch(/at least as much/);
    expect(validateTiers([ok[0]!, { ...ok[1]!, slug: 'bronze' }])).toMatch(/used twice/);
    expect(validateTiers([{ ...ok[0]!, slug: 'Bad Key' }])).toMatch(/lowercase/);
    expect(validateTiers([{ ...ok[0]!, min_spend: -1 }])).toMatch(/0 or more/);
  });
});

describe('Customers list', () => {
  beforeEach(() => signInAs());

  it('shows ID, mobile, level, COD / online status and wallet balance, never a password', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/users': page([customer]) });
    renderApp('/users');

    const row = (await screen.findByRole('link', { name: 'Asha Rao' })).closest('tr')!;
    expect(within(row).getByText('ID #42')).toBeInTheDocument();
    expect(within(row).getByText('+91 9876543210')).toBeInTheDocument();
    expect(within(row).getByText('Silver')).toBeInTheDocument();
    expect(within(row).getByText('Disabled')).toBeInTheDocument();
    expect(within(row).getByText('Enabled')).toBeInTheDocument();
    expect(within(row).getByText('₹320.50')).toBeInTheDocument();
    expect(screen.queryByText(/password/i)).toBeNull();

    await userEvent.selectOptions(screen.getByLabelText('COD status'), 'disabled');
    await waitFor(() => expect(api.calls.some((c) => c.path === '/admin/users' && c.query.cod === 'disabled')).toBe(true));
  });
});

describe('Customer detail', () => {
  beforeEach(() => signInAs());

  const routes = (extra: Record<string, unknown> = {}) => ({
    'GET /admin/orders': page([]),
    'GET /admin/users/42': customer,
    'GET /admin/users/42/history': [historyRow],
    ...extra,
  });

  it('changes a payment permission only with a reason', async () => {
    const api = mockApi(routes({ 'PUT /admin/users/42/payment-permissions': { user_id: 42, cod_enabled: true, online_enabled: true } }));
    renderApp('/users/42');

    await screen.findByText('Payment permissions');
    expect(screen.getByText('Set (never displayed)')).toBeInTheDocument();
    await userEvent.click(within(screen.getByText('Payment permissions').closest('div')!.parentElement!).getByRole('button', { name: 'Change' }));

    const dialog = await screen.findByRole('dialog');
    await userEvent.click(within(dialog).getAllByRole('switch')[0]!);
    const save = within(dialog).getByRole('button', { name: 'Save' });
    expect(save).toBeDisabled();

    await userEvent.type(within(dialog).getByPlaceholderText(/Why is this change/), 'Verified by phone');
    expect(save).toBeEnabled();
    await userEvent.click(save);

    await waitFor(() => expect(api.calls.some((c) => c.method === 'PUT')).toBe(true));
    expect(api.calls.find((c) => c.method === 'PUT' && c.path.endsWith('/payment-permissions'))!.body).toEqual({ cod_enabled: true, reason: 'Verified by phone' });
    expect(await screen.findByText('Payment permissions updated')).toBeInTheDocument();
  });

  it('links to the full, paginated order and ride history of the customer', async () => {
    const api = mockApi(
      routes({
        'GET /admin/rides': page([]),
        'GET /admin/users/42': { ...customer, summary: { ...customer.summary, orders_count: 57, rides_count: 31 } },
      }),
    );
    renderApp('/users/42');

    const allOrders = await screen.findByRole('link', { name: 'View all orders (57)' });
    expect(allOrders).toHaveAttribute('href', '/orders?user_id=42&user_name=Asha+Rao');
    expect(screen.getByRole('link', { name: 'View all rides (31)' })).toHaveAttribute('href', '/rides?user_id=42&user_name=Asha+Rao');

    await userEvent.click(allOrders);
    expect(await screen.findByRole('button', { name: 'Ordered by Asha Rao · Clear' })).toBeInTheDocument();
    await waitFor(() =>
      expect(api.calls.some((c) => c.path === '/admin/orders' && c.query.user_id === '42' && c.query.per_page !== '40')).toBe(true),
    );
  });

  it('shows who changed the account, why and when on the History tab', async () => {
    mockApi(routes());
    renderApp('/users/42?tab=history');

    expect(await screen.findByText('Payment permissions changed')).toBeInTheDocument();
    expect(screen.getByText('COD: Enabled → Disabled')).toBeInTheDocument();
    expect(screen.getByText('Priya Staff')).toBeInTheDocument();
    expect(screen.getByText('Repeated fake COD orders')).toBeInTheDocument();
  });

  it('shows a generated temporary password once', async () => {
    const api = mockApi(routes({ 'POST /admin/users/42/temporary-password': { temporary_password: 'Tmp-Pass-1234' } }));
    renderApp('/users/42');

    await userEvent.click(await screen.findByRole('button', { name: /Set temporary password/ }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.type(within(dialog).getByPlaceholderText(/Why is this change/), 'Locked out, ID checked');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Generate password' }));

    expect(await screen.findByTestId('temporary-password')).toHaveTextContent('Tmp-Pass-1234');
    expect(api.calls.find((c) => c.method === 'POST' && c.path.endsWith('/temporary-password'))!.body).toEqual({ reason: 'Locked out, ID checked' });

    await userEvent.click(screen.getByRole('button', { name: 'Done' }));
    await waitFor(() => expect(screen.queryByText('Tmp-Pass-1234')).toBeNull());
  });

  it('surfaces a server refusal', async () => {
    mockApi(routes({
      'PUT /admin/users/42/level': respond(403, { success: false, message: 'Admin and staff accounts cannot be changed from customer management.' }),
      'GET /admin/settings/customer-levels': [{ slug: 'bronze', name: 'Bronze', min_completed: 0, min_spend: '0.00' }, { slug: 'gold', name: 'Gold', min_completed: 20, min_spend: '5000.00' }],
    }));
    renderApp('/users/42');

    await screen.findByText('Customer level');
    await userEvent.click(within(screen.getByText('Customer level').closest('div')!.parentElement!).getByRole('button', { name: 'Change' }));
    const dialog = await screen.findByRole('dialog');
    await within(dialog).findByRole('option', { name: 'Gold' });
    await userEvent.selectOptions(within(dialog).getByLabelText('Level'), 'gold');
    await userEvent.type(within(dialog).getByPlaceholderText(/Why is this change/), 'VIP account');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save' }));

    expect(await screen.findByText(/cannot be changed from customer management/)).toBeInTheDocument();
  });

  it('offers level choices from the customer detail without settings access', async () => {
    signInAs(restricted(['users.view', 'users.update']));
    const api = mockApi(routes({
      'GET /admin/users/42': { ...customer, customer_level_options: [{ slug: 'bronze', name: 'Bronze' }, { slug: 'platinum', name: 'Platinum' }] },
      'PUT /admin/users/42/level': { ...level, slug: 'platinum', name: 'Platinum', is_override: true },
    }));
    renderApp('/users/42');

    await screen.findByText('Customer level');
    await userEvent.click(within(screen.getByText('Customer level').closest('div')!.parentElement!).getByRole('button', { name: 'Change' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.selectOptions(within(dialog).getByLabelText('Level'), 'platinum');
    await userEvent.type(within(dialog).getByPlaceholderText(/Why is this change/), 'VIP account');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'PUT' && c.path.endsWith('/level'))).toBe(true));
    expect(api.calls.find((c) => c.method === 'PUT' && c.path.endsWith('/level'))!.body).toEqual({ level: 'platinum', reason: 'VIP account' });
    expect(api.calls.some((c) => c.path === '/admin/settings/customer-levels')).toBe(false);
  });

  it('hides change actions for a view-only admin', async () => {
    signInAs(restricted(['users.view']));
    mockApi(routes());
    renderApp('/users/42');

    await screen.findByText('Payment permissions');
    expect(screen.queryByRole('button', { name: 'Change' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Set temporary password/ })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Adjust wallet' })).toBeNull();
  });
});
