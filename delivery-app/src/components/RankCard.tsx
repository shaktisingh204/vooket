import React from 'react';
import { Text, View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { partnerApi } from '@/api/partner';
import type { PartnerRank } from '@/api/types';
import { Badge, Card, KV, Label, Muted, Row, colors } from './ui';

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
  const rankQ = useQuery({ queryKey: ['partner-rank'], queryFn: partnerApi.rank, staleTime: 5 * 60_000 });
  const data = rankQ.data;
  if (!data) return null;

  const { rank } = data;
  const needs = nextRankNeeds(rank);
  const progress =
    rank.next && rank.next.min_deliveries > 0 ? Math.min(1, rank.stats.deliveries / rank.next.min_deliveries) : 1;

  return (
    <Card>
      <Row style={{ justifyContent: 'space-between' }}>
        <Label>Your rank</Label>
        <Badge text={rank.name ?? 'Unranked'} tone="brand" />
      </Row>
      <KV k="Deliveries" v={String(rank.stats.deliveries)} />
      <KV k="Rating" v={rank.stats.rating_count > 0 ? rank.stats.rating.toFixed(1) : '—'} />
      <KV
        k={`On time (within ${data.on_time_minutes} min)`}
        v={rank.stats.on_time_percent !== null ? `${rank.stats.on_time_percent}%` : '—'}
      />
      {rank.incentive_percent > 0 ? <KV k="Rank bonus" v={`+${rank.incentive_percent}% on every delivery`} /> : null}
      {rank.benefits.length > 0 ? (
        <View style={{ marginTop: 6 }}>
          {rank.benefits.map((b) => (
            <Muted key={b}>• {b}</Muted>
          ))}
        </View>
      ) : null}
      {rank.next ? (
        <View style={{ marginTop: 10 }}>
          <Text style={{ fontWeight: '700', color: colors.ink }}>Next: {rank.next.name}</Text>
          <View
            accessibilityRole="progressbar"
            accessibilityLabel={`Progress to ${rank.next.name}`}
            accessibilityValue={{ min: 0, max: 100, now: Math.round(progress * 100) }}
            style={{ height: 8, borderRadius: 4, backgroundColor: colors.border, marginTop: 6, overflow: 'hidden' }}
          >
            <View style={{ width: `${Math.round(progress * 100)}%`, height: 8, backgroundColor: colors.brand }} />
          </View>
          <Muted style={{ marginTop: 4 }}>{needs.length > 0 ? `Needs ${needs.join(', ')}` : 'Keep it up to move up soon.'}</Muted>
        </View>
      ) : (
        <Muted style={{ marginTop: 8 }}>You are at the top rank.</Muted>
      )}
    </Card>
  );
}
