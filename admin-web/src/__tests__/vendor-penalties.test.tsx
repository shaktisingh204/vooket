import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs, superAdmin } from '@/test/render';
import { adminOrder, page } from '@/test/fixtures';
import { normalizeRule, normalizeSummary } from '@/repositories/penalties';
import type { VendorPenaltyRule } from '@/repositories/penalties';
import { describeRule, ruleAmount } from '@/components/penalties/penalty-meta';
import { validateDraft } from '@/pages/vendor-penalty-rules';
import type { AdminUser } from '@/typings/models';

/** Seeded defaults from the shared contract (decimals as strings, booleans as 0/1, like Laravel). */
const seededRules = [
  { id: 1, reason: 'out_of_stock', is_enabled: 1, charge_type: 'fixed', amount: '50.00', min_amount: null, max_amount: null, free_per_month: 0, applies_to: 'all' },
  { id: 2, reason: 'store_closed', is_enabled: 1, charge_type: 'percent', amount: '10.00', min_amount: '50.00', max_amount: '200.00', free_per_month: 0, applies_to: 'all' },
  { id: 3, reason: 'other', is_enabled: 1, charge_type: 'fixed', amount: '0.00', min_amount: null, max_amount: null, free_per_month: 0, applies_to: 'all' },
];

const vendor = {
  id: 3,
  business_name: 'Spice Route Kitchen',
  vendor_type: 'restaurant',
  owner_name: 'Ravi',
  email: 'ravi@spice.test',
  phone: '9876500000',
  status: 'approved',
  commission_rate: 15,
  is_active: true,
  created_at: '2026-01-10T10:00:00Z',
  restaurants: [{ id: 11, name: 'Spice Route MG Road', is_open: true }],
  stores: [],
};

function penalty(overrides: Record<string, unknown> = {}) {
  return {
    id: 501,
    vendor_id: 3,
    vendor: { id: 3, business_name: 'Spice Route Kitchen', vendor_type: 'restaurant' },
    order_id: 4401,
    order: { id: 4401, order_number: 'VK-4401' },
    reason: 'out_of_stock',
    description: 'Rejected: paneer out of stock',
    amount: '50.00',
    status: 'applied',
    source: 'auto',
    settlement_id: null,
    created_at: '2026-11-18T10:00:00Z',
    ...overrides,
  };
}

const summary = {
  total_count: 3,
  total_amount: 300,
  waived_count: 1,
  waived_amount: 50,
  by_reason: [
    { reason: 'out_of_stock', count: 2, amount: 100 },
    { reason: 'store_closed', count: 1, amount: 200 },
  ],
};

function penaltyList(rows: unknown[] = [penalty()], meta: Record<string, unknown> = {}) {
  // The list is served as a Laravel paginator with the summary alongside it.
  return { data: rows, current_page: 1, last_page: 1, per_page: 25, total: rows.length, summary, ...meta };
}

const listCalls = (calls: ApiCall[]) => calls.filter((c) => c.method === 'GET' && c.path === '/admin/vendor-penalties');
const restricted = (permissions: string[]) => ({ ...superAdmin, is_super_admin: false, roles: [{ id: 2, name: 'Ops', slug: 'operations_admin' }], permissions }) as unknown as AdminUser;

