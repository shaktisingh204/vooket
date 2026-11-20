import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';

const base = {
  amount: '250.00',
  currency: 'INR',
  status: 'PENDING',
  created_at: '2026-11-19T10:00:00Z',
  updated_at: '2026-11-19T10:00:00Z',
};

const vendorPayout = {
  ...base,
  id: 1,
  payout_number: 'WD_VENDOR_1',
  party_type: 'vendor',
  vendor: { id: 3, business_name: 'Spice Villa' },
  category: 'vendor',
  category_details: { business_name: 'Spice Villa', vendor_type: 'restaurant', phone: '9876500000', zone: 'Bhadrak Central', outlets: ['Spice Villa MG Road'] },
};

const slotPayout = {
  ...base,
  id: 2,
  payout_number: 'WD_SLOT_1',
  party_type: 'delivery_partner',
  delivery_partner: { id: 9, user: { name: 'Asha Partner', phone: '9000000001' } },
  category: 'grocery_schedule_partner',
  category_details: {
    name: 'Asha Partner',
    phone: '9000000001',
    vehicle_type: 'bike',
    vehicle_number: 'OD22XY0001',
    zone: 'Bhadrak Central',
    scheduled_orders_delivered: 3,
    batches_completed: 1,
    last_scheduled_delivery_at: null,
  },
};

const counts = { vendor: 1, partner: 0, rider: 0, grocery_schedule_partner: 1 };

const listCalls = (calls: ApiCall[]) => calls.filter((c) => c.method === 'GET' && c.path === '/admin/payouts');

describe('Payouts page categories', () => {
  beforeEach(() => signInAs());

  const routes = () => ({
    'GET /admin/payouts': (call: ApiCall) =>
      respond(200, {
        success: true,
        message: '',
        data: page<object>(call.query.category === 'grocery_schedule_partner' ? [slotPayout] : call.query.category === 'vendor' ? [vendorPayout] : []),
        meta: { category_counts: counts },
      }),
  });

  it('starts with the category selector and shows vendor columns for the vendor category', async () => {
    const api = mockApi(routes());
    renderApp('/payouts');

    const category = await screen.findByLabelText('Payout category');
    expect(category.compareDocumentPosition(screen.getByLabelText('Search payouts')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.getByLabelText('Filter by status')).toBeInTheDocument();

    const row = (await screen.findByText('#WD_VENDOR_1')).closest('tr')!;
    expect(within(row).getByText('Spice Villa')).toBeInTheDocument();
    expect(within(row).getByText('Spice Villa MG Road')).toBeInTheDocument();
    expect(within(row).getByText('Bhadrak Central')).toBeInTheDocument();
    expect(screen.getByRole('columnheader', { name: 'Outlet & zone' })).toBeInTheDocument();
    expect(listCalls(api.calls)[0].query.category).toBe('vendor');
    expect(screen.getByText('1 vendor payout')).toBeInTheDocument();
    await waitFor(() => expect(within(category).getByRole('option', { name: 'Grocery Schedule Partner (1)' })).toBeInTheDocument());
  });

  it('switches to grocery schedule partners with their batch columns and keeps the status filter', async () => {
    const api = mockApi(routes());
    renderApp('/payouts');
    await screen.findByText('#WD_VENDOR_1');

    await userEvent.selectOptions(screen.getByLabelText('Filter by status'), 'PENDING');
    await userEvent.selectOptions(screen.getByLabelText('Payout category'), 'grocery_schedule_partner');

    const row = (await screen.findByText('#WD_SLOT_1')).closest('tr')!;
    expect(within(row).getByText('Asha Partner')).toBeInTheDocument();
    expect(within(row).getByText('3 slot orders · 1 batch')).toBeInTheDocument();
    expect(within(row).getByText('bike · OD22XY0001')).toBeInTheDocument();
    expect(screen.getByRole('columnheader', { name: 'Scheduled deliveries' })).toBeInTheDocument();
    expect(screen.queryByRole('columnheader', { name: 'Outlet & zone' })).toBeNull();

    const last = listCalls(api.calls).at(-1)!.query;
    expect(last).toEqual(expect.objectContaining({ category: 'grocery_schedule_partner', status: 'PENDING' }));
  });

  it('opens the category from the URL', async () => {
    const api = mockApi(routes());
    renderApp('/payouts?category=rider');
    await screen.findByRole('columnheader', { name: 'Trips' });
    expect(listCalls(api.calls)[0].query.category).toBe('rider');
    expect(screen.getByText('0 rider payouts')).toBeInTheDocument();
  });
});
