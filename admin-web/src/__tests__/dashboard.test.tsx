import { describe, expect, it, beforeEach } from 'vitest';
import { screen } from '@testing-library/react';
import { mockApi, respond } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { dashboard, liveSnapshot, page } from '@/test/fixtures';

describe('Admin dashboard', () => {
  beforeEach(() => signInAs());

  it('renders platform counters, pending issues and top vendors from the API', async () => {
    const api = mockApi({
      'GET /admin/dashboard': dashboard,
      'GET /admin/dashboard/live': liveSnapshot,
      'GET /admin/orders': page([]),
    });
    renderApp('/');

    expect(await screen.findByRole('heading', { name: 'Dashboard' })).toBeInTheDocument();
    const todayOrders = screen.getByText("Today's Orders").parentElement!;
    expect(todayOrders).toHaveTextContent('342');
    expect(await screen.findByText('No active orders right now.')).toBeInTheDocument();
    expect(screen.getByText('Open support tickets')).toBeInTheDocument();
    expect(screen.getAllByText('Spice Route Kitchen').length).toBeGreaterThan(0);
    expect(screen.getByRole('link', { name: 'View all orders' })).toHaveAttribute('href', '/orders');
    // Ride fares are reported next to food & grocery order value.
    expect(screen.getByText("Today's Ride Fares").parentElement!).toHaveTextContent('₹31.5k');
    expect(screen.getByText('Total Gross Value').parentElement!).toHaveTextContent('₹1.1Cr');
    expect(document.body).toHaveTextContent(/210 rides · ₹31,500(\.00)? fares/);
    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/admin/dashboard', query: { days: '7' } }));
  });

  it('shows the server ETA on the live order and ride boards', async () => {
    mockApi({
      'GET /admin/dashboard': dashboard,
      'GET /admin/dashboard/live': {
        ...liveSnapshot,
        orders: [
          {
            id: 7, order_number: 'ORD_LIVE1', order_type: 'food', status: 'OUT_FOR_DELIVERY', total_amount: 230,
            created_at: null, updated_at: null, user: { id: 1, name: 'Asha' }, vendor: { id: 2, business_name: 'Spice Villa' },
            live_eta: { minutes: 6, distance_km: 2.4, stage: 'to_customer', source: 'google', arrives_at: null },
          },
          {
            id: 8, order_number: 'ORD_WAIT1', order_type: 'food', status: 'PREPARING', total_amount: 120,
            created_at: null, updated_at: null, user: null, vendor: null,
            live_eta: { minutes: null, distance_km: null, stage: null, source: null, arrives_at: null },
          },
        ],
        rides: [
          {
            id: 9, ride_number: 'RIDE_LIVE1', status: 'driver_arrived', estimated_fare: 150, pickup_address: 'A',
            destination_address: 'B', vehicle_type: 'Auto', created_at: null, updated_at: null, user: null, driver: null,
            live_eta: { minutes: 0, distance_km: null, stage: 'to_pickup', source: 'arrived', arrives_at: null },
          },
        ],
      },
      'GET /admin/orders': page([]),
    });
    renderApp('/');

    expect(await screen.findByText(/ETA 6 min to customer/)).toBeInTheDocument();
    expect(screen.getByText(/2\.4 km/)).toBeInTheDocument();
    expect(screen.getByText(/ETA Arrived/)).toBeInTheDocument();
    // A waiting order has no ETA, so no chip is rendered for it.
    expect(screen.getAllByText(/^ETA /)).toHaveLength(2);
  });

  it('shows a retryable error when the dashboard API fails', async () => {
    mockApi({
      'GET /admin/dashboard': respond(500, { success: false, message: 'Server error' }),
      'GET /admin/dashboard/live': liveSnapshot,
      'GET /admin/orders': page([]),
    });
    renderApp('/');

    expect(await screen.findByText('Failed to load dashboard')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /retry/i })).toBeInTheDocument();
  });
});
