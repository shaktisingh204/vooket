import { useState } from 'react';
import { Link } from 'react-router-dom';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { AlarmClock, CheckCircle2, Clock, Download, ListTodo, Timer, Activity } from 'lucide-react';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { StatCard } from '@/components/ui/stat';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, TBody, TCell, THead, THeadCell, THeadRow, TRow } from '@/components/ui/table';
import { DateRangeFilter } from '@/components/ui/date-range-filter';
import { toast } from '@/components/ui/toast';
import { cn, formatDate } from '@/lib/utils';
import { departmentsApi, staffReportsApi } from '@/repositories/staff';
import type { StaffReportFilters } from '@/repositories/staff';
import { useAuthStore } from '@/store/authStore';
import { errorMessage } from '@/components/staff/task-badges';
import { canExportStaff, formatDuration, formatPercent, formatTime, isoDay } from '@/components/staff/staff-meta';

function daysAgo(days: number): string {
  const d = new Date();
  d.setDate(d.getDate() - days);
  return isoDay(d);
}

/** Staff performance / productivity and daily work reports with CSV export. */
export function StaffReportsPage() {
  const profile = useAuthStore((s) => s.profile);
  const [tab, setTab] = useState<'performance' | 'daily'>('performance');
  const [range, setRange] = useState({ from: daysAgo(6), to: isoDay() });
  const [department, setDepartment] = useState('');
  const [downloading, setDownloading] = useState(false);

  const filters: StaffReportFilters = {
    from: range.from || daysAgo(6),
    to: range.to || isoDay(),
    department_id: department ? Number(department) : null,
  };

  const performance = useQuery({
    queryKey: ['admin-staff-reports', 'performance', filters],
    queryFn: () => staffReportsApi.performance(filters),
    enabled: tab === 'performance',
    placeholderData: keepPreviousData,
  });
  const daily = useQuery({
    queryKey: ['admin-staff-reports', 'daily', filters],
    queryFn: () => staffReportsApi.daily(filters),
    enabled: tab === 'daily',
    placeholderData: keepPreviousData,
  });
  const departments = useQuery({ queryKey: ['admin-staff-departments'], queryFn: departmentsApi.list });

  const download = async () => {
    setDownloading(true);
    try {
      await staffReportsApi.download(filters, tab);
    } catch (err) {
      toast(errorMessage(err, 'Could not export the report'), 'error');
    } finally {
      setDownloading(false);
    }
  };

  const active = tab === 'performance' ? performance : daily;

  return (
    <>
      <PageHeader
        title="Staff reports"
        description="Productivity per staff member (tasks completed against assigned, on-time rate, completion time, actions) and the day-by-day work report."
        actions={
          canExportStaff(profile) ? (
            <Button variant="outline" size="sm" loading={downloading} onClick={() => void download()}>
              <Download className="h-3.5 w-3.5" /> Export CSV
            </Button>
          ) : undefined
        }
      />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div role="tablist" className="flex rounded-xl bg-ink-50 p-1">
          {(['performance', 'daily'] as const).map((t) => (
            <button
              key={t}
              role="tab"
              aria-selected={tab === t}
              className={cn('rounded-lg px-3 py-1.5 text-sm font-medium', tab === t ? 'bg-white text-neutral-900 shadow-sm' : 'text-neutral-500')}
              onClick={() => setTab(t)}
            >
              {t === 'performance' ? 'Performance' : 'Daily work'}
            </button>
          ))}
        </div>
        <DateRangeFilter from={range.from} to={range.to} onChange={setRange} />
        <Select aria-label="Filter by department" className="w-48" value={department} onChange={(e) => setDepartment(e.target.value)}>
          <option value="">All departments</option>
          {(departments.data ?? []).map((d) => (
            <option key={d.id} value={d.id}>
              {d.name}
            </option>
          ))}
        </Select>
      </div>

      {active.isLoading ? (
        <Skeleton className="p-6" />
      ) : active.isError ? (
        <ErrorState message={errorMessage(active.error, 'Could not load the report')} onRetry={() => void active.refetch()} />
      ) : tab === 'performance' && performance.data ? (
        <>
          <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-5">
            <StatCard label="Tasks assigned" value={performance.data.totals.tasks_assigned} icon={ListTodo} />
            <StatCard
              label="Tasks completed"
              value={performance.data.totals.tasks_completed}
              sub={`Completion ${formatPercent(performance.data.totals.completion_rate)}`}
              icon={CheckCircle2}
              tone="success"
            />
            <StatCard label="On-time rate" value={formatPercent(performance.data.totals.on_time_rate)} icon={Timer} tone="violet" />
            <StatCard label="Avg completion time" value={formatDuration(performance.data.totals.avg_completion_seconds)} icon={Clock} tone="slate" />
            <StatCard label="Overdue now" value={performance.data.totals.tasks_overdue} icon={AlarmClock} tone="warning" />
          </div>
          <Card className="px-0 py-0">
            <Table>
              <THead>
                <THeadRow>
                  <THeadCell>Staff</THeadCell>
                  <THeadCell>Department</THeadCell>
                  <THeadCell>Assigned</THeadCell>
                  <THeadCell>Completed</THeadCell>
                  <THeadCell>Completion</THeadCell>
                  <THeadCell>On time</THeadCell>
                  <THeadCell>Avg completion</THeadCell>
                  <THeadCell>Avg work</THeadCell>
                  <THeadCell>Open / overdue</THeadCell>
                  <THeadCell>Actions</THeadCell>
                  <THeadCell>Active time</THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {performance.data.rows.map((r) => (
                  <TRow key={r.user_id}>
                    <TCell>
                      <Link to={`/staff/${r.user_id}`} className="font-medium text-neutral-900 hover:text-brand-700">
                        {r.name}
                      </Link>
                      <p className="text-xs text-neutral-400">{[r.staff_code, r.phone].filter(Boolean).join(' · ')}</p>
                    </TCell>
                    <TCell>{r.department ?? '—'}</TCell>
                    <TCell>{r.tasks_assigned}</TCell>
                    <TCell>{r.tasks_completed}</TCell>
                    <TCell>{formatPercent(r.completion_rate)}</TCell>
                    <TCell>{formatPercent(r.on_time_rate)}</TCell>
                    <TCell>{formatDuration(r.avg_completion_seconds)}</TCell>
                    <TCell>{formatDuration(r.avg_work_seconds)}</TCell>
                    <TCell>
                      {r.tasks_open}
                      {r.tasks_overdue > 0 && <span className="ml-1 text-red-600">/ {r.tasks_overdue}</span>}
                    </TCell>
                    <TCell>{r.actions}</TCell>
                    <TCell>
                      {formatDuration(r.active_seconds)}
                      <span className="block text-xs text-neutral-400">{r.active_days} day(s)</span>
                    </TCell>
                  </TRow>
                ))}
                {performance.data.rows.length === 0 && (
                  <TRow>
                    <TCell colSpan={11} className="py-8 text-center text-neutral-500">
                      No staff in this selection.
                    </TCell>
                  </TRow>
                )}
              </TBody>
            </Table>
          </Card>
        </>
      ) : tab === 'daily' && daily.data ? (
        <Card className="px-0 py-0">
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Date</THeadCell>
                <THeadCell>Staff</THeadCell>
                <THeadCell>Department</THeadCell>
                <THeadCell>Assigned</THeadCell>
                <THeadCell>Completed</THeadCell>
                <THeadCell>Task updates</THeadCell>
                <THeadCell>Actions</THeadCell>
                <THeadCell>Active time</THeadCell>
                <THeadCell>First / last seen</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {daily.data.rows.map((r) => (
                <TRow key={`${r.date}-${r.user_id}`}>
                  <TCell>{formatDate(r.date)}</TCell>
                  <TCell>
                    <Link to={`/staff/${r.user_id}`} className="font-medium text-neutral-900 hover:text-brand-700">
                      {r.name}
                    </Link>
                  </TCell>
                  <TCell>{r.department ?? '—'}</TCell>
                  <TCell>{r.tasks_assigned}</TCell>
                  <TCell>
                    {r.tasks_completed}
                    {r.tasks_completed > 0 && <span className="block text-xs text-neutral-400">{r.tasks_completed_on_time} on time</span>}
                  </TCell>
                  <TCell>{r.task_updates}</TCell>
                  <TCell>
                    <span className="inline-flex items-center gap-1">
                      <Activity className="h-3 w-3 text-neutral-400" /> {r.actions}
                    </span>
                  </TCell>
                  <TCell>{formatDuration(r.active_seconds)}</TCell>
                  <TCell className="text-xs">
                    {formatTime(r.first_seen_at)} – {formatTime(r.last_seen_at)}
                  </TCell>
                </TRow>
              ))}
              {daily.data.rows.length === 0 && (
                <TRow>
                  <TCell colSpan={9} className="py-8 text-center text-neutral-500">
                    No work recorded in this range.
                  </TCell>
                </TRow>
              )}
            </TBody>
          </Table>
        </Card>
      ) : null}
    </>
  );
}
