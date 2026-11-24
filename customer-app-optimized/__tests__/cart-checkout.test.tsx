import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import CartScreen from '../app/cart';
import CheckoutRoute from '../app/checkout';
import { useAuthStore } from '@/features/auth/store/authStore';
import { useToastStore } from '@/shared/stores/toastStore';
import { mockApi } from './support/mockApi';
import { router, setParams } from './support/router';
import { renderScreen } from './support/render';
import { address, foodCart, page, restaurant } from './support/fixtures';

const customer = { id: 7, name: 'Asha Rao', email: 'asha@example.com', phone: '9876543210', user_type: 'customer' };

function cartRoutes(cart: unknown, walletBalance = '2000.00') {
  return {
    'GET /app-config': { payments: { online_available: false } },
    'GET /cart': { cart, items: (cart as { items?: unknown[] } | null)?.items ?? [] },
    'GET /food/restaurants/11': restaurant,
    'GET /food/restaurants/11/menu': [],
    'GET /coupons': page([]),
    'GET /addresses': [address],
    'GET /wallet': { id: 1, balance: walletBalance, currency: 'INR' },
    'POST /orders': { id: 4401, order_number: 'VK-4401', status: 'PLACED', total: '533.50' },
  };
}

describe('Customer cart & checkout', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: customer as never, isAuthenticated: true, initialized: true });
  });

  it('sends the legacy /checkout link to the cart', () => {
    setParams({ type: 'grocery' });
    renderScreen(<CheckoutRoute />);
    expect(screen.getByTestId('redirect')).toHaveTextContent('/cart?type=grocery');
  });

  it('shows the empty state when the API cart has no items', async () => {
    mockApi(cartRoutes(null));
    renderScreen(<CartScreen />);
    expect(await screen.findByText('Your cart is empty')).toBeOnTheScreen();
  });

  it('renders cart lines and places a wallet order', async () => {
    const api = mockApi(cartRoutes(foodCart()));
    renderScreen(<CartScreen />);

    expect(await screen.findByText('Paneer Butter Masala')).toBeOnTheScreen();
    await screen.findByText(/₹2,000/);
    fireEvent.press(screen.getByLabelText('Place Order'));

    await waitFor(() => expect(router.replace).toHaveBeenCalledWith('/order-confirmation/4401'));
    expect(useToastStore.getState().toasts).toContainEqual(expect.objectContaining({ message: 'Order placed successfully!' }));
    const order = api.calls.find((c) => c.method === 'POST' && c.path === '/orders');
    expect(order?.body).toEqual(
      expect.objectContaining({ order_type: 'food', address_id: 12, payment_method: 'wallet', idempotency_key: expect.any(String) }),
    );
  });

  it('refuses a wallet order the balance cannot cover', async () => {
    const api = mockApi(cartRoutes(foodCart(), '10.00'));
    renderScreen(<CartScreen />);

    await screen.findByText(/₹10/);
    fireEvent.press(screen.getByLabelText('Place Order'));

    await waitFor(() =>
      expect(useToastStore.getState().toasts).toContainEqual(
        expect.objectContaining({ type: 'error', message: expect.stringContaining('Not enough wallet balance') }),
      ),
    );
    expect(api.calls.some((c) => c.path === '/orders')).toBe(false);
    expect(router.replace).not.toHaveBeenCalled();
  });

  it('disables cash on delivery after repeated cancellations and explains why', async () => {
    const message = 'Cash on delivery is disabled after 2 cancellations — pay online';
    const api = mockApi({
      ...cartRoutes(foodCart()),
      'GET /profile/payment-permissions': {
        cod_enabled: false,
        online_enabled: true,
        cod_disabled_reason: 'cancellation_limit',
        cod_message: message,
        cancellation_threshold: 2,
      },
    });
    renderScreen(<CartScreen />);

    await screen.findByText('Paneer Butter Masala');
    fireEvent.press(screen.getByLabelText('Choose payment method'));
    expect(await screen.findByText(message)).toBeOnTheScreen();

    fireEvent.press(screen.getByText('Cash on delivery'));
    expect(useToastStore.getState().toasts).toContainEqual(expect.objectContaining({ type: 'error', message }));
    expect(api.calls.some((c) => c.path === '/orders')).toBe(false);
  });

  it('never calls the signed-in cart or orders APIs for a signed-out customer', async () => {
    // The cart API is signed-in only: a guest sees an empty cart and no 401.
    useAuthStore.setState({ user: null, isAuthenticated: false });
    const api = mockApi(cartRoutes(foodCart()));
    renderScreen(<CartScreen />);

    expect(await screen.findByText('Your cart is empty')).toBeOnTheScreen();
    expect(api.calls.some((c) => c.path === '/cart')).toBe(false);
    expect(api.calls.some((c) => c.path === '/orders')).toBe(false);
  });
});
