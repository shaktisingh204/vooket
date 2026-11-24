import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';
import {
  distanceDraftFromSettings,
  distanceSettingValues,
  validateDistanceDraft,
} from '@/components/settings/delivery-distance-rules-card';
import { describeGlobalRule } from '@/pages/zone-delivery-configurations';
import type { AdminSetting } from '@/typings/models';

const settings: AdminSetting[] = [
  { id: 1, group: 'general', key: 'platform_name', label: 'Platform Name', value: 'Vooket', type: 'text', sort_order: 1 },
  { id: 21, group: 'pricing_options', key: 'delivery_gst_on_weather_surcharge', label: 'Apply delivery GST to weather surcharge', value: '0', type: 'boolean', sort_order: 1 },
  { id: 22, group: 'pricing_options', key: 'gold_discount_applies', label: 'Gold discount applies', value: 'before_coupon', type: 'select', options: ['before_coupon', 'after_coupon'], sort_order: 2 },
  { id: 31, group: 'delivery_distance_rules', key: 'delivery_max_distance_km', label: 'Maximum delivery distance (km)', value: null, type: 'number', sort_order: 1 },
  { id: 32, group: 'delivery_distance_rules', key: 'delivery_extra_distance_after_km', label: 'Base delivery distance (km)', value: '7', type: 'number', sort_order: 2 },
  { id: 33, group: 'delivery_distance_rules', key: 'delivery_extra_distance_fee_per_km', label: 'Extra charge per km', value: '0', type: 'number', sort_order: 3 },
  { id: 34, group: 'delivery_distance_rules', key: 'delivery_cod_max_distance_km', label: 'Cash on delivery allowed within (km)', value: '5', type: 'number', sort_order: 4 },
];

const echo = (id: number) => (c: ApiCall) => ({ ...settings.find((s) => s.id === id), value: String((c.body as { value: string }).value) });

function puts(calls: ApiCall[]) {
  return calls.filter((c) => c.method === 'PUT').map((c) => ({ path: c.path, value: (c.body as { value: string }).value }));
}

describe('distance rule helpers', () => {
  it('reads blank as off and an extra charge of 0 as off', () => {
    const draft = distanceDraftFromSettings({ max: null, extraAfter: '7', extraFee: '0', cod: '5' });
    expect(draft.on).toEqual({ max: false, extra: false, cod: true });
  });

  it('saves a switched-off rule as blank and requires values for a rule that is on', () => {
    const draft = distanceDraftFromSettings({ max: '10', extraAfter: '7', extraFee: '12', cod: '5' });
    draft.on.cod = false;
    expect(distanceSettingValues(draft)).toEqual({ max: '10', extraAfter: '7', extraFee: '12', cod: '' });

    // A rule that was already off keeps what is stored.
    const stored = distanceDraftFromSettings({ max: null, extraAfter: '7', extraFee: '0', cod: '5' });
    expect(distanceSettingValues(stored, stored)).toEqual({ max: '', extraAfter: '7', extraFee: '0', cod: '5' });

    draft.values.max = '';
    draft.values.extraFee = '0';
    const errors = validateDistanceDraft(draft);
    expect(errors.max).toMatch(/switch the rule off/);
    expect(errors.extraFee).toMatch(/above ₹0/);
    expect(errors.cod).toBeUndefined();
  });

  it('describes the global default a zone follows', () => {
    expect(describeGlobalRule('max_delivery_distance', { max_delivery_distance_km: null })).toBe('off (no limit)');
    expect(describeGlobalRule('cod_radius', { cod_max_distance_km: 5 })).toBe('on, within 5 km');
    expect(describeGlobalRule('extra_distance_charge', { extra_distance_after_km: 7, extra_distance_fee_per_km: 0 })).toBe('off (no extra charge)');
    expect(describeGlobalRule('extra_distance_charge', { extra_distance_after_km: 7, extra_distance_fee_per_km: 10 })).toBe('on, ₹10/km after 7 km');
  });
});

