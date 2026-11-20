import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, respond } from '@/test/mockApi';
import { renderApp, renderWith, signInAs, superAdmin } from '@/test/render';
import { StaffHeartbeat } from '@/components/staff/staff-heartbeat';
import { DepartmentsModal } from '@/components/staff/departments-modal';
import type { ApiCall } from '@/test/mockApi';
import { formatDuration, nextStatuses, formatPercent } from '@/components/staff/staff-meta';
import type { AdminUser } from '@/typings/models';

const restricted = (permissions: string[]) =>
  ({ ...superAdmin, id: 7, is_super_admin: false, roles: [{ id: 2, name: 'Support', slug: 'support_admin' }], permissions }) as unknown as AdminUser;

/** The API envelope with pagination / summary meta, as Laravel sends it. */
const listed = (data: unknown[], meta: Record<string, unknown> = {}) =>
  respond(200, { success: true, message: 'OK', data, meta: { pagination: { current_page: 1, last_page: 1, per_page: 50, total: data.length }, ...meta } });

function task(overrides: Record<string, unknown> = {}) {
  return {
    id: 31,
    task_number: 'TSK-261119-ABCDE',
    title: 'Clear the refund backlog',
    description: 'All refunds older than 2 days',
    priority: 'high',
    status: 'pending',
    status_label: 'Pending',
    department: { id: 2, name: 'Support' },
    department_id: 2,
    assigned_to: 7,
    assignee: { id: 7, name: 'Asha Rao' },
    assigned_by: 1,
    assigner: { id: 1, name: 'Platform Admin' },
    due_at: '2026-11-19T12:00:00Z',
    started_at: null,
    completed_at: null,
    completed_on_time: null,
    is_overdue: false,
    time_spent_seconds: 0,
    created_at: '2026-11-19T04:00:00Z',
    updates: [{ id: 1, type: 'created', from_status: null, to_status: 'pending', comment: null, user: { id: 1, name: 'Platform Admin' }, created_at: '2026-11-19T04:00:00Z' }],
    ...overrides,
  };
}

const summary = { by_status: { pending: 1, in_progress: 0, on_hold: 0, completed: 0 }, overdue: 0 };

const staffRow = {
  id: 7,
  staff_code: 'SUP-01',
  employee_code: 'SUP-01',
  name: 'Asha Rao',
  email: 'asha@vooket.test',
  phone: null,
  is_active: true,
  roles: [{ id: 2, name: 'Support', slug: 'support_admin' }],
  department: { id: 2, name: 'Support', slug: 'support', description: null, is_active: true, sort_order: 1 },
  designation: 'Refund desk',
  responsibilities: ['Refund approvals'],
  last_active_at: new Date().toISOString(),
  is_online: true,
  current_section: 'refunds',
  current_section_label: 'Refunds',
  current_path: '/refunds',
  today: { actions: 14, tasks_completed: 2, active_seconds: 5400 },
  open_tasks: 3,
  overdue_tasks: 1,
};

const options = {
  staff: [{ id: 7, name: 'Asha Rao', email: 'asha@vooket.test', department_id: 2 }],
  departments: [
    { id: 1, name: 'Operations', slug: 'operations', description: null, is_active: true, sort_order: 0 },
    { id: 2, name: 'Support', slug: 'support', description: null, is_active: true, sort_order: 1 },
  ],
  statuses: [],
  priorities: ['low', 'medium', 'high', 'urgent'],
};

describe('staff helpers', () => {
  it('formats durations and rates', () => {
    expect(formatDuration(0)).toBe('—');
    expect(formatDuration(45)).toBe('45s');
    expect(formatDuration(5400)).toBe('1h 30m');
    expect(formatDuration(90000)).toBe('1d 1h');
    expect(formatPercent(null)).toBe('—');
    expect(formatPercent(66.7)).toBe('66.7%');
    expect(formatPercent(50)).toBe('50%');
  });

  it('only offers reopening a completed task to managers', () => {
    expect(nextStatuses('pending', false)).toEqual(['in_progress', 'on_hold', 'completed']);
    expect(nextStatuses('completed', false)).toEqual([]);
    expect(nextStatuses('completed', true)).toEqual(['in_progress']);
  });
});

