import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { page } from '@/test/fixtures';
import { normalizeReason, reasonAmount } from '@/repositories/partner-penalties';
import { validateReasonDraft } from '@/pages/partner-penalty-reasons';
import type { AdminUser } from '@/typings/models';

/** Seeded reasons as Laravel sends them (decimals as strings, booleans as 0/1). */
const reasons = {
  auto_penalties_enabled: 0,
  reasons: [
    { id: 1, code: 'late_delivery', label: 'Late delivery', applies_to: 'all', charge_type: 'fixed', amount: '30.00', min_amount: null, max_amount: null, is_enabled: 1, requires_note: 0, auto_trigger: null, auto_apply: 0, is_system: 1, sort_order: 10, text: 'Late delivery: ₹30 per case.' },
    { id: 2, code: 'rejected_after_accept', label: 'Order rejected after accepting', applies_to: 'all', charge_type: 'fixed', amount: '50.00', min_amount: null, max_amount: null, is_enabled: 1, requires_note: 0, auto_trigger: 'rejected_after_accept', auto_apply: 0, is_system: 1, sort_order: 20, text: '' },
    { id: 3, code: 'food_damaged', label: 'Food spilled or damaged', applies_to: 'delivery_partner', charge_type: 'percent', amount: '50.00', min_amount: '20.00', max_amount: '100.00', is_enabled: 1, requires_note: 0, auto_trigger: null, auto_apply: 0, is_system: 1, sort_order: 30, text: '' },
    { id: 4, code: 'other', label: 'Other (custom text)', applies_to: 'all', charge_type: 'fixed', amount: '0.00', min_amount: null, max_amount: null, is_enabled: 1, requires_note: 1, auto_trigger: null, auto_apply: 0, is_system: 1, sort_order: 40, text: '' },
  ],
};

function penalty(overrides: Record<string, unknown> = {}) {
  return {
    id: 901,
    penalty_number: 'PPN_1',
    party_type: 'delivery_partner',
    party_id: 9,
    party_name: 'Ravi Kumar',
    zone_name: 'Bhilwara',
    reason: 'late_delivery',
    reason_label: 'Late delivery',
    description: 'Delivered 40 minutes late',
    order_id: 4401,
    order_number: 'VK-4401',
    ride_id: null,
    ride_number: null,
    amount: '30.00',
    status: 'applied',
    source: 'admin',
    created_by_name: 'Platform Admin',
    recovered_amount: '30.00',
    outstanding_amount: '0.00',
    created_at: '2026-11-24T10:00:00Z',
    ...overrides,
  };
}

