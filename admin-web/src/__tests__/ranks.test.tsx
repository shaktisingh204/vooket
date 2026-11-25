import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { page } from '@/test/fixtures';
import { describeCustomerPerks, describePlan, validateDriverTiers, validatePartnerTiers, type DriverRankTier, type PartnerRankTier } from '@/repositories/memberships';
import { validateCustomerTiers } from '@/pages/ranks';
import { canOpenRoute } from '@/lib/permissions';
import type { AdminUser } from '@/typings/models';

const ranks = {
  customer: {
    tiers: [
      { id: 1, slug: 'bronze', name: 'Bronze', min_completed: 0, min_spend: '0.00', benefits: null, color: null },
      { id: 2, slug: 'silver', name: 'Silver', min_completed: 5, min_spend: '1000.00', benefits: ['Priority support'], color: '#c0c0c0', discount_percent: '2.00', max_discount: '20.00', free_delivery_min_order: null, priority_support: false },
    ],
  },
  driver: {
    tiers: [
      { id: 1, slug: 'starter', name: 'Starter', min_rides: 0, min_rating: '0.00', min_acceptance_percent: '0.00', max_cancellation_percent: '100.00', incentive_percent: '0.00', dispatch_priority: 0, benefits: ['Standard ride earnings'], color: null },
      { id: 2, slug: 'pro', name: 'Pro', min_rides: 100, min_rating: '4.30', min_acceptance_percent: '70.00', max_cancellation_percent: '10.00', incentive_percent: '2.00', dispatch_priority: 1, benefits: null, color: null },
    ],
  },
  delivery_partner: {
    on_time_minutes: 30,
    tiers: [
      { id: 1, slug: 'starter', name: 'Starter', min_deliveries: 0, min_rating: '0.00', min_on_time_percent: '0.00', incentive_percent: '0.00', dispatch_priority: 0, benefits: null, color: null },
      { id: 2, slug: 'pro', name: 'Pro', min_deliveries: 100, min_rating: '4.20', min_on_time_percent: '80.00', incentive_percent: '2.00', dispatch_priority: 1, benefits: null, color: null },
    ],
  },
};

const plan = {
  id: 7,
  name: 'Vooket Gold',
  description: null,
  price: '99.00',
  validity_days: 30,
  order_limit: 10,
  free_delivery_min_order: '49.00',
  discount_percent: '10.00',
  max_discount_per_order: '50.00',
  min_order_value: '0.00',
  min_completed_orders: 0,
  min_rank: null,
  rank_discounts: [{ rank: 'silver', extra_discount_percent: 2 }],
  included_ranks: null,
  zone_ids: null,
  features: ['Free delivery above ₹49'],
  is_active: true,
  sort_order: 0,
  active_members_count: 3,
};