describe('Settings → Pricing options', () => {
  beforeEach(() => signInAs());

  it('shows both options with plain-English help and saves the admin choice', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/app-settings': settings,
      'PUT /admin/app-settings/21': echo(21),
      'PUT /admin/app-settings/22': echo(22),
    });
    renderApp('/settings');

    const card = await screen.findByRole('group', { name: 'Pricing options' });
    const weather = within(card).getByRole('switch', { name: 'Apply delivery GST to weather surcharge' });
    expect(weather).toHaveAttribute('aria-checked', 'false');
    expect(within(card).getByText(/Gold free delivery never removes the weather surcharge or its GST/)).toBeInTheDocument();
    expect(within(card).getByRole('radio', { name: /Before coupon \(on full item total\)/ })).toBeChecked();
    // Not repeated as a generic settings group.
    expect(screen.queryByText('gold_discount_applies')).toBeNull();

    await userEvent.click(weather);
    await userEvent.click(within(card).getByRole('radio', { name: /After coupon \(on total after coupon\)/ }));
    await userEvent.click(within(card).getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(puts(api.calls)).toHaveLength(2));
    expect(puts(api.calls)).toEqual([
      { path: '/admin/app-settings/21', value: '1' },
      { path: '/admin/app-settings/22', value: 'after_coupon' },
    ]);
  });
});

describe('Settings → Delivery distance rules', () => {
  beforeEach(() => signInAs());

  it('turns each rule on or off with a switch; off is saved blank', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/app-settings': settings,
      'PUT /admin/app-settings/31': echo(31),
      'PUT /admin/app-settings/34': echo(34),
    });
    renderApp('/settings');

    const card = await screen.findByRole('group', { name: 'Delivery distance rules' });
    const max = within(card).getByRole('switch', { name: 'Maximum delivery distance' });
    const extra = within(card).getByRole('switch', { name: 'Extra charge per km after a distance' });
    const cod = within(card).getByRole('switch', { name: 'Cash on delivery radius' });
    expect(max).toHaveAttribute('aria-checked', 'false');
    expect(extra).toHaveAttribute('aria-checked', 'false');
    expect(cod).toHaveAttribute('aria-checked', 'true');
    expect(within(card).getByText('Off: no distance limit. Any outlet in the zone can deliver.')).toBeInTheDocument();

    await userEvent.click(max);
    await userEvent.type(within(card).getByLabelText('Deliver within'), '10');
    await userEvent.click(cod);
    expect(within(card).getByText('Off: cash on delivery is allowed at any distance.')).toBeInTheDocument();
    await userEvent.click(within(card).getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(puts(api.calls)).toHaveLength(2));
    expect(puts(api.calls)).toEqual([
      { path: '/admin/app-settings/31', value: '10' },
      { path: '/admin/app-settings/34', value: '' },
    ]);
  });

  it('blocks turning the extra charge on without a charge per km', async () => {
    const api = mockApi({ 'GET /admin/orders': page([]), 'GET /admin/app-settings': settings });
    renderApp('/settings');

    const card = await screen.findByRole('group', { name: 'Delivery distance rules' });
    await userEvent.click(within(card).getByRole('switch', { name: 'Extra charge per km after a distance' }));
    await userEvent.click(within(card).getByRole('button', { name: 'Save' }));

    expect(await within(card).findByText('Enter a charge above ₹0, or switch the rule off.')).toBeInTheDocument();
    expect(puts(api.calls)).toHaveLength(0);
  });
});

