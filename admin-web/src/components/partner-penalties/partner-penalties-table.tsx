import { Link } from 'react-router-dom';
import { Bot, UserRound } from 'lucide-react';
import type { PartnerPenalty, PartnerPenaltySummary } from '@/repositories/partner-penalties';
import { PARTY_LABELS } from '@/repositories/partner-penalties';
import { Table, THead, THeadRow, THeadCell, TBody, TRow, TCell } from '@/components/ui/table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatCurrency, formatDateTime, formatNumber } from '@/lib/utils';
import { hasPermission } from '@/lib/permissions';
import type { AdminUser } from '@/typings/models';
import { STATUS_LABELS, STATUS_TONES } from '@/components/penalties/penalty-meta';
import { orderLink } from '@/components/penalties/penalties-table';

/** Mirrors backend module `partner_penalties`: create applies, adjust waives, update edits reasons. */
export const canApplyPartnerPenalties = (p: AdminUser | null | undefined) => hasPermission(p, 'partner_penalties.create');
export const canWaivePartnerPenalties = (p: AdminUser | null | undefined) => hasPermission(p, 'partner_penalties.adjust');
export const canEditPartnerPenaltyReasons = (p: AdminUser | null | undefined) => hasPermission(p, 'partner_penalties.update');

export function partyLink(p: Pick<PartnerPenalty, 'party_type' | 'party_id'>): string {
  return p.party_type === 'driver' ? `/riders/${p.party_id}` : `/delivery-partners/${p.party_id}`;
}

interface Props {
  rows: PartnerPenalty[];
  showParty?: boolean;
  canWaive?: boolean;
  onWaive?: (penalty: PartnerPenalty) => void;
  empty?: string;
}

export function PartnerPenaltiesTable({ rows, showParty = true, canWaive = false, onWaive, empty = 'No penalties match these filters.' }: Props) {
  if (rows.length === 0) return <p className="px-5 py-8 text-center text-sm text-neutral-500">{empty}</p>;
  const actions = canWaive && Boolean(onWaive);
  return (
    <Table className="table-fixed">
      <THead>
        <THeadRow>
          <THeadCell compact className="w-[15%]">Date</THeadCell>
          <THeadCell compact className={showParty ? 'w-[22%]' : 'w-[16%]'}>{showParty ? 'Partner & job' : 'Job'}</THeadCell>
          <THeadCell compact>Reason</THeadCell>
          <THeadCell compact className="w-[11%] text-right">Amount</THeadCell>
          <THeadCell compact className="w-[16%]">Status</THeadCell>
          {actions && (
            <THeadCell compact className="w-20 text-right">
              <span className="sr-only">Actions</span>
            </THeadCell>
          )}
        </THeadRow>
      </THead>
      <TBody>
        {rows.map((p) => (
          <TRow key={p.id}>
            <TCell compact>
              <p className="text-sm">{formatDateTime(p.created_at)}</p>
              <p className="flex items-center gap-1 text-xs text-neutral-400">
                {p.source === 'auto' ? <Bot className="h-3 w-3 shrink-0" /> : <UserRound className="h-3 w-3 shrink-0" />}
                <span className="min-w-0 break-words">{p.source === 'auto' ? 'Automatic' : `By ${p.created_by_name ?? 'admin'}`}</span>
              </p>
            </TCell>
            <TCell compact>
              {showParty && (
                <>
                  <Link to={partyLink(p)} className="block font-semibold leading-snug text-neutral-900 hover:text-brand-700 hover:underline">
                    {p.party_name ?? `${PARTY_LABELS[p.party_type]} #${p.party_id}`}
                  </Link>
                  <p className="text-xs text-neutral-400">
                    {PARTY_LABELS[p.party_type]}
                    {p.zone_name ? ` · ${p.zone_name}` : ''}
                  </p>
                </>
              )}
              <div className={showParty ? 'mt-0.5 text-xs' : 'text-sm'}>
                {p.order_number ? (
                  <Link to={orderLink(p.order_number)} className="font-medium text-brand-700 hover:underline">
                    {p.order_number}
                  </Link>
                ) : p.ride_number ? (
                  <Link to={`/rides?search=${encodeURIComponent(p.ride_number)}`} className="font-medium text-brand-700 hover:underline">
                    {p.ride_number}
                  </Link>
                ) : (
                  <span className="text-neutral-400">No job linked</span>
                )}
              </div>
            </TCell>
            <TCell compact>
              <p className="font-medium text-neutral-900">
                {p.reason_label}
                {p.penalty_number ? <span className="ml-1.5 text-xs font-normal text-neutral-400">{p.penalty_number}</span> : null}
              </p>
              {p.description && (
                <p className="line-clamp-2 text-xs text-neutral-500" title={p.description}>
                  {p.description}
                </p>
              )}
              {p.status !== 'applied' && p.waived_reason && (
                <p className="mt-0.5 text-xs text-emerald-700">
                  Waived{p.waived_by_name ? ` by ${p.waived_by_name}` : ''}: {p.waived_reason}
                </p>
              )}
            </TCell>
            <TCell compact className={`text-right font-semibold tabular-nums ${p.status === 'applied' ? 'text-red-700' : 'text-neutral-400 line-through'}`}>
              {formatCurrency(p.amount)}
            </TCell>
            <TCell compact>
              <Badge tone={STATUS_TONES[p.status] ?? 'neutral'}>{STATUS_LABELS[p.status] ?? p.status}</Badge>
              {p.status === 'applied' && p.outstanding_amount > 0 ? (
                <p className="mt-0.5 text-xs text-neutral-500">{formatCurrency(p.outstanding_amount)} from next earnings</p>
              ) : p.status === 'applied' ? (
                <p className="mt-0.5 text-xs text-neutral-500">Deducted</p>
              ) : null}
            </TCell>
            {actions && (
              <TCell compact className="text-right">
                {p.status === 'applied' && onWaive ? (
                  <Button size="sm" variant="outline" onClick={() => onWaive(p)}>
                    Waive
                  </Button>
                ) : null}
              </TCell>
            )}
          </TRow>
        ))}
      </TBody>
    </Table>
  );
}

export function PartnerPenaltySummaryCards({ summary }: { summary: PartnerPenaltySummary }) {
  const top = [...summary.by_reason].filter((r) => r.count > 0).sort((a, b) => b.amount - a.amount).slice(0, 3);
  return (
    <section className="grid grid-cols-2 gap-3 md:grid-cols-4" aria-label="Penalty totals">
      <div className="rounded-2xl border border-ink-100 bg-white p-4 shadow-card" data-testid="partner-penalty-total">
        <p className="text-xs font-medium text-neutral-500">Total applied</p>
        <p className="mt-1 text-2xl font-bold tracking-tight text-neutral-900">{formatCurrency(summary.total_amount)}</p>
        <p className="mt-1 text-xs text-neutral-400">
          {formatNumber(summary.total_count)} penalties
          {summary.waived_count > 0 ? ` · ${formatNumber(summary.waived_count)} waived (${formatCurrency(summary.waived_amount)})` : ''}
        </p>
      </div>
      {top.map((row) => (
        <div key={row.reason} className="rounded-2xl border border-ink-100 bg-white p-4 shadow-card">
          <p className="truncate text-xs font-medium text-neutral-500" title={row.label}>
            {row.label}
          </p>
          <p className="mt-1 text-2xl font-bold tracking-tight text-neutral-900">{formatCurrency(row.amount)}</p>
          <p className="mt-1 text-xs text-neutral-400">{formatNumber(row.count)} penalties</p>
        </div>
      ))}
    </section>
  );
}