describe('penalty helpers', () => {
  const rules = seededRules.map((r) => normalizeRule(r));
  const [oos, closed, other] = rules as [VendorPenaltyRule, VendorPenaltyRule, VendorPenaltyRule];

  it('normalises API strings and 0/1 flags', () => {
    expect(closed).toEqual(expect.objectContaining({ is_enabled: true, charge_type: 'percent', amount: 10, min_amount: 50, max_amount: 200 }));
    expect(normalizeRule({ reason: 'hack', is_enabled: 0, charge_type: 'weird', amount: 'x' })).toEqual(
      expect.objectContaining({ reason: 'other', is_enabled: false, charge_type: 'fixed', amount: 0, applies_to: 'all' }),
    );
  });

  it('computes the rule amount: fixed, percent clamped to min and max, and nothing for a zero rule', () => {
    expect(ruleAmount(oos, 1000)).toBe(50);
    expect(ruleAmount(closed, 1000)).toBe(100);
    expect(ruleAmount(closed, 100)).toBe(50); // 10 → min 50
    expect(ruleAmount(closed, 5000)).toBe(200); // 500 → cap 200
    expect(ruleAmount(closed, null)).toBe(50); // no order: falls back to the minimum
    expect(ruleAmount(other, 1000)).toBeNull();
    expect(ruleAmount(undefined, 1000)).toBeNull();
    // A bound of 0 means "no bound", as on the backend: no silent ₹0 cap.
    expect(ruleAmount({ ...closed, min_amount: 0, max_amount: 0 }, 5000)).toBe(500);
    expect(ruleAmount({ ...closed, min_amount: null, max_amount: 0 }, null)).toBeNull();
    expect(describeRule({ ...closed, max_amount: 0 })).toBe('10% of order value, min ₹50');
  });

  it('zero-fills the summary, ignores unknown reasons and accepts a keyed object', () => {
    const s = normalizeSummary({ by_reason: { store_closed: { count: '2', total: '150.5' }, bogus: { count: 9, amount: 9 } } });
    expect(s.by_reason.map((r) => r.reason)).toEqual(['out_of_stock', 'store_closed', 'other']);
    expect(s.by_reason[1]).toEqual({ reason: 'store_closed', count: 2, amount: 150.5 });
    expect(s.total_count).toBe(2);
    expect(s.total_amount).toBe(150.5);
    expect(normalizeSummary(undefined).total_amount).toBe(0);
  });

  it('rejects invalid rule drafts', () => {
    const base = { reason: 'store_closed' as const, label: 'Store closed', description: '', is_system: true, is_enabled: true, charge_type: 'percent' as const, amount: '10', min_amount: '50', max_amount: '200', free_per_month: '0', applies_to: 'all' as const };
    expect(validateDraft(base)).toBeNull();
    expect(validateDraft({ ...base, amount: '-5' })).toMatch(/0 or more/);
    expect(validateDraft({ ...base, amount: '150' })).toMatch(/above 100/);
    expect(validateDraft({ ...base, min_amount: '300' })).toMatch(/minimum cannot be more/);
    expect(validateDraft({ ...base, max_amount: '0' })).toBeNull(); // 0 = no cap, not a cap below the minimum
    expect(validateDraft({ ...base, free_per_month: '1.5' })).toMatch(/whole number/);
    expect(validateDraft({ ...base, amount: '0' })).toMatch(/above 0 or switch/);
    expect(validateDraft({ ...base, reason: 'other', charge_type: 'fixed', amount: '0' })).toBeNull();
    expect(validateDraft({ ...base, is_enabled: false, amount: '0' })).toBeNull();
  });
});

