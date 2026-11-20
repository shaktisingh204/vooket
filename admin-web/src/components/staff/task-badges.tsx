import { Badge } from '@/components/ui/badge';
import { ApiError } from '@/lib/api';
import type { TaskPriority, TaskStatus } from '@/repositories/staff';
import { PRIORITY_LABELS, PRIORITY_TONES, TASK_STATUS_LABELS, TASK_STATUS_TONES } from './staff-meta';

export function TaskStatusBadge({ status }: { status: TaskStatus }) {
  return <Badge tone={TASK_STATUS_TONES[status] ?? 'neutral'}>{TASK_STATUS_LABELS[status] ?? status}</Badge>;
}

export function PriorityBadge({ priority }: { priority: TaskPriority }) {
  return <Badge tone={PRIORITY_TONES[priority] ?? 'neutral'}>{PRIORITY_LABELS[priority] ?? priority}</Badge>;
}

export function OnlineDot({ online }: { online: boolean }) {
  return (
    <span
      aria-label={online ? 'Online' : 'Offline'}
      title={online ? 'Online' : 'Offline'}
      className={`inline-block h-2 w-2 shrink-0 rounded-full ${online ? 'bg-emerald-500' : 'bg-neutral-300'}`}
    />
  );
}

/** First validation message of an API error, or its message. */
export function errorMessage(err: unknown, fallback: string): string {
  if (err instanceof ApiError && err.errors) return Object.values(err.errors).flat()[0] ?? err.message;
  return err instanceof Error ? err.message : fallback;
}
