import React from 'react';
import { Text, View } from 'react-native';
import { useQuery } from '@tanstack/react-query';
import { driverApi } from '@/api/driver';
import type { DriverRank } from '@/api/types';
import { Badge, Card, KV, Label, Muted, Row, colors } from './ui';

const pct = (value: number | null) => (value === null ? '—' : `${value}%`);

/** What is still missing for the next rider rank, e.g. "12 more rides, rating 4.5". */
export function nextDriverRankNeeds(rank: DriverRank['rank']): string[] {
  const next = rank.next;
  if (!next) return [];
  const needs: string[] = [];
  if (next.remaining_rides > 0) needs.push(`${next.remaining_rides} more ${next.remaining_rides === 1 ? 'ride' : 'rides'}`);
  if (next.min_rating > 0 && rank.stats.rating + 0.005 < next.min_rating) needs.push(`rating ${next.min_rating.toFixed(1)}`);
  if (next.min_acceptance_percent > 0 && (rank.stats.acceptance_percent ?? 0) + 0.05 < next.min_acceptance_percent) {
    needs.push(`${next.min_acceptance_percent}% acceptance`);
  }
  if (next.max_cancellation_percent < 100 && (rank.stats.cancellation_percent ?? 0) > next.max_cancellation_percent + 0.05) {
    needs.push(`cancellations at most ${next.max_cancellation_percent}%`);
  }
  return needs;
}

/**
 * The ride driver's own rank: current tier and its benefits, the stats it
 * is based on, and what is needed to reach the next tier.
 */
export function DriverRankCard() {
  const rankQ = useQuery({ queryKey: ['driver-rank'], queryFn: driverApi.rank, staleTime: 5 * 60_000 });
  const data = rankQ.data;
  if (!data) return null;

  const { rank } = data;
  const needs = nextDriverRankNeeds(rank);
  const progress = rank.next && rank.next.min_rides > 0 ? Math.min(1, rank.stats.rides / rank.next.min_rides) : 1;

  return (
    <Card>
      <Row style={{ justifyContent: 'space-between' }}>
        <Label>Your rider rank</Label>
        <Badge text={rank.name ?? 'Unranked'} tone="brand" />
      </Row>
      <KV k="Completed rides" v={String(rank.stats.rides)} />
      <KV k="Rating" v={rank.stats.rating_count > 0 ? rank.stats.rating.toFixed(1) : '—'} />
      <KV k="Acceptance" v={pct(rank.stats.acceptance_percent)} />
      <KV k="Cancellations" v={pct(rank.stats.cancellation_percent)} />
      {rank.incentive_percent > 0 ? <KV k="Rank bonus" v={`+${rank.incentive_percent}% on every ride`} /> : null}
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