describe('Penalty rules settings', () => {
  beforeEach(() => signInAs());

  it('shows each reason and saves the edited rules in one PUT', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/vendor-penalty-rules': seededRules,
      'PUT /admin/vendor-penalty-rules': (c: ApiCall) => (c.body as { rules: unknown[] }).rules,
    });
    renderApp('/vendor-penalty-rules');

    const closed = await screen.findByRole('group', { name: 'Store closed rule' });
    expect(within(closed).getByLabelText('Percent (%)')).toHaveValue(10);
    expect(within(closed).getByLabelText(/^Maximum cap/)).toHaveValue(200);
    expect(within(closed).getByText(/Vendors see: 10% of order value, min ₹50, max ₹200/)).toBeInTheDocument();

    const oos = screen.getByRole('group', { name: 'Out of stock rule' });
    expect(within(oos).queryByLabelText(/^Maximum cap/)).toBeNull(); // caps only for percent
    await userEvent.clear(within(oos).getByLabelText('Amount (₹)'));
    await userEvent.type(within(oos).getByLabelText('Amount (₹)'), '75');
    await userEvent.clear(within(oos).getByLabelText(/Free per month/));
    await userEvent.type(within(oos).getByLabelText(/Free per month/), '2');
    await userEvent.selectOptions(within(oos).getByLabelText('Applies to'), 'grocery');

    const other = screen.getByRole('group', { name: 'Other issue rule' });
    await userEvent.click(within(other).getByRole('switch'));

    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'PUT')).toBe(true));
    const body = api.calls.find((c) => c.method === 'PUT')!.body as { rules: Record<string, unknown>[] };
    expect(body.rules).toEqual([
      { reason: 'out_of_stock', is_enabled: true, charge_type: 'fixed', amount: 75, min_amount: null, max_amount: null, free_per_month: 2, applies_to: 'grocery' },
      { reason: 'store_closed', is_enabled: true, charge_type: 'percent', amount: 10, min_amount: 50, max_amount: 200, free_per_month: 0, applies_to: 'all' },
      { reason: 'other', is_enabled: false, charge_type: 'fixed', amount: 0, min_amount: null, max_amount: null, free_per_month: 0, applies_to: 'all' },
    ]);
    expect(await screen.findByText('Penalty rules saved')).toBeInTheDocument();
  });

  it('blocks an invalid cap without calling the API', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/vendor-penalty-rules': seededRules });
    renderApp('/vendor-penalty-rules');
    const closed = await screen.findByRole('group', { name: 'Store closed rule' });

    await userEvent.clear(within(closed).getByLabelText('Minimum (₹)'));
    await userEvent.type(within(closed).getByLabelText('Minimum (₹)'), '500');
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Store closed: minimum cannot be more than the maximum.');
    expect(api.calls.some((c) => c.method === 'PUT')).toBe(false);
  });

  it('shows the server validation error', async () => {
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/vendor-penalty-rules': seededRules,
      'PUT /admin/vendor-penalty-rules': respond(422, { success: false, message: 'Invalid', errors: { 'rules.0.amount': ['The amount is too large.'] } }),
    });
    renderApp('/vendor-penalty-rules');
    await screen.findByRole('group', { name: 'Store closed rule' });
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('The amount is too large.');
  });

  it('is read-only without update permission', async () => {
    signInAs(restricted(['vendors.view']));
    mockApi({ 'GET /admin/orders': page([]), 'GET /admin/vendor-penalty-rules': seededRules });
    renderApp('/vendor-penalty-rules');
    const oos = await screen.findByRole('group', { name: 'Out of stock rule' });
    expect(within(oos).getByLabelText('Amount (₹)')).toBeDisabled();
    expect(screen.queryByRole('button', { name: 'Save rules' })).toBeNull();
  });
});

