import React from 'react';
import { ActivityIndicator, FlatList, RefreshControl, Text, View } from 'react-native';
import { useInfiniteQuery } from '@tanstack/react-query';
import { Badge, Card, Empty, Loading, Row, Screen, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { money, shortDate } from '@/lib/orderStatus';
import { PenaltyPolicyCard, PenaltySummaryCard } from '@/components/PenaltyCards';
import {
  penaltyOrderNumber,
  reasonLabel,
  statusLabel,
  summariseMonth,
  type PenaltiesPage,
  type VendorPenalty,
} from '@/lib/penalties';
import { penaltiesApi } from '@/repositories/vendor';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

const statusColor = (status: string): string =>
  status === 'applied' ? colors.primary : status === 'waived' || status === 'reversed' ? colors.success : colors.muted;

function PenaltyItem({ item }: { item: VendorPenalty }) {
  const order = penaltyOrderNumber(item);
  const credited = item.status === 'waived' || item.status === 'reversed';
  return (
    <Card>
      <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: 4 }}>
        <Text style={[styles.bold, { flex: 1 }]}>{reasonLabel(item.reason, item.reason_label)}</Text>
        <Badge text={statusLabel(String(item.status))} color={statusColor(String(item.status))} />
      </View>
      <Text style={[styles.muted, { fontSize: 12, marginBottom: 4 }]}>
        {shortDate(item.created_at)}
        {order ? ` · Order #${order}` : ''}
        {item.source === 'admin' ? ' · Added by admin' : ''}
      </Text>
      <Row
        label={credited ? 'Amount (credited back)' : 'Amount'}
        value={<Text style={credited ? { textDecorationLine: 'line-through', color: colors.muted } : undefined}>- {money(item.amount)}</Text>}
        bold
      />
      {item.is_grace ? (
        <Text style={[styles.muted, { marginTop: 4 }]}>Free this time (monthly allowance). Next one is charged.</Text>
      ) : null}
      {item.description ? <Text style={[styles.text, { marginTop: 4 }]}>{item.description}</Text> : null}
      {credited && item.waived_reason ? (
        <Text style={[styles.muted, { marginTop: 4 }]}>Waived: {item.waived_reason}</Text>
      ) : null}
    </Card>
  );
}

/** Owner only: penalties charged to the store, this month's summary and the policy. */
export default function PenaltiesScreen() {
  const staff = isDarkStoreStaff(useAuthStore((s) => s.user));
  const q = useInfiniteQuery({
    queryKey: ['penalties', 'list'],
    queryFn: ({ pageParam }) => penaltiesApi.list(pageParam),
    initialPageParam: 1,
    getNextPageParam: (last: PenaltiesPage) => (last.current_page < last.last_page ? last.current_page + 1 : undefined),
    enabled: !staff,
  });

  if (staff) {
    return (
      <Screen title="Penalties" back>
        <Empty text="Penalties are visible to the store owner only." />
      </Screen>
    );
  }
  if (q.isLoading) {
    return (
      <Screen title="Penalties" back>
        <Loading />
      </Screen>
    );
  }
  if (q.isError) {
    return (
      <Screen title="Penalties" back>
        <Empty text={errorMessage(q.error)} onRetry={() => q.refetch()} />
      </Screen>
    );
  }

  const pages = q.data?.pages ?? [];
  const first = pages[0];
  const items = pages.flatMap((p) => p.penalties);
  const summary = first?.summary ?? summariseMonth(items);

  return (
    <Screen title="Penalties" back>
      <FlatList
        data={items}
        keyExtractor={(p) => String(p.id)}
        contentContainerStyle={styles.content}
        refreshControl={<RefreshControl refreshing={q.isRefetching && !q.isFetchingNextPage} onRefresh={() => q.refetch()} />}
        ListHeaderComponent={
          <View>
            <PenaltySummaryCard summary={summary} />
            <PenaltyPolicyCard policy={first?.policy ?? []} />
            <Text style={[styles.h2, { marginTop: 4 }]}>History</Text>
            {items.length === 0 ? <Text style={[styles.muted, { marginBottom: 8 }]}>No penalties so far. Keep it up!</Text> : null}
          </View>
        }
        renderItem={({ item }) => <PenaltyItem item={item} />}
        onEndReached={() => q.hasNextPage && !q.isFetchingNextPage && q.fetchNextPage()}
        ListFooterComponent={q.isFetchingNextPage ? <ActivityIndicator color={colors.primary} /> : null}
      />
    </Screen>
  );
}
