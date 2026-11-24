import { describe, expect, it, beforeEach, vi, afterEach } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { mockApi } from '@/test/mockApi';
import { renderApp, signInAs } from '@/test/render';
import {
  WeeklyHoursEditor,
  normaliseWeeklyHours,
  weeklyHoursError,
  weeklyHoursPayload,
} from '@/components/outlets/WeeklyHoursEditor';
import { openInNewTab } from '@/lib/utils';
import type { WeeklyHoursRow } from '@/repositories/management';

const split: WeeklyHoursRow[] = [
  { day: 1, open: '07:00', close: '12:00', closed: false, slots: [{ open: '07:00', close: '12:00' }, { open: '16:00', close: '22:00' }] },
  { day: 2, open: '09:00', close: '21:00', closed: false },
];

describe('Dark store weekly hours keep split shifts', () => {
  it('keeps every slot when loading and saving a schedule', () => {
    const week = normaliseWeeklyHours(split);
    expect(week[1].slots).toEqual([{ open: '07:00', close: '12:00' }, { open: '16:00', close: '22:00' }]);
    // A legacy single window becomes one slot; days not sent are closed.
    expect(week[2].slots).toEqual([{ open: '09:00', close: '21:00' }]);
    expect(week[0]).toMatchObject({ closed: true, slots: [] });

    const body = weeklyHoursPayload(week);
    expect(body[1]).toEqual({ day: 1, closed: false, open: '07:00', close: '12:00', slots: week[1].slots });
    expect(body[0]).toEqual({ day: 0, closed: true, open: null, close: null, slots: [] });
  });

  it('refuses overlapping slots like the server does', () => {
    const week = normaliseWeeklyHours([{ day: 1, open: null, close: null, closed: false, slots: [{ open: '07:00', close: '12:00' }, { open: '11:00', close: '14:00' }] }]);
    expect(weeklyHoursError(week)).toBe('Monday: the time slots must not overlap.');
    expect(weeklyHoursError(normaliseWeeklyHours(split))).toBeNull();
  });

  it('adds and removes slots up to three a day', async () => {
    function Harness() {
      const [rows, setRows] = useState(normaliseWeeklyHours(split));
      return (
        <>
          <WeeklyHoursEditor value={rows} onChange={setRows} />
          <output data-testid="monday">{JSON.stringify(rows[1].slots)}</output>
        </>
      );
    }
    render(<Harness />);

    expect(screen.getByLabelText('Monday slot 2 opens')).toHaveValue('16:00');
    await userEvent.click(screen.getByRole('button', { name: 'Add a time slot on Monday' }));
    expect(JSON.parse(screen.getByTestId('monday').textContent ?? '[]')).toHaveLength(3);
    // Three is the most a day can have.
    expect(screen.queryByRole('button', { name: 'Add a time slot on Monday' })).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: 'Remove Monday slot 1' }));
    expect(JSON.parse(screen.getByTestId('monday').textContent ?? '[]')[0]).toEqual({ open: '16:00', close: '22:00' });
  });
});

describe('Login as vendor opens the panel without a false pop-up error', () => {
  afterEach(() => vi.restoreAllMocks());

  it('opens a detached tab and reports a block only when the browser blocked it', () => {
    const tab = { opener: window, location: { href: '' } } as unknown as Window;
    const open = vi.spyOn(window, 'open').mockReturnValue(tab);
    expect(openInNewTab('https://vendor.example/handoff?code=abc')).toBe(true);
    expect(open).toHaveBeenCalledWith('', '_blank');
    expect(tab.opener).toBeNull();
    expect(tab.location.href).toBe('https://vendor.example/handoff?code=abc');

    open.mockReturnValue(null);
    expect(openInNewTab('https://vendor.example/handoff?code=abc')).toBe(false);
  });
});

describe('Categories of one store', () => {
  beforeEach(() => signInAs());

  it('filters the list by the store opened from the Stores section', async () => {
    const api = mockApi({ 'GET /admin/categories': [], 'GET /admin/categories/tree': [], 'GET /admin/geo/states': [] });
    renderApp('/categories?vendor_id=42&vendor_name=Spice%20Villa');

    expect(await screen.findByText('Categories used by Spice Villa')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Showing Spice Villa/ })).toBeInTheDocument();
    await waitFor(() =>
      expect(api.calls).toContainEqual(expect.objectContaining({ path: '/admin/categories', query: expect.objectContaining({ vendor_id: '42' }) })),
    );
  });
});