describe('Vendor penalties list', () => {
  beforeEach(() => signInAs());

  const routes = (extra: Record<string, unknown> = {}) => ({
    'GET /admin/orders': page([]),
    'GET /admin/vendors': page([vendor]),
    'GET /admin/vendor-penalties': penaltyList([
      penalty(),
      penalty({ id: 502, reason: 'store_closed', description: 'Closed at lunch', amount: '200.00', source: 'admin', creator: { id: 1, name: 'Platform Admin' }, settlement_id: 77, order: null, order_id: null }),
      penalty({ id: 503, status: 'waived', description: 'Rejected: rice unavailable', waived_reason: 'Our outage', waiver: { id: 1, name: 'Platform Admin' } }),
    ]),
    ...extra,
  });

  it('shows totals by reason and links each row to its vendor and order', async () => {
    mockApi(routes());
    renderApp('/vendor-penalties');

    expect(await screen.findByRole('heading', { name: 'Vendor penalties' })).toBeInTheDocument();
    expect(within(await screen.findByTestId('penalty-total-out_of_stock')).getByText('₹100')).toBeInTheDocument();
    expect(within(screen.getByTestId('penalty-total-store_closed')).getByText('1 penalties')).toBeInTheDocument();
    expect(within(screen.getByTestId('penalty-total-other')).getByText('₹0')).toBeInTheDocument();
    expect(screen.getByText('3 penalties · 1 waived (₹50)')).toBeInTheDocument();

    const first = screen.getByText('Rejected: paneer out of stock', { selector: 'p' }).closest('tr')!;
    expect(within(first).getByRole('link', { name: 'Spice Route Kitchen' })).toHaveAttribute('href', '/vendors/3');
    expect(within(first).getByRole('link', { name: 'VK-4401' })).toHaveAttribute('href', '/orders?search=VK-4401');
    expect(within(first).getByText('Automatic')).toBeInTheDocument();
    expect(within(first).getByText('Next settlement')).toBeInTheDocument();

    const manual = screen.getByText('By Platform Admin').closest('tr')!;
    expect(within(manual).getByText('#77')).toBeInTheDocument();

    // Only applied penalties can be waived.
    const waived = screen.getByText(/Waived by Platform Admin: Our outage/).closest('tr')!;
    expect(within(waived).queryByRole('button', { name: 'Waive' })).toBeNull();
    expect(screen.getAllByRole('button', { name: 'Waive' })).toHaveLength(2);
  }, 15000);

  it('shows the settlement number and marks free grace penalties', async () => {
    mockApi(
      routes({
        'GET /admin/vendor-penalties': penaltyList([
          penalty({ id: 601, penalty_number: 'PEN_1', settlement_id: 77, settlement: { id: 77, settlement_number: 'STL-0077', status: 'processing' } }),
          penalty({ id: 602, penalty_number: 'PEN_2', amount: '0.00', is_grace: 1, description: 'First one this month' }),
        ]),
      }),
    );
    renderApp('/vendor-penalties');
    const settled = (await screen.findByText('PEN_1')).closest('tr')!;
    expect(within(settled).getByText('STL-0077')).toBeInTheDocument();
    const grace = screen.getByText('PEN_2').closest('tr')!;
    expect(within(grace).getByText('Free (grace)')).toBeInTheDocument();
    expect(within(grace).queryByText('Next settlement')).toBeNull(); // nothing to deduct
  });

  it('sends the vendor, reason, status and date filters', async () => {
    const api = mockApi(routes());
    renderApp('/vendor-penalties?vendor_id=3');
    await screen.findByTestId('penalty-total-out_of_stock');
    expect(listCalls(api.calls)[0].query.vendor_id).toBe('3');

    await userEvent.selectOptions(screen.getByLabelText('Filter by reason'), 'store_closed');
    await userEvent.selectOptions(screen.getByLabelText('Filter by status'), 'waived');
    await userEvent.click(screen.getByRole('button', { name: '7 days' }));

    await waitFor(() => {
      const q = listCalls(api.calls).at(-1)!.query;
      expect(q).toEqual(expect.objectContaining({ vendor_id: '3', reason: 'store_closed', status: 'waived' }));
      expect(q.from).toBeTruthy();
      expect(q.to).toBeTruthy();
    });
  });

  it('puts the zone filter first and narrows the vendor list to that zone', async () => {
    const northVendor = { ...vendor, id: 8, business_name: 'North Kitchen', zone_id: 4 };
    const api = mockApi(
      routes({
        'GET /admin/zones': page([
          { id: 4, name: 'North' },
          { id: 5, name: 'South' },
        ]),
        'GET /admin/vendors': (call: ApiCall) => page(call.query.zone_id === '4' ? [northVendor] : [vendor, northVendor]),
      }),
    );
    renderApp('/vendor-penalties?vendor_id=3');
    await screen.findByTestId('penalty-total-out_of_stock');

    const order = ['Filter by zone', 'Filter by vendor', 'Filter by reason', 'Filter by status'].map((label) => screen.getByLabelText(label));
    for (let i = 1; i < order.length; i++) {
      expect(order[i - 1].compareDocumentPosition(order[i]) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    }

    await screen.findByRole('option', { name: 'North' });
    await userEvent.selectOptions(screen.getByLabelText('Filter by zone'), '4');

    // Changing the zone drops a vendor picked under the old one and reloads the vendors of the zone.
    await waitFor(() => {
      const q = listCalls(api.calls).at(-1)!.query;
      expect(q.zone_id).toBe('4');
      expect(q.vendor_id).toBeUndefined();
    });
    await waitFor(() => expect(api.calls.some((c) => c.path === '/admin/vendors' && c.query.zone_id === '4')).toBe(true));
    const vendorSelect = screen.getByLabelText('Filter by vendor');
    await waitFor(() => expect(within(vendorSelect).queryByRole('option', { name: 'Spice Route Kitchen' })).toBeNull());
    expect(within(vendorSelect).getByRole('option', { name: 'North Kitchen' })).toBeInTheDocument();
    expect(within(vendorSelect).getByRole('option', { name: 'All vendors in zone' })).toBeInTheDocument();
  });

  it('requires a waiver reason in the modal before posting it', async () => {
    const api = mockApi(routes({ 'POST /admin/vendor-penalties/501/waive': penalty({ status: 'waived' }) }));
    renderApp('/vendor-penalties');
    const row = (await screen.findByText('Rejected: paneer out of stock', { selector: 'p' })).closest('tr')!;
    await userEvent.click(within(row).getByRole('button', { name: 'Waive' }));

    const dialog = await screen.findByRole('dialog', { name: 'Waive penalty' });
    expect(within(dialog).getByText(/has not been settled yet/)).toBeInTheDocument();
    await userEvent.type(within(dialog).getByLabelText(/Waiver reason/), '  ');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Waive penalty' }));
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Enter a reason for the waiver');
    expect(api.calls.some((c) => c.method === 'POST')).toBe(false);

    await userEvent.type(within(dialog).getByLabelText(/Waiver reason/), 'Kitchen fire, verified');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Waive penalty' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/admin/vendor-penalties/501/waive', body: { reason: 'Kitchen fire, verified' } })),
    );
    expect(await screen.findByText('Penalty waived. The vendor is credited back.')).toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('surfaces a refused waiver (e.g. already waived) inside the modal', async () => {
    mockApi(routes({ 'POST /admin/vendor-penalties/501/waive': respond(409, { success: false, message: 'This penalty is already waived.' }) }));
    renderApp('/vendor-penalties');
    const row = (await screen.findByText('Rejected: paneer out of stock', { selector: 'p' })).closest('tr')!;
    await userEvent.click(within(row).getByRole('button', { name: 'Waive' }));
    const dialog = await screen.findByRole('dialog', { name: 'Waive penalty' });
    await userEvent.type(within(dialog).getByLabelText(/Waiver reason/), 'Duplicate');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Waive penalty' }));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('This penalty is already waived.');
  });

  it('adds a manual penalty without filtering by vendor first, picking the vendor in the dialog', async () => {
    const api = mockApi(
      routes({
        'GET /admin/vendor-penalty-rules': seededRules,
        'POST /admin/vendors/3/penalties': (c: ApiCall) => penalty({ id: 610, ...(c.body as object) }),
      }),
    );
    renderApp('/vendor-penalties');
    await screen.findByTestId('penalty-total-out_of_stock');

    await userEvent.click(screen.getByRole('button', { name: /Add penalty/ }));
    const dialog = await screen.findByRole('dialog', { name: 'Add penalty' });
    expect(within(dialog).queryByLabelText(/Amount/)).toBeNull();
    await userEvent.selectOptions(await within(dialog).findByLabelText(/^Vendor/), '3');

    await userEvent.selectOptions(within(dialog).getByLabelText(/Reason/), 'other');
    await userEvent.clear(within(dialog).getByLabelText(/Amount/));
    await userEvent.type(within(dialog).getByLabelText(/Amount/), '75');
    await userEvent.type(within(dialog).getByLabelText(/Description/), 'Rude to the rider');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add penalty' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'POST', path: '/admin/vendors/3/penalties', body: expect.objectContaining({ reason: 'other', amount: 75 }) }),
      ),
    );
  });

  it('hides waive and add actions from admins who can only view vendors', async () => {
    signInAs(restricted(['vendors.view']));
    mockApi(routes());
    renderApp('/vendor-penalties?vendor_id=3');
    await screen.findByTestId('penalty-total-out_of_stock');
    await screen.findByRole('option', { name: 'Spice Route Kitchen' });
    expect(screen.queryByRole('button', { name: 'Waive' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Add penalty/ })).toBeNull();
  });
});

