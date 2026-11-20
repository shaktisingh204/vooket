import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { RefreshCw } from 'lucide-react';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { formatDateTime } from '@/lib/utils';
import { cn } from '@/lib/utils';
import { myWorkApi, TASK_STATUSES } from '@/repositories/staff';
import type { TaskStatus } from '@/repositories/staff';
import { useAuthStore } from '@/store/authStore';
import { TaskDetailModal } from '@/components/staff/task-detail-modal';
import { PriorityBadge, TaskStatusBadge } from '@/components/staff/task-badges';
import { DailyActivityView } from '@/components/staff/daily-activity';
import { TASK_STATUS_LABELS, canManageStaff, formatDuration, isoDay } from '@/components/staff/staff-meta';

/** The signed-in staff member's own tasks and today's work. Open to every admin. */
export function MyTasksPage() {
  const profile = useAuthStore((s) => s.profile);
  const [status, setStatus] = useState<TaskStatus | ''>('');
  const [openTask, setOpenTask] = useState<number | null>(null);
  const [tab, setTab] = useState<'tasks' | 'today'>('tasks');

  const tasks = useQuery({ queryKey: ['admin-my-tasks', status], queryFn: () => myWorkApi.tasks(status) });
  const today = useQuery({ queryKey: ['admin-my-activity', isoDay()], queryFn: () => myWorkApi.activity(), enabled: tab === 'today' });

  const summary = tasks.data?.summary;
  const me = tasks.data?.profile;

  return (
    <>
      <PageHeader
        title="My tasks"
        description={
          me?.department || me?.designation
            ? [me.designation, me.department].filter(Boolean).join(' · ')
            : 'Tasks assigned to you. Starting, holding and completing a task records the times automatically.'
        }
        actions={
          <Button variant="outline" size="sm" onClick={() => void tasks.refetch()}>
            <RefreshCw className="h-3.5 w-3.5" /> Refresh
          </Button>
        }
      />

      {me && me.responsibilities.length > 0 && (
        <Card className="mb-4">
          <p className="mb-1 text-xs font-semibold uppercase tracking-wide text-neutral-400">My responsibilities</p>
          <ul className="flex flex-wrap gap-2">
            {me.responsibilities.map((r) => (
              <li key={r} className="rounded-full bg-ink-50 px-3 py-1 text-xs text-neutral-700">
                {r}
              </li>
            ))}
          </ul>
        </Card>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-2">
        <div role="tablist" className="flex rounded-xl bg-ink-50 p-1">
          {(['tasks', 'today'] as const).map((t) => (
            <button
              key={t}
              role="tab"
              aria-selected={tab === t}
              className={cn('rounded-lg px-3 py-1.5 text-sm font-medium', tab === t ? 'bg-white text-neutral-900 shadow-sm' : 'text-neutral-500')}
              onClick={() => setTab(t)}
            >
              {t === 'tasks' ? 'Tasks' : 'My day'}
            </button>
          ))}
        </div>
        {tab === 'tasks' && (
          <div className="flex flex-wrap gap-1.5">
            <FilterChip active={status === ''} onClick={() => setStatus('')}>
              All
            </FilterChip>
            {TASK_STATUSES.map((s) => (
              <FilterChip key={s} active={status === s} onClick={() => setStatus(s)}>
                {TASK_STATUS_LABELS[s]} {summary ? `(${summary.by_status[s]})` : ''}
              </FilterChip>
            ))}
            {summary && summary.overdue > 0 && <span className="self-center text-xs font-semibold text-red-600">{summary.overdue} overdue</span>}
          </div>
        )}
      </div>

      {tab === 'today' ? (
        today.isLoading ? (
          <Skeleton className="p-6" />
        ) : today.isError || !today.data ? (
          <ErrorState onRetry={() => void today.refetch()} />
        ) : (
          <DailyActivityView activity={today.data} />
        )
      ) : tasks.isLoading ? (
        <Skeleton className="p-6" />
      ) : tasks.isError || !tasks.data ? (
        <ErrorState onRetry={() => void tasks.refetch()} />
      ) : tasks.data.data.length === 0 ? (
        <Card>
          <p className="py-8 text-center text-sm text-neutral-500">No tasks here.</p>
        </Card>
      ) : (
        <div className="grid gap-3 md:grid-cols-2">
          {tasks.data.data.map((task) => (
            <button
              key={task.id}
              type="button"
              onClick={() => setOpenTask(task.id)}
              className="rounded-2xl border border-ink-100 bg-white p-4 text-left shadow-card transition-colors hover:border-brand-200"
            >
              <div className="flex flex-wrap items-center gap-2">
                <TaskStatusBadge status={task.status} />
                <PriorityBadge priority={task.priority} />
                {task.is_overdue && <span className="text-xs font-semibold text-red-600">Overdue</span>}
                <span className="ml-auto font-mono text-xs text-neutral-400">{task.task_number}</span>
              </div>
              <p className="mt-2 font-semibold text-neutral-900">{task.title}</p>
              <p className="mt-1 text-xs text-neutral-500">
                {task.department?.name ? `${task.department.name} · ` : ''}Due {formatDateTime(task.due_at)}
                {task.time_spent_seconds > 0 ? ` · ${formatDuration(task.time_spent_seconds)} spent` : ''}
              </p>
            </button>
          ))}
        </div>
      )}

      <TaskDetailModal taskId={openTask} onClose={() => setOpenTask(null)} mode="mine" canReopen={canManageStaff(profile)} />
    </>
  );
}

function FilterChip({ active, onClick, children }: { active: boolean; onClick: () => void; children: React.ReactNode }) {
  return (
    <button
      type="button"
      aria-pressed={active}
      onClick={onClick}
      className={cn(
        'h-8 rounded-full border px-3 text-xs font-medium',
        active ? 'border-brand-600 bg-brand-600 text-white' : 'border-ink-200 bg-white text-neutral-600 hover:bg-ink-50',
      )}
    >
      {children}
    </button>
  );
}
