import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { page } from '@/test/fixtures';
import { describeDay, formatTime12 } from '@/components/vendors/change-requests';
import type { AdminUser } from '@/typings/models';

const week = (slots: { open: string; close: string }[], holiday: number[] = []) =>
  [0, 1, 2, 3, 4, 5, 6].map((day) => {
    const daySlots = holiday.includes(day) ? [] : slots;
    return { day, open: daySlots[0]?.open ?? null, close: daySlots[0]?.close ?? null, closed: daySlots.length === 0, slots: daySlots };
  });

const hoursRequest = {
  id: 41,
  vendor_id: 3,
  vendor: { id: 3, business_name: 'Spice Route Kitchen', vendor_type: 'restaurant' },
  type: 'opening_hours',
  status: 'pending',
  requested: { hours: week([{ open: '11:00', close: '15:00' }, { open: '18:00', close: '23:00' }], [0]) },
  previous: { hours: week([{ open: '09:00', close: '22:00' }]) },
  requested_by: { id: 9, name: 'Ravi' },
  reviewed_by: null,
  reviewed_at: null,
  review_note: null,
  created_at: '2026-11-24T10:00:00Z',
};

const bankRequest = {
  ...hoursRequest,
  id: 42,
  type: 'bank_details',
  requested: { bank_account_name: 'Ravi Kumar', bank_account_number: '998877665544', bank_ifsc: 'ICIC0005555', bank_name: 'ICICI Bank' },
  previous: { bank_account_name: 'Ravi Kumar', bank_account_number: '50200012345678', bank_ifsc: 'HDFC0001234', bank_name: 'HDFC Bank' },
};

const routes = (extra: Record<string, unknown> = {}) => ({
  'GET /admin/orders': page([]),
  'GET /admin/vendor-change-requests': [hoursRequest, bankRequest],
  ...extra,
});

describe('vendor approval helpers', () => {
  it('shows times in 12-hour form and split shifts per day', () => {
    expect(formatTime12('00:15')).toBe('12:15 AM');
    expect(formatTime12('12:00')).toBe('12:00 PM');
    expect(describeDay({ day: 1, open: null, close: null, closed: false, slots: [{ open: '18:00', close: '23:00' }, { open: '11:00', close: '15:00' }] })).toBe(
      '11:00 AM – 3:00 PM, 6:00 PM – 11:00 PM',
    );
    expect(describeDay({ day: 0, open: '09:00', close: '22:00', closed: false })).toBe('9:00 AM – 10:00 PM');
    expect(describeDay({ day: 0, open: null, close: null, closed: true })).toBe('Holiday');
  });
});

describe('Vendor approvals page', () => {
  beforeEach(() => signInAs());

  it('lists pending hours and bank changes with current and requested values', async () => {
    const api = mockApi(routes());
    renderApp('/vendor-approvals');

    expect(await screen.findByRole('heading', { name: 'Vendor approvals' })).toBeInTheDocument();
    const hours = await screen.findByTestId('change-request-41');
    expect(within(hours).getByRole('link', { name: 'Spice Route Kitchen' })).toHaveAttribute('href', '/vendors/3');
    const monday = within(hours).getByText('Monday').closest('tr')!;
    expect(within(monday).getByText('9:00 AM – 10:00 PM')).toBeInTheDocument();
    expect(within(monday).getByText('11:00 AM – 3:00 PM, 6:00 PM – 11:00 PM')).toBeInTheDocument();
    expect(within(within(hours).getByText('Sunday').closest('tr')!).getByText('Holiday')).toBeInTheDocument();

    const bank = screen.getByTestId('change-request-42');
    expect(within(bank).getByText('998877665544')).toBeInTheDocument();
    expect(within(bank).getByText('50200012345678')).toBeInTheDocument();

    // Pending is the default filter.
    expect(api.calls.find((c) => c.path === '/admin/vendor-change-requests')?.query.status).toBe('pending');
  });

  it('approves a change', async () => {
    const api = mockApi(routes({ 'POST /admin/vendor-change-requests/41/approve': { ...hoursRequest, status: 'approved' } }));
    renderApp('/vendor-approvals');
    const card = await screen.findByTestId('change-request-41');
    await userEvent.click(within(card).getByRole('button', { name: 'Approve' }));

    await waitFor(() => expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/admin/vendor-change-requests/41/approve' })));
    expect(await screen.findByText('Opening hours approved and now live.')).toBeInTheDocument();
  });

  it('requires a reason before rejecting', async () => {
    const api = mockApi(routes({ 'POST /admin/vendor-change-requests/42/reject': { ...bankRequest, status: 'rejected' } }));
    renderApp('/vendor-approvals');
    const card = await screen.findByTestId('change-request-42');
    await userEvent.click(within(card).getByRole('button', { name: 'Reject' }));

    const dialog = await screen.findByRole('dialog', { name: 'Reject change' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Reject change' }));
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Enter a reason for the vendor');
    expect(api.calls.some((c) => c.method === 'POST')).toBe(false);

    await userEvent.type(within(dialog).getByLabelText(/Reason/), 'Name does not match the business');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Reject change' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'POST', path: '/admin/vendor-change-requests/42/reject', body: { reason: 'Name does not match the business' } }),
      ),
    );
  });

  it('hides Approve and Reject without the approve permission', async () => {
    signInAs({ ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Ops', slug: 'operations_admin' }], permissions: ['vendors.view'] } as unknown as AdminUser);
    mockApi(routes());
    renderApp('/vendor-approvals');
    await screen.findByTestId('change-request-41');
    expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Reject' })).toBeNull();
  });
});