describe('Vendor detail penalties', () => {
  beforeEach(() => signInAs());

  const routes = (extra: Record<string, unknown> = {}) => ({
    'GET /admin/orders': page([adminOrder({ subtotal: '1500.00' })]),
    'GET /admin/vendors/3': vendor,
    'GET /admin/vendor-penalty-rules': seededRules,
    'GET /admin/vendor-penalties': penaltyList(),
    'POST /admin/vendors/3/penalties': (c: ApiCall) => penalty({ id: 600, ...(c.body as object) }),
    ...extra,
  });

  it('shows the vendor penalties tab filtered to this vendor', async () => {
    const api = mockApi(routes());
    renderApp('/vendors/3?tab=penalties');
    expect(await screen.findByRole('heading', { name: 'Spice Route Kitchen' })).toBeInTheDocument();
    expect(screen.getByRole('tab', { name: 'penalties' })).toHaveAttribute('aria-selected', 'true');
    expect(await screen.findByTestId('penalty-total-store_closed')).toBeInTheDocument();
    expect(listCalls(api.calls)[0].query.vendor_id).toBe('3');
    expect(screen.getByRole('link', { name: 'VK-4401' })).toBeInTheDocument();
  });

  it('prefills the amount from the rule and posts a manual penalty', async () => {
    const api = mockApi(routes());
    renderApp('/vendors/3');
    await screen.findByRole('heading', { name: 'Spice Route Kitchen' });
    expect(screen.getByText('Spice Route MG Road')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: /Add penalty/ }));
    const dialog = await screen.findByRole('dialog', { name: 'Add penalty' });
    const amount = within(dialog).getByLabelText(/Amount/);
    await waitFor(() => expect(amount).toHaveValue(50)); // out_of_stock: fixed ₹50

    // Store closed without an order → minimum ₹50; with a ₹1,500 order → 10% = ₹150.
    await userEvent.selectOptions(within(dialog).getByLabelText(/Reason/), 'store_closed');
    expect(amount).toHaveValue(50);
    await userEvent.selectOptions(await within(dialog).findByLabelText(/Order/), '4401');
    expect(amount).toHaveValue(150);

    await userEvent.type(within(dialog).getByLabelText(/Description/), 'Marked open but did not accept');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add penalty' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          method: 'POST',
          path: '/admin/vendors/3/penalties',
          body: { reason: 'store_closed', amount: 150, description: 'Marked open but did not accept', order_id: 4401 },
        }),
      ),
    );
    expect(await screen.findByText('Penalty of ₹150 added to Spice Route Kitchen')).toBeInTheDocument();
    expect(screen.getByRole('tab', { name: 'penalties' })).toHaveAttribute('aria-selected', 'true');
  });

  it('requires an amount for "other" and rejects zero, negative, oversized and fractional-paise amounts', async () => {
    const api = mockApi(routes());
    renderApp('/vendors/3');
    await userEvent.click(await screen.findByRole('button', { name: /Add penalty/ }));
    const dialog = await screen.findByRole('dialog', { name: 'Add penalty' });
    await waitFor(() => expect(within(dialog).getByLabelText(/Amount/)).toHaveValue(50));

    await userEvent.selectOptions(within(dialog).getByLabelText(/Reason/), 'other');
    const amount = within(dialog).getByLabelText(/Amount/);
    expect(amount).toHaveValue(null); // admin enters the amount each time
    await userEvent.type(within(dialog).getByLabelText(/Description/), 'Wrong item sent');
    const submit = () => userEvent.click(within(dialog).getByRole('button', { name: 'Add penalty' }));

    await submit();
    expect(within(dialog).getByRole('alert')).toHaveTextContent('greater than ₹0');

    for (const [value, message] of [
      ['-20', 'greater than ₹0'],
      ['0', 'greater than ₹0'],
      ['999999', 'cannot exceed ₹50,000'],
      ['10.555', 'two decimal places'],
    ] as const) {
      await userEvent.clear(amount);
      await userEvent.type(amount, value);
      await submit();
      expect(within(dialog).getByRole('alert')).toHaveTextContent(message);
    }
    expect(api.calls.some((c) => c.method === 'POST')).toBe(false);

    await userEvent.clear(amount);
    await userEvent.type(amount, '120.50');
    await userEvent.clear(within(dialog).getByLabelText(/Description/));
    await submit();
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Describe what happened');
    expect(api.calls.some((c) => c.method === 'POST')).toBe(false);
  });

  it('shows the backend refusal, e.g. a second penalty on the same order', async () => {
    mockApi(
      routes({
        'POST /admin/vendors/3/penalties': respond(422, { success: false, message: 'Invalid', errors: { order_id: ['This order already has a penalty.'] } }),
      }),
    );
    renderApp('/vendors/3');
    await userEvent.click(await screen.findByRole('button', { name: /Add penalty/ }));
    const dialog = await screen.findByRole('dialog', { name: 'Add penalty' });
    await waitFor(() => expect(within(dialog).getByLabelText(/Amount/)).toHaveValue(50));
    await userEvent.type(within(dialog).getByLabelText(/Description/), 'Duplicate attempt');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add penalty' }));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('This order already has a penalty.');
  });
});

