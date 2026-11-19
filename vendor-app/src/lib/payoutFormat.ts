/** Display helpers for settlements and payouts. */
import { colors } from '@/components/ui';

export const titleCase = (v?: string | null): string =>
  (v ?? '').replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());

export const payoutStatusColor = (status: string): string => {
  const s = status.toLowerCase();
  if (s === 'paid' || s === 'completed' || s === 'success') return colors.success;
  if (s === 'failed' || s === 'rejected' || s === 'cancelled') return '#b91c1c';
  return colors.warn;
};

export const settlementStatusColor = (status: string): string => {
  const s = status.toLowerCase();
  if (s === 'paid' || s === 'settled') return colors.success;
  if (s === 'cancelled' || s === 'failed') return '#b91c1c';
  if (s === 'partially_paid') return '#2563eb';
  return colors.warn;
};

const day = (iso?: string | null) => {
  if (!iso) return '';
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
};

export const periodLabel = (s: { period_start?: string | null; period_end?: string | null }): string => {
  const a = day(s.period_start);
  const b = day(s.period_end);
  return a === b ? a : `${a} – ${b}`;
};
