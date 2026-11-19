import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, BadgeCheck, ReceiptText } from 'lucide-react';
import { penaltiesApi } from '@/repositories/vendor';
import { useAuthStore } from '@/store/authStore';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { StatCard } from '@/components/ui/stat';
import { Skeleton, ErrorState } from '@/components/ui/state';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Pagination } from '@/components/ui/pagination';
import { formatCurrency, formatDate } from '@/lib/utils';
import { penaltyOrderNumber, reasonLabel, statusLabel, summariseMonth } from '@/lib/penalties';

const statusTone = (status: string) => (status === 'applied' ? 'danger' : status === 'waived' || status === 'reversed' ? 'success' : 'neutral');

const monthTitle = (month?: string | null): string => {
  const d = month ? new Date(`${month}-01T00:00:00`) : new Date();
  return Number.isNaN(d.getTime()) ? 'This month' : d.toLocaleDateString('en-IN', { month: 'long', year: 'numeric' });
};

/**
 * Owner-only penalties section of Earnings: this month's summary, the policy
 * (from the admin's rules) and the penalty history with applied / waived status.
 */
export function PenaltiesPanel() {
  const [page, setPage] = useState(1);
  // Money is owner-only (the API answers 403 for dark-store staff).
  const staff = useAuthStore((s) => s.profile?.is_vendor_staff === true);
  const q = useQuery({ queryKey: ['vendor-penalties', page], queryFn: () => penaltiesApi.list(page), enabled: !staff });

  if (staff) return <p className="py-10 text-center text-sm text-neutral-500">Penalties are visible to the store owner only.</p>;
  if (q.isLoading) return <Skeleton className="py-10" />;
  if (q.isError || !q.data) return <ErrorState onRetry={() => void q.refetch()} />;

  const data = q.data;
  const summary = data.summary ?? summariseMonth(data.penalties);

  return (
    <div className="space-y-6">
      <div className="grid gap-4 sm:grid-cols-3">
        <StatCard
          label={`Penalties · ${monthTitle(summary.month)}`}
          value={formatCurrency(summary.total_amount)}
          icon={AlertTriangle}
          tone="brand"
          sub={`${summary.count} charged, deducted from settlements`}
        />
        <StatCard
          label="Waived this month"
          value={formatCurrency(summary.waived_amount ?? 0)}
          icon={BadgeCheck}
          tone="success"
          sub={`${summary.waived_count ?? 0} credited back`}
        />
        <Card>
          <p className="text-xs font-semibold uppercase tracking-wide text-neutral-400">By reason</p>
          {summary.by_reason.length === 0 ? (
            <p className="mt-2 text-sm text-neutral-500">No penalties this month.</p>
          ) : (
            <ul className="mt-2 space-y-1 text-sm">
              {summary.by_reason.map((r) => (
                <li key={r.reason} className="flex justify-between gap-2">
                  <span className="text-neutral-600">
                    {reasonLabel(r.reason)} ({r.count})
                  </span>
                  <span className="font-medium text-neutral-900">{formatCurrency(r.amount)}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>

      {data.policy.length > 0 && (
        <Card>
          <h2 className="flex items-center gap-2 font-bold text-neutral-900">
            <ReceiptText className="h-4 w-4" /> Penalty policy
          </h2>
          <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-neutral-700">
            {data.policy.map((line, i) => (
              <li key={i}>{line}</li>
            ))}
          </ul>
          <p className="mt-2 text-xs text-neutral-500">
            Penalties are deducted from your next settlement. Not charged when the customer or admin cancels, or when the
            order came in outside your store hours. Contact support if you think one is wrong.
          </p>
        </Card>
      )}

      <Card className="px-0 py-0">
        <Table>
          <THead>
            <THeadRow>
              <THeadCell>Date</THeadCell>
              <THeadCell>Reason</THeadCell>
              <THeadCell>Order</THeadCell>
              <THeadCell className="text-right">Amount</THeadCell>
              <THeadCell>Status</THeadCell>
            </THeadRow>
          </THead>
          <TBody>
            {data.penalties.length === 0 && (
              <TRow>
                <TCell colSpan={5} className="text-center text-neutral-400">
                  No penalties so far.
                </TCell>
              </TRow>
            )}
            {data.penalties.map((p) => {
              const credited = p.status === 'waived' || p.status === 'reversed';
              const order = penaltyOrderNumber(p);
              return (
                <TRow key={p.id}>
                  <TCell className="text-sm">{formatDate(p.created_at)}</TCell>
                  <TCell>
                    <p className="text-sm font-medium text-neutral-900">{reasonLabel(p.reason, p.reason_label)}</p>
                    {p.description && <p className="text-xs text-neutral-500">{p.description}</p>}
                    {credited && p.waived_reason && <p className="text-xs text-emerald-700">Waived: {p.waived_reason}</p>}
                    {p.is_grace && <p className="text-xs text-amber-700">Free this time (monthly allowance)</p>}
                    {p.source === 'admin' && <p className="text-xs text-neutral-400">Added by admin</p>}
                  </TCell>
                  <TCell className="font-mono text-xs">{order ? `#${order}` : '—'}</TCell>
                  <TCell className={`text-right font-medium ${credited ? 'text-neutral-400 line-through' : 'text-red-600'}`}>
                    −{formatCurrency(p.amount)}
                  </TCell>
                  <TCell>
                    <Badge tone={statusTone(String(p.status))}>{statusLabel(String(p.status))}</Badge>
                  </TCell>
                </TRow>
              );
            })}
          </TBody>
        </Table>
        <Pagination page={data.current_page} lastPage={data.last_page} total={data.total} onChange={setPage} />
      </Card>
    </div>
  );
}
