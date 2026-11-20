import { useState } from 'react';
import { Link } from 'react-router-dom';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Columns3, List, Plus, RefreshCw, Users } from 'lucide-react';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/controls';
import { Input, Select } from '@/components/ui/input';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Pagination } from '@/components/ui/pagination';
import { Table, TBody, TCell, THead, THeadCell, THeadRow, TRow } from '@/components/ui/table';
import { cn, formatDateTime } from '@/lib/utils';
import { TASK_PRIORITIES, TASK_STATUSES, staffApi, staffTasksApi } from '@/repositories/staff';
import type { StaffTask, TaskPriority, TaskStatus } from '@/repositories/staff';
import { useAuthStore } from '@/store/authStore';
import { TaskDetailModal } from '@/components/staff/task-detail-modal';
import { TaskFormModal } from '@/components/staff/task-form-modal';
import { PriorityBadge, TaskStatusBadge } from '@/components/staff/task-badges';
import { PRIORITY_LABELS, TASK_STATUS_LABELS, canAssignTasks, canDeleteTasks, canManageStaff, formatDuration } from '@/components/staff/staff-meta';

/** Every staff task as a status board or a list, with assignment and filters (managers). */
export function StaffTasksPage() {
  const profile = useAuthStore((s) => s.profile);
  const [view, setView] = useState<'board' | 'list'>('board');
  const [status, setStatus] = useState<TaskStatus | ''>('');
  const [priority, setPriority] = useState<TaskPriority | ''>('');
  const [assignee, setAssignee] = useState('');
  const [department, setDepartment] = useState('');
  const [overdue, setOverdue] = useState(false);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [assigning, setAssigning] = useState(false);
  const [openTask, setOpenTask] = useState<number | null>(null);

  const filters = {
    page: view === 'board' ? 1 : page,
    per_page: view === 'board' ? 200 : 25,
    status: view === 'board' ? ('' as const) : status,
    priority,
    assigned_to: assignee ? Number(assignee) : null,
    department_id: department ? Number(department) : null,
    overdue,
    search: search.trim(),
  };

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-staff-tasks', filters],
    queryFn: () => staffTasksApi.list(filters),
    placeholderData: keepPreviousData,
  });
  const options = useQuery({ queryKey: ['admin-staff-options'], queryFn: staffApi.options, staleTime: 60_000 });

  const reset = () => setPage(1);

  return (
    <>
      <PageHeader
        title="Staff tasks"
        description="Assign work to staff and follow it from Pending to Completed. Start and completion times are recorded automatically."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" size="sm" onClick={() => void refetch()}>
              <RefreshCw className="h-3.5 w-3.5" /> Refresh
            </Button>
            <Button asChild variant="outline" size="sm">
              <Link to="/staff">
                <Users className="h-3.5 w-3.5" /> Staff
              </Link>
            </Button>
            {canAssignTasks(profile) && (
              <Button size="sm" onClick={() => setAssigning(true)}>
                <Plus className="h-3.5 w-3.5" /> Assign task
              </Button>
            )}
          </div>
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="flex rounded-xl bg-ink-50 p-1">
          <button
            type="button"
            aria-pressed={view === 'board'}
            className={cn('flex items-center gap-1 rounded-lg px-3 py-1.5 text-sm font-medium', view === 'board' ? 'bg-white shadow-sm' : 'text-neutral-500')}
            onClick={() => setView('board')}
          >
            <Columns3 className="h-3.5 w-3.5" /> Board
          </button>
          <button
            type="button"
            aria-pressed={view === 'list'}
            className={cn('flex items-center gap-1 rounded-lg px-3 py-1.5 text-sm font-medium', view === 'list' ? 'bg-white shadow-sm' : 'text-neutral-500')}
            onClick={() => setView('list')}
          >
            <List className="h-3.5 w-3.5" /> List
          </button>
        </div>
        <Input
          aria-label="Search tasks"
          className="w-52"
          placeholder="Search title or number"
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            reset();
          }}
        />
        <Select aria-label="Filter by staff" className="w-48" value={assignee} onChange={(e) => (setAssignee(e.target.value), reset())}>
          <option value="">All staff</option>
          {(options.data?.staff ?? []).map((s) => (
            <option key={s.id} value={s.id}>
              {s.name}
            </option>
          ))}
        </Select>
        <Select aria-label="Filter by department" className="w-44" value={department} onChange={(e) => (setDepartment(e.target.value), reset())}>
          <option value="">All sections</option>
          {(options.data?.departments ?? []).map((d) => (
            <option key={d.id} value={d.id}>
              {d.name}
            </option>
          ))}
        </Select>
        <Select aria-label="Filter by priority" className="w-36" value={priority} onChange={(e) => (setPriority(e.target.value as TaskPriority | ''), reset())}>
          <option value="">Any priority</option>
          {TASK_PRIORITIES.map((p) => (
            <option key={p} value={p}>
              {PRIORITY_LABELS[p]}
            </option>
          ))}
        </Select>
        {view === 'list' && (
          <Select aria-label="Filter by status" className="w-40" value={status} onChange={(e) => (setStatus(e.target.value as TaskStatus | ''), reset())}>
            <option value="">All statuses</option>
            {TASK_STATUSES.map((s) => (
              <option key={s} value={s}>
                {TASK_STATUS_LABELS[s]}
              </option>
            ))}
          </Select>
        )}
        <Checkbox label="Overdue only" checked={overdue} onChange={(e) => (setOverdue(e.target.checked), reset())} />
      </div>

      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : view === 'board' ? (
        <div className={`grid gap-4 md:grid-cols-2 xl:grid-cols-4 ${isFetching ? 'opacity-70' : ''}`}>
          {TASK_STATUSES.map((column) => {
            const tasks = data.data.filter((t) => t.status === column);
            return (
              <section key={column} aria-label={TASK_STATUS_LABELS[column]} className="rounded-2xl bg-ink-50/70 p-3">
                <header className="mb-3 flex items-center justify-between">
                  <h3 className="text-sm font-semibold text-neutral-800">{TASK_STATUS_LABELS[column]}</h3>
                  <span className="rounded-full bg-white px-2 py-0.5 text-xs font-semibold text-neutral-600">{data.summary.by_status[column]}</span>
                </header>
                <div className="space-y-2">
                  {tasks.map((task) => (
                    <TaskCard key={task.id} task={task} onOpen={() => setOpenTask(task.id)} />
                  ))}
                  {tasks.length === 0 && <p className="py-4 text-center text-xs text-neutral-400">Nothing here</p>}
                </div>
              </section>
            );
          })}
        </div>
      ) : (
        <Card className={`px-0 py-0 ${isFetching ? 'opacity-70' : ''}`}>
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Task</THeadCell>
                <THeadCell>Assigned to</THeadCell>
                <THeadCell>Status</THeadCell>
                <THeadCell>Priority</THeadCell>
                <THeadCell>Due</THeadCell>
                <THeadCell>Started</THeadCell>
                <THeadCell>Completed</THeadCell>
                <THeadCell>Time spent</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {data.data.map((t) => (
                <TRow key={t.id} clickable onClick={() => setOpenTask(t.id)}>
                  <TCell>
                    <p className="font-medium text-neutral-900">{t.title}</p>
                    <p className="text-xs text-neutral-400">
                      {t.task_number}
                      {t.department ? ` · ${t.department.name}` : ''}
                    </p>
                  </TCell>
                  <TCell>{t.assignee?.name ?? `#${t.assigned_to}`}</TCell>
                  <TCell>
                    <TaskStatusBadge status={t.status} />
                    {t.is_overdue && <span className="ml-1 text-xs font-semibold text-red-600">Overdue</span>}
                  </TCell>
                  <TCell>
                    <PriorityBadge priority={t.priority} />
                  </TCell>
                  <TCell>{formatDateTime(t.due_at)}</TCell>
                  <TCell>{formatDateTime(t.started_at)}</TCell>
                  <TCell>{formatDateTime(t.completed_at)}</TCell>
                  <TCell>{formatDuration(t.time_spent_seconds)}</TCell>
                </TRow>
              ))}
              {data.data.length === 0 && (
                <TRow>
                  <TCell colSpan={8} className="py-8 text-center text-neutral-500">
                    No tasks match these filters.
                  </TCell>
                </TRow>
              )}
            </TBody>
          </Table>
          <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </Card>
      )}

      {view === 'board' && data && data.total > data.data.length && (
        <p className="mt-3 text-xs text-neutral-500">Showing the first {data.data.length} of {data.total} tasks. Narrow the filters or use the list view.</p>
      )}

      <TaskFormModal open={assigning} onOpenChange={setAssigning} />
      <TaskDetailModal
        taskId={openTask}
        onClose={() => setOpenTask(null)}
        mode="manager"
        canReopen={canManageStaff(profile)}
        canEdit={canManageStaff(profile)}
        canDelete={canDeleteTasks(profile)}
      />
    </>
  );
}

function TaskCard({ task, onOpen }: { task: StaffTask; onOpen: () => void }) {
  return (
    <button type="button" onClick={onOpen} className="w-full rounded-xl border border-ink-100 bg-white p-3 text-left shadow-sm hover:border-brand-200">
      <div className="flex items-center gap-1.5">
        <PriorityBadge priority={task.priority} />
        {task.is_overdue && <span className="text-[11px] font-semibold text-red-600">Overdue</span>}
        <span className="ml-auto font-mono text-[11px] text-neutral-400">{task.task_number}</span>
      </div>
      <p className="mt-1.5 text-sm font-medium text-neutral-900">{task.title}</p>
      <p className="mt-1 text-xs text-neutral-500">
        {task.assignee?.name ?? `#${task.assigned_to}`}
        {task.department ? ` · ${task.department.name}` : ''}
      </p>
      <p className="mt-0.5 text-xs text-neutral-400">
        {task.status === 'completed' ? `Done ${formatDateTime(task.completed_at)}` : `Due ${formatDateTime(task.due_at)}`}
      </p>
    </button>
  );
}
