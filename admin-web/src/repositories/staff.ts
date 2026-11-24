import { apiBlob, apiClient, apiPayload } from '@/lib/api';

/**
 * Staff activity tracking (backend: StaffController, StaffTaskController,
 * StaffDepartmentController, StaffReportController, MyStaffWorkController).
 *
 * Staff are admin-panel users. Managers (module `staff`) see everyone's
 * work; every admin sees and updates their own tasks under `/admin/me/*`.
 * Start / completion times and time spent are recorded by the server on
 * status changes.
 */
export type TaskStatus = 'pending' | 'in_progress' | 'on_hold' | 'completed';
export type TaskPriority = 'low' | 'medium' | 'high' | 'urgent';

export const TASK_STATUSES: TaskStatus[] = ['pending', 'in_progress', 'on_hold', 'completed'];
export const TASK_PRIORITIES: TaskPriority[] = ['low', 'medium', 'high', 'urgent'];

export interface StaffDepartment {
  id: number;
  name: string;
  slug: string;
  description: string | null;
  is_active: boolean;
  sort_order: number;
  staff_count?: number;
  open_tasks?: number;
}

export interface StaffMember {
  id: number;
  staff_code: string;
  employee_code: string | null;
  name: string;
  email: string | null;
  phone: string | null;
  avatar?: string | null;
  is_active: boolean;
  roles: { id: number; name: string; slug: string }[];
  department: StaffDepartment | null;
  designation: string | null;
  responsibilities: string[];
  last_active_at: string | null;
  is_online: boolean;
  current_section: string | null;
  current_section_label: string | null;
  current_path: string | null;
  last_login_at?: string | null;
  today?: { actions: number; tasks_completed: number; active_seconds: number };
  open_tasks?: number;
  overdue_tasks?: number;
}

export interface StaffTaskUpdate {
  id: number;
  type: 'created' | 'status_changed' | 'comment' | 'updated' | 'reassigned' | 'deleted' | string;
  from_status: TaskStatus | null;
  to_status: TaskStatus | null;
  comment: string | null;
  meta?: Record<string, unknown> | null;
  user: { id: number; name: string } | null;
  created_at: string | null;
}

export interface StaffTask {
  id: number;
  task_number: string;
  title: string;
  description: string | null;
  priority: TaskPriority;
  status: TaskStatus;
  status_label: string;
  department: { id: number; name: string } | null;
  department_id: number | null;
  assigned_to: number;
  assignee: { id: number; name: string; email?: string | null } | null;
  assigned_by: number | null;
  assigner: { id: number; name: string } | null;
  due_at: string | null;
  started_at: string | null;
  completed_at: string | null;
  completed_on_time: boolean | null;
  is_overdue: boolean;
  time_spent_seconds: number;
  created_at: string | null;
  updated_at?: string | null;
  updates?: StaffTaskUpdate[];
}

export interface StaffDetail extends StaffMember {
  task_counts: Record<TaskStatus, number>;
  overdue_tasks: number;
  tasks: StaffTask[];
}

export interface StaffOptions {
  staff: { id: number; name: string; email: string | null; department_id: number | null }[];
  departments: StaffDepartment[];
  /** Admin-panel roles a staff account can be given. */
  roles?: { id: number; name: string; slug: string }[];
}

/** Create a staff account (super admin only). Staff ID is generated when blank. */
export interface StaffAccountPayload {
  name: string;
  designation: string;
  phone: string;
  email: string;
  password: string;
  role_id: number;
  employee_code?: string | null;
  department_id?: number | null;
}

/** Edit a staff account (super admin only). A blank password keeps the current one. */
export type StaffAccountUpdatePayload = Partial<Omit<StaffAccountPayload, 'password' | 'department_id'>> & {
  password?: string | null;
};

export interface ActivitySection {
  section: string;
  label: string;
  active_seconds: number;
  actions: number;
}

export interface DailyActivity {
  date: string;
  timezone: string;
  summary: {
    actions: number;
    task_updates: number;
    tasks_completed: number;
    tasks_completed_on_time: number;
    active_seconds: number;
    task_seconds: number;
    first_seen_at: string | null;
    last_seen_at: string | null;
  };
  sections: ActivitySection[];
  actions: {
    id: number;
    action: string;
    description: string | null;
    entity_type: string | null;
    entity_id: number | null;
    section: string;
    section_label: string;
    level: string;
    created_at: string | null;
  }[];
  actions_truncated: boolean;
  task_updates: (Omit<StaffTaskUpdate, 'user' | 'meta'> & { task: { id: number; task_number: string; title: string; status: TaskStatus } | null })[];
  completed_tasks: {
    id: number;
    task_number: string;
    title: string;
    department: string | null;
    started_at: string | null;
    completed_at: string | null;
    due_at: string | null;
    completed_on_time: boolean | null;
    time_spent_seconds: number;
  }[];
}

