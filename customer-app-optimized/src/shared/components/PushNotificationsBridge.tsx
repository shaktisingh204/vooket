import { useEffect, useRef } from 'react';
import { Platform } from 'react-native';
import { router } from 'expo-router';
import * as Notifications from 'expo-notifications';
import { useAuthStore } from '@/features/auth/store/authStore';
import { queryClient } from '@/shared/query/queryClient';
import { disconnectReverb } from '@/shared/services/reverb';
import {
  configureNotificationHandler,
  registerForPushNotifications,
  routeForPushData,
} from '@/shared/services/push';

configureNotificationHandler();

/**
 * Wires push notifications and realtime to the auth session. Renders nothing.
 *
 * - Signed in: registers the device's Expo push token.
 * - Signed out: drops the realtime socket (the token is revoked in logout()).
 * - Foreground notification: refreshes the affected order/ride caches.
 * - Tap (warm or cold start): deep-links to the order or ride detail.
 */
export function PushNotificationsBridge() {
  const isAuthenticated = useAuthStore((s) => s.isAuthenticated);
  const userId = useAuthStore((s) => s.user?.id);
  const handledResponseId = useRef<string | null>(null);

  useEffect(() => {
    if (isAuthenticated) {
      void registerForPushNotifications();
    } else {
      disconnectReverb();
    }
  }, [isAuthenticated, userId]);

  useEffect(() => {
    if (Platform.OS === 'web') return;

    const openFromResponse = (response: Notifications.NotificationResponse | null) => {
      if (!response) return;
      const id = response.notification.request.identifier;
      if (handledResponseId.current === id) return;
      handledResponseId.current = id;
      const route = routeForPushData(response.notification.request.content.data);
      if (route) router.push(route as never);
    };

    let received: { remove(): void } | null = null;
    let responded: { remove(): void } | null = null;
    try {
      received = Notifications.addNotificationReceivedListener((notification) => {
        const data = notification.request.content.data as Record<string, unknown> | undefined;
        const orderId = Number(data?.order_id);
        const rideId = Number(data?.ride_id);
        if (Number.isFinite(orderId) && orderId > 0) {
          void queryClient.invalidateQueries({ queryKey: ['order', orderId] });
          void queryClient.invalidateQueries({ queryKey: ['orders'] });
        }
        if (Number.isFinite(rideId) && rideId > 0) {
          void queryClient.invalidateQueries({ queryKey: ['ride', rideId] });
        }
        void queryClient.invalidateQueries({ queryKey: ['notifications'] });
      });
      responded = Notifications.addNotificationResponseReceivedListener(openFromResponse);
      Notifications.getLastNotificationResponseAsync()
        .then(openFromResponse)
        .catch(() => undefined);
    } catch {
      // notifications unavailable in this runtime
    }

    return () => {
      received?.remove();
      responded?.remove();
    };
  }, []);

  return null;
}