describe('Order detail penalty', () => {
  beforeEach(() => signInAs());

  it('adds a penalty tied to the expanded order with the capped percent amount', async () => {
    const order = adminOrder({ subtotal: '3000.00', vendor: { id: 3, business_name: 'Spice Route Kitchen', vendor_type: 'restaurant' }, items: [] });
    const api = mockApi({
      'GET /admin/orders': page([order]),
      'GET /admin/orders/4401': order,
      'GET /admin/vendor-penalty-rules': seededRules,
      'POST /admin/vendors/3/penalties': penalty({ id: 700 }),
    });
    renderApp('/orders');
    const row = (await screen.findByText('VK-4401')).closest('tr')!;
    await userEvent.click(within(row).getByRole('button', { name: 'Details' }));
    await userEvent.click(await screen.findByRole('button', { name: /Add penalty/ }));

    const dialog = await screen.findByRole('dialog', { name: 'Add penalty' });
    expect(within(dialog).getByText('Charge Spice Route Kitchen for VK-4401')).toBeInTheDocument();
    expect(within(dialog).queryByLabelText(/Order \(optional\)/)).toBeNull();
    await waitFor(() => expect(within(dialog).getByLabelText(/Amount/)).toHaveValue(50));
    await userEvent.selectOptions(within(dialog).getByLabelText(/Reason/), 'store_closed');
    expect(within(dialog).getByLabelText(/Amount/)).toHaveValue(200); // 10% of ₹3,000 capped at ₹200

    await userEvent.type(within(dialog).getByLabelText(/Description/), 'Closed during hours');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add penalty' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'POST', path: '/admin/vendors/3/penalties', body: { reason: 'store_closed', amount: 200, description: 'Closed during hours', order_id: 4401 } }),
      ),
    );
  });

  it('hides the action from admins without penalty permission', async () => {
    signInAs(restricted(['orders.view']));
    const order = adminOrder({ items: [] });
    mockApi({ 'GET /admin/orders': page([order]), 'GET /admin/orders/4401': order });
    renderApp('/orders');
    const row = (await screen.findByText('VK-4401')).closest('tr')!;
    await userEvent.click(within(row).getByRole('button', { name: 'Details' }));
    await screen.findByText('No items found for this order.');
    expect(screen.queryByRole('button', { name: /Add penalty/ })).toBeNull();
  });

  it('opens the orders screen pre-searched from a penalty link', async () => {
    const api = mockApi({ 'GET /admin/orders': page([adminOrder()]) });
    renderApp('/orders?search=VK-4401');
    await screen.findByText('VK-4401');
    expect(api.calls.some((c) => c.path === '/admin/orders' && c.query.search === 'VK-4401')).toBe(true);
  });
});