export interface TaskSummary {
  by_status: Record<TaskStatus, number>;
  overdue: number;
}

export interface Paged<T> {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
}

export interface StaffList extends Paged<StaffMember> {
  summary: { total_staff: number; online: number; open_tasks: number; overdue_tasks: number; completed_today: number };
}

export interface TaskList extends Paged<StaffTask> {
  summary: TaskSummary;
}

export interface MyTaskList extends TaskList {
  profile: { department: string | null; designation: string | null; responsibilities: string[] };
}

export interface PerformanceRow {
  user_id: number;
  staff_code: string;
  name: string;
  email: string | null;
  phone?: string | null;
  designation?: string | null;
  department: string | null;
  tasks_assigned: number;
  tasks_completed: number;
  tasks_open: number;
  tasks_overdue: number;
  completion_rate: number | null;
  on_time_rate: number | null;
  avg_completion_seconds: number | null;
  avg_work_seconds: number | null;
  actions: number;
  task_updates: number;
  active_seconds: number;
  active_days: number;
}

export interface PerformanceReport {
  rows: PerformanceRow[];
  totals: {
    staff: number;
    tasks_assigned: number;
    tasks_completed: number;
    tasks_open: number;
    tasks_overdue: number;
    completion_rate: number | null;
    on_time_rate: number | null;
    avg_completion_seconds: number | null;
    actions: number;
    active_seconds: number;
  };
}

export interface DailyReportRow {
  date: string;
  user_id: number;
  staff_code: string;
  name: string;
  email: string | null;
  phone?: string | null;
  designation?: string | null;
  department: string | null;
  tasks_assigned: number;
  tasks_completed: number;
  tasks_completed_on_time: number;
  task_updates: number;
  actions: number;
  active_seconds: number;
  first_seen_at: string | null;
  last_seen_at: string | null;
}

export interface StaffReportFilters {
  from: string;
  to: string;
  department_id?: number | null;
  user_id?: number | null;
}

export interface TaskFilters {
  page?: number;
  status?: TaskStatus | '';
  priority?: TaskPriority | '';
  assigned_to?: number | null;
  department_id?: number | null;
  overdue?: boolean;
  search?: string;
  per_page?: number;
}

export interface TaskPayload {
  title: string;
  description?: string | null;
  department_id?: number | null;
  priority?: TaskPriority;
  assigned_to: number;
  due_at?: string | null;
}

export interface ProfilePayload {
  department_id: number | null;
  employee_code: string | null;
  designation: string | null;
  responsibilities: string[];
}

type Pagination = { current_page?: number; last_page?: number; total?: number };

function qs(params: Record<string, string | number | boolean | null | undefined>): string {
  const q = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value === null || value === undefined || value === '' || value === false) continue;
    q.set(key, value === true ? '1' : String(value));
  }
  const s = q.toString();
  return s ? `?${s}` : '';
}

async function paged<T, S>(path: string): Promise<Paged<T> & { summary: S; meta: Record<string, unknown> }> {
  const payload = await apiPayload<T[]>(path);
  const rows = Array.isArray(payload.data) ? payload.data : [];
  const meta = (payload.meta ?? {}) as { pagination?: Pagination; summary?: S } & Record<string, unknown>;
  const pg = meta.pagination ?? {};
  return {
    data: rows,
    current_page: pg.current_page ?? 1,
    last_page: pg.last_page ?? 1,
    total: pg.total ?? rows.length,
    summary: (meta.summary ?? {}) as S,
    meta,
  };
}

const emptyTaskSummary = (): TaskSummary => ({ by_status: { pending: 0, in_progress: 0, on_hold: 0, completed: 0 }, overdue: 0 });

function taskSummary(raw: Partial<TaskSummary> | undefined): TaskSummary {
  const base = emptyTaskSummary();
  return { by_status: { ...base.by_status, ...(raw?.by_status ?? {}) }, overdue: Number(raw?.overdue ?? 0) };
}

