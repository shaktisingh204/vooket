import { Fragment, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Search } from 'lucide-react';
import { auditLogsApi } from '@/repositories/ops';
import { PageHeader } from '@/components/ui/page-header';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { StatusBadge } from '@/components/ui/status';
import { formatDateTime } from '@/lib/utils';

export function AuditLogsPage() {
  const [page, setPage] = useState(1);
  const [level, setLevel] = useState('');
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [openId, setOpenId] = useState<number | null>(null);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-audit-logs', page, level, search],
    queryFn: () => auditLogsApi.list({ page, level: level || null, search: search || null }),
  });

  return (
    <>
      <PageHeader title="Audit logs" description="Who changed what, when and why: every privileged action with the staff member's name, Staff ID and mobile" />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <div className="relative">
          <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-400" />
          <Input
            placeholder="Action, entity or description…"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === 'Enter') {
                setSearch(query.trim());
                setPage(1);
              }
            }}
            className="w-72 pl-9"
          />
        </div>
        <select
          aria-label="Filter by level"
          className="h-10 rounded-lg border border-ink-200 bg-white px-3 text-sm"
          value={level}
          onChange={(e) => {
            setLevel(e.target.value);
            setPage(1);
          }}
        >
          <option value="">All levels</option>
          <option value="info">info</option>
          <option value="warning">warning</option>
          <option value="error">error</option>
        </select>
      </div>

      <Card className="px-0 py-0">
        {isLoading ? (
          <Skeleton className="p-6" />
        ) : isError || !data ? (
          <ErrorState message="Failed to load audit logs" onRetry={() => void refetch()} />
        ) : (
          <>
            <Table>
              <THead>
                <THeadRow>
                  <THeadCell>When</THeadCell>
                  <THeadCell>Actor</THeadCell>
                  <THeadCell>Action</THeadCell>
                  <THeadCell>Entity</THeadCell>
                  <THeadCell>Level</THeadCell>
                </THeadRow>
              </THead>
              <TBody>
                {data.data.length === 0 && (
                  <TRow>
                    <TCell colSpan={5} className="text-center text-neutral-400">
                      No audit entries.
                    </TCell>
                  </TRow>
                )}
                {data.data.map((log) => (
                  <Fragment key={log.id}>
                    <TRow onClick={() => setOpenId(openId === log.id ? null : log.id)}>
                      <TCell className="text-xs text-neutral-500">{formatDateTime(log.created_at)}</TCell>
                      <TCell className="text-sm">
                        {log.actor?.name ?? log.user?.name ?? 'System'}
                        {(log.actor?.staff_code || log.actor?.phone) && (
                          <span className="block text-xs text-neutral-500">
                            {[log.actor?.staff_code, log.actor?.phone].filter(Boolean).join(' · ')}
                          </span>
                        )}
                        <span className="block text-xs text-neutral-400">{log.role ?? ''}</span>
                      </TCell>
                      <TCell>
                        <p className="font-medium text-neutral-900">{log.action}</p>
                        {log.description && <p className="text-xs text-neutral-500">{log.description}</p>}
                        {log.reason && <p className="text-xs text-neutral-500">Reason: {log.reason}</p>}
                      </TCell>
                      <TCell className="text-sm">
                        {log.entity_type ?? '—'}
                        {log.entity_id ? ` #${log.entity_id}` : ''}
                      </TCell>
                      <TCell>
                        <StatusBadge status={log.level ?? 'info'} />
                      </TCell>
                    </TRow>
                    {openId === log.id && (
                      <TRow>
                        <TCell colSpan={5} className="bg-neutral-50/70">
                          <div className="grid gap-3 md:grid-cols-2">
                            <pre className="overflow-x-auto rounded-lg bg-white p-3 text-xs text-neutral-700">
                              Before: {JSON.stringify(log.old_values ?? {}, null, 2)}
                            </pre>
                            <pre className="overflow-x-auto rounded-lg bg-white p-3 text-xs text-neutral-700">
                              After: {JSON.stringify(log.new_values ?? {}, null, 2)}
                            </pre>
                          </div>
                          <p className="mt-2 text-xs text-neutral-400">IP {log.ip_address ?? '—'}</p>
                        </TCell>
                      </TRow>
                    )}
                  </Fragment>
                ))}
              </TBody>
            </Table>
            <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
          </>
        )}
      </Card>
    </>
  );
}
