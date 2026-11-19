import { describe, expect, it, beforeEach } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';

function rideTicketRow(overrides: Record<string, unknown> = {}) {
  return {
    id: 71,
    ticket_number: 'TKT-71',
    subject: 'Driver overcharged me',
    status: 'open',
    priority: 'high',
    ticket_type: 'ride',
    meta: { module: 'ride' },
    user: { id: 5, name: 'Asha Rao' },
    messages_count: 2,
    reference: { type: 'ride', id: 900, number: 'RIDE_ABC', status: 'COMPLETED', service: 'ride' },
    created_at: '2026-11-18T10:00:00Z',
    updated_at: '2026-11-18T10:05:00Z',
    ...overrides,
  };
}

function rideShape(overrides: Record<string, unknown> = {}) {
  return {
    id: 900,
    ride_number: 'RIDE_ABC',
    status: 'COMPLETED',
    payment_status: 'PAID',
    payment_method: 'wallet',
    estimated_fare: '140.00',
    final_fare: '150.00',
    total_amount: '150.00',
    distance_km: 6.2,
    duration_min: 18,
    fare_breakdown: { base: '40.00' },
    driver_earning: '120.00',
    admin_commission: '30.00',
    created_at: '2026-11-18T09:00:00Z',
    completed_at: '2026-11-18T09:30:00Z',
    user: { id: 5, name: 'Asha Rao', phone: '9000000001' },
    driver: { id: 3, name: 'Ravi Kumar', phone: '9000000002', vehicle_number: 'OD01AB1234' },
    vehicle_type: 'Auto',
    pickup: { address: 'Station Square', latitude: 21.5, longitude: 86.9 },
    drop: { address: 'Airport Road', latitude: 21.4, longitude: 86.8 },
    ...overrides,
  };
}

function rideTicketDetail(overrides: Record<string, unknown> = {}) {
  return {
    ...rideTicketRow(),
    description: 'Charged 150 for a 100 ride',
    reference_type: 'ride',
    reference_id: 900,
    messages: [
      { id: 1, message: 'I was overcharged', is_from_customer: true, is_internal: false, user: { name: 'Asha Rao' }, created_at: '2026-11-18T10:00:00Z' },
      { id: 2, message: 'Looking into it', is_from_customer: false, is_internal: false, user: { name: 'Ops' }, created_at: '2026-11-18T10:02:00Z' },
      { id: 3, message: 'Thanks, waiting', is_from_customer: true, is_internal: false, user: { name: 'Asha Rao' }, created_at: '2026-11-18T10:04:00Z' },
    ],
    attachments: [],
    order: null,
    ride: { ...rideShape(), sos_incidents: [{ id: 4, status: 'resolved', ride_status: 'IN_PROGRESS', message: 'Driver rash', created_at: '2026-11-18T09:10:00Z', resolved_at: null }] },
    refund_summary: {
      original_paid_amount: 150,
      previously_refunded_amount: 0,
      remaining_refundable_amount: 150,
      suggested_refund_amount: 150,
      allowed_destinations: ['wallet'],
      can_approve_refund: true,
      approval_block_reason: null,
    },
    financial_review: { transaction_summary: { total_amount: 150, payment_method: 'wallet' }, note: 'Server-calculated.' },
    ...overrides,
  };
}

