import { Link } from 'react-router-dom';
import { Bot, UserRound } from 'lucide-react';
import type { PenaltySummary, VendorPenalty } from '@/repositories/penalties';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatCurrency, formatDateTime, formatNumber } from '@/lib/utils';
import { REASON_LABELS, STATUS_LABELS, STATUS_TONES } from './penalty-meta';

/** Link to the orders screen pre-searched for this order. */
export function orderLink(orderNumber: string): string {
  return `/orders?search=${encodeURIComponent(orderNumber)}`;
}

interface PenaltiesTableProps {
  rows: VendorPenalty[];
  showVendor?: boolean;
  canWaive?: boolean;
  onWaive?: (penalty: VendorPenalty) => void;
  empty?: string;
}

export function PenaltiesTable({ rows, showVendor = true, canWaive = false, onWaive, empty = 'No penalties match these filters.' }: PenaltiesTableProps) {
  if (rows.length === 0) return <p className="px-5 py-8 text-center text-sm text-neutral-500">{empty}</p>;
  return (
    <Table>
      <THead>
        <THeadRow>
          <THeadCell>Date</THeadCell>
          {showVendor && <THeadCell>Vendor</THeadCell>}
          <THeadCell>Order</THeadCell>
          <THeadCell>Reason</THeadCell>
          <THeadCell className="text-right">Amount</THeadCell>
          <THeadCell>Status</THeadCell>
          <THeadCell>Settlement</THeadCell>
          <THeadCell className="text-right">Actions</THeadCell>
        </THeadRow>
      </THead>
      <TBody>
        {rows.map((p) => (
          <TRow key={p.id}>
            <TCell>
              <p className="text-sm">{formatDateTime(p.created_at)}</p>
              <p className="flex items-center gap-1 text-xs text-neutral-400">
                {p.source === 'auto' ? <Bot className="h-3 w-3" /> : <UserRound className="h-3 w-3" />}
                {p.source === 'auto' ? 'Automatic' : `By ${p.creator?.name ?? 'admin'}`}
              </p>
            </TCell>
            {showVendor && (
              <TCell>
                <Link to={`/vendors/${p.vendor_id}`} className="font-semibold text-neutral-900 hover:text-brand-700 hover:underline">
                  {p.vendor?.business_name ?? `Vendor #${p.vendor_id}`}
                </Link>
              </TCell>
            )}
            <TCell>
              {p.order ? (
                <Link to={orderLink(p.order.order_number)} className="font-medium text-brand-700 hover:underline">
                  {p.order.order_number}
                </Link>
              ) : p.order_id ? (
                <span className="text-sm">#{p.order_id}</span>
              ) : (
                <span className="text-neutral-400">—</span>
              )}
            </TCell>
            <TCell className="max-w-xs">
              <p className="font-medium text-neutral-900">
                {REASON_LABELS[p.reason] ?? p.reason}
                {p.penalty_number ? <span className="ml-1.5 text-xs font-normal text-neutral-400">{p.penalty_number}</span> : null}
              </p>
              {p.description && <p className="line-clamp-2 text-xs text-neutral-500">{p.description}</p>}
              {p.status !== 'applied' && p.waived_reason && (
                <p className="mt-0.5 text-xs text-emerald-700">
                  Waived{p.waiver?.name ? ` by ${p.waiver.name}` : ''}: {p.waived_reason}
                </p>
              )}
            </TCell>
            <TCell className={`text-right font-semibold ${p.status === 'applied' ? 'text-red-700' : 'text-neutral-400 line-through'}`}>
              {formatCurrency(p.amount)}
            </TCell>
            <TCell>
              <Badge tone={STATUS_TONES[p.status] ?? 'neutral'}>{STATUS_LABELS[p.status] ?? p.status}</Badge>
              {p.is_grace && p.status === 'applied' ? (
                <p className="mt-0.5 text-xs text-neutral-500" title="Within the rule's free-per-month allowance; nothing is deducted">
                  Free (grace)
                </p>
              ) : null}
            </TCell>
            <TCell className="text-xs text-neutral-500">
              {p.settlement_id
                ? (p.settlement?.settlement_number ?? `#${p.settlement_id}`)
                : p.status === 'applied' && p.amount > 0
                  ? 'Next settlement'
                  : '—'}
            </TCell>
            <TCell className="text-right">
              {canWaive && p.status === 'applied' && onWaive ? (
                <Button size="sm" variant="outline" onClick={() => onWaive(p)}>
                  Waive
                </Button>
              ) : null}
            </TCell>
          </TRow>
        ))}
      </TBody>
    </Table>
  );
}

/** Applied totals by reason (count and amount) plus the overall figure. */
export function PenaltySummaryCards({ summary }: { summary: PenaltySummary }) {
  return (
    <section className="grid grid-cols-2 gap-3 md:grid-cols-4" aria-label="Penalty totals by reason">
      <div className="rounded-2xl border border-ink-100 bg-white p-4 shadow-card">
        <p className="text-xs font-medium text-neutral-500">Total charged</p>
        <p className="mt-1 text-2xl font-bold tracking-tight text-neutral-900">{formatCurrency(summary.total_amount)}</p>
        <p className="mt-1 text-xs text-neutral-400">
          {formatNumber(summary.total_count)} penalties
          {summary.waived_count > 0 ? ` · ${formatNumber(summary.waived_count)} waived (${formatCurrency(summary.waived_amount)})` : ''}
        </p>
      </div>
      {summary.by_reason.map((row) => (
        <div key={row.reason} className="rounded-2xl border border-ink-100 bg-white p-4 shadow-card" data-testid={`penalty-total-${row.reason}`}>
          <p className="text-xs font-medium text-neutral-500">{REASON_LABELS[row.reason]}</p>
          <p className="mt-1 text-2xl font-bold tracking-tight text-neutral-900">{formatCurrency(row.amount)}</p>
          <p className="mt-1 text-xs text-neutral-400">{formatNumber(row.count)} penalties</p>
        </div>
      ))}
    </section>
  );
}
