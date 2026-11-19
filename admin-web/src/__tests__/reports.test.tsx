import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { page } from '@/test/fixtures';
import type { AdminUser } from '@/typings/models';

function metrics(overrides: Record<string, number> = {}) {
  return {
    orders: 0,
    completed: 0,
    cancelled: 0,
    gmv: 0,
    commission: 0,
    refunds: 0,
    delivery_fees: 0,
    ride_fares: 0,
    partner_earnings: 0,
    driver_earnings: 0,
    ...overrides,
  };
}

function report(overrides: Record<string, unknown> = {}) {
  return {
    filters: { from: '2026-10-21', to: '2026-11-19', service: null, vendor_id: null, zone_id: null },
    totals: metrics({ orders: 1240, completed: 1180, cancelled: 60, gmv: 482500, commission: 61200, refunds: 3400, delivery_fees: 18200, ride_fares: 95000, partner_earnings: 21500, driver_earnings: 76000 }),
    by_service: [
      { key: 'food', label: 'Food', service: 'food', ...metrics({ orders: 700, completed: 670, cancelled: 30, gmv: 280000, commission: 42000 }) },
      { key: 'ride', label: 'Ride', service: 'ride', ...metrics({ orders: 540, completed: 510, cancelled: 30, gmv: 202500, commission: 19200, ride_fares: 95000 }) },
    ],
    by_vendor: [
      { key: 'v3', label: 'Spice Route Kitchen', vendor_id: 3, vendor_type: 'restaurant', ...metrics({ orders: 410, completed: 400, cancelled: 10, gmv: 168000, commission: 25200 }) },
    ],
    vendor_count: 14,
    by_zone: [{ key: 'z1', label: 'Balasore Central', zone_id: 1, ...metrics({ orders: 1240, gmv: 482500 }) }],
    series: [
      { key: '2026-11-18', label: '18 Nov', date: '2026-11-18', ...metrics({ orders: 40, gmv: 16000, commission: 2000 }), gmv_by_service: { food: 9000, grocery: 0, ride: 7000 } },
      { key: '2026-11-19', label: '19 Nov', date: '2026-11-19', ...metrics({ orders: 45, gmv: 17500, commission: 2200 }), gmv_by_service: { food: 10000, grocery: 500, ride: 7000 } },
    ],
    ...overrides,
  };
}

const options = {
  vendors: [
    { id: 3, name: 'Spice Route Kitchen', vendor_type: 'restaurant' },
    { id: 5, name: 'FreshMart Saket', vendor_type: 'grocery' },
  ],
  zones: [{ id: 1, name: 'Balasore Central' }],
};

const reportCalls = (calls: ApiCall[]) => calls.filter((c) => c.method === 'GET' && c.path === '/admin/reports');
const lastReport = (calls: ApiCall[]) => reportCalls(calls).at(-1)!;

