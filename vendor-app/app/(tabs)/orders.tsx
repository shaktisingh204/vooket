import React, { useMemo, useState } from 'react';
import { ActivityIndicator, FlatList, Pressable, RefreshControl, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { Badge, Card, Empty, Loading, Screen, Segmented, colors, styles } from '@/components/ui';
import { errorMessage } from '@/lib/api';
import { ORDER_POLL_MS } from '@/lib/config';
import { isNewOrder, money, shortDate, statusColor, statusLabel } from '@/lib/orderStatus';
import { customizationSummary, itemLineTotal, itemTitle } from '@/lib/orderItems';
import type { VendorOrder } from '@/lib/types';
import { ordersApi } from '@/repositories/vendor';
import { useAlertStore } from '@/store/alertStore';
import { useAuthStore, usesPickPackFlow } from '@/store/authStore';

type Tab = 'new' | 'active' | 'history';
type HistoryFilter = 'delivered' | 'cancelled';

function OrderCard({ order, pickPack }: { order: VendorOrder; pickPack: boolean }) {
  const itemCount = (order.items ?? []).reduce((n, i) => n + Number(i.quantity || 0), 0);
  return (
    <Pressable onPress={() => router.push(`/order/${order.id}`)} accessibilityRole="button">
      <Card>
        <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
          <Text style={styles.bold}>#{order.order_number}</Text>
          <Badge text={statusLabel(order.status, pickPack)} color={statusColor(order.status)} />
        </View>
        <Text style={[styles.muted, { marginTop: 6 }]}>
          {order.user?.name ?? 'Customer'}
          {itemCount ? ` · ${itemCount} item${itemCount > 1 ? 's' : ''}` : ''} · {money(order.total_amount)}
        </Text>
        {(order.items ?? []).slice(0, 4).map((it, idx) => {
          const opts = customizationSummary(it);
          return (
            <View key={it.id ?? idx} style={{ marginTop: 4 }}>
              <View style={{ flexDirection: 'row', justifyContent: 'space-between', gap: 8 }}>
                <Text style={[styles.text, { fontSize: 13, flex: 1 }]} numberOfLines={1}>
                  {itemTitle(it)}
                </Text>
                <Text style={[styles.text, { fontSize: 13 }]}>{money(itemLineTotal(it))}</Text>
              </View>
              {opts ? <Text style={[styles.muted, { fontSize: 12 }]}>{opts}</Text> : null}
            </View>
          );
        })}
        {(order.items?.length ?? 0) > 4 ? (
          <Text style={[styles.muted, { fontSize: 12, marginTop: 2 }]}>+{(order.items?.length ?? 0) - 4} more</Text>
        ) : null}
        <Text style={[styles.muted, { marginTop: 2, fontSize: 12 }]}>
          {order.timing_type === 'scheduled' && order.scheduled_at ? `Scheduled ${shortDate(order.scheduled_at)}` : shortDate(order.created_at)}
          {order.payment_method ? ` · ${order.payment_method.toUpperCase()}` : ''}
        </Text>
      </Card>
    </Pressable>
  );
}

export default function OrdersScreen() {
  const [tab, setTab] = useState<Tab>('new');
  const [history, setHistory] = useState<HistoryFilter>('delivered');
  const user = useAuthStore((s) => s.user);
  const pickPack = usesPickPackFlow(user);
  const realtime = useAlertStore((s) => s.realtime);

  const live = useQuery({
    queryKey: ['orders', 'live'],
    queryFn: () => ordersApi.list({ page: 1, per_page: 100 }),
    refetchInterval: realtime ? false : ORDER_POLL_MS,
    enabled: tab !== 'history',
  });

  const hist = useInfiniteQuery({
    queryKey: ['orders', 'history', history],
    queryFn: ({ pageParam }) => ordersApi.list({ page: pageParam, status: history }),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.current_page < last.last_page ? last.current_page + 1 : undefined),
    enabled: tab === 'history',
  });

  const { newOrders, activeOrders } = useMemo(() => {
    const all = live.data?.data ?? [];
    return {
      newOrders: all.filter((o) => isNewOrder(o.status)),
      activeOrders: all.filter((o) => !isNewOrder(o.status)),
    };
  }, [live.data]);

  const data: VendorOrder[] =
    tab === 'new' ? newOrders : tab === 'active' ? activeOrders : (hist.data?.pages ?? []).flatMap((p) => p.data);
  const loading = tab === 'history' ? hist.isLoading : live.isLoading;
  const error = tab === 'history' ? hist.error : live.error;
  const refetch = () => (tab === 'history' ? hist.refetch() : live.refetch());

  return (
    <Screen title="Orders">
      <Segmented<Tab>
        options={[
          { key: 'new', label: `New${newOrders.length ? ` (${newOrders.length})` : ''}` },
          { key: 'active', label: `Active${activeOrders.length ? ` (${activeOrders.length})` : ''}` },
          { key: 'history', label: 'History' },
        ]}
        value={tab}
        onChange={setTab}
      />
      {tab === 'history' ? (
        <View style={{ flexDirection: 'row', gap: 8, paddingHorizontal: 16, marginBottom: 4 }}>
          {(['delivered', 'cancelled'] as HistoryFilter[]).map((f) => (
            <Pressable key={f} onPress={() => setHistory(f)}>
              <Badge text={f === 'delivered' ? 'Delivered' : 'Cancelled'} color={history === f ? colors.primary : colors.muted} />
            </Pressable>
          ))}
        </View>
      ) : null}
      {loading ? (
        <Loading />
      ) : error ? (
        <Empty text={errorMessage(error)} onRetry={refetch} />
      ) : (
        <FlatList
          data={data}
          keyExtractor={(o) => String(o.id)}
          contentContainerStyle={[styles.content, data.length === 0 && { flex: 1 }]}
          renderItem={({ item }) => <OrderCard order={item} pickPack={pickPack} />}
          refreshControl={<RefreshControl refreshing={false} onRefresh={refetch} />}
          ListEmptyComponent={
            <Empty text={tab === 'new' ? 'No new orders. You will hear an alert when one arrives.' : 'Nothing here yet.'} />
          }
          onEndReached={() => {
            if (tab === 'history' && hist.hasNextPage && !hist.isFetchingNextPage) hist.fetchNextPage();
          }}
          ListFooterComponent={hist.isFetchingNextPage ? <ActivityIndicator color={colors.primary} /> : null}
        />
      )}
    </Screen>
  );
}
