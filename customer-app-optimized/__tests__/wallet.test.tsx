import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import WalletScreen from '../app/wallet';
import { useToastStore } from '@/shared/stores/toastStore';
import { mockApi, respond } from './support/mockApi';
import { renderScreen } from './support/render';

const wallet = {
  id: 1,
  user_id: 7,
  wallet_type: 'customer',
  balance: '1250.00',
  pending_balance: '0.00',
  total_credited: '2000.00',
  total_debited: '750.00',
  currency: 'INR',
  status: 'active',
};

function tx(id: number, overrides: Record<string, unknown> = {}) {
  return {
    id,
    transaction_id: `TXN-${id}`,
    wallet_id: 1,
    type: 'REFUND',
    amount: '120.00',
    balance_before: '1130.00',
    balance_after: '1250.00',
    currency: 'INR',
    direction: 'credit',
    status: 'completed',
    reference_type: 'order',
    reference_id: 4401,
    description: `Refund for order ${id}`,
    created_at: '2026-11-01T10:00:00Z',
    ...overrides,
  };
}

function txPage(data: unknown[], current = 1, last = 1, total = data.length) {
  return { current_page: current, last_page: last, per_page: 20, total, data };
}

const toasts = () => useToastStore.getState().toasts;

describe('Customer wallet', () => {
  it('shows the balance and the first page of transactions', async () => {
    const api = mockApi({
      'GET /app-config': { payments: { online_available: true } },
      'GET /wallet': wallet,
      'GET /wallet/transactions': txPage([tx(1), tx(2, { direction: 'debit', type: 'PURCHASE', description: 'Order VK-9' })]),
    });
    renderScreen(<WalletScreen />);

    expect(await screen.findByText('₹1,250')).toBeOnTheScreen();
    expect(await screen.findByText('Refund for order 1')).toBeOnTheScreen();
    expect(screen.getByText('Order VK-9')).toBeOnTheScreen();
    expect(screen.getByText('-₹120')).toBeOnTheScreen();
    expect(screen.getByText('+₹120')).toBeOnTheScreen();
    const list = api.calls.find((c) => c.path === '/wallet/transactions');
    expect(list?.query).toEqual(expect.objectContaining({ page: '1', per_page: '20' }));
  });

  it('pages through transactions with Load more', async () => {
    const api = mockApi({
      'GET /app-config': {},
      'GET /wallet': wallet,
      'GET /wallet/transactions': ({ query }: { query: URLSearchParams }) =>
        query.get('page') === '2' ? txPage([tx(3)], 2, 2, 3) : txPage([tx(1), tx(2)], 1, 2, 3),
    });
    renderScreen(<WalletScreen />);

    fireEvent.press(await screen.findByText('Load more (2 of 3)'));

    expect(await screen.findByText('Refund for order 3')).toBeOnTheScreen();
    expect(screen.queryByText(/Load more/)).toBeNull();
    expect(api.calls.filter((c) => c.path === '/wallet/transactions').map((c) => c.query.page)).toEqual(['1', '2']);
  });

  it('opens transaction details when a row is tapped', async () => {
    mockApi({ 'GET /app-config': {}, 'GET /wallet': wallet, 'GET /wallet/transactions': txPage([tx(1)]) });
    renderScreen(<WalletScreen />);

    fireEvent.press(await screen.findByText('Refund for order 1'));

    expect(await screen.findByText('Transaction details')).toBeOnTheScreen();
    expect(screen.getByText('TXN-1')).toBeOnTheScreen();
    expect(screen.getByText('Balance after')).toBeOnTheScreen();
  });

  it('shows the empty state when there are no transactions', async () => {
    mockApi({ 'GET /app-config': {}, 'GET /wallet': wallet, 'GET /wallet/transactions': txPage([]) });
    renderScreen(<WalletScreen />);

    expect(await screen.findByText('No transactions yet')).toBeOnTheScreen();
  });

  it('offers a retry when the wallet fails to load', async () => {
    let fail = true;
    const api = mockApi({
      'GET /app-config': {},
      'GET /wallet': () => (fail ? respond(500, { success: false, message: 'Server error' }) : wallet),
      'GET /wallet/transactions': txPage([]),
    });
    renderScreen(<WalletScreen />);

    const retry = await screen.findByText('Retry');
    expect(screen.getByText("Couldn't load wallet")).toBeOnTheScreen();
    fail = false;
    fireEvent.press(retry);

    expect(await screen.findByText('₹1,250')).toBeOnTheScreen();
    expect(api.calls.filter((c) => c.path === '/wallet')).toHaveLength(2);
  });

  it('tops up through the mock gateway and verifies the payment', async () => {
    const api = mockApi({
      'GET /app-config': { payments: { online_available: true } },
      'GET /wallet': wallet,
      'GET /wallet/transactions': txPage([]),
      'POST /wallet/topup': { topup_id: 'tu_1', razorpay_order_id: 'order_mock_1', key_id: null, amount: 1000, currency: 'INR', mock: true },
      'POST /wallet/topup/verify': { balance: '2250.00' },
    });
    renderScreen(<WalletScreen />);

    await screen.findByText('₹1,250');
    fireEvent.press(screen.getAllByText('Add money')[0]);
    fireEvent.press(await screen.findByText('₹1,000'));
    fireEvent.press(screen.getByText('Add ₹1,000 to wallet'));

    await waitFor(() => expect(toasts()).toContainEqual(expect.objectContaining({ message: '₹1,000 added to wallet' })));
    const topup = api.calls.find((c) => c.method === 'POST' && c.path === '/wallet/topup');
    expect(topup?.body).toEqual({ amount: 1000, idempotency_key: expect.stringMatching(/^wallet-topup:/) });
    const verify = api.calls.find((c) => c.path === '/wallet/topup/verify');
    expect(verify?.body).toEqual(
      expect.objectContaining({ topup_id: 'tu_1', razorpay_order_id: 'order_mock_1', razorpay_signature: 'mock' }),
    );
  });

  it('blocks top-ups outside the allowed range', async () => {
    const api = mockApi({
      'GET /app-config': { payments: { online_available: true } },
      'GET /wallet': wallet,
      'GET /wallet/transactions': txPage([]),
    });
    renderScreen(<WalletScreen />);

    await screen.findByText('₹1,250');
    fireEvent.press(screen.getAllByText('Add money')[0]);
    fireEvent.changeText(await screen.findByLabelText('Top-up amount'), '5');

    expect(screen.getByText('Enter an amount between ₹10 and ₹50,000')).toBeOnTheScreen();
    fireEvent.press(screen.getByText('Add ₹5 to wallet'));
    expect(api.calls.some((c) => c.path === '/wallet/topup')).toBe(false);
  });

  it('surfaces a server refusal of the top-up', async () => {
    mockApi({
      'GET /app-config': { payments: { online_available: true } },
      'GET /wallet': wallet,
      'GET /wallet/transactions': txPage([]),
      'POST /wallet/topup': respond(422, { success: false, message: 'Wallet is frozen' }),
    });
    renderScreen(<WalletScreen />);

    await screen.findByText('₹1,250');
    fireEvent.press(screen.getAllByText('Add money')[0]);
    fireEvent.press(await screen.findByText('Add ₹500 to wallet'));

    await waitFor(() => expect(toasts()).toContainEqual(expect.objectContaining({ type: 'error', message: 'Wallet is frozen' })));
  });

  it('explains instead of opening checkout when online payments are off', async () => {
    const api = mockApi({
      'GET /app-config': { payments: { online_available: false } },
      'GET /wallet': wallet,
      'GET /wallet/transactions': txPage([]),
    });
    renderScreen(<WalletScreen />);

    expect(await screen.findByText('Adding money online is not available yet.')).toBeOnTheScreen();
    fireEvent.press(screen.getAllByText('Add money')[0]);

    expect(toasts()).toContainEqual(expect.objectContaining({ type: 'error', message: expect.stringContaining('Online payment is not configured') }));
    expect(screen.queryByText('Add ₹500 to wallet')).toBeNull();
    expect(api.calls.some((c) => c.path === '/wallet/topup')).toBe(false);
  });
});