const summary = { total_count: 1, total_amount: 30, waived_count: 1, waived_amount: 20, by_reason: [{ reason: 'late_delivery', label: 'Late delivery', count: 1, amount: 30 }] };
const list = (rows: unknown[]) => ({ ...page(rows), summary });
const listCalls = (calls: ApiCall[]) => calls.filter((c) => c.method === 'GET' && c.path === '/admin/partner-penalties');
const restricted = (permissions: string[]) => ({ ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Ops', slug: 'operations_admin' }], permissions }) as unknown as AdminUser;

const routes = (extra: Record<string, unknown> = {}) => ({
  'GET /admin/zones': page([{ id: 4, name: 'Bhilwara' }]),
  'GET /admin/partner-penalty-reasons': reasons,
  'GET /admin/partner-penalties/parties': (c: ApiCall) =>
    c.query.zone_id === '4' ? [{ id: 9, name: 'Ravi Kumar', phone: '98' }] : [{ id: 9, name: 'Ravi Kumar', phone: '98' }, { id: 10, name: 'Sunil' }],
  'GET /admin/partner-penalties': list([penalty(), penalty({ id: 902, status: 'waived', reason_label: 'Not wearing uniform / no delivery bag', description: 'No bag', waived_reason: 'Bag was in the vehicle', waived_by_name: 'Platform Admin', amount: '20.00' })]),
  'GET /admin/orders': page([]),
  'GET /admin/rides': page([]),
  ...extra,
});

describe('partner penalty helpers', () => {
  it('normalises reasons and computes the default amount', () => {
    const [late, , damaged, other] = reasons.reasons.map((r) => normalizeReason(r));
    expect(late).toEqual(expect.objectContaining({ amount: 30, is_enabled: true, requires_note: false, applies_to: 'all' }));
    expect(reasonAmount(late)).toBe(30);
    expect(reasonAmount(damaged, 60)).toBe(30);
    expect(reasonAmount(damaged, 10)).toBe(20); // min
    expect(reasonAmount(damaged, 1000)).toBe(100); // max
    expect(reasonAmount(damaged)).toBeNull(); // no job to measure
    expect(reasonAmount(other)).toBeNull();
  });

  it('validates a reason draft', () => {
    const d = { label: 'Wrong item', applies_to: 'all' as const, charge_type: 'fixed' as const, amount: '50', min_amount: '', max_amount: '', is_enabled: true, requires_note: false, auto_apply: false };
    expect(validateReasonDraft(d)).toBeNull();
    expect(validateReasonDraft({ ...d, label: 'x' })).toMatch(/Name the reason/);
    expect(validateReasonDraft({ ...d, charge_type: 'percent', amount: '150' })).toMatch(/above 100/);
    expect(validateReasonDraft({ ...d, charge_type: 'percent', amount: '10', min_amount: '200', max_amount: '100' })).toMatch(/minimum/);
  });
});

describe('Partner penalties page', () => {
  beforeEach(() => signInAs());

  it('lists penalties with totals and filters Zone -> Partner -> Reason -> Status', async () => {
    const api = mockApi(routes());
    renderApp('/partner-penalties');

    expect(await screen.findByRole('heading', { name: 'Partner penalties' })).toBeInTheDocument();
    expect(within(await screen.findByTestId('partner-penalty-total')).getByText('1 penalties · 1 waived (₹20)')).toBeInTheDocument();
    const row = screen.getByText('Delivered 40 minutes late').closest('tr')!;
    expect(within(row).getByRole('link', { name: 'Ravi Kumar' })).toHaveAttribute('href', '/delivery-partners/9');
    expect(within(row).getByRole('link', { name: 'VK-4401' })).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: 'Waive' })).toHaveLength(1);

    const order = ['Filter by zone', 'Filter by partner', 'Filter by reason', 'Filter by status'].map((l) => screen.getByLabelText(l));
    for (let i = 1; i < order.length; i++) expect(order[i - 1].compareDocumentPosition(order[i]) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();

    await screen.findByRole('option', { name: 'Bhilwara' });
    await userEvent.selectOptions(screen.getByLabelText('Filter by zone'), '4');
    await waitFor(() => expect(api.calls.some((c) => c.path === '/admin/partner-penalties/parties' && c.query.zone_id === '4')).toBe(true));
    await waitFor(() => expect(within(screen.getByLabelText('Filter by partner')).queryByRole('option', { name: 'Sunil' })).toBeNull());
    await userEvent.selectOptions(screen.getByLabelText('Filter by partner'), '9');
    await screen.findByRole('option', { name: 'Late delivery' });
    await userEvent.selectOptions(screen.getByLabelText('Filter by reason'), 'late_delivery');
    await userEvent.selectOptions(screen.getByLabelText('Filter by status'), 'applied');

    await waitFor(() =>
      expect(listCalls(api.calls).at(-1)!.query).toEqual(
        expect.objectContaining({ party_type: 'delivery_partner', zone_id: '4', delivery_partner_id: '9', reason: 'late_delivery', status: 'applied' }),
      ),
    );

    // Riders tab switches the party type and clears the partner.
    await userEvent.click(screen.getByRole('tab', { name: 'Riders' }));
    await waitFor(() => {
      const q = listCalls(api.calls).at(-1)!.query;
      expect(q.party_type).toBe('driver');
      expect(q.delivery_partner_id).toBeUndefined();
      expect(q.driver_id).toBeUndefined();
    });
  }, 20000);

  it('applies a penalty with a note, picking the partner in the dialog', async () => {
    const api = mockApi(routes({ 'POST /admin/delivery-partners/9/penalties': (c: ApiCall) => penalty({ id: 950, ...(c.body as object) }) }));
    renderApp('/partner-penalties');
    await screen.findByTestId('partner-penalty-total');

    await userEvent.click(screen.getByRole('button', { name: /Apply penalty/ }));
    const dialog = await screen.findByRole('dialog', { name: 'Apply penalty' });
    await screen.findByRole('option', { name: 'Ravi Kumar' });
    await userEvent.selectOptions(within(dialog).getByLabelText(/^Partner/), '9');

    await within(dialog).findByRole('option', { name: 'Other (custom text)' });
    await userEvent.selectOptions(within(dialog).getByLabelText(/^Reason/), '4');
    await userEvent.type(within(dialog).getByLabelText(/Amount/), '75');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Apply penalty' }));
    // "Other" needs a note before anything is sent.
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Describe the issue');
    expect(api.calls.some((c) => c.method === 'POST')).toBe(false);

    await userEvent.type(within(dialog).getByLabelText(/^Note/), 'Argued with restaurant staff');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Apply penalty' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'POST', path: '/admin/delivery-partners/9/penalties', body: { reason_id: 4, amount: 75, description: 'Argued with restaurant staff' } }),
      ),
    );
  });

  it('waives with a reason and shows a refusal inside the dialog', async () => {
    const api = mockApi(routes({ 'POST /admin/partner-penalties/901/waive': respond(422, { success: false, message: 'This penalty is already waived' }) }));
    renderApp('/partner-penalties');
    const row = (await screen.findByText('Delivered 40 minutes late')).closest('tr')!;
    await userEvent.click(within(row).getByRole('button', { name: 'Waive' }));
    const dialog = await screen.findByRole('dialog', { name: 'Waive penalty' });
    expect(within(dialog).getByText(/₹30 was already deducted/)).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Waive penalty' }));
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Enter a reason for the waiver');

    await userEvent.type(within(dialog).getByLabelText(/Waiver reason/), 'Restaurant delayed it');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Waive penalty' }));
    await waitFor(() => expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/admin/partner-penalties/901/waive', body: { reason: 'Restaurant delayed it' } })));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('This penalty is already waived');
  });

  it('hides apply and waive from admins who can only view', async () => {
    signInAs(restricted(['partner_penalties.view']));
    mockApi(routes());
    renderApp('/partner-penalties');
    await screen.findByTestId('partner-penalty-total');
    expect(screen.queryByRole('button', { name: 'Waive' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Apply penalty/ })).toBeNull();
  });
});

