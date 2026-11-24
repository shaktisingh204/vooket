import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';
import { validateRingMinutes } from '@/components/settings/vendor-ring-duration-card';
import type { AdminSetting } from '@/typings/models';

const settings: AdminSetting[] = [
  { id: 1, group: 'general', key: 'platform_name', label: 'Platform Name', value: 'Vooket', type: 'text', sort_order: 1 },
  {
    id: 7,
    group: 'vendor',
    key: 'vendor_new_order_ring_minutes',
    label: 'New Order Ring (minutes)',
    help_text: 'How long the store panel and store app keep ringing.',
    value: '5',
    type: 'number',
    sort_order: 20,
  },
];

function routes(extra: Record<string, unknown> = {}) {
  return {
    'GET /admin/orders': page([]),
    'GET /admin/app-settings': settings,
    ...extra,
  };
}

describe('validateRingMinutes', () => {
  it('accepts whole minutes from 1 to 30 only', () => {
    expect(validateRingMinutes('1')).toBeNull();
    expect(validateRingMinutes('30')).toBeNull();
    expect(validateRingMinutes(' 12 ')).toBeNull();
    expect(validateRingMinutes('')).not.toBeNull();
    expect(validateRingMinutes('0')).toMatch(/between 1 and 30/);
    expect(validateRingMinutes('31')).toMatch(/between 1 and 30/);
    expect(validateRingMinutes('2.5')).toMatch(/whole number/);
  });
});

describe('Settings → Vendor alerts', () => {
  beforeEach(() => signInAs());

  it('shows the ring duration in its own card with the helper text', async () => {
    mockApi(routes());
    renderApp('/settings');

    const card = await screen.findByRole('group', { name: 'Vendor alerts' });
    expect(within(card).getByLabelText('New order ring duration (minutes)')).toHaveValue(5);
    expect(within(card).getByText("New orders ring on the vendor's screen until accepted, for up to 5 minutes.")).toBeInTheDocument();
    // Not duplicated as a generic field in the vendor group card.
    expect(screen.queryByText('vendor_new_order_ring_minutes')).toBeNull();
  });

  it('saves a valid duration to the app setting', async () => {
    const api = mockApi(
      routes({ 'PUT /admin/app-settings/7': (c: ApiCall) => ({ ...settings[1], value: String((c.body as { value: string }).value) }) }),
    );
    renderApp('/settings');

    const card = await screen.findByRole('group', { name: 'Vendor alerts' });
    const input = within(card).getByLabelText('New order ring duration (minutes)');
    await userEvent.clear(input);
    await userEvent.type(input, '12');
    expect(within(card).getByText(/for up to 12 minutes\./)).toBeInTheDocument();
    await userEvent.click(within(card).getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'PUT')).toBe(true));
    expect(api.calls.find((c) => c.method === 'PUT')).toMatchObject({ path: '/admin/app-settings/7', body: { value: '12' } });
  });

  it('blocks a duration outside 1–30 minutes without calling the API', async () => {
    const api = mockApi(routes());
    renderApp('/settings');

    const card = await screen.findByRole('group', { name: 'Vendor alerts' });
    const input = within(card).getByLabelText('New order ring duration (minutes)');
    await userEvent.clear(input);
    await userEvent.type(input, '45');
    await userEvent.click(within(card).getByRole('button', { name: 'Save' }));

    expect(await within(card).findByRole('alert')).toHaveTextContent('Choose between 1 and 30 minutes.');
    expect(api.calls.some((c) => c.method === 'PUT')).toBe(false);
  });
});
