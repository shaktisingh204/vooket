import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { ArrowLeft, Pencil, Plus } from 'lucide-react';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, TBody, TCell, THead, THeadCell, THeadRow, TRow } from '@/components/ui/table';
import { formatDateTime, timeFromNow } from '@/lib/utils';
import { TASK_STATUSES, staffApi } from '@/repositories/staff';
import { useAuthStore } from '@/store/authStore';
import { DailyActivityView } from '@/components/staff/daily-activity';
import { StaffProfileModal } from '@/components/staff/staff-profile-modal';
import { TaskDetailModal } from '@/components/staff/task-detail-modal';
import { TaskFormModal } from '@/components/staff/task-form-modal';
import { OnlineDot, PriorityBadge, TaskStatusBadge } from '@/components/staff/task-badges';
import { StaffAccountModal } from '@/components/staff/staff-account-modal';
import { TASK_STATUS_LABELS, canAssignTasks, canDeleteTasks, canManageStaff, formatDuration, isSuperAdmin, isoDay } from '@/components/staff/staff-meta';

/** One staff member: details, responsibilities, tasks and a day-by-day activity view. */
export function StaffDetailPage() {
  const { id } = useParams();
  const staffId = Number(id);
  const profile = useAuthStore((s) => s.profile);
  const [date, setDate] = useState(isoDay());
  const [editing, setEditing] = useState(false);
  const [editingAccount, setEditingAccount] = useState(false);
  const [assigning, setAssigning] = useState(false);
  const [openTask, setOpenTask] = useState<number | null>(null);

  const staff = useQuery({ queryKey: ['admin-staff', 'detail', staffId], queryFn: () => staffApi.show(staffId), enabled: Number.isFinite(staffId) });
  const activity = useQuery({ queryKey: ['admin-staff', 'activity', staffId, date], queryFn: () => staffApi.activity(staffId, date), enabled: Number.isFinite(staffId) });

  if (staff.isLoading) return <Skeleton className="p-6" />;
  if (staff.isError || !staff.data) return <ErrorState message="Staff member not found" onRetry={() => void staff.refetch()} />;

  const s = staff.data;

  return (
    <>
      <Link to="/staff" className="mb-3 inline-flex items-center gap-1 text-sm text-neutral-500 hover:text-neutral-800">
        <ArrowLeft className="h-4 w-4" /> Staff
      </Link>
      <PageHeader
        title={s.name}
        description={[s.staff_code, s.designation, s.department?.name].filter(Boolean).join(' · ')}
        actions={
          <div className="flex flex-wrap gap-2">
            {isSuperAdmin(profile) && (
              <Button variant="outline" size="sm" onClick={() => setEditingAccount(true)}>
                <Pencil className="h-3.5 w-3.5" /> Edit account
              </Button>
            )}
            {canManageStaff(profile) && (
              <Button variant="outline" size="sm" onClick={() => setEditing(true)}>
                <Pencil className="h-3.5 w-3.5" /> Edit details
              </Button>
            )}
            {canAssignTasks(profile) && (
              <Button size="sm" onClick={() => setAssigning(true)}>
                <Plus className="h-3.5 w-3.5" /> Assign task
              </Button>
            )}
          </div>
        }
      />

      <div className="mb-4 grid gap-4 lg:grid-cols-3">
        <Card>
          <div className="flex items-center gap-2">
            <OnlineDot online={s.is_online} />
            <span className="text-sm font-medium text-neutral-800">{s.is_online ? 'Online' : 'Offline'}</span>
          </div>
          <dl className="mt-3 space-y-2 text-sm">
            <Row label="Working in" value={s.current_section_label ?? '—'} />
            <Row label="Last active" value={s.last_active_at ? `${timeFromNow(s.last_active_at)} (${formatDateTime(s.last_active_at)})` : 'Never'} />
            <Row label="Staff ID" value={s.staff_code} />
            <Row label="Designation" value={s.designation?.trim() || '—'} />
            <Row label="Mobile" value={s.phone ?? '—'} />
            <Row label="Email" value={s.email ?? '—'} />
            <Row label="Role" value={s.roles.map((r) => r.name).join(', ') || '—'} />
            <Row label="Account" value={s.is_active ? 'Active' : 'Inactive'} />
          </dl>
        </Card>
        <Card>
          <p className="text-sm font-semibold text-neutral-800">Responsibilities</p>
          {s.responsibilities.length === 0 ? (
            <p className="mt-2 text-sm text-neutral-400">None recorded.</p>
          ) : (
            <ul className="mt-2 list-inside list-disc space-y-1 text-sm text-neutral-700">
              {s.responsibilities.map((r) => (
                <li key={r}>{r}</li>
              ))}
            </ul>
          )}
        </Card>
        <Card>
          <p className="text-sm font-semibold text-neutral-800">Tasks</p>
          <div className="mt-3 grid grid-cols-2 gap-2 text-sm">
            {TASK_STATUSES.map((st) => (
              <div key={st} className="rounded-lg bg-ink-50 px-3 py-2">
                <p className="text-xs text-neutral-500">{TASK_STATUS_LABELS[st]}</p>
                <p className="text-lg font-bold text-neutral-900">{s.task_counts[st] ?? 0}</p>
              </div>
            ))}
          </div>
          {s.overdue_tasks > 0 && <p className="mt-2 text-xs font-semibold text-red-600">{s.overdue_tasks} overdue</p>}
        </Card>
      </div>

      <Card className="mb-6 px-0 py-0">
        <div className="border-b border-ink-100 px-4 py-3">
          <h3 className="text-sm font-semibold text-neutral-800">Assigned tasks</h3>
        </div>
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Task</THeadCell>
              <THeadCell>Status</THeadCell>
              <THeadCell>Priority</THeadCell>
              <THeadCell>Due</THeadCell>
              <THeadCell>Started</THeadCell>
              <THeadCell>Completed</THeadCell>
              <THeadCell>Time spent</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {s.tasks.map((t) => (
              <TRow key={t.id} clickable onClick={() => setOpenTask(t.id)}>
                <TCell>
                  <p className="font-medium text-neutral-900">{t.title}</p>
                  <p className="text-xs text-neutral-400">
                    {t.task_number}
                    {t.department ? ` · ${t.department.name}` : ''}
                  </p>
                </TCell>
                <TCell>
                  <TaskStatusBadge status={t.status} /> {t.is_overdue && <Badge tone="danger">Overdue</Badge>}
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
            {s.tasks.length === 0 && (
              <TRow>
                <TCell colSpan={7} className="py-6 text-center text-neutral-500">
                  No tasks assigned yet.
                </TCell>
              </TRow>
            )}
          </TBody>
        </Table>
      </Card>

      <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h3 className="text-lg font-bold text-neutral-900">Daily work</h3>
        <input
          type="date"
          aria-label="Activity date"
          className="h-10 rounded-lg border border-ink-200 bg-white px-2 text-sm"
          value={date}
          max={isoDay()}
          onChange={(e) => e.target.value && setDate(e.target.value)}
        />
      </div>
      {activity.isLoading ? (
        <Skeleton className="p-6" />
      ) : activity.isError || !activity.data ? (
        <ErrorState onRetry={() => void activity.refetch()} />
      ) : (
        <DailyActivityView activity={activity.data} />
      )}

      <StaffProfileModal staff={editing ? s : null} onClose={() => setEditing(false)} />
      <StaffAccountModal open={editingAccount} staff={s} onClose={() => setEditingAccount(false)} />
      <TaskFormModal open={assigning} onOpenChange={setAssigning} defaultAssignee={s.id} />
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

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between gap-3">
      <dt className="text-neutral-500">{label}</dt>
      <dd className="text-right font-medium text-neutral-800">{value}</dd>
    </div>
  );
}
