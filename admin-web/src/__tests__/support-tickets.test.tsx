import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { page } from '@/test/fixtures';
import type { AdminUser } from '@/typings/models';

/** Food-order tickets; ride tickets are covered in support-rides.test.tsx. */
function ticketRow(overrides: Record<string, unknown> = {}) {
  return {
    id: 81,
    ticket_number: 'TKT-81',
    subject: 'Missing item in my order',
    status: 'open',
    priority: 'medium',
    ticket_type: 'order',
    meta: { module: 'food' },
    user: { id: 7, name: 'Asha Rao' },
    messages_count: 1,
    reference: { type: 'order', id: 4401, number: 'VK-4401', status: 'DELIVERED', service: 'food' },
    created_at: '2026-11-18T10:00:00Z',
    updated_at: '2026-11-18T10:05:00Z',
    ...overrides,
  };
}

function ticketDetail(overrides: Record<string, unknown> = {}) {
  return {
    ...ticketRow(),
    description: 'The raita was missing',
    reference_type: 'order',
    reference_id: 4401,
    meta: { module: 'food', internal_notes: [{ note: 'Called the restaurant', added_at: '2026-11-18T10:03:00Z' }] },
    messages: [
      { id: 1, message: 'The raita was missing', is_from_customer: true, is_internal: false, user: { name: 'Asha Rao' }, created_at: '2026-11-18T10:00:00Z' },
      { id: 2, message: 'Staff-only: restaurant confirmed', is_from_customer: false, is_internal: true, user: { name: 'Ops' }, created_at: '2026-11-18T10:01:00Z' },
    ],
    attachments: [],
    order: {
      id: 4401,
      order_number: 'VK-4401',
      status: 'DELIVERED',
      restaurant: { name: 'Spice Route Kitchen' },
      subtotal: '480.00',
      delivery_fee: '25.00',
      discount_amount: '0.00',
      total_amount: '533.50',
      payment_method: 'wallet',
      payment_status: 'paid',
      created_at: '2026-11-18T09:00:00Z',
      items: [{ id: 1, product_name: 'Raita', quantity: 1, line_total: '40.00' }],
    },
    ride: null,
    refund_summary: {
      original_paid_amount: 533.5,
      previously_refunded_amount: 0,
      remaining_refundable_amount: 533.5,
      suggested_refund_amount: 40,
      allowed_destinations: ['wallet', 'original_payment'],
      can_approve_refund: true,
      approval_block_reason: null,
    },
    financial_review: { transaction_summary: { total_amount: 533.5, payment_method: 'wallet' }, note: 'Server-calculated.' },
    ...overrides,
  };
}

const ticketPuts = (calls: ApiCall[]) => calls.filter((c) => c.method === 'PUT' && c.path === '/admin/support-tickets/81');

async function openTicket() {
  await userEvent.click(await screen.findByRole('button', { name: 'Review' }));
  const dialog = await screen.findByRole('dialog');
  await within(dialog).findByRole('region', { name: 'Conversation' });
  return dialog;
}

