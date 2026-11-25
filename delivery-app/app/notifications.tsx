import React from 'react';
import { FlatList, Pressable, RefreshControl, Text, View } from 'react-native';
import { router } from 'expo-router';
import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { errorMessage } from '@/api/client';
import { notificationKeys, notificationsApi } from '@/api/notifications';
import type { AppNotification } from '@/api/types';
import { Button, Empty, ErrorText, Loading, Muted, colors, styles } from '@/components/ui';
import { formatDate } from '@/lib/format';
import { useAuthStore } from '@/store/auth';

/**
 * Where a notification leads inside this app. Penalty notices open the
 * Penalties view of Earnings; other job events open Home, where the active
 * job and offers live.
 */
export function destination(n: AppNotification): '/home' | { pathname: '/earnings'; params: { view: 'penalties' } } | null {
  const event = String(n.data?.event ?? '');
  if (n.data?.screen === 'penalties' || /^(partner|driver)\.penalty_/.test(event)) return { pathname: '/earnings', params: { view: 'penalties' } };
  return event.startsWith('partner.') || event.startsWith('driver.') ? '/home' : null;
}

export default function Notifications() {
  const qc = useQueryClient();
  const role = useAuthStore((s) => s.role);

  const q = useInfiniteQuery({
    queryKey: notificationKeys.list(role),
    enabled: !!role,
    initialPageParam: 1,
    queryFn: ({ pageParam }) => notificationsApi.list(role!, pageParam),
    getNextPageParam: (last) => (last && last.current_page < last.last_page ? last.current_page + 1 : undefined),
  });
  const rows = q.data?.pages.flatMap((p) => p?.data ?? []) ?? [];
  const hasUnread = rows.some((n) => !n.is_read);

  const refreshCounts = () => {
    void qc.invalidateQueries({ queryKey: notificationKeys.list(role) });
    void qc.invalidateQueries({ queryKey: notificationKeys.unread(role) });
  };

  const markRead = useMutation({ mutationFn: (id: number) => notificationsApi.markRead(id), onSuccess: refreshCounts });
  const markAll = useMutation({ mutationFn: () => notificationsApi.markAllRead(role!), onSuccess: refreshCounts });

  const open = (n: AppNotification) => {
    if (!n.is_read) markRead.mutate(n.id);
    const to = destination(n);
    if (to) router.navigate(to);
  };

  return (
    <View style={styles.safe}>
      <FlatList
        data={rows}
        keyExtractor={(n) => String(n.id)}
        contentContainerStyle={styles.content}
        refreshControl={<RefreshControl refreshing={q.isRefetching && !q.isFetchingNextPage} onRefresh={() => void q.refetch()} />}
        onEndReachedThreshold={0.4}
        onEndReached={() => {
          if (q.hasNextPage && !q.isFetchingNextPage) void q.fetchNextPage();
        }}
        ListHeaderComponent={
          <>
            {hasUnread ? (
              <Button title="Mark all as read" variant="ghost" loading={markAll.isPending} onPress={() => markAll.mutate()} style={{ marginBottom: 12 }} />
            ) : null}
            <ErrorText>{q.error ? errorMessage(q.error) : markAll.error ? errorMessage(markAll.error) : null}</ErrorText>
            {q.isLoading ? <Loading /> : null}
          </>
        }
        ListEmptyComponent={!q.isLoading && !q.error ? <Empty text="No notifications yet. New offers, pickups and trip updates show up here." /> : null}
        ListFooterComponent={q.isFetchingNextPage ? <Loading /> : null}
        renderItem={({ item: n }) => (
          <Pressable
            accessibilityRole="button"
            onPress={() => open(n)}
            style={({ pressed }) => [
              styles.card,
              { opacity: pressed ? 0.85 : 1, borderColor: n.is_read ? colors.border : colors.brand, flexDirection: 'row', gap: 10 },
            ]}
          >
            <View
              style={{ width: 8, height: 8, borderRadius: 4, marginTop: 6, backgroundColor: n.is_read ? 'transparent' : colors.brand }}
            />
            <View style={{ flex: 1 }}>
              <Text style={{ fontSize: 15, fontWeight: n.is_read ? '600' : '800', color: colors.ink }}>{n.title}</Text>
              {n.body ? <Text style={{ fontSize: 14, color: colors.ink, marginTop: 2 }}>{n.body}</Text> : null}
              <Muted style={{ marginTop: 4 }}>{formatDate(n.created_at)}</Muted>
            </View>
          </Pressable>
        )}
      />
    </View>
  );
}
