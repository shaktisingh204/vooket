import React from 'react';
import { Pressable, Text, View } from 'react-native';
import { router } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useQuery } from '@tanstack/react-query';
import { colors } from '@/components/ui';
import { notificationsApi } from '@/repositories/account';

export const UNREAD_KEY = ['notifications', 'unread'] as const;

/** Unread inbox count, shared by the bell and the Account menu. */
export function useUnreadNotifications(): number {
  const q = useQuery({ queryKey: UNREAD_KEY, queryFn: notificationsApi.unreadCount, refetchInterval: 60_000 });
  return q.data ?? 0;
}

/** Header bell that opens the notification inbox. */
export function NotificationBell() {
  const unread = useUnreadNotifications();
  return (
    <Pressable
      onPress={() => router.push('/notifications')}
      accessibilityRole="button"
      accessibilityLabel={unread ? `Notifications, ${unread} unread` : 'Notifications'}
      hitSlop={10}
    >
      <Ionicons name="notifications-outline" size={24} color={colors.text} />
      {unread > 0 ? (
        <View
          style={{
            position: 'absolute',
            top: -4,
            right: -6,
            minWidth: 18,
            height: 18,
            borderRadius: 9,
            paddingHorizontal: 4,
            backgroundColor: colors.primary,
            alignItems: 'center',
            justifyContent: 'center',
          }}
        >
          <Text style={{ color: '#fff', fontSize: 11, fontWeight: '800' }}>{unread > 99 ? '99+' : unread}</Text>
        </View>
      ) : null}
    </Pressable>
  );
}
