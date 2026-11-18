import React from 'react';
import { ActivityIndicator, FlatList, RefreshControl, Text, View } from 'react-native';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { Badge, Card, Row, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { money, shortDate } from '@/lib/orderStatus';
import { earningsApi } from '@/repositories/vendor';

export default function EarningsScreen() {
  const overview = useQuery({ queryKey: ['earnings', 'overview'], queryFn: earningsApi.overview });
  const rows = useInfiniteQuery({
    queryKey: ['earnings', 'orders'],
    queryFn: ({ pageParam }) => earningsApi.orders(pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.current_page < last.last_page ? last.current_page + 1 : undefined),
  });
  const data = (rows.data?.pages ?? []).flatMap((p) => p.data);
  const o = overview.data;

  return (
    <Screen title="Earnings">
      <FlatList
        data={data}
        keyExtractor={(r) => String(r.order_id)}
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl
            refreshing={false}
            onRefresh={() => {
              overview.refetch();
              rows.refetch();
            }}
          />
        }
        ListHeaderComponent={
          <View>
            <Card>
              <Text style={styles.muted}>Wallet balance</Text>
              <Text style={[styles.h1, { marginVertical: 4 }]}>{o ? money(o.wallet?.balance) : '—'}</Text>
              {overview.isError ? <Text style={styles.error}>{errorMessage(overview.error)}</Text> : null}
              <Row label="Due for settlement" value={o ? money(o.due_settlement) : '—'} />
              <Row label="Total settled" value={o ? money(o.total_settled) : '—'} />
              <Row label="Pending payouts" value={o ? money(o.pending_payouts) : '—'} />
              {o?.max_withdrawable_amount !== undefined ? <Row label="Withdrawable now" value={money(o.max_withdrawable_amount)} bold /> : null}
            </Card>
            <Text style={styles.h2}>Per-order earnings</Text>
            {rows.isLoading ? <ActivityIndicator color={colors.primary} /> : null}
            {rows.isError ? (
              <Text style={styles.muted}>
                {(rows.error as { status?: number }).status === 404 ? 'Per-order breakdown is not available yet.' : errorMessage(rows.error)}
              </Text>
            ) : null}
            {!rows.isLoading && !rows.isError && data.length === 0 ? <Text style={styles.muted}>No completed orders yet.</Text> : null}
          </View>
        }
        renderItem={({ item }) => (
          <Card>
            <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 6 }}>
              <Text style={styles.bold}>#{item.order_number}</Text>
              <Badge text={item.settlement_status} color={item.settlement_status === 'settled' || item.settlement_status === 'paid' ? colors.success : colors.warn} />
            </View>
            <Text style={[styles.muted, { fontSize: 12, marginBottom: 4 }]}>{shortDate(item.created_at)}</Text>
            <Row label="Subtotal" value={money(item.subtotal)} />
            <Row label="Commission" value={`- ${money(item.commission)}`} />
            <Row label="Tax" value={`- ${money(item.tax)}`} />
            <Row label="Your payout" value={money(item.payout)} bold />
          </Card>
        )}
        onEndReached={() => rows.hasNextPage && !rows.isFetchingNextPage && rows.fetchNextPage()}
        ListFooterComponent={rows.isFetchingNextPage ? <ActivityIndicator color={colors.primary} /> : null}
      />
    </Screen>
  );
}
