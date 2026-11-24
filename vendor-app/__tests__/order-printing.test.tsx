import { Linking } from 'react-native';
import { act, fireEvent, screen, waitFor } from '@testing-library/react-native';
import { Audio } from 'expo-av';
import OrderDetailScreen from '../app/order/[id]';
import DashboardScreen from '../app/(tabs)/index';
import { NewOrderBanner } from '@/components/NewOrderBanner';
import { useAuthStore } from '@/store/authStore';
import { useAlertStore } from '@/store/alertStore';
import { usePrintStore } from '@/store/printStore';
import { mockApi } from './support/mockApi';
import { setParams } from './support/router';
import { renderScreen } from './support/render';
import { dashboard, vendorOrder, vendorUser } from './support/fixtures';

const BILL_URL = 'https://api.example.com/api/v1/vendor-bills/701?signature=abc';

describe('Vendor order bills', () => {
  beforeEach(() => {
    useAuthStore.setState({ user: vendorUser as never, isAuthenticated: true, initialized: true, bootError: null });
    usePrintStore.setState({ thermalWidth: 80, includeKot: true, loaded: true });
    setParams({ id: '701' });
  });

  it('opens a signed A4 bill in the browser', async () => {
    const openURL = jest.spyOn(Linking, 'openURL').mockResolvedValue(true);
    const api = mockApi({
      'GET /vendor/orders/701': vendorOrder('ACCEPTED'),
      'POST /vendor/orders/701/bill/link': { url: BILL_URL, expires_at: '2026-11-24T10:10:00Z' },
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('button', { name: 'Print bill' }));

    await waitFor(() => expect(openURL).toHaveBeenCalledWith(BILL_URL));
    expect(api.calls).toContainEqual(
      expect.objectContaining({ method: 'POST', path: '/vendor/orders/701/bill/link', body: { layout: 'a4', autoprint: true } }),
    );
    openURL.mockRestore();
  });

  it('prints the thermal bill on the chosen paper width', async () => {
    const openURL = jest.spyOn(Linking, 'openURL').mockResolvedValue(true);
    const api = mockApi({
      'GET /vendor/orders/701': vendorOrder('ACCEPTED'),
      'POST /vendor/orders/701/bill/link': { url: BILL_URL, expires_at: '2026-11-24T10:10:00Z' },
    });
    renderScreen(<OrderDetailScreen />);

    fireEvent.press(await screen.findByRole('tab', { name: '58mm paper' }));
    fireEvent.press(await screen.findByRole('button', { name: 'Print thermal bill (58mm)' }));

    await waitFor(() => expect(openURL).toHaveBeenCalledWith(BILL_URL));
    expect(api.calls).toContainEqual(
      expect.objectContaining({
        path: '/vendor/orders/701/bill/link',
        body: { layout: 'thermal', paper: 58, kot: true, autoprint: true },
      }),
    );
    openURL.mockRestore();
  });

  it('explains the ring and print options on the dashboard', async () => {
    mockApi({ 'GET /vendor/dashboard': dashboard, 'GET /notifications/unread-count': { count: 0 } });
    useAlertStore.setState({ ringMinutes: 5 });
    renderScreen(<DashboardScreen />);

    expect(await screen.findByText('New-order ring and bill printing')).toBeOnTheScreen();
    expect(screen.getByText(/rings on loop for up to 5 minutes/)).toBeOnTheScreen();
  });
});

describe('New-order ring', () => {
  beforeEach(() => {
    jest.useFakeTimers();
    useAlertStore.setState({ alerts: [], ringing: false, ringMinutes: 5 });
  });

  afterEach(() => {
    act(() => useAlertStore.getState().dismiss());
    jest.useRealTimers();
  });

  it('rings for the ring window, then goes quiet but keeps the banner', async () => {
    renderScreen(<NewOrderBanner />);
    act(() => useAlertStore.getState().push({ orderId: 9, orderNumber: 'VK-9' }));

    expect(useAlertStore.getState().ringing).toBe(true);
    expect(screen.getByLabelText('Stop ring')).toBeOnTheScreen();

    act(() => jest.advanceTimersByTime(5 * 60_000 - 1000));
    expect(useAlertStore.getState().ringing).toBe(true);

    act(() => jest.advanceTimersByTime(1000));
    expect(useAlertStore.getState().ringing).toBe(false);
    expect(screen.getByText('Still waiting · tap to view')).toBeOnTheScreen();
    expect(useAlertStore.getState().alerts).toHaveLength(1);
  });

  it('follows the admin ring length and stops on "Stop ring"', async () => {
    renderScreen(<NewOrderBanner />);
    act(() => useAlertStore.getState().setRingMinutes(2));
    act(() => useAlertStore.getState().push({ orderId: 10 }));

    fireEvent.press(screen.getByLabelText('Stop ring'));
    expect(useAlertStore.getState().ringing).toBe(false);
    expect(screen.getByLabelText('Dismiss alerts')).toBeOnTheScreen();

    // A later order rings again, for the admin's 2 minutes.
    act(() => useAlertStore.getState().push({ orderId: 11 }));
    expect(useAlertStore.getState().ringing).toBe(true);
    act(() => jest.advanceTimersByTime(2 * 60_000));
    expect(useAlertStore.getState().ringing).toBe(false);
    expect(Audio.Sound.createAsync).toHaveBeenCalled();
  });

  it('stops ringing once the order is accepted', () => {
    act(() => useAlertStore.getState().push({ orderId: 12 }));
    act(() => useAlertStore.getState().dismiss(12));
    expect(useAlertStore.getState().ringing).toBe(false);
    expect(useAlertStore.getState().alerts).toHaveLength(0);
  });
});