describe('Admin reports', () => {
  beforeEach(() => signInAs());
  afterEach(() => vi.restoreAllMocks());

  it('loads the last 30 days with totals, service, zone and vendor breakdowns', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/reports': report(), 'GET /admin/reports/options': options });
    renderApp('/reports');

    expect(await screen.findByRole('heading', { name: 'Reports' })).toBeInTheDocument();
    expect(await screen.findByText('1,180 completed · 60 cancelled')).toBeInTheDocument();
    expect(screen.getAllByText('1,240').length).toBeGreaterThan(0);
    expect(screen.getByText('₹4.8L')).toBeInTheDocument();
    expect(screen.getByRole('img', { name: 'Daily GMV stacked by service' })).toBeInTheDocument();
    expect(screen.getByText('Top 1 of 14 vendors by GMV. Download "By vendor" for the full list.')).toBeInTheDocument();
    expect(screen.getAllByText('Balasore Central').length).toBeGreaterThan(0);

    const vendorRow = screen.getAllByText('Spice Route Kitchen').map((el) => el.closest('tr')).find(Boolean)!;
    expect(within(vendorRow).getByText('₹1,68,000')).toBeInTheDocument();

    const first = lastReport(api.calls).query;
    expect(first).toEqual(expect.objectContaining({ vendor_limit: '25' }));
    const days = (new Date(`${first.to}T00:00:00`).getTime() - new Date(`${first.from}T00:00:00`).getTime()) / 86_400_000;
    expect(days).toBe(29);
  });

  it('refetches with the service, vendor and zone filters', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/reports': report(), 'GET /admin/reports/options': options });
    renderApp('/reports');
    await screen.findByText('1,180 completed · 60 cancelled');

    await userEvent.selectOptions(screen.getByLabelText('Service'), 'food');
    await waitFor(() => expect(lastReport(api.calls).query.service).toBe('food'));

    await userEvent.selectOptions(await screen.findByLabelText(/Vendor/), '3');
    await waitFor(() => expect(lastReport(api.calls).query.vendor_id).toBe('3'));
    expect(screen.getByText('Rides have no vendor and are excluded.')).toBeInTheDocument();

    await userEvent.selectOptions(screen.getByLabelText('Zone'), '1');
    await waitFor(() => expect(lastReport(api.calls).query).toEqual(expect.objectContaining({ service: 'food', vendor_id: '3', zone_id: '1' })));
  });

  it('applies a date preset', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/reports': report(), 'GET /admin/reports/options': options });
    renderApp('/reports');
    await screen.findByText('1,180 completed · 60 cancelled');

    await userEvent.click(screen.getByRole('button', { name: 'Today' }));

    await waitFor(() => {
      const q = lastReport(api.calls).query;
      expect(q.from).toBe(q.to);
    });
  });

  it('refuses a start date after the end date without calling the API', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/reports': report(), 'GET /admin/reports/options': options });
    renderApp('/reports');
    await screen.findByText('1,180 completed · 60 cancelled');
    const before = reportCalls(api.calls).length;

    const from = screen.getByLabelText('From') as HTMLInputElement;
    await userEvent.clear(from);
    await userEvent.type(from, '2099-01-01');

    expect(await screen.findByText('Start date must be on or before the end date.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Download CSV/ })).toBeDisabled();
    expect(reportCalls(api.calls).filter((c) => c.query.from === '2099-01-01')).toHaveLength(0);
    expect(reportCalls(api.calls).length).toBeGreaterThanOrEqual(before);
  });

  it('shows the API error with a retry', async () => {
    let fail = true;
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/reports': () => (fail ? respond(500, { success: false, message: 'Report service unavailable' }) : report()),
      'GET /admin/reports/options': options,
    });
    renderApp('/reports');

    expect(await screen.findByText('Report service unavailable')).toBeInTheDocument();
    fail = false;
    await userEvent.click(screen.getByRole('button', { name: /retry/i }));
    expect(await screen.findByText('1,180 completed · 60 cancelled')).toBeInTheDocument();
  });

  it('shows empty breakdowns for a range with no activity', async () => {
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/reports': report({ totals: metrics(), by_service: [], by_vendor: [], vendor_count: 0, by_zone: [], series: [] }),
      'GET /admin/reports/options': options,
    });
    renderApp('/reports');

    expect(await screen.findByText('0 vendors with orders in this range')).toBeInTheDocument();
    expect(screen.getAllByText('No activity in this range.').length).toBeGreaterThanOrEqual(3);
  });

  it('downloads the chosen CSV export', async () => {
    const createObjectURL = vi.fn(() => 'blob:report');
    const revokeObjectURL = vi.fn();
    Object.assign(URL, { createObjectURL, revokeObjectURL });
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/reports': report(),
      'GET /admin/reports/options': options,
      'GET /admin/reports/export': 'date,orders\n2026-11-19,45\n',
    });
    renderApp('/reports');
    await screen.findByText('1,180 completed · 60 cancelled');

    await userEvent.selectOptions(screen.getByLabelText('Export type'), 'vendor');
    await userEvent.click(screen.getByRole('button', { name: /Download CSV/ }));

    expect(await screen.findByText('Report downloaded')).toBeInTheDocument();
    const exportCall = api.calls.find((c) => c.path === '/admin/reports/export')!;
    expect(exportCall.query).toEqual(expect.objectContaining({ type: 'vendor', from: expect.any(String), to: expect.any(String) }));
    expect(createObjectURL).toHaveBeenCalled();
    expect(click).toHaveBeenCalled();
  });

  it('reports a failed export', async () => {
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/reports': report(),
      'GET /admin/reports/options': options,
      'GET /admin/reports/export': respond(403, { success: false, message: 'You cannot export reports.' }),
    });
    renderApp('/reports');
    await screen.findByText('1,180 completed · 60 cancelled');

    await userEvent.click(screen.getByRole('button', { name: /Download CSV/ }));

    expect(await screen.findByText('You cannot export reports.')).toBeInTheDocument();
  });

  it('hides the export for admins who can only view reports', async () => {
    signInAs({ ...superAdmin, is_super_admin: false, roles: [{ id: 3, name: 'Analyst', slug: 'analyst' }], permissions: ['reports.view'] } as unknown as AdminUser);
    mockApi({ 'GET /admin/orders': page([]), 'GET /admin/reports': report(), 'GET /admin/reports/options': options });
    renderApp('/reports');

    expect(await screen.findByText('1,180 completed · 60 cancelled')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Download CSV/ })).toBeNull();
    expect(screen.queryByLabelText('Export type')).toBeNull();
  });
});
