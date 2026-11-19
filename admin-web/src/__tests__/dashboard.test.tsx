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
    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/admin/dashboard', query: { days: '7' } }));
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
