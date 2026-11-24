import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { AlarmClock, Building2, ChartColumn, CheckCircle2, ClipboardList, ListTodo, RefreshCw, UserPlus, Users, Wifi } from 'lucide-react';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input, Select } from '@/components/ui/input';
import { StatCard } from '@/components/ui/stat';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Pagination } from '@/components/ui/pagination';
import { Table, TBody, TCell, THead, THeadCell, THeadRow, TRow } from '@/components/ui/table';
import { timeFromNow } from '@/lib/utils';
import { departmentsApi, staffApi } from '@/repositories/staff';
import { useAuthStore } from '@/store/authStore';
import { DepartmentsModal } from '@/components/staff/departments-modal';
import { OnlineDot } from '@/components/staff/task-badges';
import { StaffAccountModal } from '@/components/staff/staff-account-modal';
import { canDeleteTasks, canManageStaff, formatDuration, isSuperAdmin } from '@/components/staff/staff-meta';

/** Staff overview: who is working, in which section, and today's work. */
export function StaffPage() {
  const profile = useAuthStore((s) => s.profile);
  const navigate = useNavigate();
  const [search, setSearch] = useState('');
  const [department, setDepartment] = useState('');
  const [presence, setPresence] = useState<'' | 'online' | 'offline'>('');
  const [page, setPage] = useState(1);
  const [departmentsOpen, setDepartmentsOpen] = useState(false);
  const [addOpen, setAddOpen] = useState(false);

  const { data, isLoading, isError, refetch, isFetching } = useQuery({
    queryKey: ['admin-staff', 'list', { page, search, department, presence }],
    queryFn: () => staffApi.list({ page, search: search.trim(), department_id: department ? Number(department) : null, presence }),
    placeholderData: keepPreviousData,
    refetchInterval: 60_000,
  });
  const departments = useQuery({ queryKey: ['admin-staff-departments'], queryFn: departmentsApi.list });

  return (
    <>
      <PageHeader
        title="Staff activity"
        description="Every admin staff member with their Staff ID, designation, mobile, role, what section they are working in right now and what they have done today."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            {isSuperAdmin(profile) && (
              <Button size="sm" onClick={() => setAddOpen(true)}>
                <UserPlus className="h-3.5 w-3.5" /> Add staff
              </Button>
            )}
            <Button variant="outline" size="sm" onClick={() => void refetch()}>
              <RefreshCw className="h-3.5 w-3.5" /> Refresh
            </Button>
            <Button variant="outline" size="sm" onClick={() => setDepartmentsOpen(true)}>
              <Building2 className="h-3.5 w-3.5" /> Departments
            </Button>
            <Button asChild variant="outline" size="sm">
              <Link to="/staff-reports">
                <ChartColumn className="h-3.5 w-3.5" /> Reports
              </Link>
            </Button>
            <Button asChild size="sm">
              <Link to="/staff-tasks">
                <ClipboardList className="h-3.5 w-3.5" /> Tasks
              </Link>
            </Button>
          </div>
        }
      />

      {data && (
        <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-5">
          <StatCard label="Staff" value={data.summary.total_staff} icon={Users} />
          <StatCard label="Online now" value={data.summary.online} icon={Wifi} tone="success" />
          <StatCard label="Open tasks" value={data.summary.open_tasks} icon={ListTodo} tone="violet" />
          <StatCard label="Overdue tasks" value={data.summary.overdue_tasks} icon={AlarmClock} tone="warning" />
          <StatCard label="Completed today" value={data.summary.completed_today} icon={CheckCircle2} tone="success" />
        </div>
      )}

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Input
          aria-label="Search staff"
          className="w-60"
          placeholder="Search name, email, mobile"
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            setPage(1);
          }}
        />
        <Select
          aria-label="Filter by department"
          className="w-48"
          value={department}
          onChange={(e) => {
            setDepartment(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All departments</option>
          {(departments.data ?? []).map((d) => (
            <option key={d.id} value={d.id}>
              {d.name}
            </option>
          ))}
        </Select>
        <Select
          aria-label="Filter by presence"
          className="w-36"
          value={presence}
          onChange={(e) => {
            setPresence(e.target.value as '' | 'online' | 'offline');
            setPage(1);
          }}
        >
          <option value="">Everyone</option>
          <option value="online">Online</option>
          <option value="offline">Offline</option>
        </Select>
      </div>

      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : (
        <Card className={`px-0 py-0 ${isFetching ? 'opacity-70 transition-opacity' : 'transition-opacity'}`}>
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Staff</THeadCell>
                <THeadCell>Staff ID</THeadCell>
                <THeadCell>Contact</THeadCell>
                <THeadCell>Role</THeadCell>
                <THeadCell>Department</THeadCell>
                <THeadCell>Now working in</THeadCell>
                <THeadCell>Last active</THeadCell>
                <THeadCell>Today</THeadCell>
                <THeadCell>Tasks</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {data.data.map((s) => (
                <TRow key={s.id} clickable onClick={() => navigate(`/staff/${s.id}`)}>
                  <TCell>
                    <div className="flex items-center gap-2">
                      <OnlineDot online={s.is_online} />
                      <div>
                        <Link to={`/staff/${s.id}`} className="font-medium text-neutral-900 hover:text-brand-700" onClick={(e) => e.stopPropagation()}>
                          {s.name}
                        </Link>
                        <p className="text-xs text-neutral-400">{s.designation ?? 'No designation'}</p>
                      </div>
                    </div>
                  </TCell>
                  <TCell className="whitespace-nowrap font-mono text-xs">{s.staff_code}</TCell>
                  <TCell className="text-xs">
                    <p className="text-neutral-800">{s.phone ?? '—'}</p>
                    <p className="text-neutral-400">{s.email ?? ''}</p>
                  </TCell>
                  <TCell className="text-xs">{s.roles.map((r) => r.name).join(', ') || '—'}</TCell>
                  <TCell>{s.department?.name ?? <span className="text-neutral-400">Not assigned</span>}</TCell>
                  <TCell>{s.is_online && s.current_section_label ? s.current_section_label : <span className="text-neutral-400">{s.current_section_label ? `Last: ${s.current_section_label}` : '—'}</span>}</TCell>
                  <TCell>{s.last_active_at ? timeFromNow(s.last_active_at) : 'Never'}</TCell>
                  <TCell className="text-xs">
                    {s.today?.actions ?? 0} actions · {s.today?.tasks_completed ?? 0} done · {formatDuration(s.today?.active_seconds)}
                  </TCell>
                  <TCell className="text-xs">
                    {s.open_tasks ?? 0} open
                    {(s.overdue_tasks ?? 0) > 0 && <span className="ml-1 font-semibold text-red-600">· {s.overdue_tasks} overdue</span>}
                  </TCell>
                </TRow>
              ))}
              {data.data.length === 0 && (
                <TRow>
                  <TCell colSpan={9} className="py-8 text-center text-neutral-500">
                    No staff found.
                  </TCell>
                </TRow>
              )}
            </TBody>
          </Table>
          <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </Card>
      )}

      <StaffAccountModal open={addOpen} onClose={() => setAddOpen(false)} />
      <DepartmentsModal open={departmentsOpen} onOpenChange={setDepartmentsOpen} canEdit={canManageStaff(profile)} canDelete={canDeleteTasks(profile)} />
    </>
  );
}
