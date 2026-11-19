import { Alert } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import OrderDetailScreen from '../app/order/[id]';
import { useAuthStore } from '@/store/authStore';
import { mockApi, respond } from './support/mockApi';
import { setParams } from './support/router';
import { renderScreen } from './support/render';
import { vendorOrder, vendorUser } from './support/fixtures';

const groceryUser = {
  ...vendorUser,
  vendor: { ...vendorUser.vendor, business_name: 'FreshMart Saket', vendor_type: 'grocery' },
};

const groceryOrder = (status: string, extra: Record<string, unknown> = {}) =>
  vendorOrder(status, {
    order_type: 'grocery',
    items: [
      { id: 1, product_name: 'Toned Milk 500ml', quantity: 3, unit_price: '30.00', total_price: '90.00', line_total: '90.00' },
      { id: 2, product_name: 'Brown Bread', quantity: 1, unit_price: '45.00', total_price: '45.00', line_total: '45.00' },
    ],
    ...extra,
  });

const button = (name: string) => screen.findByRole('button', { name });

describe('Vendor grocery order: accept, pick, pack', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: groceryUser as never, isAuthenticated: true, initialized: true, bootError: null });
    setParams({ id: '701' });
  });

  it('walks an order from new to packed & ready through the pick/pack endpoints', async () => {
    let status = 'PLACED';
    const api = mockApi({
      'GET /vendor/orders/701': () => groceryOrder(status),
      'PUT /vendor/orders/701/status': ({ body }) => {
        status = body.status === 'accepted' ? 'ACCEPTED' : body.status === 'ready' ? 'READY' : status;
        return groceryOrder(status);
      },
      'POST /vendor/orders/701/picking': () => {
        status = 'PICKING';
        return groceryOrder(status);
      },
      'POST /vendor/orders/701/packing': () => {
        status = 'PACKING';
        return groceryOrder(status);
      },
    });
    renderScreen(<OrderDetailScreen />);

    expect(await screen.findByText('Items to pick')).toBeOnTheScreen();
    expect(screen.getByText(/Toned Milk 500ml/)).toBeOnTheScreen();

    fireEvent.press(await button('Accept order'));
    fireEvent.press(await button('Start picking'));
    fireEvent.press(await button('Start packing'));
    fireEvent.press(await button('Mark packed & ready'));

    await waitFor(() => expect(screen.queryByRole('button', { name: 'Mark packed & ready' })).toBeNull());
    const writes = api.calls.filter((c) => c.method !== 'GET').map((c) => `${c.method} ${c.path} ${JSON.stringify(c.body ?? null)}`);
    expect(writes).toEqual([
      'PUT /vendor/orders/701/status {"status":"accepted"}',
      'POST /vendor/orders/701/picking null',
      'POST /vendor/orders/701/packing null',
      'PUT /vendor/orders/701/status {"status":"ready"}',
    ]);
  });

  it('falls back to the generic status endpoint when picking is not deployed', async () => {
    let status = 'ACCEPTED';
    const api = mockApi({
      'GET /vendor/orders/701': () => groceryOrder(status),
      'PUT /vendor/orders/701/status': ({ body }) => {
        status = body.status === 'preparing' ? 'PICKING' : status;
        return groceryOrder(status);
      },
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await button('Start picking'));

    expect(await button('Start packing')).toBeOnTheScreen();
    expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/vendor/orders/701/picking' }));
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'PUT', path: '/vendor/orders/701/status', body: { status: 'preparing' } }),
    );
  });

  it('follows the server’s vendor_actions for a partner-held order', async () => {
    mockApi({
      'GET /vendor/orders/701': groceryOrder('PARTNER_ASSIGNED', { vendor_actions: ['packing'], picking_at: '2026-11-18T10:05:00Z' }),
    });
    renderScreen(<OrderDetailScreen />);

    expect(await button('Start packing')).toBeOnTheScreen();
    expect(screen.queryByRole('button', { name: 'Start picking' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Accept order' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Cancel order' })).toBeNull();
  });

  it('offers no actions once the order has left the store', async () => {
    mockApi({ 'GET /vendor/orders/701': groceryOrder('OUT_FOR_DELIVERY') });
    renderScreen(<OrderDetailScreen />);

    // Status badge plus the timeline row.
    expect((await screen.findAllByText('Out for delivery')).length).toBeGreaterThan(0);
    expect(screen.queryByRole('button', { name: /Accept|picking|packing|ready|Cancel/i })).toBeNull();
  });

  it('cancels an accepted order with a reason the customer will see', async () => {
    const api = mockApi({
      'GET /vendor/orders/701': groceryOrder('ACCEPTED'),
      'PUT /vendor/orders/701/status': groceryOrder('CANCELLED', { cancel_reason: 'Store too busy' }),
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await button('Cancel order'));
    expect(screen.getByText('Cancel order #VK-701')).toBeOnTheScreen();
    const confirm = screen.getAllByRole('button', { name: 'Cancel order' }).at(-1)!;
    expect(confirm).toBeDisabled();

    fireEvent.press(screen.getByRole('radio', { name: 'Store closed / too busy' }));
    fireEvent.changeText(screen.getByLabelText('Details for the customer (optional)'), 'Rush hour');
    await waitFor(() => expect(screen.getAllByRole('button', { name: 'Cancel order' }).at(-1)!).toBeEnabled());
    fireEvent.press(screen.getAllByRole('button', { name: 'Cancel order' }).at(-1)!);

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          method: 'PUT',
          path: '/vendor/orders/701/status',
          body: { status: 'cancelled', reason: 'Store closed / too busy: Rush hour', reason_code: 'store_closed' },
        }),
      ),
    );
  });

  it('alerts when packing is refused because the order moved on', async () => {
    const alert = jest.spyOn(Alert, 'alert').mockImplementation(() => undefined);
    mockApi({
      'GET /vendor/orders/701': groceryOrder('PICKING'),
      'POST /vendor/orders/701/packing': respond(409, { success: false, message: 'Order was cancelled by the customer.' }),
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await button('Start packing'));

    await waitFor(() => expect(alert).toHaveBeenCalledWith('Could not update order', 'Order was cancelled by the customer.'));
    alert.mockRestore();
  });
});

describe('Vendor restaurant order: accept and prepare', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: vendorUser as never, isAuthenticated: true, initialized: true, bootError: null });
    setParams({ id: '701' });
  });

  it('moves an accepted order to preparing and then ready', async () => {
    let status = 'ACCEPTED';
    const api = mockApi({
      'GET /vendor/orders/701': () => vendorOrder(status),
      'PUT /vendor/orders/701/status': ({ body }) => {
        status = String(body.status).toUpperCase();
        return vendorOrder(status);
      },
    });
    renderScreen(<OrderDetailScreen />);

    expect(await screen.findByText('Items')).toBeOnTheScreen();
    fireEvent.press(await button('Start preparing'));
    fireEvent.press(await button('Mark ready'));

    await waitFor(() => expect(screen.queryByRole('button', { name: 'Mark ready' })).toBeNull());
    expect(api.calls.filter((c) => c.method === 'PUT').map((c) => c.body)).toEqual([{ status: 'preparing' }, { status: 'ready' }]);
  });
});
