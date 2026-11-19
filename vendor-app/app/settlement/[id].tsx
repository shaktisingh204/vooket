import React from 'react';
import { RefreshControl, ScrollView, Text, View } from 'react-native';
import { useLocalSearchParams } from 'expo-router';
import { useQuery } from '@tanstack/react-query';
import { Badge, Card, Empty, Loading, Row, Screen, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { money, shortDate } from '@/lib/orderStatus';
import { payoutStatusColor, periodLabel, settlementStatusColor, titleCase } from '@/lib/payoutFormat';
import { payoutsApi } from '@/repositories/account';

/** One settlement: totals, what was paid against it, and its line items. */
export default function SettlementDetailScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const q = useQuery({ queryKey: ['earnings', 'settlement', Number(id)], queryFn: () => payoutsApi.settlement(Number(id)) });
  const s = q.data;

  if (q.isLoading) {
    return (
      <Screen title="Settlement" back>
        <Loading />
      </Screen>
    );
  }
  if (q.isError || !s) {
    return (
      <Screen title="Settlement" back>
        <Empty text={q.isError ? errorMessage(q.error) : 'Settlement not found.'} onRetry={() => q.refetch()} />
      </Screen>
    );
  }

  const payouts = s.payouts?.length ? s.payouts : s.payout ? [s.payout] : [];
  const optional = (label: string, v?: string | number | null) =>
    v !== undefined && v !== null && Number(v) !== 0 ? <Row label={label} value={money(v)} /> : null;

  return (
    <Screen title={s.settlement_number} back>
      <ScrollView contentContainerStyle={styles.content} refreshControl={<RefreshControl refreshing={false} onRefresh={() => q.refetch()} />}>
        <Card>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 6 }}>
            <Text style={styles.bold}>{periodLabel(s)}</Text>
            <Badge text={titleCase(s.status)} color={settlementStatusColor(s.status)} />
          </View>
          <Row label="Gross earnings" value={money(s.gross_earnings)} />
          <Row label="Commission" value={`- ${money(s.total_commission)}`} />
          {optional('Incentives', s.total_incentives)}
          {optional('Bonuses', s.total_bonuses)}
          {optional('Adjustments', s.total_adjustments)}
          {s.total_refunds && Number(s.total_refunds) !== 0 ? <Row label="Refunds" value={`- ${money(s.total_refunds)}`} /> : null}
          <Row label="Net payable" value={money(s.net_payable)} bold />
          {s.amount_paid !== undefined && s.amount_paid !== null ? <Row label="Paid so far" value={money(s.amount_paid)} /> : null}
          {s.outstanding !== undefined && s.outstanding !== null ? <Row label="Still owed" value={money(s.outstanding)} bold /> : null}
          {s.paid_at ? <Row label="Paid on" value={shortDate(s.paid_at)} /> : null}
          {s.notes ? <Text style={[styles.muted, { marginTop: 6 }]}>{s.notes}</Text> : null}
        </Card>

        <Text style={styles.h2}>Payouts</Text>
        {payouts.length === 0 ? <Text style={[styles.muted, { marginBottom: 12 }]}>No payout has been made against this settlement yet.</Text> : null}
        {payouts.map((p) => {
          const utr: string | null = p.utr ?? (p as { provider_reference?: string | null }).provider_reference ?? null;
          return (
            <Card key={p.id}>
              <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
                <Text style={styles.bold}>{p.payout_number}</Text>
                <Badge text={titleCase(p.status)} color={payoutStatusColor(p.status)} />
              </View>
              <Row label="Amount" value={money(p.amount)} />
              {utr ? <Row label="Bank reference (UTR)" value={utr} /> : null}
              {p.processed_at ? <Row label="Processed" value={shortDate(p.processed_at)} /> : null}
            </Card>
          );
        })}

        <Text style={styles.h2}>Items ({s.settlement_items_count ?? s.settlement_items?.length ?? 0})</Text>
        {(s.settlement_items ?? []).map((item) => (
          <Card key={item.id} style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 8 }}>
            <View style={{ flex: 1 }}>
              <Text style={styles.text} numberOfLines={2}>
                {item.description || `${titleCase(item.source_type)} #${item.source_id ?? ''}`}
              </Text>
              {item.created_at ? <Text style={[styles.muted, { fontSize: 12 }]}>{shortDate(item.created_at)}</Text> : null}
            </View>
            <Text style={[styles.bold, { color: item.direction === 'debit' ? '#b91c1c' : '#15803d' }]}>
              {item.direction === 'debit' ? '- ' : '+ '}
              {money(item.amount)}
            </Text>
          </Card>
        ))}
      </ScrollView>
    </Screen>
  );
}