describe('My tasks', () => {
  beforeEach(() => signInAs(restricted(['orders.view'])));

  it('sends a presence heartbeat with the current admin screen', async () => {
    const api = mockApi({ 'POST /admin/me/heartbeat': { last_active_at: '2026-11-19T05:00:00Z', current_section: 'orders', interval_seconds: 60 } });
    renderWith(<StaffHeartbeat enabled />, '/orders/55');

    await waitFor(() => expect(api.calls.find((c) => c.path === '/admin/me/heartbeat')?.body).toEqual({ path: '/orders/55' }));
  });

  it('lists the staff member’s own tasks and starts one', async () => {
    const api = mockApi({
      'GET /admin/me/tasks': listed([task()], { summary, profile: { department: 'Support', designation: 'Refund desk', responsibilities: ['Refund approvals'] } }),
      'GET /admin/me/tasks/31': task(),
      'POST /admin/me/tasks/31/status': ({ body }: ApiCall) => task({ status: (body as { status: string }).status, status_label: 'In Progress', started_at: '2026-11-19T05:00:00Z' }),
    });
    const user = userEvent.setup();
    renderApp('/my-tasks');

    expect(await screen.findByText('Clear the refund backlog')).toBeInTheDocument();
    expect(screen.getByText('Refund approvals')).toBeInTheDocument();
    expect(screen.getByText('Refund desk · Support')).toBeInTheDocument();

    // Restricted staff see My tasks but not the manager screens.
    const nav = screen.getAllByRole('navigation')[0]!;
    expect(within(nav).getByRole('link', { name: /My tasks/ })).toBeInTheDocument();
    expect(within(nav).queryByRole('link', { name: /Staff activity/ })).not.toBeInTheDocument();
    expect(within(nav).queryByRole('link', { name: /Staff reports/ })).not.toBeInTheDocument();

    await user.click(screen.getByText('Clear the refund backlog'));
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText('Comment'), 'On it');
    await user.click(await within(dialog).findByRole('button', { name: 'Start' }));

    await waitFor(() =>
      expect(api.calls.find((c) => c.method === 'POST' && c.path === '/admin/me/tasks/31/status')?.body).toEqual({ status: 'in_progress', comment: 'On it' }),
    );
    // Staff never reach the manager task endpoints.
    expect(api.calls.some((c) => c.path.startsWith('/admin/staff-tasks'))).toBe(false);
  });

  it('does not offer to reopen a completed task without staff.update', async () => {
    const done = task({ status: 'completed', status_label: 'Completed', completed_at: '2026-11-19T06:00:00Z', completed_on_time: true });
    mockApi({
      'GET /admin/me/tasks': listed([done], { summary }),
      'GET /admin/me/tasks/31': done,
    });
    const user = userEvent.setup();
    renderApp('/my-tasks');

    await user.click(await screen.findByText('Clear the refund backlog'));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('Yes')).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Start' })).not.toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: /Comment/ })).toBeInTheDocument();
  });
});

