import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { formatDateTime } from '@/lib/utils';
import { CUSTOMER_EVENT_LABELS, customersApi, type CustomerAccountEvent } from '@/repositories/customers';

const FIELD_LABELS: Record<string, string> = {
  cod_enabled: 'COD',
  online_enabled: 'Online payment',
  customer_level_override: 'Level',
  is_active: 'Active',
  banned_at: 'Banned at',
  ban_reason: 'Ban reason',
  name: 'Name',
  amount: 'Amount',
  type: 'Type',
  balance_after: 'Balance after',
  phone: 'Mobile',
  email: 'Email',
  role: 'Role',
  language: 'Language',
  timezone: 'Time zone',
  currency: 'Currency',
  anonymized: 'Personal data removed',
};

function formatValue(key: string, value: unknown): string {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'boolean') {
    return key === 'cod_enabled' || key === 'online_enabled' ? (value ? 'Enabled' : 'Disabled') : value ? 'Yes' : 'No';
  }
  if (key === 'banned_at' && typeof value === 'string') return formatDateTime(value);
  return String(value);
}

/** "COD: Enabled → Disabled" lines for one history row. */
export function describeChange(event: Pick<CustomerAccountEvent, 'old_values' | 'new_values'>): string[] {
  const oldValues = event.old_values ?? {};
  const newValues = event.new_values ?? {};
  const keys = Array.from(new Set([...Object.keys(oldValues), ...Object.keys(newValues)]));
  return keys.map((key) => {
    const label = FIELD_LABELS[key] ?? key.replace(/_/g, ' ');
    if (key in oldValues) return `${label}: ${formatValue(key, oldValues[key])} → ${formatValue(key, newValues[key])}`;
    return `${label}: ${formatValue(key, newValues[key])}`;
  });
}

/** Customer account history: who changed what, why and when. */
export function CustomerHistoryTab({ customerId }: { customerId: number }) {
  const [page, setPage] = useState(1);
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['admin-customer-history', customerId, page],
    queryFn: () => customersApi.history(customerId, page),
  });

  return (
    <Card className="px-0 py-0">
      <div className="border-b border-ink-100 px-5 py-3">
        <p className="text-sm font-semibold text-neutral-900">Account history</p>
        <p className="text-xs text-neutral-400">Every change to this account and its payment permissions, with who made it, why and when.</p>
      </div>
      {isLoading ? (
        <Skeleton className="p-6" />
      ) : isError || !data ? (
        <ErrorState onRetry={() => void refetch()} />
      ) : data.data.length === 0 ? (
        <p className="px-5 py-6 text-sm text-neutral-400">No changes recorded yet.</p>
      ) : (
        <>
          <Table>
            <THead>
              <THeadRow>
                <THeadCell>Date &amp; time</THeadCell>
                <THeadCell>Change</THeadCell>
                <THeadCell>Changed by</THeadCell>
                <THeadCell>Reason</THeadCell>
              </THeadRow>
            </THead>
            <TBody>
              {data.data.map((event) => (
                <TRow key={event.id}>
                  <TCell className="whitespace-nowrap text-xs text-neutral-500">{formatDateTime(event.created_at)}</TCell>
                  <TCell>
                    <p className="text-sm font-semibold text-neutral-900">{CUSTOMER_EVENT_LABELS[event.event] ?? event.event.replace(/_/g, ' ')}</p>
                    {describeChange(event).map((line) => (
                      <p key={line} className="text-xs text-neutral-500">{line}</p>
                    ))}
                  </TCell>
                  <TCell>
                    {event.actor_type === 'system' ? (
                      <Badge tone="slate">System</Badge>
                    ) : event.actor_type === 'customer' ? (
                      <Badge tone="info">Customer (in app)</Badge>
                    ) : (
                      <>
                        <p className="text-sm">{event.actor_name ?? '—'}</p>
                        {(event.actor_staff_code || event.actor_phone) && (
                          <p className="text-xs text-neutral-500">
                            {[event.actor_staff_code, event.actor_phone].filter(Boolean).join(' · ')}
                          </p>
                        )}
                        {event.actor_role && <p className="text-xs capitalize text-neutral-400">{event.actor_role.replace(/_/g, ' ')}</p>}
                      </>
                    )}
                  </TCell>
                  <TCell className="max-w-xs whitespace-normal text-sm text-neutral-700">{event.reason ?? '—'}</TCell>
                </TRow>
              ))}
            </TBody>
          </Table>
          <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
        </>
      )}
    </Card>
  );
}
