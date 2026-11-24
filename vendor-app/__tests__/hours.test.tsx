import React from 'react';
import { fireEvent, screen, waitFor } from '@testing-library/react-native';
import HoursScreen from '../app/hours';
import { useAuthStore } from '@/store/authStore';
import { describeDay, formatTime12, from12h, normaliseWeek, suggestNextSlot, to12h, toPayload, weekProblems } from '@/lib/hours';
import { mockApi } from './support/mockApi';
import { renderScreen } from './support/render';
import { vendorUser } from './support/fixtures';

const week = (slots: { open: string; close: string }[]) =>
  [0, 1, 2, 3, 4, 5, 6].map((day) => ({ day, open: slots[0]?.open ?? null, close: slots[0]?.close ?? null, closed: slots.length === 0, slots }));

describe('opening hours helpers', () => {
  it('converts between 24-hour values and 12-hour AM/PM', () => {
    expect(to12h('00:30')).toEqual({ hour: 12, minute: 30, period: 'AM' });
    expect(to12h('12:00')).toEqual({ hour: 12, minute: 0, period: 'PM' });
    expect(to12h('18:45')).toEqual({ hour: 6, minute: 45, period: 'PM' });
    expect(from12h(12, 0, 'AM')).toBe('00:00');
    expect(from12h(12, 15, 'PM')).toBe('12:15');
    expect(from12h(6, 5, 'PM')).toBe('18:05');
    expect(formatTime12('23:00')).toBe('11:00 PM');
  });

  it('reads older single-window rows as one slot and describes split shifts and holidays', () => {
    const rows = normaliseWeek([
      { day: 1, open: '11:00', close: '15:00', closed: false },
      { day: 2, open: null, close: null, closed: false, slots: [{ open: '18:00', close: '23:00' }, { open: '11:00', close: '15:00' }] },
    ]);
    expect(rows[1].slots).toEqual([{ open: '11:00', close: '15:00' }]);
    expect(describeDay(rows[2])).toBe('11:00 AM – 3:00 PM, 6:00 PM – 11:00 PM');
    expect(describeDay(rows[0])).toBe('Holiday');
  });

  it('flags overlapping slots, missing slots and more than three slots', () => {
    const rows = normaliseWeek([]);
    rows[1] = { day: 1, open: null, close: null, closed: false, slots: [{ open: '10:00', close: '15:00' }, { open: '14:00', close: '18:00' }] };
    rows[2] = { day: 2, open: null, close: null, closed: false, slots: [] };
    rows[3] = {
      day: 3,
      open: null,
      close: null,
      closed: false,
      slots: [{ open: '06:00', close: '07:00' }, { open: '08:00', close: '09:00' }, { open: '10:00', close: '11:00' }, { open: '12:00', close: '13:00' }],
    };
    rows[4] = { day: 4, open: null, close: null, closed: false, slots: [{ open: '18:00', close: '02:00' }] };
    const problems = weekProblems(rows);
    expect(problems[1]).toMatch(/overlap/);
    expect(problems[2]).toMatch(/holiday/);
    expect(problems[3]).toMatch(/at most 3/);
    expect(problems[4]).toBeUndefined();
  });

  it('suggests a next slot that starts after the last one ends', () => {
    expect(suggestNextSlot([])).toEqual({ open: '09:00', close: '22:00' });
    expect(suggestNextSlot([{ open: '11:00', close: '15:00' }])).toEqual({ open: '16:00', close: '19:00' });
    expect(suggestNextSlot([{ open: '09:00', close: '22:00' }])).toEqual({ open: '22:00', close: '23:59' });
    expect(weekProblems(normaliseWeek([{ day: 1, open: null, close: null, closed: false, slots: [{ open: '18:00', close: '02:00' }, suggestNextSlot([{ open: '18:00', close: '02:00' }])] }]))[1]).toBeUndefined();
  });

  it('sends holidays without slots and sorts each day by opening time', () => {
    const rows = normaliseWeek([]);
    rows[1] = { day: 1, open: null, close: null, closed: false, slots: [{ open: '18:00', close: '23:00' }, { open: '11:00', close: '15:00' }] };
    rows[0] = { day: 0, open: '09:00', close: '22:00', closed: true, slots: [{ open: '09:00', close: '22:00' }] };
    const payload = toPayload(rows);
    expect(payload[0]).toEqual({ day: 0, closed: true, slots: [] });
    expect(payload[1].slots.map((s) => s.open)).toEqual(['11:00', '18:00']);
  });
});

describe('Store hours screen', () => {
  beforeEach(() => useAuthStore.setState({ user: vendorUser as never, isAuthenticated: true, initialized: true, bootError: null }));

  it('shows the pending change awaiting admin approval in 12-hour time', async () => {
    mockApi({
      'GET /vendor/hours': {
        hours: week([{ open: '09:00', close: '22:00' }]),
        pending_change: {
          id: 7,
          type: 'opening_hours',
          status: 'pending',
          submitted_at: '2026-11-24T10:00:00Z',
          reviewed_at: null,
          review_note: null,
          requested: { hours: week([{ open: '11:00', close: '15:00' }, { open: '18:00', close: '23:00' }]) },
        },
      },
    });
    renderScreen(<HoursScreen />);

    expect(await screen.findByText('Pending admin approval')).toBeOnTheScreen();
    expect(screen.getByText('Monday: 11:00 AM – 3:00 PM, 6:00 PM – 11:00 PM')).toBeOnTheScreen();
    // The form starts from the requested schedule.
    expect(screen.getAllByText('6:00 PM').length).toBeGreaterThan(0);
  });

  it('applies one day to all days and submits split shifts for approval', async () => {
    const api = mockApi({
      'GET /vendor/hours': { hours: week([{ open: '09:00', close: '22:00' }]), pending_change: null, last_rejected_change: null },
      'PUT /vendor/hours': ({ body }) => ({
        hours: week([{ open: '09:00', close: '22:00' }]),
        pending_change: { id: 9, type: 'opening_hours', status: 'pending', submitted_at: null, reviewed_at: null, review_note: null, requested: { hours: body.hours } },
      }),
    });
    renderScreen(<HoursScreen />);

    await screen.findByText('Monday');
    // Monday (first card) gets an evening shift, then becomes every day's hours.
    fireEvent.press(screen.getAllByText('+ Add time slot')[0]);
    fireEvent.press(screen.getAllByText('Apply to all days')[0]);
    fireEvent.press(screen.getByText('Submit for approval'));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'PUT' && c.path === '/vendor/hours')).toBe(true));
    const sent = api.calls.find((c) => c.method === 'PUT')!.body.hours as { day: number; slots: unknown[] }[];
    expect(sent).toHaveLength(7);
    for (const day of sent) {
      expect(day.slots).toEqual([
        { open: '09:00', close: '22:00' },
        { open: '22:00', close: '23:59' },
      ]);
    }
    expect(await screen.findByText(/Sent for admin approval/)).toBeOnTheScreen();
  });
});
