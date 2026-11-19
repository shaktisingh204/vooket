import React from 'react';
import { ActivityIndicator, FlatList, Pressable, RefreshControl, Text, View } from 'react-native';
import { router } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useInfiniteQuery, useMutation, useQueryClient, type InfiniteData } from '@tanstack/react-query';
import { Card, Empty, Loading, Screen, colors, styles } from '@/components/ui';
import { UNREAD_KEY } from '@/components/NotificationBell';
import { errorMessage } from '@/lib/api';
import { shortDate } from '@/lib/orderStatus';
import type { AppNotification } from '@/lib/accountTypes';
import type { Paginated } from '@/lib/types';
import { isPenaltyNotification } from '@/lib/penalties';
import { notificationsApi } from '@/repositories/account';
import { isDarkStoreStaff, useAuthStore } from '@/store/authStore';

const KEY = ['notifications', 'list'];

type IconName = React.ComponentProps<typeof Ionicons>['name'];

const iconFor = (n: AppNotification): IconName => {
  const event = String(n.data?.event ?? '');
  if (isPenaltyNotification(n)) return 'alert-circle-outline';
  if (event.includes('cancel')) return 'close-circle-outline';
  if (event.includes('order_new')) return 'bag-add-outline';
  if (n.type === 'payout' || event.includes('payout') || event.includes('settlement')) return 'wallet-outline';
  if (n.type === 'order') return 'receipt-outline';
  return 'notifications-outline';
};

/** Order id a notification points at, from its reference or push data. */
const orderIdOf = (n: AppNotification): number | null => {
  // The inbox is per user: an owner who also shops as a customer gets
  // customer order updates (order.*) too, and those orders are not theirs to
  // open in the vendor app.
  const event = String(n.data?.event ?? '');
  if (event && !event.startsWith('vendor.')) return null;
  if (n.reference_type === 'order' && n.reference_id) return Number(n.reference_id);
  const fromData = Number(n.data?.order_id ?? 0);
  return fromData > 0 ? fromData : null;
};

/** In-app notification inbox: new orders, cancellations, status changes, payouts. */
export default function NotificationsScreen() {
  const qc = useQueryClient();
  const staff = isDarkStoreStaff(useAuthStore((s) => s.user));
  const q = useInfiniteQuery({
    queryKey: KEY,
    queryFn: ({ pageParam }) => notificationsApi.list(pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.current_page < last.last_page ? last.current_page + 1 : undefined),
  });

  const markLocal = (predicate: (n: AppNotification) => boolean) =>
    qc.setQueryData<InfiniteData<Paginated<AppNotification>>>(KEY, (old) =>
      old
        ? { ...old, pages: old.pages.map((p) => ({ ...p, data: p.data.map((n) => (predicate(n) ? { ...n, is_read: true } : n)) })) }
        : old,
    );

  const markRead = useMutation({
    mutationFn: (id: number) => notificationsApi.markRead(id),
    onMutate: (id) => markLocal((n) => n.id === id),
    onSettled: () => qc.invalidateQueries({ queryKey: UNREAD_KEY }),
  });
  const markAll = useMutation({
    mutationFn: notificationsApi.markAllRead,
    onMutate: () => markLocal(() => true),
    onSettled: () => qc.invalidateQueries({ queryKey: ['notifications'] }),
  });

  const items = (q.data?.pages ?? []).flatMap((p) => p.data);
  const hasUnread = items.some((n) => !n.is_read);

  const open = (n: AppNotification) => {
    if (!n.is_read) markRead.mutate(n.id);
    // Penalty charged / waived: open the penalties list (owner only), not the order it refers to.
    if (isPenaltyNotification(n)) {
      if (!staff) router.push('/penalties');
      return;
    }
    const orderId = orderIdOf(n);
    if (orderId) {
      router.push(`/order/${orderId}`);
      return;
    }
    const event = String(n.data?.event ?? '');
    if (!staff && (n.type === 'payout' || event.includes('payout') || event.includes('settlement'))) router.push('/earnings');
  };

  return (
    <Screen
      title="Notifications"
      back
      right={
        hasUnread ? (
          <Pressable onPress={() => markAll.mutate()} accessibilityRole="button" hitSlop={8} disabled={markAll.isPending}>
            <Text style={{ color: colors.primary, fontWeight: '700' }}>Mark all read</Text>
          </Pressable>
        ) : null
      }
    >
      {q.isLoading ? (
        <Loading />
      ) : q.isError ? (
        <Empty text={errorMessage(q.error)} onRetry={() => q.refetch()} />
      ) : (
        <FlatList
          data={items}
          keyExtractor={(n) => String(n.id)}
          contentContainerStyle={[styles.content, items.length === 0 && { flex: 1 }]}
          refreshControl={
            <RefreshControl
              refreshing={q.isRefetching && !q.isFetchingNextPage}
              onRefresh={() => {
                q.refetch();
                qc.invalidateQueries({ queryKey: UNREAD_KEY });
              }}
            />
          }
          ListEmptyComponent={<Empty text="No notifications yet. New orders, cancellations, payout updates and penalties appear here." />}
          onEndReached={() => q.hasNextPage && !q.isFetchingNextPage && q.fetchNextPage()}
          ListFooterComponent={q.isFetchingNextPage ? <ActivityIndicator color={colors.primary} /> : null}
          renderItem={({ item }) => (
            <Pressable onPress={() => open(item)} accessibilityRole="button" accessibilityState={{ selected: !item.is_read }}>
              <Card style={{ flexDirection: 'row', gap: 12, backgroundColor: item.is_read ? colors.card : '#fff7f7' }}>
                <Ionicons name={iconFor(item)} size={22} color={item.is_read ? colors.muted : colors.primary} style={{ marginTop: 2 }} />
                <View style={{ flex: 1 }}>
                  <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
                    <Text style={[styles.bold, { flex: 1 }]} numberOfLines={1}>
                      {item.title}
                    </Text>
                    {!item.is_read ? <View style={{ width: 8, height: 8, borderRadius: 4, backgroundColor: colors.primary }} /> : null}
                  </View>
                  <Text style={[styles.text, { marginTop: 2 }]}>{item.body}</Text>
                  <Text style={[styles.muted, { fontSize: 12, marginTop: 4 }]}>{shortDate(item.created_at)}</Text>
                </View>
              </Card>
            </Pressable>
          )}
        />
      )}
    </Screen>
  );
}