describe('rank helpers', () => {
  it('describes a plan in plain words', () => {
    expect(describePlan(plan)).toBe('Free delivery above ₹49 · 10% extra off (up to ₹50 per order) · 30 days · 10 orders');
  });

  it('rejects ranks whose thresholds go down', () => {
    const tiers = ranks.delivery_partner.tiers as unknown as PartnerRankTier[];
    expect(validatePartnerTiers(tiers)).toBeNull();
    expect(validatePartnerTiers([tiers[1], tiers[0]])).toMatch(/Starter must need at least as many deliveries/);
    expect(validateCustomerTiers([{ slug: 'a', name: 'A', min_completed: 5, min_spend: 0 }, { slug: 'b', name: 'B', min_completed: 1, min_spend: 0 }])).toMatch(/B must need/);
    expect(validateCustomerTiers([{ slug: 'Bad Key', name: 'A', min_completed: 0, min_spend: 0 }])).toMatch(/lowercase/);
    expect(validateCustomerTiers([{ slug: 'a', name: 'A', min_completed: 0, min_spend: 0, discount_percent: '60' }])).toMatch(/member discount must be between 0 and 50/);
    expect(validateCustomerTiers([{ slug: 'a', name: 'A', min_completed: 0, min_spend: 0, max_discount: '-1' }])).toMatch(/maximum discount must be 0 or more/);
  });

  it('checks rider ranks: minimums may not drop and the cancellation limit may not rise', () => {
    const tiers = ranks.driver.tiers as unknown as DriverRankTier[];
    expect(validateDriverTiers(tiers)).toBeNull();
    expect(validateDriverTiers([tiers[1], tiers[0]])).toMatch(/Starter must need at least as many rides/);
    expect(validateDriverTiers([tiers[0], { ...tiers[1], max_cancellation_percent: 100.5 }])).toMatch(/cancellation % must be between 0 and 100/);
    expect(validateDriverTiers([{ ...tiers[0], max_cancellation_percent: 10 }, { ...tiers[1], max_cancellation_percent: 20 }])).toMatch(
      /Pro may not allow more cancellations than Starter/,
    );
  });

  it('describes customer rank perks in plain words', () => {
    expect(describeCustomerPerks({ discount_percent: '3', max_discount: '40', free_delivery_min_order: '499', priority_support: true })).toEqual([
      '3% member discount (up to ₹40 per order)',
      'Free delivery above ₹499',
      'Priority support',
    ]);
    expect(describeCustomerPerks({ discount_percent: 0, max_discount: null, free_delivery_min_order: '', priority_support: false })).toEqual([]);
  });

  it('hides the Ranks screen from admins without loyalty access', () => {
    const restricted = { ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Ops', slug: 'operations_admin' }], permissions: ['users.view'] } as unknown as AdminUser;
    expect(canOpenRoute(restricted, '/ranks')).toBe(false);
    expect(canOpenRoute({ ...restricted, permissions: ['loyalty.view'] } as unknown as AdminUser, '/ranks')).toBe(true);
  });
});

describe('Ranks page', () => {
  beforeEach(() => signInAs());

  it('saves customer rank benefits', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/ranks': ranks,
      'PUT /admin/ranks/customer': (c: ApiCall) => (c.body as { tiers: unknown[] }).tiers,
    });
    renderApp('/ranks');

    const bronze = await screen.findByRole('group', { name: 'Customer rank 1' });
    await userEvent.type(within(bronze).getByLabelText('Benefits shown to customers (one per line)'), 'Member prices');
    await userEvent.click(screen.getByRole('button', { name: 'Save customer ranks' }));

    const put = await waitForCall(api.calls, 'PUT', '/admin/ranks/customer');
    const tiers = (put.body as { tiers: Array<{ slug: string; benefits: string[] }> }).tiers;
    expect(tiers[0]).toEqual(expect.objectContaining({ slug: 'bronze', benefits: ['Member prices'] }));
    expect(tiers[1]).toEqual(expect.objectContaining({ slug: 'silver', benefits: ['Priority support'], color: '#c0c0c0' }));
  });

  it('saves the member discount, its cap, free delivery and priority support per customer rank', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/ranks': ranks,
      'PUT /admin/ranks/customer': (c: ApiCall) => (c.body as { tiers: unknown[] }).tiers,
    });
    renderApp('/ranks');

    const silver = await screen.findByRole('group', { name: 'Customer rank 2' });
    expect(within(silver).getByLabelText('Silver applied benefits')).toHaveTextContent('2% member discount (up to ₹20 per order)');
    const pct = within(silver).getByLabelText(/Member discount \(%\)/);
    await userEvent.clear(pct);
    await userEvent.type(pct, '4');
    await userEvent.type(within(silver).getByLabelText(/Free delivery above/), '399');
    await userEvent.click(within(silver).getByLabelText('Priority support'));
    const bronze = screen.getByRole('group', { name: 'Customer rank 1' });
    await userEvent.clear(within(bronze).getByLabelText(/Max discount per order/));
    await userEvent.click(screen.getByRole('button', { name: 'Save customer ranks' }));

    const put = await waitForCall(api.calls, 'PUT', '/admin/ranks/customer');
    const tiers = (put.body as { tiers: Array<Record<string, unknown>> }).tiers;
    expect(tiers[0]).toEqual(expect.objectContaining({ slug: 'bronze', discount_percent: 0, max_discount: null, free_delivery_min_order: null, priority_support: false }));
    expect(tiers[1]).toEqual(expect.objectContaining({ slug: 'silver', discount_percent: 4, max_discount: 20, free_delivery_min_order: 399, priority_support: true }));
  });

  it('shows and saves rider ranks', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/ranks': ranks,
      'PUT /admin/ranks/driver': (c: ApiCall) => c.body,
    });
    renderApp('/ranks');
    await userEvent.click(await screen.findByRole('tab', { name: 'Rider ranks' }));

    const pro = screen.getByRole('group', { name: 'Rider rank 2' });
    expect(within(pro).getByLabelText('Min. completed rides')).toHaveValue(100);
    const incentive = within(pro).getByLabelText('Incentive % on ride earnings');
    await userEvent.clear(incentive);
    await userEvent.type(incentive, '3');
    const cancel = within(pro).getByLabelText(/Max. cancellation %/);
    await userEvent.clear(cancel);
    await userEvent.type(cancel, '8');
    await userEvent.click(screen.getByRole('button', { name: 'Save rider ranks' }));

    const put = await waitForCall(api.calls, 'PUT', '/admin/ranks/driver');
    const body = put.body as { tiers: Array<Record<string, unknown>> };
    expect(body.tiers[0]).toEqual(expect.objectContaining({ slug: 'starter', benefits: ['Standard ride earnings'], max_cancellation_percent: 100 }));
    expect(body.tiers[1]).toEqual(
      expect.objectContaining({ slug: 'pro', min_rides: 100, min_rating: 4.3, min_acceptance_percent: 70, max_cancellation_percent: 8, incentive_percent: 3, dispatch_priority: 1 }),
    );
  });

  it('saves delivery partner ranks with the on-time window', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/ranks': ranks,
      'PUT /admin/ranks/delivery-partner': (c: ApiCall) => c.body,
    });
    renderApp('/ranks');
    await userEvent.click(await screen.findByRole('tab', { name: 'Delivery partner ranks' }));

    const window = screen.getByLabelText(/On-time window/);
    await userEvent.clear(window);
    await userEvent.type(window, '40');
    const pro = screen.getByRole('group', { name: 'Partner rank 2' });
    await userEvent.clear(within(pro).getByLabelText('Incentive % on earnings'));
    await userEvent.type(within(pro).getByLabelText('Incentive % on earnings'), '3');
    await userEvent.click(screen.getByRole('button', { name: 'Save partner ranks' }));

    const put = await waitForCall(api.calls, 'PUT', '/admin/ranks/delivery-partner');
    const body = put.body as { on_time_minutes: number; tiers: Array<{ slug: string; incentive_percent: number; min_rating: number }> };
    expect(body.on_time_minutes).toBe(40);
    expect(body.tiers[1]).toEqual(expect.objectContaining({ slug: 'pro', incentive_percent: 3, min_rating: 4.2 }));
  });

  it('lets an admin set a partner rank incentive to 0 and change its dispatch priority', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/ranks': ranks,
      'PUT /admin/ranks/delivery-partner': (c: ApiCall) => c.body,
    });
    renderApp('/ranks');
    await userEvent.click(await screen.findByRole('tab', { name: 'Delivery partner ranks' }));

    const pro = screen.getByRole('group', { name: 'Partner rank 2' });
    const incentive = within(pro).getByLabelText('Incentive % on earnings');
    await userEvent.clear(incentive);
    await userEvent.type(incentive, '0');
    const priority = within(pro).getByLabelText(/Dispatch priority/);
    await userEvent.clear(priority);
    await userEvent.type(priority, '3');
    expect(screen.queryByRole('alert')).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Save partner ranks' }));

    const put = await waitForCall(api.calls, 'PUT', '/admin/ranks/delivery-partner');
    const body = put.body as { tiers: Array<{ slug: string; incentive_percent: number; dispatch_priority: number }> };
    expect(body.tiers[1]).toEqual(expect.objectContaining({ slug: 'pro', incentive_percent: 0, dispatch_priority: 3 }));
  });

  it('shows where the Gold discount applies on the Gold plans tab', async () => {
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/ranks': ranks,
      'GET /admin/membership-plans': [plan],
      'GET /admin/memberships': { data: [], current_page: 1, last_page: 1, per_page: 20, total: 0 },
      'GET /admin/app-settings': [
        { id: 22, group: 'pricing_options', key: 'gold_discount_applies', label: 'Gold discount applies', value: 'after_coupon', type: 'select' },
      ],
    });
    renderApp('/ranks');
    await userEvent.click(await screen.findByRole('tab', { name: 'Vooket Gold plans' }));

    const note = await screen.findByRole('note', { name: 'Gold discount order' });
    expect(await within(note).findByText(/After coupon \(on total after coupon\)/)).toBeInTheDocument();
    expect(within(note).getByRole('link', { name: /Change in Settings → Pricing options/ })).toHaveAttribute('href', '/settings');
  });

  it('lists Gold plans and creates a new one', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/ranks': ranks,
      'GET /admin/membership-plans': [plan],
      'GET /admin/memberships': { data: [], current_page: 1, last_page: 1, per_page: 20, total: 0 },
      'GET /admin/zones': page([{ id: 3, name: 'Balasore' }]),
      'POST /admin/membership-plans': (c: ApiCall) => ({ id: 8, ...(c.body as object) }),
    });
    renderApp('/ranks');
    await userEvent.click(await screen.findByRole('tab', { name: 'Vooket Gold plans' }));

    const card = await screen.findByRole('group', { name: 'Plan Vooket Gold' });
    expect(within(card).getByText(/₹99 · Free delivery above ₹49/)).toBeInTheDocument();
    expect(within(card).getByText(/Silver \+2%/)).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: /New plan/ }));
    await userEvent.type(screen.getByLabelText('Extra discount % for Silver'), '3');
    await userEvent.click(await screen.findByLabelText('Balasore'));
    await userEvent.click(screen.getByRole('button', { name: 'Create plan' }));

    const post = await waitForCall(api.calls, 'POST', '/admin/membership-plans');
    expect(post.body).toEqual(
      expect.objectContaining({
        name: 'Vooket Gold',
        price: 99,
        validity_days: 30,
        free_delivery_min_order: 49,
        rank_discounts: [{ rank: 'silver', extra_discount_percent: 3 }],
        zone_ids: [3],
      }),
    );
  });
});

async function waitForCall(calls: ApiCall[], method: string, path: string): Promise<ApiCall> {
  let call: ApiCall | undefined;
  await waitFor(() => {
    call = calls.find((c) => c.method === method && c.path === path);
    expect(call).toBeDefined();
  });
  return call as ApiCall;
}
