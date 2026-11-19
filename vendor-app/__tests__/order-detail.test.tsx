import { Alert } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import OrderDetailScreen from '../app/order/[id]';
import { useAuthStore } from '@/store/authStore';
import { mockApi, respond } from './support/mockApi';
import { setParams } from './support/router';
import { renderScreen } from './support/render';
import { vendorOrder, vendorUser } from './support/fixtures';

describe('Vendor order detail', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: vendorUser as never, isAuthenticated: true, initialized: true, bootError: null });
    setParams({ id: '701' });
  });

  it('renders a new order with its items, totals and actions', async () => {
    mockApi({ 'GET /vendor/orders/701': vendorOrder('PLACED') });
    renderScreen(<OrderDetailScreen />);

    expect(await screen.findByText('#VK-701')).toBeOnTheScreen();
    expect(screen.getByText('Customer note: Less spicy please')).toBeOnTheScreen();
    expect(screen.getByText('₹529.00')).toBeOnTheScreen();
    expect(screen.getByRole('button', { name: 'Accept order' })).toBeEnabled();
    expect(screen.getByRole('button', { name: 'Reject' })).toBeOnTheScreen();
  });

  it('accepts the order and reloads it', async () => {
    let status = 'PLACED';
    const api = mockApi({
      'GET /vendor/orders/701': () => vendorOrder(status),
      'PUT /vendor/orders/701/status': ({ body }) => {
        status = 'ACCEPTED';
        return vendorOrder(status, { requested: body });
      },
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Accept order' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'PUT', path: '/vendor/orders/701/status', body: { status: 'accepted' } })),
    );
    expect(await screen.findByRole('button', { name: 'Start preparing' })).toBeOnTheScreen();
    expect(screen.queryByRole('button', { name: 'Accept order' })).toBeNull();
  });

  it('alerts and reloads when the order already moved on (409)', async () => {
    const alert = jest.spyOn(Alert, 'alert').mockImplementation(() => undefined);
    let cancelled = false;
    mockApi({
      'GET /vendor/orders/701': () => vendorOrder(cancelled ? 'CANCELLED' : 'PLACED', cancelled ? { cancel_reason: 'Customer cancelled' } : {}),
      'PUT /vendor/orders/701/status': () => {
        cancelled = true;
        return respond(409, { success: false, message: 'This order was cancelled by the customer.' });
      },
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Accept order' }));

    await waitFor(() => expect(alert).toHaveBeenCalledWith('Could not update order', 'This order was cancelled by the customer.'));
    expect(await screen.findByText('Cancelled: Customer cancelled')).toBeOnTheScreen();
    expect(screen.queryByRole('button', { name: 'Accept order' })).toBeNull();
    alert.mockRestore();
  });

  it('requires a reason before rejecting', async () => {
    const api = mockApi({ 'GET /vendor/orders/701': vendorOrder('PLACED'), 'PUT /vendor/orders/701/status': vendorOrder('CANCELLED') });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Reject' }));
    expect(screen.getByRole('button', { name: 'Reject order' })).toBeDisabled();

    fireEvent.press(screen.getByText('Item(s) out of stock'));
    fireEvent.press(screen.getByRole('button', { name: 'Reject order' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'PUT', path: '/vendor/orders/701/status', body: { status: 'cancelled', reason: 'Item(s) out of stock' } }),
      ),
    );
  });
});
