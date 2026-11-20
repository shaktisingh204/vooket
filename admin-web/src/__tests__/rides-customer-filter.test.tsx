import { describe, expect, it, beforeEach } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import { page } from '@/test/fixtures';

describe('Admin rides customer filter', () => {
  beforeEach(() => signInAs());

  it('lists one customer\'s rides from ?user_id= and clears the filter', async () => {
    const api = mockApi({ 'GET /admin/rides': page([]), 'GET /admin/orders': page([]) });
    renderApp('/rides?user_id=42&user_name=Asha%20Rao');

    const chip = await screen.findByRole('button', { name: 'Booked by Asha Rao · Clear' });
    await waitFor(() => expect(api.calls.some((c) => c.path === '/admin/rides' && c.query.user_id === '42')).toBe(true));

    await userEvent.click(chip);
    await waitFor(() => expect(screen.queryByRole('button', { name: /Booked by/ })).toBeNull());
    const last = api.calls.filter((c) => c.path === '/admin/rides').at(-1)!;
    expect(last.query.user_id).toBeUndefined();
  });
});
