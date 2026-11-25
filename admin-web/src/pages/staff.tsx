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
          {/* Fits a 1366px laptop: fixed layout, wrapping cells and merged columns. */}
          <Table className="table-fixed">
            <THead>
              <THeadRow>
                <THeadCell compact className="w-[22%]">Staff</THeadCell>
                <THeadCell compact className="w-[20%]">Contact</THeadCell>
                <THeadCell compact className="w-[18%]">Role &amp; department</THeadCell>
                <THeadCell compact className="w-[18%]">Now working in</THeadCell>
                <THeadCell compact className="w-[22%]">Today &amp; tasks</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {data.data.map((s) => (
                <TRow key={s.id} clickable onClick={() => navigate(`/staff/${s.id}`)}>
                  <TCell compact>
                    <div className="flex items-start gap-2">
                      <span className="mt-1.5 flex">
                        <OnlineDot online={s.is_online} />
                      </span>
                      <div className="min-w-0">
                        <Link to={`/staff/${s.id}`} className="font-medium text-neutral-900 hover:text-brand-700" onClick={(e) => e.stopPropagation()}>
                          {s.name}
                        </Link>
                        <p className="text-xs text-neutral-400">{s.designation?.trim() || 'No designation'}</p>
                        <p className="font-mono text-xs text-neutral-500">{s.staff_code}</p>
                      </div>
                    </div>
                  </TCell>
                  <TCell compact className="text-xs">
                    <p className="text-neutral-800">{s.phone ?? '—'}</p>
                    <p className="break-all text-neutral-400">{s.email ?? ''}</p>
                  </TCell>
                  <TCell compact className="text-xs">
                    <p className="text-neutral-800">{s.roles.map((r) => r.name).join(', ') || '—'}</p>
                    <p className="text-neutral-400">{s.department?.name ?? 'No department'}</p>
                  </TCell>
                  <TCell compact className="text-sm">
                    <p>
                      {s.is_online && s.current_section_label ? (
                        s.current_section_label
                      ) : (
                        <span className="text-neutral-400">{s.current_section_label ? `Last: ${s.current_section_label}` : '—'}</span>
                      )}
                    </p>
                    <p className="text-xs text-neutral-400">Last active {s.last_active_at ? timeFromNow(s.last_active_at) : 'never'}</p>
                  </TCell>
                  <TCell compact className="text-xs">
                    <p>
                      {s.today?.actions ?? 0} actions · {s.today?.tasks_completed ?? 0} done · {formatDuration(s.today?.active_seconds)}
                    </p>
                    <p className="text-neutral-500">
                      {s.open_tasks ?? 0} open tasks
                      {(s.overdue_tasks ?? 0) > 0 && <span className="ml-1 font-semibold text-red-600">· {s.overdue_tasks} overdue</span>}
                    </p>
                  </TCell>
                </TRow>
              ))}
              {data.data.length === 0 && (
                <TRow>
                  <TCell compact colSpan={5} className="py-8 text-center text-neutral-500">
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