describe('Grocery item adjustment penalty', () => {
  beforeEach(() => signInAs());

  const groceryOrder = () =>
    adminOrder({
      order_type: 'grocery',
      service: 'grocery',
      vendor: { id: 3, business_name: 'Fresh Mart', vendor_type: 'grocery' },
      items: [{ id: 91, product_name: 'Amul Butter 500g', quantity: 2, unit_price: '280.00' }],
    });

  async function openAdjust(api: ReturnType<typeof mockApi>) {
    renderApp('/orders');
    const row = (await screen.findByText('VK-4401')).closest('tr')!;
    await userEvent.click(within(row).getByRole('button', { name: 'Details' }));
    await userEvent.click(await screen.findByRole('button', { name: /Adjust items/ }));
    const dialog = await screen.findByRole('dialog', { name: /Adjust items/ });
    await userEvent.clear(within(dialog).getByLabelText('Refund qty'));
    await userEvent.type(within(dialog).getByLabelText('Refund qty'), '1');
    return { dialog, api };
  }

  it('requires a reason code and sends out_of_stock only when the store was out of stock', async () => {
    const order = groceryOrder();
    const api = mockApi({
      'GET /admin/orders': page([order]),
      'GET /admin/orders/4401': order,
      'POST /admin/orders/4401/adjust-items': { refund_amount: '280.00', penalty: { id: 9, amount: '50.00' } },
    });
    const { dialog } = await openAdjust(api);
    const submit = within(dialog).getByRole('button', { name: 'Refund selected' });
    expect(submit).toBeDisabled(); // no reason chosen yet

    await userEvent.selectOptions(within(dialog).getByLabelText(/Why are these items refunded/), 'out_of_stock');
    expect(within(dialog).getByText(/charged its out-of-stock penalty/)).toBeInTheDocument();
    await userEvent.click(submit);
    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          method: 'POST',
          path: '/admin/orders/4401/adjust-items',
          body: expect.objectContaining({ reason_code: 'out_of_stock', reason: 'Out of stock at the store', items: [{ order_item_id: 91, quantity: 1 }] }),
        }),
      ),
    );
  });

  it('sends "missing" (no vendor penalty) instead of letting the backend guess from free text', async () => {
    const order = groceryOrder();
    const api = mockApi({
      'GET /admin/orders': page([order]),
      'GET /admin/orders/4401': order,
      'POST /admin/orders/4401/adjust-items': { refund_amount: '280.00', penalty: null },
    });
    const { dialog } = await openAdjust(api);
    await userEvent.selectOptions(within(dialog).getByLabelText(/Why are these items refunded/), 'missing');
    // Free text that mentions "unavailable" must not turn into an out-of-stock charge.
    await userEvent.type(within(dialog).getByLabelText(/Note/), 'Rider says item unavailable in bag');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Refund selected' }));
    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({
          path: '/admin/orders/4401/adjust-items',
          body: expect.objectContaining({ reason_code: 'missing', reason: 'Rider says item unavailable in bag' }),
        }),
      ),
    );
  });
});

