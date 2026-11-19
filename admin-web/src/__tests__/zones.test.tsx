import { describe, expect, it, beforeEach, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page, zone } from '@/test/fixtures';

const base = {
  'GET /admin/orders': page([]),
  'GET /config/maps': { public_key: null },
};

describe('Admin service zones', () => {
  beforeEach(() => signInAs());

  it('lists zones with their coverage and delivery-config state', async () => {
    const api = mockApi({ ...base, 'GET /admin/zones': page([zone(), zone({ id: 2, name: 'Kota North', code: 'KOT-N', city: 'Kota', is_active: false, delivery_configs_count: 0 })]) });
    renderApp('/zones');

    expect(await screen.findByRole('heading', { name: 'Service Zones' })).toBeInTheDocument();
    const jaipur = (await screen.findByText('Jaipur Central')).closest('tr')!;
    expect(within(jaipur).getByText('Active')).toBeInTheDocument();
    expect(within(jaipur).getByText('3/3 configured')).toBeInTheDocument();
    const kota = screen.getByText('Kota North').closest('tr')!;
    expect(within(kota).getByText('Inactive')).toBeInTheDocument();
    expect(within(kota).getByText('Setup required')).toBeInTheDocument();
    expect(screen.getByText(/Google Maps browser key not configured/)).toBeInTheDocument();
    expect(api.calls).toContainEqual(expect.objectContaining({ path: '/admin/zones', query: { page: '1', per_page: '25' } }));
  });

  it('creates a zone from the form', async () => {
    const api = mockApi({ ...base, 'GET /admin/zones': page([zone()]), 'POST /admin/zones': zone({ id: 3, name: 'Udaipur Old City' }) });
    renderApp('/zones');
    await screen.findByText('Jaipur Central');

    await userEvent.click(screen.getByRole('button', { name: /New zone/ }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByRole('button', { name: 'Create zone' })).toBeDisabled();
    await userEvent.type(within(dialog).getByPlaceholderText('e.g. Jaipur Central'), 'Udaipur Old City');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create zone' }));

    await waitFor(() =>
      expect(api.calls).toContainEqual(
        expect.objectContaining({ method: 'POST', path: '/admin/zones', body: expect.objectContaining({ name: 'Udaipur Old City' }) }),
      ),
    );
    expect(await screen.findByText('Zone created')).toBeInTheDocument();
  });

  it('toggles a zone and reports a refused delete', async () => {
    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
    const api = mockApi({
      ...base,
      'GET /admin/zones': page([zone()]),
      'POST /admin/zones/1/toggle': zone({ is_active: false }),
      'DELETE /admin/zones/1': respond(422, { success: false, message: 'Zone still has active restaurants.' }),
    });
    renderApp('/zones');
    const row = (await screen.findByText('Jaipur Central')).closest('tr')!;

    await userEvent.click(within(row).getByTitle('Disable'));
    await waitFor(() => expect(api.calls).toContainEqual(expect.objectContaining({ method: 'POST', path: '/admin/zones/1/toggle' })));

    await userEvent.click(within(row).getByTitle('Delete zone'));
    expect(confirm).toHaveBeenCalledWith('Delete zone Jaipur Central?');
    expect(await screen.findByText('Zone still has active restaurants.')).toBeInTheDocument();
    expect(screen.getByText('Jaipur Central')).toBeInTheDocument();
  });

  it('shows the empty state when the search matches nothing', async () => {
    mockApi({ ...base, 'GET /admin/zones': page([]) });
    renderApp('/zones');
    expect(await screen.findByText('No zones match your search.')).toBeInTheDocument();
  });
});
