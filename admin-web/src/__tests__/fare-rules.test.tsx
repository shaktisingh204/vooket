import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page, zone } from '@/test/fixtures';
import { commissionLabel, commissionPreview, commissionSplit, groupRulesByZone } from '@/pages/fare-rules';
import type { AdminFareRule } from '@/typings/models';

const vehicleTypes = [
  { id: 1, name: 'Bike', code: 'bike', is_active: true },
  { id: 2, name: 'Cab Mini', code: 'cab_mini', is_active: true },
];

const jaipur = zone({ id: 7, name: 'Jaipur Central', code: 'JAI-C', city: 'Jaipur' });
const delhi = zone({ id: 9, name: 'Delhi NCR', code: 'DEL', city: 'Delhi' });

/** A fare rule as the API presents it (decimals as strings, zone and effective commission attached). */
function rule(overrides: Partial<AdminFareRule> = {}): AdminFareRule {
  const vt = vehicleTypes.find((v) => v.id === (overrides.vehicle_type_id ?? 2))!;
  return {
    id: 1,
    vehicle_type_id: vt.id,
    vehicle_type: { id: vt.id, name: vt.name, code: vt.code },
    zone_id: null,
    zone: null,
    zone_name: 'All zones (global)',
    is_global: true,
    city: null,
    base_fare: '50.00',
    per_km: '10.00',
    per_minute: '1.00',
    minimum_fare: '60.00',
    booking_fee: '10.00',
    platform_fee: '5.00',
    tax_rate: '5.00',
    commission_percent: null,
    driver_earn_percent: null,
    commission_override_applies: false,
    effective_commission_percent: 20,
    commission_source: 'app_settings',
    global_commission_percent: 20,
    is_active: true,
    ...overrides,
  };
}

const globalCab = rule({ id: 1 });
const jaipurCab = rule({
  id: 2,
  zone_id: '7',
  zone: { id: 7, name: 'Jaipur Central' },
  zone_name: 'Jaipur Central',
  is_global: false,
  base_fare: '120.00',
  commission_percent: 12,
  driver_earn_percent: 88,
  commission_override_applies: true,
  driver_commission_percent: 12,
  effective_commission_percent: 12,
  commission_source: 'zone_fare_rule',
});
const delhiBike = rule({
  id: 3,
  vehicle_type_id: 1,
  zone_id: '9',
  zone: { id: 9, name: 'Delhi NCR' },
  zone_name: 'Delhi NCR',
  is_global: false,
});

const routes = (extra: Record<string, unknown> = {}) => ({
  'GET /admin/orders': page([]),
  'GET /admin/vehicle-types': vehicleTypes,
  'GET /admin/zones': page([jaipur, delhi]),
  'GET /admin/fare-rules': [jaipurCab, delhiBike, globalCab],
  'POST /admin/fare-rules/preview': { currency: 'INR', base_fare: 0, distance_charge: 0, time_charge: 0, booking_fee: 0, platform_fee: 0, tax_amount: 0, subtotal: 0, estimated_fare: 0 },
  ...extra,
});

const rowOf = (id: number) => screen.getByTestId(`fare-rule-${id}`);

describe('fare rule helpers', () => {
  it('labels the effective commission: the zone rule own % or the global setting', () => {
    expect(commissionLabel(jaipurCab, 20)).toBe('12%');
    expect(commissionLabel(delhiBike, 20)).toBe('Global (20%)');
    expect(commissionLabel({ ...globalCab, global_commission_percent: undefined }, 15)).toBe('Global (15%)');
    expect(commissionLabel({ ...globalCab, global_commission_percent: undefined }, null)).toBe('Global setting');
  });

  it('splits a fare into commission and driver share', () => {
    expect(commissionSplit(200, 12)).toEqual({ commission: 24, driver: 176 });
    expect(commissionSplit(200, 12.25)).toEqual({ commission: 24.5, driver: 175.5 });
    expect(commissionPreview(12)).toBe('On a ₹200 fare: commission ₹24, driver ₹176');
    expect(commissionPreview(null)).toBeNull();
    expect(commissionPreview(120)).toBeNull();
  });

  it('groups global rules first, then zones by name', () => {
    expect(groupRulesByZone([jaipurCab, delhiBike, globalCab]).map((g) => g.label)).toEqual([
      'All zones (global)',
      'Delhi NCR',
      'Jaipur Central',
    ]);
  });
});

