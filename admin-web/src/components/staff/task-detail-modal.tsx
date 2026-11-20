import { useState } from 'react';
import type { FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Clock, MessageSquare, Pencil, Trash2 } from 'lucide-react';
import { Modal } from '@/components/ui/modal';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/input';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { toast } from '@/components/ui/toast';
import { formatDateTime } from '@/lib/utils';
import { myWorkApi, staffTasksApi } from '@/repositories/staff';
import type { StaffTask, StaffTaskUpdate, TaskStatus } from '@/repositories/staff';
import { STATUS_ACTION_LABELS, TASK_STATUS_LABELS, formatDuration, nextStatuses } from './staff-meta';
import { PriorityBadge, TaskStatusBadge, errorMessage } from './task-badges';
import { TaskFormModal } from './task-form-modal';

interface TaskDetailModalProps {
  taskId: number | null;
  onClose: () => void;
  /** `mine`: the signed-in staff member's own task (/admin/me); `manager`: any task. */
  mode: 'mine' | 'manager';
  /** Whether the viewer may reopen a completed task (staff.update). */
  canReopen?: boolean;
  canEdit?: boolean;
  canDelete?: boolean;
}

export function TaskDetailModal({ taskId, onClose, mode, canReopen = false, canEdit = false, canDelete = false }: TaskDetailModalProps) {
  return (
    <Modal open={taskId !== null} onOpenChange={(open) => !open && onClose()} title="Task" wide>
      {taskId !== null && (
        <TaskDetail
          taskId={taskId}
          mode={mode}
          canReopen={canReopen}
          canEdit={canEdit && mode === 'manager'}
          canDelete={canDelete && mode === 'manager'}
          onClose={onClose}
        />
      )}
    </Modal>
  );
}

