import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';
import type { AdminSettlementRow } from '@/typings/settlements';

/** List-level behaviour of the settlement register; the cycle editor and detail are in settlements.test.tsx. */
function row(overrides: Partial<AdminSettlementRow> = {}): AdminSettlementRow {
  return {
    id: 7,
    settlement_number: 'STL_20261119_ABC123',
    party_type: 'vendor',
    party: { id: 3, name: 'Spice Route Kitchen', phone: '9811111111' },
    status: 'processing',
    is_unpaid: true,
    period_type: 'weekly',
    period_start: '2026-11-10',
    period_end: '2026-11-16',
    gross_earnings: '12000.00',
    total_commission: '1800.00',
    total_adjustments: '0.00',
    total_refunds: '200.00',
    net_payable: '10000.00',
    amount_paid: '0.00',
    outstanding: '10000.00',
    items_count: 42,
    payouts_count: 0,
    paid_at: null,
    created_at: '2026-11-17T00:15:00+05:30',
    ...overrides,
  };
}

function list(rows: AdminSettlementRow[], pagination = { current_page: 1, last_page: 1, per_page: 20, total: rows.length }) {
  return respond(200, {
    success: true,
    message: 'OK',
    data: rows,
    meta: {
      pagination,
      summary: {
        unpaid_count: 2,
        unpaid_outstanding: '10450.00',
        unpaid_by_party: {
          vendor: { count: 1, outstanding: '10000.00' },
          driver: { count: 0, outstanding: '0.00' },
          delivery_partner: { count: 1, outstanding: '450.00' },
        },
        not_yet_settled: { driver: { amount: '0.00', count: 0 }, delivery_partner: { amount: '0.00', count: 0 } },
      },
      cycle: {
        cycle: 'weekly',
        week_day: 'monday',
        current_period: { type: 'weekly', start: '2026-11-17', end: '2026-11-23' },
        next_generation_on: '2026-11-24',
        week_days: ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
      },
    },
  });
}

const listCalls = (calls: ApiCall[]) => calls.filter((c) => c.method === 'GET' && c.path === '/admin/settlements');

describe('Admin settlement register list', () => {
  beforeEach(() => signInAs());

  it('shows unpaid totals per party, the weekly cycle and the row amounts', async () => {
    mockApi({ 'GET /admin/orders': page([]), 'GET /admin/settlements': () => list([row()]) });
    renderApp('/settlements');

    const settlement = (await screen.findByText('STL_20261119_ABC123')).closest('tr')!;
    expect(within(settlement).getByText('Spice Route Kitchen')).toBeInTheDocument();
    expect(within(settlement).getByText('42 items')).toBeInTheDocument();
    expect(within(settlement).getAllByText('₹10,000')).toHaveLength(2);
    expect(within(settlement).getByText('Unpaid')).toBeInTheDocument();

    expect(screen.getByText(/Settlement cycle: Weekly/)).toBeInTheDocument();
    expect(screen.getByText(/next settlement run on 2026-11-24/)).toBeInTheDocument();
    expect(screen.getByText('₹10,450')).toBeInTheDocument();
    expect(screen.getByText('2 settlements')).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'Settlements' }).length).toBeGreaterThan(0);
  });

  it('shows paid settlements when the status filter is cleared', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/settlements': ({ query }: ApiCall) =>
        query.status === 'unpaid'
          ? list([row()])
          : list([row(), row({ id: 8, settlement_number: 'STL_PAID_1', status: 'paid', is_unpaid: false, amount_paid: '10000.00', outstanding: '0.00', paid_at: '2026-11-18T12:00:00Z', payouts_count: 1 })]),
    });
    renderApp('/settlements');
    await screen.findByText('STL_20261119_ABC123');
    expect(screen.queryByText('STL_PAID_1')).toBeNull();

    await userEvent.selectOptions(screen.getByLabelText('Filter by status'), '');

    const paid = (await screen.findByText('STL_PAID_1')).closest('tr')!;
    expect(within(paid).getByText('42 items · 1 payout')).toBeInTheDocument();
    expect(within(paid).getByText('Paid')).toBeInTheDocument();
    expect(within(paid).queryByText('Unpaid')).toBeNull();
    expect(listCalls(api.calls).at(-1)!.query).not.toHaveProperty('status');
  });

  it('searches on Enter and resets to the first page', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/settlements': ({ query }: ApiCall) =>
        list([row()], { current_page: Number(query.page ?? 1), last_page: 3, per_page: 20, total: 55 }),
    });
    renderApp('/settlements');
    await screen.findByText('STL_20261119_ABC123');

    const buttons = screen.getAllByRole('button');
    await userEvent.click(buttons[buttons.length - 1]);
    await waitFor(() => expect(listCalls(api.calls).some((c) => c.query.page === '2')).toBe(true));

    await userEvent.type(screen.getByLabelText('Search settlements'), 'Spice{Enter}');
    await waitFor(() => expect(listCalls(api.calls).at(-1)!.query).toEqual(expect.objectContaining({ search: 'Spice', page: '1' })));
  });

  it('recovers from a failed load with retry', async () => {
    let fail = true;
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/settlements': () => (fail ? respond(500, { success: false, message: 'boom' }) : list([row()])),
    });
    renderApp('/settlements');

    const retry = await screen.findByRole('button', { name: /retry/i });
    fail = false;
    await userEvent.click(retry);
    expect(await screen.findByText('STL_20261119_ABC123')).toBeInTheDocument();
  });

  it('hides the register from admins without the settlements permission, and shows a server refusal', async () => {
    signInAs({
      id: 9,
      name: 'Support Agent',
      email: 'agent@vooket.test',
      roles: [{ id: 5, name: 'Support', slug: 'support_agent' }],
      is_super_admin: false,
      is_active: true,
      phone: null,
      permissions: ['support.view'],
    } as never);
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/settlements': respond(403, { success: false, message: 'This action is unauthorized.' }),
    });
    renderApp('/settlements');

    // The nav never offers the screen, and a deep link gets the API's refusal, not data.
    expect(await screen.findByRole('button', { name: /retry/i }, { timeout: 3000 })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Settlements' })).toBeNull();
    expect(screen.queryByText('STL_20261119_ABC123')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Change cycle' })).toBeNull();
  });
});
