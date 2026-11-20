import { Activity, CheckCircle2, Clock, ListChecks } from 'lucide-react';
import { Card } from '@/components/ui/card';
import { StatCard } from '@/components/ui/stat';
import { Badge } from '@/components/ui/badge';
import type { DailyActivity } from '@/repositories/staff';
import { formatDuration, formatTime } from './staff-meta';
import { describeUpdate } from './task-detail-modal';

/** One staff member's day: totals, time and actions per section, the action log and task work. */
export function DailyActivityView({ activity }: { activity: DailyActivity }) {
  const { summary } = activity;
  const maxSeconds = Math.max(1, ...activity.sections.map((s) => s.active_seconds));

  return (
    <div className="space-y-4">
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Actions performed" value={summary.actions} icon={Activity} />
        <StatCard
          label="Tasks completed"
          value={summary.tasks_completed}
          sub={summary.tasks_completed ? `${summary.tasks_completed_on_time} on time` : undefined}
          icon={CheckCircle2}
          tone="success"
        />
        <StatCard label="Task updates" value={summary.task_updates} icon={ListChecks} tone="violet" />
        <StatCard
          label="Active time"
          value={formatDuration(summary.active_seconds)}
          sub={summary.first_seen_at ? `${formatTime(summary.first_seen_at)} – ${formatTime(summary.last_seen_at)}` : 'Not seen'}
          icon={Clock}
          tone="warning"
        />
      </div>

      <div className="grid gap-4 lg:grid-cols-2">
        <Card>
          <h4 className="mb-3 text-sm font-semibold text-neutral-800">Sections worked in</h4>
          {activity.sections.length === 0 ? (
            <p className="text-sm text-neutral-400">No activity recorded.</p>
          ) : (
            <ul className="space-y-2.5">
              {activity.sections.map((s) => (
                <li key={s.section}>
                  <div className="flex items-center justify-between text-sm">
                    <span className="font-medium text-neutral-800">{s.label}</span>
                    <span className="text-xs text-neutral-500">
                      {formatDuration(s.active_seconds)} · {s.actions} action{s.actions === 1 ? '' : 's'}
                    </span>
                  </div>
                  <div className="mt-1 h-1.5 rounded-full bg-ink-100">
                    <div className="h-1.5 rounded-full bg-brand-500" style={{ width: `${Math.round((s.active_seconds / maxSeconds) * 100)}%` }} />
                  </div>
                </li>
              ))}
            </ul>
          )}
        </Card>

        <Card>
          <h4 className="mb-3 text-sm font-semibold text-neutral-800">Tasks</h4>
          {activity.completed_tasks.length === 0 && activity.task_updates.length === 0 ? (
            <p className="text-sm text-neutral-400">No task work recorded.</p>
          ) : (
            <ul className="space-y-2 text-sm">
              {activity.completed_tasks.map((t) => (
                <li key={`done-${t.id}`} className="flex items-start justify-between gap-3">
                  <span>
                    <span className="font-medium text-neutral-800">{t.title}</span>
                    <span className="block text-xs text-neutral-500">
                      {t.task_number}
                      {t.department ? ` · ${t.department}` : ''} · started {formatTime(t.started_at)} · done {formatTime(t.completed_at)} · {formatDuration(t.time_spent_seconds)}
                    </span>
                  </span>
                  <Badge tone={t.completed_on_time === false ? 'danger' : 'success'}>{t.completed_on_time === false ? 'Late' : 'Done'}</Badge>
                </li>
              ))}
              {activity.task_updates
                .filter((u) => u.type !== 'status_changed' || u.to_status !== 'completed')
                .map((u) => (
                  <li key={`upd-${u.id}`} className="text-xs text-neutral-600">
                    <span className="text-neutral-400">{formatTime(u.created_at)}</span> · {describeUpdate(u)}
                    {u.task ? ` · ${u.task.task_number} ${u.task.title}` : ''}
                  </li>
                ))}
            </ul>
          )}
        </Card>
      </div>

      <Card className="px-0 py-0">
        <div className="flex items-center justify-between border-b border-ink-100 px-4 py-3">
          <h4 className="text-sm font-semibold text-neutral-800">Action log</h4>
          {activity.actions_truncated && <span className="text-xs text-neutral-400">Showing the latest {activity.actions.length}</span>}
        </div>
        {activity.actions.length === 0 ? (
          <p className="px-4 py-6 text-sm text-neutral-400">No actions recorded on this day.</p>
        ) : (
          <ul className="divide-y divide-ink-100">
            {activity.actions.map((a) => (
              <li key={a.id} className="flex items-start gap-3 px-4 py-2.5 text-sm">
                <span className="w-16 shrink-0 text-xs text-neutral-400">{formatTime(a.created_at)}</span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-neutral-800">{a.description ?? a.action}</span>
                  <span className="text-xs text-neutral-400">
                    {a.action}
                    {a.entity_type ? ` · ${a.entity_type}${a.entity_id ? ` #${a.entity_id}` : ''}` : ''}
                  </span>
                </span>
                <Badge tone="slate">{a.section_label}</Badge>
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  );
}
