import React from 'react';
import * as Notifications from 'expo-notifications';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, renderHook, screen, waitFor } from '@testing-library/react-native';
import { usePenaltyNotificationTaps } from '@/hooks/usePenaltyNotificationTaps';
import PenaltiesScreen from '../app/penalties';
import NotificationsScreen from '../app/notifications';
import EarningsScreen from '../app/(tabs)/earnings';
import { useAuthStore } from '@/store/authStore';
import {
  cancellationPayload,
  describeRule,
  estimatePenalty,
  isPenaltyNotification,
  normalisePenalties,
  penaltyWarning,
  ruleFor,
} from '@/lib/penalties';
import { mockApi } from './support/mockApi';
import { router } from './support/router';
import { renderScreen } from './support/render';
import { penaltiesResponse, penaltyRules, vendorUser } from './support/fixtures';

const ownerLogin = () =>
  useAuthStore.setState({ user: vendorUser as never, isAuthenticated: true, initialized: true, bootError: null });
const staffLogin = () =>
  useAuthStore.setState({ user: { ...vendorUser, is_vendor_staff: true } as never, isAuthenticated: true, initialized: true, bootError: null });

describe('Penalties screen', () => {
  beforeEach(ownerLogin);

  it('shows the monthly summary, the policy and each penalty with its status', async () => {
    mockApi({ 'GET /vendor/penalties': penaltiesResponse() });
    renderScreen(<PenaltiesScreen />);

    expect(await screen.findByText('Penalty policy')).toBeOnTheScreen();
    expect(screen.getByText('1 penalty charged this month')).toBeOnTheScreen();
    expect(screen.getByText('Out of stock (1)')).toBeOnTheScreen();
    expect(screen.getByText('Waived (1)')).toBeOnTheScreen();
    // Policy generated from the admin's rules.
    expect(screen.getByText('• Out of stock: ₹50 per order.')).toBeOnTheScreen();
    expect(screen.getByText('• Store closed / too busy: 10% of the order value (min ₹50, max ₹200).')).toBeOnTheScreen();
    expect(screen.getByText('• Other issue: amount decided by the admin for each case.')).toBeOnTheScreen();
    // History rows.
    expect(screen.getByText('Applied')).toBeOnTheScreen();
    expect(screen.getByText('Waived')).toBeOnTheScreen();
    expect(screen.getByText(/Order #VK-701/)).toBeOnTheScreen();
    expect(screen.getByText('Waived: Power cut in the area')).toBeOnTheScreen();
  });

  it('prefers the server policy text when it is sent', async () => {
    mockApi({ 'GET /vendor/penalties': penaltiesResponse({ policy: 'Line one.\nLine two.' }) });
    renderScreen(<PenaltiesScreen />);

    expect(await screen.findByText('• Line one.')).toBeOnTheScreen();
    expect(screen.getByText('• Line two.')).toBeOnTheScreen();
  });

  it('hides money from dark-store staff without calling the API', async () => {
    staffLogin();
    const api = mockApi({ 'GET /vendor/penalties': penaltiesResponse() });
    renderScreen(<PenaltiesScreen />);

    expect(await screen.findByText('Penalties are visible to the store owner only.')).toBeOnTheScreen();
    expect(api.calls).toHaveLength(0);
  });
});

describe('Penalty notifications', () => {
  beforeEach(ownerLogin);

  const inbox = (rows: unknown[]) => ({ data: rows, current_page: 1, last_page: 1, per_page: 20, total: rows.length });

  it('opens the penalties list, not the order, for a penalty notification', async () => {
    mockApi({
      'GET /notifications': inbox([
        {
          id: 5,
          title: 'Penalty charged: ₹50',
          body: 'Order VK-701 was rejected as out of stock.',
          type: 'vendor',
          data: { event: 'vendor.penalty_applied', order_id: 701, penalty_id: 91 },
          is_read: true,
          created_at: '2026-11-18T10:06:00Z',
        },
      ]),
    });
    renderScreen(<NotificationsScreen />);

    fireEvent.press(await screen.findByText('Penalty charged: ₹50'));
    expect(router.push).toHaveBeenCalledWith('/penalties');
    expect(router.push).not.toHaveBeenCalledWith('/order/701');
  });

  it('still opens the order for an ordinary order notification', async () => {
    mockApi({
      'GET /notifications': inbox([
        {
          id: 6,
          title: 'Order cancelled',
          body: 'Customer cancelled VK-701',
          type: 'order',
          data: { event: 'vendor.order_cancelled', order_id: 701 },
          is_read: true,
          created_at: '2026-11-18T10:06:00Z',
        },
      ]),
    });
    renderScreen(<NotificationsScreen />);

    fireEvent.press(await screen.findByText('Order cancelled'));
    expect(router.push).toHaveBeenCalledWith('/order/701');
  });

  it('does not route staff to the owner-only penalties list', async () => {
    staffLogin();
    mockApi({
      'GET /notifications': inbox([
        { id: 7, title: 'Penalty waived', body: '₹50 credited back', reference_type: 'vendor_penalty', reference_id: 91, is_read: true, created_at: '2026-11-18T10:06:00Z' },
      ]),
    });
    renderScreen(<NotificationsScreen />);

    fireEvent.press(await screen.findByText('Penalty waived'));
    expect(router.push).not.toHaveBeenCalled();
  });
});

describe('Penalty push taps', () => {
  const tap = (data: Record<string, unknown>) => ({ notification: { request: { content: { data } } } });

  it('opens the penalties list when a penalty push is tapped', () => {
    const listen = Notifications.addNotificationResponseReceivedListener as jest.Mock;
    listen.mockClear();
    const client = new QueryClient();
    const wrapper = ({ children }: { children: React.ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
    const { unmount } = renderHook(() => usePenaltyNotificationTaps(true), { wrapper });

    const handler = listen.mock.calls[0][0];
    handler(tap({ event: 'vendor.order_new', order_id: 3 }));
    expect(router.push).not.toHaveBeenCalled();
    handler(tap({ event: 'vendor.penalty_waived', penalty_id: 91 }));
    expect(router.push).toHaveBeenCalledWith('/penalties');
    unmount();
    client.clear();
  });

  it('opens the penalties list once when a penalty push launched the app', async () => {
    const last = Notifications.getLastNotificationResponseAsync as jest.Mock;
    const response = { notification: { request: { identifier: 'cold-1', content: { data: { event: 'vendor.penalty_applied', order_id: 701 } } } } };
    last.mockResolvedValue(response);
    const client = new QueryClient();
    const wrapper = ({ children }: { children: React.ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
    const first = renderHook(() => usePenaltyNotificationTaps(true), { wrapper });
    await waitFor(() => expect(router.push).toHaveBeenCalledWith('/penalties'));
    first.unmount();

    // Remounting the tabs must not replay the same launch tap.
    (router.push as jest.Mock).mockClear();
    const second = renderHook(() => usePenaltyNotificationTaps(true), { wrapper });
    await Promise.resolve();
    await Promise.resolve();
    expect(router.push).not.toHaveBeenCalled();
    second.unmount();
    last.mockResolvedValue(null);
    client.clear();
  });

  it('does not listen for staff', () => {
    const listen = Notifications.addNotificationResponseReceivedListener as jest.Mock;
    listen.mockClear();
    const client = new QueryClient();
    const wrapper = ({ children }: { children: React.ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
    const { unmount } = renderHook(() => usePenaltyNotificationTaps(false), { wrapper });
    expect(listen).not.toHaveBeenCalled();
    unmount();
    client.clear();
  });
});

describe('Earnings penalties section', () => {
  beforeEach(ownerLogin);

  it('shows this month\'s penalties and links to the list', async () => {
    mockApi({
      'GET /vendor/earnings': { wallet: { balance: '1000.00' }, due_settlement: 0, total_settled: 0, pending_payouts: 0 },
      'GET /vendor/earnings/orders': { data: [], current_page: 1, last_page: 1, per_page: 20, total: 0 },
      'GET /vendor/penalties': penaltiesResponse(),
    });
    renderScreen(<EarningsScreen />);

    expect(await screen.findByText('Penalties this month')).toBeOnTheScreen();
    expect(screen.getByText('1 · ₹50.00 deducted from settlements')).toBeOnTheScreen();
    fireEvent.press(screen.getByRole('button', { name: 'View penalties' }));
    expect(router.push).toHaveBeenCalledWith('/penalties');
  });
});

describe('penalty helpers', () => {
  it('builds the cancel body with a code and keeps the customer text', () => {
    expect(cancellationPayload(null, 'x')).toBeNull();
    expect(cancellationPayload('out_of_stock', '')).toEqual({ reason: 'Out of stock', reason_code: 'out_of_stock' });
    expect(cancellationPayload('store_closed', ' busy ')).toEqual({ reason: 'Store closed / too busy: busy', reason_code: 'store_closed' });
    expect(cancellationPayload('other', 'ab')).toBeNull();
    expect(cancellationPayload('other', 'abc')).toEqual({ reason: 'abc', reason_code: 'other' });
  });

  it('applies min, max, disabled rules and per-type rules', () => {
    const closed = ruleFor(penaltyRules, 'store_closed', 'food');
    expect(estimatePenalty(closed, 100)).toBe(50); // 10 → min 50
    expect(estimatePenalty(closed, 1200)).toBe(120);
    expect(estimatePenalty(closed, 9000)).toBe(200); // capped
    expect(estimatePenalty(ruleFor(penaltyRules, 'other'), 500)).toBeNull();
    expect(estimatePenalty({ reason: 'out_of_stock', is_enabled: false, amount: 50 }, 500)).toBeNull();
    expect(estimatePenalty({ reason: 'out_of_stock', is_enabled: 0, amount: 50 }, 500)).toBeNull();

    const typed = [
      { reason: 'out_of_stock', amount: 30, charge_type: 'fixed', applies_to: 'grocery' },
      { reason: 'out_of_stock', amount: 50, charge_type: 'fixed', applies_to: 'all' },
    ];
    expect(estimatePenalty(ruleFor(typed, 'out_of_stock', 'grocery'), 0)).toBe(30);
    expect(estimatePenalty(ruleFor(typed, 'out_of_stock', 'food'), 0)).toBe(50);
    expect(ruleFor([{ reason: 'out_of_stock', amount: 30, applies_to: 'grocery' }], 'out_of_stock', 'food')).toBeUndefined();
  });

  it('describes rules and warns accordingly', () => {
    expect(describeRule({ reason: 'out_of_stock', amount: 50, charge_type: 'fixed', free_per_month: 2 })).toBe(
      'Out of stock: ₹50 per order. First 2 each month are free.',
    );
    expect(describeRule({ reason: 'store_closed', is_enabled: false })).toBe('Store closed / too busy: no penalty.');
    expect(penaltyWarning('out_of_stock', { order_type: 'food', subtotal: '100' }, [])).toBe('No penalty applies for this reason.');
    expect(penaltyWarning('out_of_stock', { order_type: 'food' }, undefined)).toMatch(/may be charged to the store/);
  });

  it('normalises list, paginator-with-meta and keyed-rule shapes', () => {
    const flat = normalisePenalties([{ id: 1, reason: 'other', amount: 10, status: 'applied', created_at: '2026-11-01' }], {
      rules: { out_of_stock: { amount: 50, charge_type: 'fixed' } },
      pagination: { current_page: 1, last_page: 3, total: 41 },
    });
    expect(flat.penalties).toHaveLength(1);
    expect(flat.last_page).toBe(3);
    expect(flat.rules[0].reason).toBe('out_of_stock');
    expect(flat.policy).toEqual(['Out of stock: ₹50 per order.']);
    expect(flat.summary).toBeNull();

    const nested = normalisePenalties(penaltiesResponse());
    expect(nested.penalties.map((p) => p.id)).toEqual([91, 92]);
    expect(nested.summary?.total_amount).toBe(50);

    const keyedSummary = normalisePenalties({ penalties: [], summary: { total: '75.5', count: 2, by_reason: { store_closed: { count: 2, amount: '75.5' } } } });
    expect(keyedSummary.summary?.by_reason).toEqual([{ reason: 'store_closed', count: 2, amount: 75.5 }]);
    expect(normalisePenalties(null).penalties).toEqual([]);
  });

  it('reads the vendor PenaltyController response (data + meta.pagination)', () => {
    const page = normalisePenalties(
      {
        penalties: [
          { id: 5, order_id: 9, order_number: 'VK-9', reason: 'store_closed', reason_label: 'Store closed', amount: '0.00', is_grace: true, status: 'applied', source: 'auto', created_at: '2026-11-18T10:00:00+05:30' },
        ],
        summary: {
          month: '2026-11',
          count: 1,
          total_count: 1,
          total_amount: 0,
          waived_count: 0,
          waived_amount: 0,
          by_reason: [
            { reason: 'out_of_stock', label: 'Out of stock', count: 0, amount: 0, waived_count: 0, waived_amount: 0 },
            { reason: 'store_closed', label: 'Store closed', count: 1, amount: 0, waived_count: 0, waived_amount: 0 },
            { reason: 'other', label: 'Other issue', count: 0, amount: 0, waived_count: 0, waived_amount: 0 },
          ],
        },
        rules: [{ reason: 'out_of_stock', is_enabled: true, charge_type: 'fixed', amount: '50.00', min_amount: null, max_amount: null, free_per_month: 0, applies_to: 'all', text: 'Out of stock: ₹50 per order. Deducted from your next settlement.' }],
        policy: ['Out of stock: ₹50 per order. Deducted from your next settlement.'],
      },
      { pagination: { current_page: 1, last_page: 2, per_page: 20, total: 21 } },
    );
    expect(page.penalties).toHaveLength(1);
    expect(page.last_page).toBe(2);
    expect(page.total).toBe(21);
    expect(page.policy).toEqual(['Out of stock: ₹50 per order. Deducted from your next settlement.']);
    expect(page.summary?.count).toBe(1);
    // Zero rows for reasons that did not happen are dropped; a free (₹0) one is kept.
    expect(page.summary?.by_reason).toEqual([{ reason: 'store_closed', count: 1, amount: 0 }]);
  });

  it('recognises penalty notifications by event, type or reference', () => {
    expect(isPenaltyNotification({ data: { event: 'vendor.penalty_applied' } })).toBe(true);
    expect(isPenaltyNotification({ type: 'penalty' })).toBe(true);
    expect(isPenaltyNotification({ reference_type: 'vendor_penalty' })).toBe(true);
    expect(isPenaltyNotification({ data: { event: 'vendor.order_cancelled', order_id: 1 } })).toBe(false);
  });
});