describe('Fare rules page', () => {
  beforeEach(() => signInAs());

  it('shows zone names, groups by zone and the effective commission', async () => {
    mockApi(routes());
    renderApp('/fare-rules');

    await screen.findByTestId('fare-rule-2');
    expect(within(rowOf(1)).getByText('All zones (global)')).toBeInTheDocument();
    expect(within(rowOf(1)).getByText('Global (20%)')).toBeInTheDocument();
    expect(within(rowOf(2)).getByText('Jaipur Central')).toBeInTheDocument();
    expect(within(rowOf(2)).getByText('12%')).toBeInTheDocument();
    expect(within(rowOf(3)).getByText('Global (20%)')).toBeInTheDocument();

    const order = screen.getAllByTestId(/^fare-rule-/).map((row) => row.getAttribute('data-testid'));
    expect(order).toEqual(['fare-rule-1', 'fare-rule-3', 'fare-rule-2']);
  });

  it('filters by zone: global only or one zone', async () => {
    mockApi(routes());
    renderApp('/fare-rules');
    await screen.findByTestId('fare-rule-2');

    await userEvent.selectOptions(screen.getByLabelText('Zone'), 'global');
    expect(screen.getByTestId('fare-rule-1')).toBeInTheDocument();
    expect(screen.queryByTestId('fare-rule-2')).toBeNull();

    await userEvent.selectOptions(screen.getByLabelText('Zone'), '7');
    expect(screen.getByTestId('fare-rule-2')).toBeInTheDocument();
    expect(screen.queryByTestId('fare-rule-1')).toBeNull();
    expect(screen.queryByTestId('fare-rule-3')).toBeNull();
  });

  it('creates a zone rule from the zone dropdown with its own commission', async () => {
    const api = mockApi(routes({ 'POST /admin/fare-rules': (c: ApiCall) => ({ ...jaipurCab, id: 10, ...(c.body as object) }) }));
    renderApp('/fare-rules');
    await screen.findByTestId('fare-rule-2');

    await userEvent.click(screen.getByRole('button', { name: /New rule/ }));
    const dialog = await screen.findByRole('dialog');
    const zoneSelect = within(dialog).getByLabelText('Zone');
    expect(within(zoneSelect).getAllByRole('option').map((o) => o.textContent)).toEqual(['All zones (global)', 'Delhi NCR', 'Jaipur Central']);

    // The global rule always uses the global commission.
    const commission = within(dialog).getByLabelText('Commission (%)');
    expect(commission).toBeDisabled();
    expect(within(dialog).getByText(/always uses the ride commission setting \(20%\)/)).toBeInTheDocument();

    await userEvent.selectOptions(zoneSelect, '7');
    expect(commission).toBeEnabled();
    expect(within(dialog).getByText(/Our commission on the fare in this zone; driver earns the rest/)).toBeInTheDocument();
    expect(within(dialog).getByTestId('commission-preview')).toHaveTextContent('On a ₹200 fare: commission ₹40, driver ₹160');

    await userEvent.type(commission, '12');
    expect(within(dialog).getByTestId('commission-preview')).toHaveTextContent('On a ₹200 fare: commission ₹24, driver ₹176');

    const fields = within(dialog).getAllByRole('spinbutton');
    for (const [index, value] of ['80', '15', '2', '80'].entries()) await userEvent.type(fields[index]!, value);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create rule' }));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/admin/fare-rules')).toBe(true));
    const body = api.calls.find((c) => c.method === 'POST' && c.path === '/admin/fare-rules')!.body as Record<string, unknown>;
    expect(body).toEqual(expect.objectContaining({ vehicle_type_id: 1, zone_id: 7, commission_percent: 12, base_fare: '80' }));
  });

  it('rejects a commission above 100 before saving', async () => {
    mockApi(routes());
    renderApp('/fare-rules');
    await screen.findByTestId('fare-rule-2');
    await userEvent.click(within(rowOf(2)).getByRole('button', { name: 'Edit rule' }));
    const dialog = await screen.findByRole('dialog');

    expect(within(dialog).getByLabelText('Zone')).toHaveValue('7');
    const commission = within(dialog).getByLabelText('Commission (%)');
    expect(commission).toHaveValue(12);
    await userEvent.clear(commission);
    await userEvent.type(commission, '150');
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Commission must be between 0 and 100.');
    expect(within(dialog).getByRole('button', { name: 'Save changes' })).toBeDisabled();
  });

  it('sets up zone pricing by copying rules into a zone', async () => {
    const api = mockApi(
      routes({
        'POST /admin/fare-rules/copy-to-zone': respond(201, {
          success: true,
          message: '1 created, 0 updated, 0 skipped',
          data: { zone: { id: 9, name: 'Delhi NCR' }, source: { id: 7, name: 'Jaipur Central' }, created: [], updated: [], skipped: [] },
        }),
      })
    );
    renderApp('/fare-rules');
    await screen.findByTestId('fare-rule-2');

    await userEvent.click(screen.getByRole('button', { name: /Set up zone pricing/ }));
    const dialog = await screen.findByRole('dialog');
    const copy = within(dialog).getByRole('button', { name: 'Copy rules to zone' });
    expect(copy).toBeDisabled();

    await userEvent.selectOptions(within(dialog).getByLabelText('Zone'), '9');
    // Delhi already has a rule; Jaipur has its own rules to copy from.
    expect(within(dialog).getByText('This zone already has 1 active rule.')).toBeInTheDocument();
    await userEvent.selectOptions(within(dialog).getByLabelText('Copy fares from'), '7');
    await userEvent.click(within(dialog).getByLabelText('Bike'));
    await userEvent.type(within(dialog).getByLabelText('Commission (%)'), '15');
    expect(within(dialog).getByText('On a ₹200 fare: commission ₹30, driver ₹170')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByLabelText(/Replace existing rules/));
    await userEvent.click(copy);

    await waitFor(() => expect(api.calls.some((c) => c.path === '/admin/fare-rules/copy-to-zone')).toBe(true));
    expect(api.calls.find((c) => c.path === '/admin/fare-rules/copy-to-zone')!.body).toEqual({
      zone_id: 9,
      source_zone_id: 7,
      vehicle_type_ids: [2],
      overwrite: true,
      commission_percent: 15,
    });
    expect(await screen.findByText(/Zone pricing for Delhi NCR: 1 created, 0 updated, 0 skipped/)).toBeInTheDocument();
  });

  it('shows the server error when the zone setup fails', async () => {
    mockApi(
      routes({
        'POST /admin/fare-rules/copy-to-zone': respond(422, { success: false, message: 'There are no active fare rules to copy from the global rules.' }),
      })
    );
    renderApp('/fare-rules');
    await screen.findByTestId('fare-rule-2');

    await userEvent.click(screen.getByRole('button', { name: /Set up zone pricing/ }));
    const dialog = await screen.findByRole('dialog');
    await userEvent.selectOptions(within(dialog).getByLabelText('Zone'), '7');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Copy rules to zone' }));

    expect(await screen.findByText('There are no active fare rules to copy from the global rules.')).toBeInTheDocument();
  });
});