export const staffApi = {
  list: async (filters: { page?: number; search?: string; department_id?: number | null; presence?: 'online' | 'offline' | '' } = {}): Promise<StaffList> => {
    const res = await paged<StaffMember, Partial<StaffList['summary']>>(`/admin/staff${qs({ ...filters, per_page: 50 })}`);
    return {
      ...res,
      summary: { total_staff: 0, online: 0, open_tasks: 0, overdue_tasks: 0, completed_today: 0, ...res.summary },
    };
  },
  options: () => apiClient.get<StaffOptions>('/admin/staff/options'),
  show: (id: number) => apiClient.get<StaffDetail>(`/admin/staff/${id}`),
  updateProfile: (id: number, body: Partial<ProfilePayload>) => apiClient.put<StaffMember>(`/admin/staff/${id}/profile`, body),
  createAccount: (body: StaffAccountPayload) => apiClient.post<StaffMember>('/admin/staff/accounts', body),
  updateAccount: (id: number, body: StaffAccountUpdatePayload) => apiClient.put<StaffMember>(`/admin/staff/${id}/account`, body),
  activity: (id: number, date?: string) => apiClient.get<DailyActivity>(`/admin/staff/${id}/activity${qs({ date })}`),
};

export const departmentsApi = {
  list: () => apiClient.get<StaffDepartment[]>('/admin/staff-departments'),
  create: (body: { name: string; description?: string | null }) => apiClient.post<StaffDepartment>('/admin/staff-departments', body),
  update: (id: number, body: Partial<Pick<StaffDepartment, 'name' | 'description' | 'is_active' | 'sort_order'>>) =>
    apiClient.put<StaffDepartment>(`/admin/staff-departments/${id}`, body),
  remove: (id: number) => apiClient.delete<null>(`/admin/staff-departments/${id}`),
};

export const staffTasksApi = {
  list: async (filters: TaskFilters = {}): Promise<TaskList> => {
    const res = await paged<StaffTask, Partial<TaskSummary>>(`/admin/staff-tasks${qs({ per_page: 50, ...filters })}`);
    return { ...res, summary: taskSummary(res.summary) };
  },
  show: (id: number) => apiClient.get<StaffTask>(`/admin/staff-tasks/${id}`),
  create: (body: TaskPayload) => apiClient.post<StaffTask>('/admin/staff-tasks', body),
  update: (id: number, body: Partial<TaskPayload>) => apiClient.put<StaffTask>(`/admin/staff-tasks/${id}`, body),
  setStatus: (id: number, status: TaskStatus, comment?: string) =>
    apiClient.post<StaffTask>(`/admin/staff-tasks/${id}/status`, { status, ...(comment ? { comment } : {}) }),
  comment: (id: number, comment: string) => apiClient.post<StaffTask>(`/admin/staff-tasks/${id}/comments`, { comment }),
  remove: (id: number) => apiClient.delete<null>(`/admin/staff-tasks/${id}`),
};

export const myWorkApi = {
  tasks: async (status: TaskStatus | '' = ''): Promise<MyTaskList> => {
    const res = await paged<StaffTask, Partial<TaskSummary>>(`/admin/me/tasks${qs({ status, per_page: 100 })}`);
    const profile = (res.meta.profile ?? {}) as Partial<MyTaskList['profile']>;
    return {
      ...res,
      summary: taskSummary(res.summary),
      profile: { department: profile.department ?? null, designation: profile.designation ?? null, responsibilities: profile.responsibilities ?? [] },
    };
  },
  show: (id: number) => apiClient.get<StaffTask>(`/admin/me/tasks/${id}`),
  setStatus: (id: number, status: TaskStatus, comment?: string) =>
    apiClient.post<StaffTask>(`/admin/me/tasks/${id}/status`, { status, ...(comment ? { comment } : {}) }),
  comment: (id: number, comment: string) => apiClient.post<StaffTask>(`/admin/me/tasks/${id}/comments`, { comment }),
  activity: (date?: string) => apiClient.get<DailyActivity>(`/admin/me/activity${qs({ date })}`),
  heartbeat: (path: string) => apiClient.post<{ last_active_at: string; current_section: string; interval_seconds: number }>('/admin/me/heartbeat', { path }),
};

export const staffReportsApi = {
  performance: (filters: StaffReportFilters) =>
    apiClient.get<PerformanceReport & { filters: StaffReportFilters }>(`/admin/staff-reports/performance${qs({ ...filters })}`),
  daily: (filters: StaffReportFilters) =>
    apiClient.get<{ filters: StaffReportFilters; rows: DailyReportRow[] }>(`/admin/staff-reports/daily${qs({ ...filters })}`),
  /** Download the CSV export and hand it to the browser as a file. */
  async download(filters: StaffReportFilters, type: 'daily' | 'performance'): Promise<void> {
    const blob = await apiBlob(`/admin/staff-reports/export${qs({ ...filters, type })}`);
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `vooket-staff-${type}-report-${filters.from}-to-${filters.to}.csv`;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  },
};
