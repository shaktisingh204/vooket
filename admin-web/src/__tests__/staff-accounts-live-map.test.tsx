import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import type { ApiCall } from '@/test/mockApi';
import type { AdminUser } from '@/typings/models';
import { liveMapMarkers } from '@/pages/live-map';

const restricted = (permissions: string[]) =>
  ({ ...superAdmin, id: 7, is_super_admin: false, roles: [{ id: 2, name: 'Support', slug: 'support_admin' }], permissions }) as unknown as AdminUser;

const listed = (data: unknown[], meta: Record<string, unknown> = {}) =>
  respond(200, { success: true, message: 'OK', data, meta: { pagination: { current_page: 1, last_page: 1, per_page: 50, total: data.length }, ...meta } });

const staffRow = {
  id: 7,
  staff_code: 'VKT-STF-0007',
  employee_code: 'VKT-STF-0007',
  name: 'Asha Rao',
  email: 'asha@vooket.test',
  phone: '9876543210',
  is_active: true,
  roles: [{ id: 2, name: 'Support', slug: 'support_admin' }],
  department: null,
  designation: 'Refund desk',
  responsibilities: [],
  last_active_at: null,
  is_online: false,
  current_section: null,
  current_section_label: null,
  current_path: null,
  today: { actions: 0, tasks_completed: 0, active_seconds: 0 },
  open_tasks: 0,
  overdue_tasks: 0,
};

const options = {
  staff: [],
  departments: [],
  roles: [{ id: 2, name: 'Support', slug: 'support_admin' }],
  statuses: [],
  priorities: [],
};

const staffList = listed([staffRow], { summary: { total_staff: 1, online: 0, open_tasks: 0, overdue_tasks: 0, completed_today: 0 } });

describe('Staff accounts', () => {
  beforeEach(() => signInAs());

  it('lists Staff ID, designation, mobile and role', async () => {
    mockApi({ 'GET /admin/staff': staffList, 'GET /admin/staff-departments': [] });
    renderApp('/staff');

    const row = (await screen.findByRole('link', { name: 'Asha Rao' })).closest('tr')!;
    expect(row).toHaveTextContent('VKT-STF-0007');
    expect(row).toHaveTextContent('Refund desk');
    expect(row).toHaveTextContent('9876543210');
    expect(row).toHaveTextContent('Support');
  });

  it('lets a super admin create a staff account', async () => {
    const api = mockApi({
      'GET /admin/staff': staffList,
      'GET /admin/staff-departments': [],
      'GET /admin/staff/options': options,
      'POST /admin/staff/accounts': ({ body }: ApiCall) => ({ ...staffRow, id: 9, staff_code: 'VKT-STF-0008', ...(body as object) }),
    });
    const user = userEvent.setup();
    renderApp('/staff');

    await user.click(await screen.findByRole('button', { name: /Add staff/ }));
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText(/^Name/), 'Ravi Kumar');
    await user.type(within(dialog).getByLabelText(/Designation/), 'Dispatcher');
    await user.type(within(dialog).getByLabelText(/Mobile number/), '9123456780');
    await user.type(within(dialog).getByLabelText(/^Email/), 'ravi@vooket.test');
    await user.type(within(dialog).getByLabelText(/^Password/), 'secret-pass');
    await waitFor(() => expect(within(dialog).getByRole('option', { name: 'Support' })).toBeInTheDocument());
    await user.selectOptions(within(dialog).getByLabelText(/^Role/), '2');
    await user.click(within(dialog).getByRole('button', { name: 'Create staff account' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          method: 'POST',
          path: '/admin/staff/accounts',
          body: expect.objectContaining({ name: 'Ravi Kumar', designation: 'Dispatcher', phone: '9123456780', email: 'ravi@vooket.test', role_id: 2, employee_code: null }),
        }),
      ),
    );
  });

  it('hides account creation from admins who are not super admins', async () => {
    signInAs(restricted(['staff.view', 'staff.update']));
    mockApi({ 'GET /admin/staff': staffList, 'GET /admin/staff-departments': [] });
    renderApp('/staff');

    await screen.findByRole('link', { name: 'Asha Rao' });
    expect(screen.queryByRole('button', { name: /Add staff/ })).not.toBeInTheDocument();
  });
});

describe('Live map', () => {
  beforeEach(() => signInAs());

  it('polls the live map endpoint with the zone and layer filters', async () => {
    const snapshot = {
      partners: [],
      drivers: [],
      orders: [],
      rides: [],
      zones: [{ id: 3, name: 'Central', latitude: 20.3, longitude: 85.8 }],
      counts: { partners_online: 4, partners_on_order: 1, drivers_online: 2, drivers_on_ride: 0, active_orders: 5, active_rides: 0 },
      generated_at: new Date().toISOString(),
    };
    const api = mockApi({ 'GET /config/maps': { public_key: null }, 'GET /admin/live-map': snapshot });
    const user = userEvent.setup();
    renderApp('/live-map');

    expect(await screen.findByRole('heading', { name: 'Live map' })).toBeInTheDocument();
    expect(await screen.findByText('4 (1 on order)')).toBeInTheDocument();
    expect(screen.getByText(/browser key is not configured/)).toBeInTheDocument();

    await user.selectOptions(screen.getByLabelText('Filter by zone'), '3');
    await user.click(screen.getByLabelText('Active rides'));

    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ path: '/admin/live-map', query: expect.objectContaining({ zone_id: '3' }) })),
    );
  });

  it("plots the ordering customer's live location apart from the delivery address", () => {
    const now = new Date().toISOString();
    const order = {
      id: 1, order_number: 'ORD_1', order_type: 'food', status: 'PREPARING', customer_name: 'Asha', zone_id: 3,
      delivery_latitude: 20.35, delivery_longitude: 85.85, delivery_address: '1 Main Road', partner_id: null,
      live_latitude: null, live_longitude: null, live_updated_at: null, created_at: now,
    };
    const markers = liveMapMarkers({
      partners: [],
      drivers: [],
      orders: [
        { ...order, customer_live_latitude: 20.331, customer_live_longitude: 85.842, customer_live_updated_at: now },
        { ...order, id: 2, order_number: 'ORD_2', customer_live_latitude: null, customer_live_longitude: null },
      ],
      rides: [
        {
          id: 9, ride_number: 'RIDE_9', status: 'driver_arriving', customer_name: 'Ravi', driver_id: 4, zone_id: 3,
          pickup: { latitude: 20.25, longitude: 85.8, address: 'Pickup' }, drop: null,
          customer_live_latitude: 20.26, customer_live_longitude: 85.81, customer_live_updated_at: now,
        },
      ],
      zones: [],
      counts: { partners_online: 0, partners_on_order: 0, drivers_online: 0, drivers_on_ride: 0, active_orders: 2, active_rides: 1 },
      generated_at: now,
    });

    const live = markers.filter((m) => m.title.startsWith('Customer live location'));
    expect(live.map((m) => m.title)).toEqual(['Customer live location · Order ORD_1', 'Customer live location · Ride RIDE_9']);
    expect(live[0].position).toEqual({ lat: 20.331, lng: 85.842 });
    expect(live[0].html).toContain('Updated just now');
    // The delivery-address pins are still drawn for both orders.
    expect(markers.filter((m) => m.title.startsWith('Order ')).length).toBe(2);
  });
});