describe('Zone Delivery Configuration → distance rules', () => {
  beforeEach(() => signInAs());

  const values = {
    delivery_fee_per_km: 5,
    delivery_fee_paid_by_admin_per_km: 5,
    free_delivery_above: null,
    free_delivery_km: null,
    delivery_gst_percent: 18,
    partner_free_distance_earning: 20,
    packaging_charge: 0,
    handling_fee: 0,
    admin_fee_per_parcel: null,
    max_delivery_distance_km: 12,
    extra_distance_after_km: null,
    extra_distance_fee_per_km: null,
    cod_max_distance_km: null,
    distance_rules_off: ['cod_radius'],
  };
  const block = (saved: boolean) => ({ module: 'food', delivery_mode: 'standard', configured: saved, saved, values, global: { ...values, max_delivery_distance_km: null, distance_rules_off: [] } });

  it('shows follow-global / zone value / off per rule and saves the switched-off rules', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/zones/delivery-config-status': {
        zones: [{ id: 4, name: 'Balasore', is_active: true, food_enabled: true, grocery_enabled: true, configured: { food: true, grocery_instant: true, grocery_scheduled: true }, missing: [] }],
        missing_count: 0,
      },
      'GET /admin/zones/4/delivery-configs': {
        zone: { id: 4, name: 'Balasore' },
        configs: { food: block(true), grocery_instant: block(true), grocery_scheduled: block(true) },
        distance_defaults: { max_delivery_distance_km: 10, extra_distance_after_km: 7, extra_distance_fee_per_km: 10, cod_max_distance_km: 5 },
      },
      'PUT /admin/zones/4/delivery-configs': (c: ApiCall) => ({ config: {}, values: c.body }),
    });
    renderApp('/zone-delivery-configurations');

    const maxRule = await screen.findByRole('group', { name: 'Maximum delivery distance' });
    expect(within(maxRule).getByLabelText('Maximum delivery distance in this zone')).toHaveValue('zone');
    expect(within(maxRule).getByLabelText(/Maximum delivery distance \(km\)/)).toHaveValue('12');

    const extraRule = screen.getByRole('group', { name: 'Extra charge per km after a distance' });
    const extraMode = within(extraRule).getByLabelText('Extra charge per km after a distance in this zone');
    expect(extraMode).toHaveValue('global');
    expect(within(extraRule).getByText('Uses the global setting: on, ₹10/km after 7 km.')).toBeInTheDocument();

    const codRule = screen.getByRole('group', { name: 'Cash on delivery radius' });
    expect(within(codRule).getByLabelText('Cash on delivery radius in this zone')).toHaveValue('off');
    expect(within(codRule).getByText(/Off in this zone: cash on delivery at any distance/)).toBeInTheDocument();

    await userEvent.selectOptions(extraMode, 'off');
    await userEvent.click(screen.getByRole('button', { name: /Save changes/ }));

    const put = await waitForCall(api.calls, 'PUT', '/admin/zones/4/delivery-configs');
    expect(put.body).toEqual(
      expect.objectContaining({
        max_delivery_distance_km: 12,
        extra_distance_after_km: null,
        extra_distance_fee_per_km: null,
        cod_max_distance_km: null,
        distance_rules_off: ['extra_distance_charge', 'cod_radius'],
      }),
    );
  });

  it('opens zones saved before the switches (extra ₹0/km, one extra value, COD 0 km) without blocking the save', async () => {
    const legacy = (extra: Record<string, number | null>) => ({
      module: 'food',
      delivery_mode: 'standard',
      configured: true,
      saved: true,
      values: { ...values, distance_rules_off: [], ...extra },
      global: { ...values, max_delivery_distance_km: null, distance_rules_off: [] },
    });
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/zones/delivery-config-status': {
        zones: [{ id: 4, name: 'Balasore', is_active: true, food_enabled: true, grocery_enabled: true, configured: { food: true, grocery_instant: true, grocery_scheduled: true }, missing: [] }],
        missing_count: 0,
      },
      'GET /admin/zones/4/delivery-configs': {
        zone: { id: 4, name: 'Balasore' },
        configs: {
          food: legacy({ extra_distance_after_km: 3, extra_distance_fee_per_km: 0, cod_max_distance_km: 0 }),
          grocery_instant: block(true),
          grocery_scheduled: block(true),
        },
        distance_defaults: { extra_distance_after_km: 7, extra_distance_fee_per_km: 10 },
      },
      'PUT /admin/zones/4/delivery-configs': (c: ApiCall) => ({ config: {}, values: c.body }),
    });
    renderApp('/zone-delivery-configurations');

    // ₹0 per extra km already meant "no extra charge": it opens as off.
    const extraRule = await screen.findByRole('group', { name: 'Extra charge per km after a distance' });
    expect(within(extraRule).getByLabelText('Extra charge per km after a distance in this zone')).toHaveValue('off');
    // COD radius 0 km (online payment only) is still a valid zone value.
    const codRule = screen.getByRole('group', { name: 'Cash on delivery radius' });
    expect(within(codRule).getByLabelText('Cash on delivery radius in this zone')).toHaveValue('zone');

    // An unrelated edit must save without touching the distance rules.
    const maxInput = within(screen.getByRole('group', { name: 'Maximum delivery distance' })).getByLabelText(/Maximum delivery distance \(km\)/);
    await userEvent.clear(maxInput);
    await userEvent.type(maxInput, '13');
    await userEvent.click(screen.getByRole('button', { name: /Save changes/ }));
    const put = await waitForCall(api.calls, 'PUT', '/admin/zones/4/delivery-configs');
    expect(put.body).toEqual(
      expect.objectContaining({
        extra_distance_after_km: null,
        extra_distance_fee_per_km: null,
        max_delivery_distance_km: 13,
        cod_max_distance_km: 0,
        distance_rules_off: ['extra_distance_charge'],
      }),
    );
  });

  it('keeps a blank second value of the extra charge following the global one', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/zones/delivery-config-status': {
        zones: [{ id: 4, name: 'Balasore', is_active: true, food_enabled: true, grocery_enabled: true, configured: { food: true, grocery_instant: true, grocery_scheduled: true }, missing: [] }],
        missing_count: 0,
      },
      'GET /admin/zones/4/delivery-configs': {
        zone: { id: 4, name: 'Balasore' },
        configs: {
          food: { ...block(true), values: { ...values, extra_distance_fee_per_km: 15 } },
          grocery_instant: block(true),
          grocery_scheduled: block(true),
        },
        distance_defaults: { extra_distance_after_km: 7, extra_distance_fee_per_km: 10 },
      },
      'PUT /admin/zones/4/delivery-configs': (c: ApiCall) => ({ config: {}, values: c.body }),
    });
    renderApp('/zone-delivery-configurations');

    const extraRule = await screen.findByRole('group', { name: 'Extra charge per km after a distance' });
    expect(within(extraRule).getByLabelText('Extra charge per km after a distance in this zone')).toHaveValue('zone');
    expect(within(extraRule).getByLabelText(/Base delivery distance \(km\)/)).toHaveAttribute('placeholder', 'Blank: global 7 km');

    // An unrelated edit must save without touching the distance rules.
    const maxInput = within(screen.getByRole('group', { name: 'Maximum delivery distance' })).getByLabelText(/Maximum delivery distance \(km\)/);
    await userEvent.clear(maxInput);
    await userEvent.type(maxInput, '13');
    await userEvent.click(screen.getByRole('button', { name: /Save changes/ }));
    const put = await waitForCall(api.calls, 'PUT', '/admin/zones/4/delivery-configs');
    expect(put.body).toEqual(expect.objectContaining({ extra_distance_after_km: null, extra_distance_fee_per_km: 15 }));
  });

  it('asks for a value when a rule is set for the zone', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/zones/delivery-config-status': {
        zones: [{ id: 4, name: 'Balasore', is_active: true, food_enabled: true, grocery_enabled: true, configured: { food: true, grocery_instant: true, grocery_scheduled: true }, missing: [] }],
        missing_count: 0,
      },
      'GET /admin/zones/4/delivery-configs': {
        zone: { id: 4, name: 'Balasore' },
        configs: { food: block(true), grocery_instant: block(true), grocery_scheduled: block(true) },
        distance_defaults: {},
      },
    });
    renderApp('/zone-delivery-configurations');

    const codRule = await screen.findByRole('group', { name: 'Cash on delivery radius' });
    await userEvent.selectOptions(within(codRule).getByLabelText('Cash on delivery radius in this zone'), 'zone');
    await userEvent.click(screen.getByRole('button', { name: /Save changes/ }));

    expect(await within(codRule).findByText(/Enter a value, or choose "Follow global setting"/)).toBeInTheDocument();
    expect(api.calls.some((c) => c.method === 'PUT')).toBe(false);
  });
});

async function waitForCall(calls: ApiCall[], method: string, path: string): Promise<ApiCall> {
  let call: ApiCall | undefined;
  await waitFor(() => {
    call = calls.find((c) => c.method === method && c.path === path);
    expect(call).toBeDefined();
  });
  return call as ApiCall;
}