describe('Admin support tickets', () => {
  beforeEach(() => signInAs());

  it('paginates and filters the ticket list and shows the linked ride', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': { ...page([rideTicketRow()]), last_page: 3, total: 41 },
    });
    renderApp('/support-tickets');

    expect(await screen.findByText('TKT-71')).toBeInTheDocument();
    expect(screen.getByText('RIDE_ABC')).toBeInTheDocument();
    expect(screen.getByText(/41 records/)).toBeInTheDocument();

    await userEvent.selectOptions(screen.getByLabelText('Filter by linked record'), 'ride');
    await waitFor(() =>
      expect(api.calls.some((c) => c.path === '/admin/support-tickets' && c.query.reference_type === 'ride' && c.query.page === '1')).toBe(true),
    );

    const buttons = screen.getAllByRole('button');
    const next = buttons[buttons.length - 1];
    await userEvent.click(next);
    await waitFor(() => expect(api.calls.some((c) => c.path === '/admin/support-tickets' && c.query.page === '2')).toBe(true));
  });

  it('shows the full conversation and linked ride with SOS, and resolves the ticket', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([rideTicketRow()]),
      'GET /admin/support-tickets/71': rideTicketDetail(),
      'PUT /admin/support-tickets/71': rideTicketDetail({ status: 'resolved' }),
    });
    renderApp('/support-tickets');

    await userEvent.click(await screen.findByRole('button', { name: 'Review' }));
    const dialog = await screen.findByRole('dialog');

    const thread = await within(dialog).findByRole('region', { name: 'Conversation' });
    const items = within(thread).getAllByRole('listitem').map((li) => li.textContent);
    expect(items[0]).toContain('I was overcharged');
    expect(items[1]).toContain('Looking into it');
    expect(items[2]).toContain('Thanks, waiting');

    const linked = within(dialog).getByRole('region', { name: 'Linked ride' });
    expect(within(linked).getByRole('link', { name: 'RIDE_ABC' })).toHaveAttribute('href', '/rides?search=RIDE_ABC');
    expect(within(linked).getByText(/Driver rash/)).toBeInTheDocument();

    await userEvent.click(within(dialog).getByRole('button', { name: 'Resolve' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'PUT', path: '/admin/support-tickets/71', body: { status: 'resolved' } })),
    );
  });

  it('offers reopen on a closed ticket', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([rideTicketRow({ status: 'closed' })]),
      'GET /admin/support-tickets/71': rideTicketDetail({ status: 'closed' }),
      'PUT /admin/support-tickets/71': rideTicketDetail({ status: 'open' }),
    });
    renderApp('/support-tickets');

    await userEvent.click(await screen.findByRole('button', { name: 'Review' }));
    const dialog = await screen.findByRole('dialog');
    const controls = await within(dialog).findByRole('region', { name: 'Status controls' });
    expect(within(controls).queryByRole('button', { name: 'Resolve' })).toBeNull();
    await userEvent.click(within(controls).getByRole('button', { name: 'Reopen' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'PUT', path: '/admin/support-tickets/71', body: { status: 'open' } })),
    );
  });

  it('approves a ride ticket refund to the wallet', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([rideTicketRow()]),
      'GET /admin/support-tickets/71': rideTicketDetail(),
      'POST /admin/support-tickets/71/refund': { id: 1, status: 'COMPLETED' },
    });
    renderApp('/support-tickets');

    await userEvent.click(await screen.findByRole('button', { name: 'Review' }));
    const dialog = await screen.findByRole('dialog');
    const amount = await within(dialog).findByLabelText('Refund amount');
    await userEvent.clear(amount);
    await userEvent.type(amount, '50');
    await userEvent.type(within(dialog).getByLabelText('Refund reason'), 'Overcharged');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Approve refund' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'POST', path: '/admin/support-tickets/71/refund', body: { amount: 50, reason: 'Overcharged', destination: 'wallet' } }),
      ),
    );
  });

  it('shows why a ride ticket cannot be refunded', async () => {
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([rideTicketRow()]),
      'GET /admin/support-tickets/71': rideTicketDetail({
        refund_summary: {
          original_paid_amount: 0,
          previously_refunded_amount: 0,
          remaining_refundable_amount: 0,
          suggested_refund_amount: 0,
          allowed_destinations: ['wallet'],
          can_approve_refund: false,
          approval_block_reason: 'This ride has no settled payment to refund.',
        },
      }),
    });
    renderApp('/support-tickets');

    await userEvent.click(await screen.findByRole('button', { name: 'Review' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('This ride has no settled payment to refund.')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Approve refund' })).toBeNull();
  });
});

describe('Admin ride detail', () => {
  beforeEach(() => signInAs());

  it('lists SOS incidents and tickets for the ride and refunds a completed ride', async () => {
    const detail = {
      ...rideShape(),
      cancel_reason: null,
      cancelled_by_type: null,
      cancelled_at: null,
      otp_verified: true,
      cash_collected: false,
      status_history: [],
      payments: [],
      refunds: [],
      refund_summary: {
        original_paid_amount: 150,
        previously_refunded_amount: 0,
        remaining_refundable_amount: 150,
        allowed_destinations: ['wallet'],
        can_approve_refund: true,
        approval_block_reason: null,
      },
      sos_incidents: [{ id: 4, status: 'open', ride_status: 'IN_PROGRESS', message: 'Help me', created_at: '2026-11-18T09:10:00Z', resolved_at: null }],
      support_tickets: [
        { id: 71, ticket_number: 'TKT-71', subject: 'Overcharged', status: 'open', priority: 'high', ticket_type: 'ride', raised_by: { id: 5, name: 'Asha Rao', user_type: 'customer' }, created_at: '2026-11-18T10:00:00Z' },
      ],
    };
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/rides': page([rideShape()]),
      'GET /admin/rides/900': detail,
      'POST /admin/rides/900/refund': { refund: { id: 9, refund_number: 'REF_1', amount: '40.00', status: 'COMPLETED', destination: 'wallet' }, ride: detail },
    });
    renderApp('/rides');

    await userEvent.click(await screen.findByRole('button', { name: /Details/ }));
    expect(await screen.findByText('Help me')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'TKT-71' })).toHaveAttribute('href', '/support-tickets?ticket=71');

    await userEvent.click(screen.getByRole('button', { name: /Refund ride/ }));
    const amount = await screen.findByLabelText('Amount');
    await userEvent.clear(amount);
    await userEvent.type(amount, '40');
    await userEvent.type(screen.getByLabelText('Reason'), 'Longer route');
    await userEvent.click(screen.getByRole('button', { name: 'Issue refund' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'POST', path: '/admin/rides/900/refund', body: { amount: 40, reason: 'Longer route', destination: 'wallet' } }),
      ),
    );
    const refundCall = api.fetch.mock.calls.find(([url, init]) => String(url).includes('/admin/rides/900/refund') && init?.method === 'POST');
    const headers = new Headers(refundCall?.[1]?.headers as HeadersInit);
    expect(headers.get('Idempotency-Key')).toMatch(/^ride-refund-/);
  });
});