describe('Partner penalty reasons', () => {
  beforeEach(() => signInAs());

  it('adds a custom reason, edits one and switches automatic penalties on', async () => {
    const api = mockApi({
      'GET /admin/partner-penalty-reasons': reasons,
      'POST /admin/partner-penalty-reasons': (c: ApiCall) => ({ id: 20, code: 'wrong_item', ...(c.body as object) }),
      'PUT /admin/partner-penalty-reasons/2': (c: ApiCall) => ({ ...reasons.reasons[1], ...(c.body as object) }),
      'PUT /admin/partner-penalty-settings': { ...reasons, auto_penalties_enabled: true },
    });
    renderApp('/partner-penalty-reasons');

    const rejected = await screen.findByRole('group', { name: 'Order rejected after accepting reason' });
    await userEvent.click(within(rejected).getByRole('switch', { name: /apply automatically/ }));
    await userEvent.click(within(rejected).getByRole('button', { name: 'Save' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'PUT', path: '/admin/partner-penalty-reasons/2', body: expect.objectContaining({ auto_apply: true, amount: 50 }) })),
    );

    // Reasons without a trigger never send auto_apply.
    const late = screen.getByRole('group', { name: 'Late delivery reason' });
    expect(within(late).queryByRole('switch', { name: /apply automatically/ })).toBeNull();

    await userEvent.click(screen.getByRole('switch', { name: 'Automatic penalties' }));
    await waitFor(() => expect(api.calls).toContainEqual(expect.objectContaining({ method: 'PUT', path: '/admin/partner-penalty-settings', body: { auto_penalties_enabled: true } })));

    await userEvent.click(screen.getByRole('button', { name: /Add reason/ }));
    const form = await screen.findByRole('group', { name: 'New reason reason' });
    await userEvent.type(within(form).getByLabelText('Name'), 'Wrong item handed over');
    await userEvent.type(within(form).getByLabelText(/Default amount/), '75');
    await userEvent.click(within(form).getByRole('button', { name: 'Add reason' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'POST', path: '/admin/partner-penalty-reasons', body: expect.objectContaining({ label: 'Wrong item handed over', amount: 75, charge_type: 'fixed' }) }),
      ),
    );
  }, 20000);

  it('is read-only without update permission', async () => {
    signInAs(restricted(['partner_penalties.view']));
    mockApi({ 'GET /admin/partner-penalty-reasons': reasons });
    renderApp('/partner-penalty-reasons');
    const late = await screen.findByRole('group', { name: 'Late delivery reason' });
    expect(within(late).getByLabelText('Name')).toBeDisabled();
    expect(screen.queryByRole('button', { name: /Add reason/ })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
  });
});