function TaskDetail({
  taskId,
  mode,
  canReopen,
  canEdit,
  canDelete,
  onClose,
}: {
  taskId: number;
  mode: 'mine' | 'manager';
  canReopen: boolean;
  canEdit: boolean;
  canDelete: boolean;
  onClose: () => void;
}) {
  const qc = useQueryClient();
  const api = mode === 'mine' ? myWorkApi : staffTasksApi;
  const queryKey = ['admin-staff-task', mode, taskId];
  const { data: task, isLoading, isError, refetch } = useQuery({ queryKey, queryFn: () => api.show(taskId) });
  const [comment, setComment] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [editing, setEditing] = useState(false);

  const refresh = (next?: StaffTask) => {
    if (next) qc.setQueryData(queryKey, next);
    void qc.invalidateQueries({ queryKey: ['admin-staff-tasks'] });
    void qc.invalidateQueries({ queryKey: ['admin-my-tasks'] });
    void qc.invalidateQueries({ queryKey: ['admin-staff'] });
  };

  const setStatus = useMutation({
    mutationFn: (status: TaskStatus) => api.setStatus(taskId, status, comment.trim() || undefined),
    onSuccess: (next) => {
      toast(`Task is now ${TASK_STATUS_LABELS[next.status] ?? next.status}`);
      setComment('');
      setError(null);
      refresh(next);
    },
    onError: (err) => setError(errorMessage(err, 'Could not update the status')),
  });

  const addComment = useMutation({
    mutationFn: () => api.comment(taskId, comment.trim()),
    onSuccess: (next) => {
      setComment('');
      setError(null);
      refresh(next);
    },
    onError: (err) => setError(errorMessage(err, 'Could not add the comment')),
  });

  const remove = useMutation({
    mutationFn: () => staffTasksApi.remove(taskId),
    onSuccess: () => {
      toast('Task deleted');
      refresh();
      onClose();
    },
    onError: (err) => setError(errorMessage(err, 'Could not delete the task')),
  });

  if (isLoading) return <Skeleton rows={6} />;
  if (isError || !task) return <ErrorState onRetry={() => void refetch()} />;

  const submitComment = (e: FormEvent) => {
    e.preventDefault();
    if (!comment.trim()) return setError('Write a comment first.');
    addComment.mutate();
  };

  return (
    <div className="space-y-5">
      <div>
        <div className="flex flex-wrap items-center gap-2">
          <span className="font-mono text-xs text-neutral-400">{task.task_number}</span>
          <TaskStatusBadge status={task.status} />
          <PriorityBadge priority={task.priority} />
          {task.is_overdue && <span className="text-xs font-semibold text-red-600">Overdue</span>}
        </div>
        <h3 className="mt-1 text-lg font-semibold text-neutral-900">{task.title}</h3>
        {task.description && <p className="mt-1 whitespace-pre-line text-sm text-neutral-600">{task.description}</p>}
      </div>

      <dl className="grid grid-cols-2 gap-3 rounded-xl bg-ink-50 p-3 text-sm sm:grid-cols-3">
        <Info label="Assigned to" value={task.assignee?.name ?? `#${task.assigned_to}`} />
        <Info label="Assigned by" value={task.assigner?.name ?? '—'} />
        <Info label="Section" value={task.department?.name ?? '—'} />
        <Info label="Due" value={formatDateTime(task.due_at)} />
        <Info label="Started" value={formatDateTime(task.started_at)} />
        <Info label="Completed" value={formatDateTime(task.completed_at)} />
        <Info label="Time spent" value={formatDuration(task.time_spent_seconds)} />
        <Info label="On time" value={task.completed_on_time == null ? '—' : task.completed_on_time ? 'Yes' : 'No, late'} />
        <Info label="Created" value={formatDateTime(task.created_at)} />
      </dl>

      {(mode === 'mine' || canEdit || canDelete) && (
        <div className="space-y-2">
          {(mode === 'mine' || canEdit) && (
            <>
              <Textarea
                aria-label="Comment"
                rows={2}
                maxLength={2000}
                value={comment}
                onChange={(e) => setComment(e.target.value)}
                placeholder="Add a note (sent with a status change, or on its own)"
              />
              <div className="flex flex-wrap items-center gap-2">
                {nextStatuses(task.status, canReopen).map((status) => (
                  <Button
                    key={status}
                    size="sm"
                    variant={status === 'completed' ? 'success' : 'outline'}
                    loading={setStatus.isPending && setStatus.variables === status}
                    disabled={setStatus.isPending}
                    onClick={() => setStatus.mutate(status)}
                  >
                    {STATUS_ACTION_LABELS[status]}
                  </Button>
                ))}
                <form onSubmit={submitComment}>
                  <Button type="submit" size="sm" variant="ghost" loading={addComment.isPending}>
                    <MessageSquare className="h-3.5 w-3.5" /> Comment
                  </Button>
                </form>
              </div>
            </>
          )}
          <div className="flex flex-wrap items-center gap-2">
            <span className="flex-1" />
            {canEdit && (
              <Button size="sm" variant="outline" onClick={() => setEditing(true)}>
                <Pencil className="h-3.5 w-3.5" /> Edit
              </Button>
            )}
            {canDelete && (
              <Button
                size="sm"
                variant="ghost"
                className="text-red-600"
                loading={remove.isPending}
                onClick={() => {
                  if (window.confirm(`Delete ${task.task_number}? It stays in the audit log.`)) remove.mutate();
                }}
              >
                <Trash2 className="h-3.5 w-3.5" /> Delete
              </Button>
            )}
          </div>
          {error && (
            <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
              {error}
            </p>
          )}
        </div>
      )}

      <div>
        <h4 className="mb-2 text-sm font-semibold text-neutral-800">History</h4>
        <ol className="space-y-3 border-l border-ink-100 pl-4">
          {(task.updates ?? []).map((update) => (
            <li key={update.id} className="relative text-sm">
              <span className="absolute -left-[21px] top-1.5 h-2.5 w-2.5 rounded-full border-2 border-white bg-brand-500" />
              <p className="text-neutral-800">{describeUpdate(update)}</p>
              {update.comment && <p className="mt-0.5 whitespace-pre-line rounded-lg bg-ink-50 px-2 py-1 text-neutral-600">{update.comment}</p>}
              <p className="mt-0.5 flex items-center gap-1 text-xs text-neutral-400">
                <Clock className="h-3 w-3" /> {formatDateTime(update.created_at)} · {update.user?.name ?? 'System'}
              </p>
            </li>
          ))}
          {(task.updates ?? []).length === 0 && <li className="text-sm text-neutral-400">No history yet.</li>}
        </ol>
      </div>

      {canEdit && <TaskFormModal open={editing} onOpenChange={setEditing} task={task} onSaved={(saved) => refresh(saved)} />}
    </div>
  );
}

function Info({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <dt className="text-xs text-neutral-500">{label}</dt>
      <dd className="font-medium text-neutral-800">{value}</dd>
    </div>
  );
}

export function describeUpdate(update: Pick<StaffTaskUpdate, 'type' | 'from_status' | 'to_status'>): string {
  const label = (s: TaskStatus | null) => (s ? (TASK_STATUS_LABELS[s] ?? s) : '—');
  switch (update.type) {
    case 'created':
      return 'Task assigned';
    case 'status_changed':
      return `Status: ${label(update.from_status)} → ${label(update.to_status)}`;
    case 'comment':
      return 'Comment';
    case 'reassigned':
      return 'Reassigned';
    case 'updated':
      return 'Details edited';
    case 'deleted':
      return 'Task deleted';
    default:
      return update.type;
  }
}