describe('Staff activity (managers)', () => {
  beforeEach(() => signInAs());

  it('shows who is online, where they are working and today’s work', async () => {
    mockApi({
      'GET /admin/staff': listed([staffRow], { summary: { total_staff: 4, online: 1, open_tasks: 3, overdue_tasks: 1, completed_today: 2 } }),
      'GET /admin/staff-departments': options.departments,
    });
    renderApp('/staff');

    const row = (await screen.findByRole('link', { name: 'Asha Rao' })).closest('tr')!;
    expect(row).toHaveTextContent('Support');
    expect(row).toHaveTextContent('Refunds');
    expect(row).toHaveTextContent('14 actions · 2 done · 1h 30m');
    expect(row).toHaveTextContent('1 overdue');
    expect(screen.getByText('Online now').parentElement).toHaveTextContent('1');
  });

  it('assigns a task with section, priority and due date', async () => {
    const api = mockApi({
      'GET /admin/staff-tasks': listed([], { summary }),
      'GET /admin/staff/options': options,
      'POST /admin/staff-tasks': ({ body }: ApiCall) => task(body as Record<string, unknown>),
    });
    const user = userEvent.setup();
    renderApp('/staff-tasks');

    await user.click(await screen.findByRole('button', { name: /Assign task/ }));
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText(/Title/), 'Verify vendor documents');
    await waitFor(() => expect(within(dialog).getByRole('option', { name: /Asha Rao/ })).toBeInTheDocument());
    await user.selectOptions(within(dialog).getByLabelText(/Assign to/), '7');
    await user.selectOptions(within(dialog).getByLabelText(/Department/), '1');
    await user.selectOptions(within(dialog).getByLabelText(/Priority/), 'urgent');
    await user.type(within(dialog).getByLabelText(/Due/), '2099-01-01T10:30');
    await user.click(within(dialog).getByRole('button', { name: 'Assign task' }));

    await waitFor(() => expect(api.calls.some((c) => c.method === 'POST' && c.path === '/admin/staff-tasks')).toBe(true));
    const body = api.calls.find((c) => c.method === 'POST' && c.path === '/admin/staff-tasks')!.body as Record<string, unknown>;
    expect(body).toEqual(
      expect.objectContaining({ title: 'Verify vendor documents', assigned_to: 7, department_id: 1, priority: 'urgent', description: null }),
    );
    expect(new Date(body.due_at as string).getFullYear()).toBe(2099);
  });

  it('requires a title and an assignee before assigning', async () => {
    const api = mockApi({ 'GET /admin/staff-tasks': listed([], { summary }), 'GET /admin/staff/options': options });
    const user = userEvent.setup();
    renderApp('/staff-tasks');

    await user.click(await screen.findByRole('button', { name: /Assign task/ }));
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByRole('button', { name: 'Assign task' }));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Enter a task title');
    expect(api.calls.some((c) => c.method === 'POST' && c.path === '/admin/staff-tasks')).toBe(false);
  });

  it('shows tasks on a status board', async () => {
    mockApi({
      'GET /admin/staff-tasks': listed([task(), task({ id: 32, title: 'Weekly payout run', status: 'in_progress', status_label: 'In Progress' })], {
        summary: { by_status: { pending: 1, in_progress: 1, on_hold: 0, completed: 0 }, overdue: 0 },
      }),
      'GET /admin/staff/options': options,
    });
    renderApp('/staff-tasks');

    const inProgress = await screen.findByRole('region', { name: 'In Progress' });
    expect(within(inProgress).getByText('Weekly payout run')).toBeInTheDocument();
    expect(within(screen.getByRole('region', { name: 'Pending' })).getByText('Clear the refund backlog')).toBeInTheDocument();
  });

  it('only offers deleting a department with staff.delete', async () => {
    mockApi({ 'GET /admin/staff-departments': options.departments });
    const { unmount } = renderWith(<DepartmentsModal open onOpenChange={() => undefined} canEdit canDelete={false} />);
    expect(await screen.findByText('Operations')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Delete Operations' })).not.toBeInTheDocument();
    unmount();

    renderWith(<DepartmentsModal open onOpenChange={() => undefined} canEdit canDelete />);
    expect(await screen.findByRole('button', { name: 'Delete Operations' })).toBeInTheDocument();
  });

  it('reports performance and hides the export without staff.export', async () => {
    signInAs(restricted(['staff.view']));
    mockApi({
      'GET /admin/staff-departments': options.departments,
      'GET /admin/staff-reports/performance': {
        filters: { from: '2026-11-13', to: '2026-11-19' },
        rows: [
          {
            user_id: 7,
            staff_code: 'SUP-01',
            name: 'Asha Rao',
            email: null,
            department: 'Support',
            tasks_assigned: 3,
            tasks_completed: 2,
            tasks_open: 1,
            tasks_overdue: 1,
            completion_rate: 66.7,
            on_time_rate: 50,
            avg_completion_seconds: 10800,
            avg_work_seconds: 5400,
            actions: 40,
            task_updates: 6,
            active_seconds: 3600,
            active_days: 2,
          },
        ],
        totals: { staff: 1, tasks_assigned: 3, tasks_completed: 2, tasks_open: 1, tasks_overdue: 1, completion_rate: 66.7, on_time_rate: 50, avg_completion_seconds: 10800, actions: 40, active_seconds: 3600 },
      },
    });
    renderApp('/staff-reports');

    const row = (await screen.findByRole('link', { name: 'Asha Rao' })).closest('tr')!;
    expect(row).toHaveTextContent('66.7%');
    expect(row).toHaveTextContent('50%');
    expect(row).toHaveTextContent('3h 0m');
    expect(screen.queryByRole('button', { name: /Export CSV/ })).not.toBeInTheDocument();
  });
});