describe('Reports penalties', () => {
  beforeEach(() => signInAs());

  const zero = { orders: 0, completed: 0, cancelled: 0, gmv: 0, commission: 0, refunds: 0, delivery_fees: 0, ride_fares: 0, partner_earnings: 0, driver_earnings: 0 };
  const report = (extra: Record<string, unknown> = {}) => ({
    filters: { from: '2026-10-21', to: '2026-11-19', service: null, vendor_id: null, zone_id: null },
    totals: zero,
    by_service: [],
    by_vendor: [],
    vendor_count: 0,
    by_zone: [],
    series: [],
    ...extra,
  });

  it('shows penalty count and amount by reason and offers the penalties CSV', async () => {
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/reports': report({ penalties: summary }),
      'GET /admin/reports/options': { vendors: [], zones: [] },
    });
    renderApp('/reports');

    const card = await screen.findByLabelText('Vendor penalties report');
    expect(within(card).getByText('3 applied · ₹300 · 1 waived (₹50)')).toBeInTheDocument();
    const closedRow = within(card).getByText('Store closed').closest('tr')!;
    expect(within(closedRow).getByText('₹200')).toBeInTheDocument();
    expect(within(within(card).getByText('Other issue').closest('tr')!).getByText('₹0')).toBeInTheDocument();
    expect(within(card).getByRole('link', { name: 'View all' })).toHaveAttribute('href', '/vendor-penalties');
    expect(screen.getByRole('option', { name: 'Vendor penalties' })).toHaveValue('penalties');
  });

  it('omits the card when the server sends no penalty data', async () => {
    mockApi({ 'GET /admin/orders': page([]), 'GET /admin/reports': report(), 'GET /admin/reports/options': { vendors: [], zones: [] } });
    renderApp('/reports');
    await screen.findByText(/figures are attributed/);
    expect(screen.queryByLabelText('Vendor penalties report')).toBeNull();
  });
});