describe('Admin support tickets (order tickets)', () => {
  beforeEach(() => signInAs());

  it('shows the order ticket with the linked order and hides internal messages from the thread', async () => {
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([ticketRow()]),
      'GET /admin/support-tickets/81': ticketDetail(),
    });
    renderApp('/support-tickets');

    expect(await screen.findByText('TKT-81')).toBeInTheDocument();
    expect(screen.getByText(/Asha Rao · Missing item in my order/)).toBeInTheDocument();

    const dialog = await openTicket();
    const thread = within(dialog).getByRole('region', { name: 'Conversation' });
    expect(within(thread).getAllByRole('listitem')).toHaveLength(1);
    expect(within(thread).queryByText('Staff-only: restaurant confirmed')).toBeNull();

    const linked = within(dialog).getByRole('region', { name: 'Linked order' });
    expect(within(linked).getByText('VK-4401 · DELIVERED')).toBeInTheDocument();
    expect(within(linked).getByText('Spice Route Kitchen')).toBeInTheDocument();
    expect(within(dialog).getByText('Called the restaurant')).toBeInTheDocument();
  });

  it('sends a reply and an internal note through the update endpoint', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([ticketRow()]),
      'GET /admin/support-tickets/81': ticketDetail(),
      'PUT /admin/support-tickets/81': ticketDetail(),
    });
    renderApp('/support-tickets');
    const dialog = await openTicket();

    const send = within(dialog).getByRole('button', { name: 'Send reply' });
    expect(send).toBeDisabled();
    await userEvent.type(within(dialog).getByLabelText('Reply to the customer'), '  We have refunded the raita.  ');
    await userEvent.click(send);
    await waitFor(() => expect(ticketPuts(api.calls).map((c) => c.body)).toContainEqual({ reply: 'We have refunded the raita.' }));
    expect(within(dialog).getByLabelText('Reply to the customer')).toHaveValue('');

    await userEvent.type(within(dialog).getByLabelText('Internal note'), 'Restaurant to be warned');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add internal note' }));
    await waitFor(() => expect(ticketPuts(api.calls).map((c) => c.body)).toContainEqual({ internal_note: 'Restaurant to be warned' }));
    expect(await screen.findAllByText('Support ticket updated')).not.toHaveLength(0);
  });

  it('offers only the allowed transitions and closes a resolved ticket', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([ticketRow({ status: 'resolved' })]),
      'GET /admin/support-tickets/81': ticketDetail({ status: 'resolved' }),
      'PUT /admin/support-tickets/81': ticketDetail({ status: 'closed' }),
    });
    renderApp('/support-tickets');
    const dialog = await openTicket();

    const controls = within(dialog).getByRole('region', { name: 'Status controls' });
    expect(within(controls).getAllByRole('button').map((b) => b.textContent)).toEqual(['Close', 'Reopen']);
    await userEvent.click(within(controls).getByRole('button', { name: 'Close' }));

    await waitFor(() => expect(ticketPuts(api.calls).map((c) => c.body)).toEqual([{ status: 'closed' }]));
  });

  it('reports a refused status change', async () => {
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([ticketRow()]),
      'GET /admin/support-tickets/81': ticketDetail(),
      'PUT /admin/support-tickets/81': respond(422, { success: false, message: 'Cannot move a closed ticket to in progress.' }),
    });
    renderApp('/support-tickets');
    const dialog = await openTicket();

    await userEvent.click(within(within(dialog).getByRole('region', { name: 'Status controls' })).getByRole('button', { name: 'Start working' }));

    expect(await screen.findByText('Cannot move a closed ticket to in progress.')).toBeInTheDocument();
  });

  it('blocks a refund above the refundable amount or without a reason', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([ticketRow()]),
      'GET /admin/support-tickets/81': ticketDetail(),
      'POST /admin/support-tickets/81/refund': ticketDetail({ meta: { module: 'food', refund_id: 12, refund_amount: 40, refund_destination: 'wallet' } }),
    });
    renderApp('/support-tickets');
    const dialog = await openTicket();
    const review = within(dialog).getByRole('region', { name: 'Refund review' });

    const amount = within(review).getByLabelText('Refund amount');
    await waitFor(() => expect(amount).toHaveValue(40));
    const approve = within(review).getByRole('button', { name: 'Approve refund' });
    expect(approve).toBeDisabled();

    await userEvent.type(within(review).getByLabelText('Refund reason'), 'Item missing');
    expect(approve).toBeEnabled();

    await userEvent.clear(amount);
    await userEvent.type(amount, '600');
    expect(approve).toBeDisabled();

    await userEvent.clear(amount);
    await userEvent.type(amount, '40');
    await userEvent.selectOptions(within(review).getByLabelText('Refund destination'), 'original_payment');
    await userEvent.click(approve);

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          method: 'POST',
          path: '/admin/support-tickets/81/refund',
          body: { amount: 40, reason: 'Item missing', destination: 'original_payment' },
        }),
      ),
    );
    expect(await screen.findByText('Refund processed')).toBeInTheDocument();
  });

  it('searches and filters the list server-side', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/support-tickets': page([ticketRow()]) });
    renderApp('/support-tickets');
    await screen.findByText('TKT-81');

    await userEvent.type(screen.getByPlaceholderText('Ticket, customer, order or ride number'), 'VK-4401{Enter}');
    await userEvent.selectOptions(screen.getByLabelText('Filter by status'), 'All active');
    await userEvent.selectOptions(screen.getByLabelText('Filter by priority'), 'urgent');

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          path: '/admin/support-tickets',
          query: expect.objectContaining({
            search: 'VK-4401',
            status: 'open,in_progress,pending,waiting_for_customer,waiting_for_vendor,waiting_for_driver',
            priority: 'urgent',
            page: '1',
          }),
        }),
      ),
    );
  });

  it('shows the empty state and an error with retry', async () => {
    let fail = true;
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': () => (fail ? respond(500, { success: false, message: 'boom' }) : page([])),
    });
    renderApp('/support-tickets');

    const retry = await screen.findByRole('button', { name: /retry/i });
    fail = false;
    await userEvent.click(retry);
    expect(await screen.findByText('No support tickets found.')).toBeInTheDocument();
  });

  it('is read-only for an admin without support.update or support.refund', async () => {
    signInAs({ ...superAdmin, is_super_admin: false, roles: [{ id: 4, name: 'Viewer', slug: 'viewer' }], permissions: ['support.view'] } as unknown as AdminUser);
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/support-tickets': page([ticketRow()]),
      'GET /admin/support-tickets/81': ticketDetail(),
    });
    renderApp('/support-tickets');
    const dialog = await openTicket();

    expect(within(dialog).queryByRole('region', { name: 'Status controls' })).toBeNull();
    expect(within(dialog).queryByLabelText('Reply to the customer')).toBeNull();
    expect(within(dialog).queryByLabelText('Internal note')).toBeNull();
    expect(within(dialog).getByText('You do not have permission to approve refunds.')).toBeInTheDocument();
    expect(api.calls.some((c) => c.method !== 'GET')).toBe(false);
  });
});
