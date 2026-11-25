import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond, type ApiCall } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';
import { filterPermissions, groupState, moduleLabel } from '@/pages/roles';
import type { AdminPermission } from '@/typings/models';

const catalog: AdminPermission[] = [
  { id: 1, name: 'Analytics View', slug: 'analytics.view', module: 'analytics' },
  { id: 2, name: 'Analytics Export', slug: 'analytics.export', module: 'analytics' },
  { id: 3, name: 'Audit_logs View', slug: 'audit_logs.view', module: 'audit_logs' },
  { id: 4, name: 'Payouts Export', slug: 'payouts.export', module: 'payouts' },
  { id: 5, name: 'Payouts Refund', slug: 'payouts.refund', module: 'payouts' },
];

const roles = [
  { id: 1, name: 'Super Admin', slug: 'super_admin', is_system: true, users_count: 1, permissions: catalog.map(({ id, slug }) => ({ id, slug })) },
  { id: 9, name: 'Office Cordinatior', slug: 'office-cordinatior', description: null, is_system: false, users_count: 2, permissions: [{ id: 4, slug: 'payouts.export' }] },
];

const detail = (id: number) => ({
  role: { ...roles.find((r) => r.id === id), permissions: catalog.filter((p) => roles.find((r) => r.id === id)?.permissions.some((rp) => rp.id === p.id)) },
  permissions: catalog,
});

describe('role permission helpers', () => {
  it('labels groups, filters by name, key or group and reports the group state', () => {
    expect(moduleLabel('audit_logs')).toBe('Audit logs');
    expect(filterPermissions(catalog, 'EXPORT').map((p) => p.id)).toEqual([2, 4]);
    expect(filterPermissions(catalog, 'audit logs').map((p) => p.id)).toEqual([3]);
    expect(filterPermissions(catalog, '  ')).toHaveLength(5);
    const payouts = catalog.filter((p) => p.module === 'payouts');
    expect(groupState(payouts, new Set())).toBe('none');
    expect(groupState(payouts, new Set([4]))).toBe('some');
    expect(groupState(payouts, new Set([4, 5]))).toBe('all');
  });
});

describe('Roles & permissions page', () => {
  beforeEach(() => signInAs());

  it('renames a role, selects a whole group and saves', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/roles': roles,
      'GET /admin/roles/9': detail(9),
      'PUT /admin/roles/9': (c: ApiCall) => ({ ...roles[1], ...(c.body as object) }),
      'PUT /admin/roles/9/permissions': (c: ApiCall) => ({ ...roles[1], permissions: c.body }),
    });
    renderApp('/roles');

    await userEvent.click(await screen.findByRole('button', { name: 'Edit Office Cordinatior' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByRole('heading', { name: 'Edit role · Office Cordinatior' })).toBeInTheDocument();

    const payoutsAll = await within(dialog).findByRole('checkbox', { name: 'Select all Payouts' });
    expect((payoutsAll as HTMLInputElement).indeterminate).toBe(true);
    expect(payoutsAll).toHaveAttribute('aria-checked', 'mixed');
    await userEvent.click(payoutsAll);
    expect((payoutsAll as HTMLInputElement).indeterminate).toBe(false);
    expect(payoutsAll).toBeChecked();

    const name = within(dialog).getByLabelText('Role name (designation)');
    await userEvent.clear(name);
    await userEvent.type(name, 'Office Coordinator');
    // The title keeps the saved name until the change is saved.
    expect(within(dialog).getByRole('heading', { name: 'Edit role · Office Cordinatior' })).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save role' }));

    const rename = await waitForCall(api.calls, 'PUT', '/admin/roles/9');
    expect(rename.body).toEqual({ name: 'Office Coordinator', description: null });
    const perms = await waitForCall(api.calls, 'PUT', '/admin/roles/9/permissions');
    expect((perms.body as { permissions: number[] }).permissions.sort()).toEqual([4, 5]);
  });

  it('searches permissions and selects or clears only what is shown', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/roles': roles,
      'GET /admin/roles/9': detail(9),
      'PUT /admin/roles/9/permissions': (c: ApiCall) => ({ ...roles[1], permissions: c.body }),
    });
    renderApp('/roles');

    await userEvent.click(await screen.findByRole('button', { name: 'Edit Office Cordinatior' }));
    const dialog = await screen.findByRole('dialog');
    await within(dialog).findByRole('checkbox', { name: 'Select all Analytics' });

    await userEvent.type(within(dialog).getByRole('searchbox', { name: 'Search permissions' }), 'analytics');
    expect(within(dialog).queryByRole('checkbox', { name: 'Select all Payouts' })).toBeNull();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Select all shown' }));
    expect(within(dialog).getByText('3 of 5 permissions selected')).toBeInTheDocument();

    await userEvent.clear(within(dialog).getByRole('searchbox', { name: 'Search permissions' }));
    await userEvent.type(within(dialog).getByRole('searchbox', { name: 'Search permissions' }), 'nothing-like-this');
    expect(within(dialog).getByText(/No permissions match/)).toBeInTheDocument();
    await userEvent.clear(within(dialog).getByRole('searchbox', { name: 'Search permissions' }));

    await userEvent.click(within(dialog).getByRole('button', { name: 'Select all' }));
    expect(within(dialog).getByText('5 of 5 permissions selected')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Clear all' }));
    expect(within(dialog).getByText('0 of 5 permissions selected')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save role' }));

    const perms = await waitForCall(api.calls, 'PUT', '/admin/roles/9/permissions');
    expect(perms.body).toEqual({ permissions: [] });
    // The name did not change, so no rename request is sent.
    expect(api.calls.some((c) => c.method === 'PUT' && c.path === '/admin/roles/9')).toBe(false);
  });

  it('starts a new role with nothing ticked and needs a name', async () => {
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/roles': roles,
      'GET /admin/roles/1': detail(1),
      'POST /admin/roles': (c: ApiCall) => ({ id: 10, slug: 'store-auditor', ...(c.body as object) }),
      'PUT /admin/roles/10/permissions': (c: ApiCall) => c.body,
    });
    renderApp('/roles');

    await userEvent.click(await screen.findByRole('button', { name: /New role/ }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByRole('heading', { name: 'New role' })).toBeInTheDocument();
    expect(await within(dialog).findByText('0 of 5 permissions selected')).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Save role' })).toBeDisabled();

    await userEvent.type(within(dialog).getByLabelText('Role name (designation)'), 'Store Auditor');
    await userEvent.click(within(dialog).getByRole('checkbox', { name: 'Select all Audit logs' }));
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save role' }));

    const post = await waitForCall(api.calls, 'POST', '/admin/roles');
    expect(post.body).toEqual({ name: 'Store Auditor' });
    const perms = await waitForCall(api.calls, 'PUT', '/admin/roles/10/permissions');
    expect(perms.body).toEqual({ permissions: [3] });
  });
});

