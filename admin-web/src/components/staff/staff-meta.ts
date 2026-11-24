import { hasPermission } from '@/lib/permissions';
import type { AdminUser } from '@/typings/models';
import type { TaskPriority, TaskStatus } from '@/repositories/staff';

export const TASK_STATUS_LABELS: Record<TaskStatus, string> = {
  pending: 'Pending',
  in_progress: 'In Progress',
  on_hold: 'On Hold',
  completed: 'Completed',
};

export const TASK_STATUS_TONES: Record<TaskStatus, 'neutral' | 'info' | 'warning' | 'success'> = {
  pending: 'neutral',
  in_progress: 'info',
  on_hold: 'warning',
  completed: 'success',
};

export const PRIORITY_LABELS: Record<TaskPriority, string> = {
  low: 'Low',
  medium: 'Medium',
  high: 'High',
  urgent: 'Urgent',
};

export const PRIORITY_TONES: Record<TaskPriority, 'slate' | 'neutral' | 'warning' | 'danger'> = {
  low: 'slate',
  medium: 'neutral',
  high: 'warning',
  urgent: 'danger',
};

/** Status a staff member can move a task to from its current one (the buttons offered). */
export function nextStatuses(status: TaskStatus, canReopen: boolean): TaskStatus[] {
  switch (status) {
    case 'pending':
      return ['in_progress', 'on_hold', 'completed'];
    case 'in_progress':
      return ['on_hold', 'completed'];
    case 'on_hold':
      return ['in_progress', 'completed'];
    case 'completed':
      return canReopen ? ['in_progress'] : [];
  }
}

export const STATUS_ACTION_LABELS: Record<TaskStatus, string> = {
  pending: 'Move to pending',
  in_progress: 'Start',
  on_hold: 'Put on hold',
  completed: 'Mark completed',
};

/** "1h 25m", "40m", "35s"; "—" for nothing recorded. */
export function formatDuration(seconds: number | null | undefined): string {
  if (seconds == null || !Number.isFinite(seconds) || seconds <= 0) return '—';
  const s = Math.round(seconds);
  const days = Math.floor(s / 86400);
  const hours = Math.floor((s % 86400) / 3600);
  const minutes = Math.floor((s % 3600) / 60);
  if (days > 0) return `${days}d ${hours}h`;
  if (hours > 0) return `${hours}h ${minutes}m`;
  if (minutes > 0) return `${minutes}m`;
  return `${s}s`;
}

export function formatPercent(value: number | null | undefined): string {
  return value == null ? '—' : `${Number(value).toFixed(value % 1 === 0 ? 0 : 1)}%`;
}

export function formatTime(value: string | null | undefined): string {
  if (!value) return '—';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '—';
  return d.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' });
}

/** `YYYY-MM-DD` in the browser's local timezone. */
export function isoDay(d: Date = new Date()): string {
  const local = new Date(d.getTime() - d.getTimezoneOffset() * 60000);
  return local.toISOString().slice(0, 10);
}

/** `datetime-local` input value (local time) <-> ISO string. */
export function toLocalInput(value: string | null | undefined): string {
  if (!value) return '';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '';
  const local = new Date(d.getTime() - d.getTimezoneOffset() * 60000);
  return local.toISOString().slice(0, 16);
}

export function fromLocalInput(value: string): string | null {
  if (!value) return null;
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? null : d.toISOString();
}

export const canViewStaff = (profile: AdminUser | null | undefined) => hasPermission(profile, 'staff.view');
export const canAssignTasks = (profile: AdminUser | null | undefined) => hasPermission(profile, 'staff.create');
export const canManageStaff = (profile: AdminUser | null | undefined) => hasPermission(profile, 'staff.update');
/** Creating staff accounts and changing their login, role or Staff ID is super admin only. */
export const isSuperAdmin = (profile: AdminUser | null | undefined) =>
  Boolean(profile?.is_super_admin || profile?.roles?.some((r) => r.slug === 'super_admin'));
export const canDeleteTasks = (profile: AdminUser | null | undefined) => hasPermission(profile, 'staff.delete');
export const canExportStaff = (profile: AdminUser | null | undefined) => hasPermission(profile, 'staff.export');
