import { Alert } from 'react-native';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import OrderDetailScreen from '../app/order/[id]';
import { useAuthStore } from '@/store/authStore';
import { mockApi, respond } from './support/mockApi';
import { setParams } from './support/router';
import { renderScreen } from './support/render';
import { penaltiesResponse, vendorOrder, vendorUser } from './support/fixtures';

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

  it('requires a reason before rejecting and sends its code', async () => {
    const api = mockApi({
      'GET /vendor/orders/701': vendorOrder('PLACED'),
      'GET /vendor/penalties': penaltiesResponse(),
      'PUT /vendor/orders/701/status': vendorOrder('CANCELLED'),
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Reject' }));
    expect(screen.getByRole('button', { name: 'Reject order' })).toBeDisabled();

    fireEvent.press(screen.getByRole('radio', { name: 'Out of stock' }));
    // The warning carries the amount from the admin's rules (fixed ₹50).
    await waitFor(() => expect(screen.getByTestId('penalty-warning')).toHaveTextContent(/penalty of ₹50 may be charged/));
    fireEvent.press(screen.getByRole('button', { name: 'Reject order' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          method: 'PUT',
          path: '/vendor/orders/701/status',
          body: { status: 'cancelled', reason: 'Out of stock', reason_code: 'out_of_stock' },
        }),
      ),
    );
  });

  it('warns with the capped percentage for store closed', async () => {
    mockApi({
      'GET /vendor/orders/701': vendorOrder('ACCEPTED', { subtotal: '2500.00', total_amount: '2600.00' }),
      'GET /vendor/penalties': penaltiesResponse(),
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Cancel order' }));
    fireEvent.press(screen.getByRole('radio', { name: 'Store closed / too busy' }));

    // 10% of ₹2500 is ₹250, capped at the rule's max of ₹200.
    await waitFor(() => expect(screen.getByTestId('penalty-warning')).toHaveTextContent(/penalty of ₹200 may be charged/));
  });

  it('needs text for Other and adds details to the customer reason', async () => {
    const api = mockApi({
      'GET /vendor/orders/701': vendorOrder('PLACED'),
      'GET /vendor/penalties': penaltiesResponse(),
      'PUT /vendor/orders/701/status': vendorOrder('CANCELLED'),
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Reject' }));
    fireEvent.press(screen.getByRole('radio', { name: 'Other' }));
    await waitFor(() => expect(screen.getByTestId('penalty-warning')).toHaveTextContent(/admin decides the amount/));
    expect(screen.getByRole('button', { name: 'Reject order' })).toBeDisabled();

    fireEvent.changeText(screen.getByLabelText('Reason for the customer'), 'Gas cylinder ran out');
    fireEvent.press(screen.getByRole('button', { name: 'Reject order' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ body: { status: 'cancelled', reason: 'Gas cylinder ran out', reason_code: 'other' } }),
      ),
    );
  });

  it('still lets the vendor reject when the penalty rules cannot be loaded', async () => {
    const api = mockApi({
      'GET /vendor/orders/701': vendorOrder('PLACED'),
      'GET /vendor/penalties': respond(500, { success: false, message: 'Server error' }),
      'PUT /vendor/orders/701/status': vendorOrder('CANCELLED'),
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Reject' }));
    fireEvent.press(screen.getByRole('radio', { name: 'Store closed / too busy' }));
    fireEvent.changeText(screen.getByLabelText('Details for the customer (optional)'), 'Kitchen closed early');
    await waitFor(() => expect(screen.getByTestId('penalty-warning')).toHaveTextContent(/A penalty may be charged to the store/));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Reject order' })).toBeEnabled());
    fireEvent.press(screen.getByRole('button', { name: 'Reject order' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          body: { status: 'cancelled', reason: 'Store closed / too busy: Kitchen closed early', reason_code: 'store_closed' },
        }),
      ),
    );
  });

  it('dark-store staff get a generic warning and never read the penalty amounts', async () => {
    useAuthStore.setState({ user: { ...vendorUser, is_vendor_staff: true } as never });
    const api = mockApi({ 'GET /vendor/orders/701': vendorOrder('PLACED') });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Reject' }));
    fireEvent.press(screen.getByRole('radio', { name: 'Out of stock' }));

    expect(screen.getByTestId('penalty-warning')).toHaveTextContent(/A penalty may be charged to the store/);
    expect(screen.getByRole('button', { name: 'Reject order' })).toBeEnabled();
    expect(api.calls.some((c) => c.path === '/vendor/penalties')).toBe(false);
  });

  it('dark-store owners are never charged, so no penalty amount is quoted', async () => {
    useAuthStore.setState({ user: { ...vendorUser, vendor: { ...vendorUser.vendor, is_dark_store: true } } as never });
    const api = mockApi({ 'GET /vendor/orders/701': vendorOrder('PLACED'), 'GET /vendor/penalties': penaltiesResponse() });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Reject' }));
    fireEvent.press(screen.getByRole('radio', { name: 'Out of stock' }));

    expect(screen.getByTestId('penalty-warning')).toHaveTextContent('No penalty applies for this reason.');
    expect(screen.getByRole('button', { name: 'Reject order' })).toBeEnabled();
    expect(api.calls.some((c) => c.path === '/vendor/penalties')).toBe(false);
  });
});
