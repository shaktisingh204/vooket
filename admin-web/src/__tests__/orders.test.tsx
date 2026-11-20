import { describe, expect, it, beforeEach } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { adminOrder, page } from '@/test/fixtures';

/** The Shell's new-order sound watcher also polls /admin/orders (per_page=40). */
const isPageList = (c: ApiCall) => c.method === 'GET' && c.path === '/admin/orders' && c.query.per_page !== '40';

describe('Admin orders list', () => {
  beforeEach(() => signInAs());

  it('lists orders returned by the API', async () => {
    mockApi({ 'GET /admin/orders': page([adminOrder(), adminOrder({ id: 4402, order_number: 'VK-4402', status: 'DELIVERED', user: { id: 8, name: 'Kabir N' } })]) });
    renderApp('/orders');

    expect(await screen.findByRole('heading', { name: 'Orders' })).toBeInTheDocument();
    const row = (await screen.findByText('VK-4401')).closest('tr')!;
    expect(within(row).getByText('Asha Rao')).toBeInTheDocument();
    expect(within(row).getByText('Spice Route Kitchen')).toBeInTheDocument();
    expect(within(row).getByRole('button', { name: 'Cancel' })).toBeInTheDocument();
    const delivered = screen.getByText('VK-4402').closest('tr')!;
    expect(within(delivered).queryByRole('button', { name: 'Cancel' })).toBeNull();
  });

  it('searches server-side on Enter', async () => {
    const api = mockApi({ 'GET /admin/orders': page([adminOrder()]) });
    renderApp('/orders');
    await screen.findByText('VK-4401');

    await userEvent.type(screen.getByPlaceholderText('Search order number, customer or delivery partner…'), 'VK-4401{Enter}');

    await waitFor(() => expect(api.calls.filter(isPageList).some((c) => c.query.search === 'VK-4401')).toBe(true));
  });

  it('advances an order status through the API', async () => {
    const api = mockApi({
      'GET /admin/orders': page([adminOrder()]),
      'PUT /admin/orders/4401/status': adminOrder({ status: 'PREPARING' }),
    });
    renderApp('/orders');
    const row = (await screen.findByText('VK-4401')).closest('tr')!;

    await userEvent.selectOptions(within(row).getByRole('combobox'), 'preparing');

    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'PUT', path: '/admin/orders/4401/status', body: { status: 'preparing' } })),
    );
    expect(await screen.findByText('Order status updated')).toBeInTheDocument();
  });

  it('rolls back and reports a rejected status change', async () => {
    mockApi({
      'GET /admin/orders': page([adminOrder()]),
      'PUT /admin/orders/4401/status': respond(422, { success: false, message: 'Cannot move a CONFIRMED order to READY.' }),
    });
    renderApp('/orders');
    const row = (await screen.findByText('VK-4401')).closest('tr')!;

    await userEvent.selectOptions(within(row).getByRole('combobox'), 'preparing');

    expect(await screen.findByText('Cannot move a CONFIRMED order to READY.')).toBeInTheDocument();
    expect(within(screen.getByText('VK-4401').closest('tr')!).getByText('confirmed')).toBeInTheDocument();
  });

  it('filters to one customer from ?user_id= and clears the filter', async () => {
    const api = mockApi({ 'GET /admin/orders': page([adminOrder()]) });
    renderApp('/orders?user_id=42&user_name=Asha%20Rao');

    const chip = await screen.findByRole('button', { name: 'Ordered by Asha Rao · Clear' });
    await waitFor(() => expect(api.calls.filter(isPageList).some((c) => c.query.user_id === '42')).toBe(true));

    await userEvent.click(chip);
    await waitFor(() => expect(screen.queryByRole('button', { name: /Ordered by/ })).toBeNull());
    const last = api.calls.filter(isPageList).at(-1)!;
    expect(last.query.user_id).toBeUndefined();
  });

  it('shows the empty state when no orders match', async () => {
    mockApi({ 'GET /admin/orders': page([]) });
    renderApp('/orders');
    expect(await screen.findByText('No orders or rides found.')).toBeInTheDocument();
  });
});
