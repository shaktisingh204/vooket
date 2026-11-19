import { describe, expect, it, beforeEach } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import type { AdminUser } from '@/typings/models';
import type { AdminSettlementRow } from '@/typings/settlements';

const cycle = {
  cycle: 'daily',
  week_day: 'monday',
  current_period: { type: 'daily', start: '2026-11-19', end: '2026-11-19' },
  next_generation_on: '2026-11-20',
  week_days: ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
};

function row(overrides: Partial<AdminSettlementRow> = {}): AdminSettlementRow {
  return {
    id: 7,
    settlement_number: 'STL_20261119_ABC123',
    party_type: 'driver',
    party: { id: 3, name: 'Ravi Kumar', phone: '9000000001' },
    status: 'processing',
    is_unpaid: true,
    period_type: 'daily',
    period_start: '2026-11-18',
    period_end: '2026-11-18',
    gross_earnings: '150.00',
    total_commission: '30.00',
    total_adjustments: '0.00',
    total_refunds: '0.00',
    net_payable: '120.00',
    amount_paid: '20.00',
    outstanding: '100.00',
    items_count: 1,
    payouts_count: 1,
    paid_at: null,
    created_at: '2026-11-19T00:15:00+05:30',
    ...overrides,
  };
}

const listResponse = (rows: AdminSettlementRow[]) =>
  respond(200, {
    success: true,
    message: 'OK',
    data: rows,
    meta: {
      pagination: { current_page: 1, last_page: 1, per_page: 20, total: rows.length },
      summary: {
        unpaid_count: 1,
        unpaid_outstanding: '100.00',
        unpaid_by_party: {
          vendor: { count: 0, outstanding: '0.00' },
          driver: { count: 1, outstanding: '100.00' },
          delivery_partner: { count: 0, outstanding: '0.00' },
        },
        not_yet_settled: { driver: { amount: '45.00', count: 1 }, delivery_partner: { amount: '0.00', count: 0 } },
      },
      cycle,
    },
  });

describe('Admin settlement register', () => {
  beforeEach(() => signInAs());

  it('lists unpaid settlements by default, filters by party and opens the detail', async () => {
    const api = mockApi({
      'GET /admin/settlements': () => listResponse([row()]),
      'GET /admin/settlements/7': {
        ...row(),
        breakdown: null,
        notes: 'Generated at the close of the daily settlement period',
        total_incentives: '0.00',
        total_bonuses: '0.00',
        items: [
          { id: 1, source_type: 'driver_earning', source_id: 42, amount: '120.00', direction: 'credit', description: 'Ride earning #9', meta: null, created_at: null },
        ],
        payouts: [
          { id: 5, payout_number: 'PO_1', amount: '20.00', applied: '20.00', status: 'SUCCESS', utr: 'HDFCN5202611190001', processed_at: null },
        ],
        status_history: [{ id: 1, from: null, to: 'processing', reason: 'created', actor_id: null, created_at: null }],
      },
    });
    renderApp('/settlements');

    expect(await screen.findByRole('heading', { name: 'Settlements' })).toBeInTheDocument();
    const settlementRow = (await screen.findByText('STL_20261119_ABC123')).closest('tr')!;
    expect(within(settlementRow).getByText('Ravi Kumar')).toBeInTheDocument();
    expect(within(settlementRow).getByText('Unpaid')).toBeInTheDocument();
    expect(screen.getByText(/Settlement cycle: Daily/)).toBeInTheDocument();
    expect(screen.getByText(/accruing this period/)).toBeInTheDocument();
    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/admin/settlements', query: { page: '1', per_page: '20', status: 'unpaid' } }));

    await userEvent.selectOptions(screen.getByLabelText('Filter by party'), 'driver');
    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ path: '/admin/settlements', query: expect.objectContaining({ party_type: 'driver', status: 'unpaid' }) }),
      ),
    );

    const refreshedRow = (await screen.findByText('STL_20261119_ABC123')).closest('tr')!;
    await userEvent.click(within(refreshedRow).getByRole('button', { name: /View STL_20261119_ABC123/ }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('Ride earning #9')).toBeInTheDocument();
    expect(within(dialog).getByText('HDFCN5202611190001')).toBeInTheDocument();
  });

  it('changes the settlement cycle to weekly and surfaces validation errors', async () => {
    let attempts = 0;
    const api = mockApi({
      'GET /admin/settlements': () => listResponse([]),
      'PUT /admin/settlements/cycle': () => {
        attempts += 1;
        return attempts === 1
          ? respond(422, { success: false, message: 'Validation failed', errors: { week_day: ['The week day field is invalid.'] } })
          : { ...cycle, cycle: 'weekly', week_day: 'friday' };
      },
    });
    renderApp('/settlements');
    expect(await screen.findByText('No settlements match these filters.')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Change cycle' }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.selectOptions(within(dialog).getByLabelText('Cycle'), 'weekly');
    await userEvent.selectOptions(within(dialog).getByLabelText(/Settlement day/), 'friday');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save cycle' }));
    expect(await within(dialog).findByText('The week day field is invalid.')).toBeInTheDocument();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Save cycle' }));
    expect(await screen.findByText('Settlement cycle updated')).toBeInTheDocument();
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'PUT', path: '/admin/settlements/cycle', body: { cycle: 'weekly', week_day: 'friday' } }),
    );
  });

  it('hides the cycle editor from admins who can only view settlements', async () => {
    signInAs({ ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Finance', slug: 'finance_admin' }], permissions: ['settlements.view'] } as unknown as AdminUser);
    mockApi({ 'GET /admin/settlements': () => listResponse([row()]) });
    renderApp('/settlements');

    expect(await screen.findByText('STL_20261119_ABC123')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Change cycle' })).not.toBeInTheDocument();
  });
});
