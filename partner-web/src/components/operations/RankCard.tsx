import { useQuery } from '@tanstack/react-query';
import { Award } from 'lucide-react';
import { partnerApi } from '@/repositories/partner';
import { Card, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import type { PartnerRank } from '@/typings/models';

/** What is still missing for the next rank, e.g. "12 more deliveries, rating 4.5". */
export function nextRankNeeds(rank: PartnerRank['rank']): string[] {
  const next = rank.next;
  if (!next) return [];
  const needs: string[] = [];
  if (next.remaining_deliveries > 0) {
    needs.push(`${next.remaining_deliveries} more ${next.remaining_deliveries === 1 ? 'delivery' : 'deliveries'}`);
  }
  if (next.min_rating > 0 && rank.stats.rating + 0.005 < next.min_rating) needs.push(`rating ${next.min_rating.toFixed(1)}`);
  if (next.min_on_time_percent > 0 && (rank.stats.on_time_percent ?? 0) + 0.05 < next.min_on_time_percent) {
    needs.push(`${next.min_on_time_percent}% on time`);
  }
  return needs;
}

/**
 * The delivery partner's own rank: current tier and its benefits, the stats
 * it is based on, and what is needed to reach the next tier.
 */
export function RankCard() {
  const rankQ = useQuery({ queryKey: ['partner-rank'], queryFn: () => partnerApi.rank(), staleTime: 5 * 60_000 });
  const data = rankQ.data;
  if (!data) return null;

  const { rank } = data;
  const needs = nextRankNeeds(rank);
  const progress = rank.next && rank.next.min_deliveries > 0 ? Math.min(1, rank.stats.deliveries / rank.next.min_deliveries) : 1;
  const stat = (label: string, value: string) => (
    <div className="rounded-xl bg-ink-50 px-3 py-2">
      <p className="text-xs text-neutral-500">{label}</p>
      <p className="font-semibold text-neutral-900">{value}</p>
    </div>
  );

  return (
    <Card className="mb-6">
      <CardHeader className="px-0 pt-0">
        <CardTitle className="flex items-center gap-2">
          <Award className="h-4 w-4 text-brand-600" /> Your rank
        </CardTitle>
        <Badge tone="info">{rank.name ?? 'Unranked'}</Badge>
      </CardHeader>
      <div className="grid gap-3 sm:grid-cols-3">
        {stat('Deliveries', String(rank.stats.deliveries))}
        {stat('Rating', rank.stats.rating_count > 0 ? rank.stats.rating.toFixed(1) : '—')}
        {stat(`On time (within ${data.on_time_minutes} min)`, rank.stats.on_time_percent !== null ? `${rank.stats.on_time_percent}%` : '—')}
      </div>
      {(rank.incentive_percent > 0 || rank.benefits.length > 0) && (
        <ul className="mt-3 list-disc space-y-0.5 pl-5 text-sm text-neutral-600">
          {rank.incentive_percent > 0 && <li>+{rank.incentive_percent}% on every delivery</li>}
          {rank.benefits.map((b) => (
            <li key={b}>{b}</li>
          ))}
        </ul>
      )}
      {rank.next ? (
        <div className="mt-4">
          <p className="text-sm font-semibold text-neutral-900">Next: {rank.next.name}</p>
          <div
            role="progressbar"
            aria-label={`Progress to ${rank.next.name}`}
            aria-valuemin={0}
            aria-valuemax={100}
            aria-valuenow={Math.round(progress * 100)}
            className="mt-2 h-2 overflow-hidden rounded-full bg-ink-100"
          >
            <div className="h-2 rounded-full bg-brand-600" style={{ width: `${Math.round(progress * 100)}%` }} />
          </div>
          <p className="mt-1 text-xs text-neutral-500">{needs.length > 0 ? `Needs ${needs.join(', ')}` : 'Keep it up to move up soon.'}</p>
        </div>
      ) : (
        <p className="mt-3 text-sm text-neutral-500">You are at the top rank.</p>
      )}
    </Card>
  );
}
