import React from 'react';
import { Text } from 'react-native';
import { Card, Row, styles } from '@/components/ui';
import { money } from '@/lib/orderStatus';
import { reasonLabel, type PenaltySummary } from '@/lib/penalties';

/** Pieces of the penalties screen also shown on the Earnings tab. */
const monthTitle = (month?: string | null): string => {
  const d = month ? new Date(`${month}-01T00:00:00`) : new Date();
  return Number.isNaN(d.getTime()) ? 'This month' : d.toLocaleDateString('en-IN', { month: 'long', year: 'numeric' });
};

export function PenaltySummaryCard({ summary }: { summary: PenaltySummary }) {
  return (
    <Card>
      <Text style={styles.muted}>Penalties · {monthTitle(summary.month)}</Text>
      <Text style={[styles.h1, { marginVertical: 4 }]}>{money(summary.total_amount)}</Text>
      <Text style={[styles.muted, { marginBottom: 6 }]}>
        {summary.count} penalt{summary.count === 1 ? 'y' : 'ies'} charged this month
      </Text>
      {summary.by_reason.map((r) => (
        <Row key={r.reason} label={`${reasonLabel(r.reason)} (${r.count})`} value={money(r.amount)} />
      ))}
      {summary.waived_count ? (
        <Row label={`Waived (${summary.waived_count})`} value={money(summary.waived_amount ?? 0)} />
      ) : null}
    </Card>
  );
}

export function PenaltyPolicyCard({ policy }: { policy: string[] }) {
  if (!policy.length) return null;
  return (
    <Card>
      <Text style={styles.h2}>Penalty policy</Text>
      {policy.map((line, i) => (
        <Text key={i} style={[styles.text, { marginBottom: 4 }]}>
          • {line}
        </Text>
      ))}
      <Text style={[styles.muted, { fontSize: 12, marginTop: 4 }]}>
        Penalties are deducted from your next settlement. Not charged when the customer or admin cancels, or when the order
        came in outside your store hours. Contact support if you think one is wrong.
      </Text>
    </Card>
  );
}