describe('Roles editor when the permission catalog fails', () => {
  beforeEach(() => signInAs());

  it('shows a retry and never saves an empty permission list over the role', async () => {
    let fail = true;
    const api = mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/roles': roles,
      'GET /admin/roles/9': () => (fail ? respond(500, { success: false, message: 'Server down' }) : detail(9)),
      'PUT /admin/roles/9/permissions': (c: ApiCall) => ({ ...roles[1], permissions: c.body }),
    });
    renderApp('/roles');

    await userEvent.click(await screen.findByRole('button', { name: 'Edit Office Cordinatior' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText(/Could not load permissions/)).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Save role' })).toBeDisabled();

    fail = false;
    await userEvent.click(within(dialog).getByRole('button', { name: /Retry/ }));
    const payoutsAll = await within(dialog).findByRole('checkbox', { name: 'Select all Payouts' });
    expect(payoutsAll).toHaveAttribute('aria-checked', 'mixed');
    expect(within(dialog).getByText('1 of 5 permissions selected')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save role' }));

    const perms = await waitForCall(api.calls, 'PUT', '/admin/roles/9/permissions');
    expect(perms.body).toEqual({ permissions: [4] });
  });

  it('drops a late catalog response for a role that is no longer open', async () => {
    let releaseFirst: () => void = () => {};
    const firstGate = new Promise<void>((resolve) => {
      releaseFirst = resolve;
    });
    mockApi({
      'GET /admin/orders': page([]),
      'GET /admin/roles': roles,
      'GET /admin/roles/1': async () => {
        await firstGate;
        return detail(1);
      },
      'GET /admin/roles/9': detail(9),
    });
    renderApp('/roles');

    await userEvent.click(await screen.findByRole('button', { name: 'Edit Super Admin' }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Close' }));
    await userEvent.click(screen.getByRole('button', { name: 'Edit Office Cordinatior' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('1 of 5 permissions selected')).toBeInTheDocument();

    releaseFirst();
    await new Promise((r) => setTimeout(r, 20));
    expect(within(dialog).getByRole('heading', { name: 'Edit role · Office Cordinatior' })).toBeInTheDocument();
    expect(within(dialog).getByText('1 of 5 permissions selected')).toBeInTheDocument();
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
