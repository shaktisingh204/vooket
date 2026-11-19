import { useEffect } from 'react';
import * as Notifications from 'expo-notifications';
import { router } from 'expo-router';
import { useQueryClient } from '@tanstack/react-query';
import { isPenaltyNotification } from '@/lib/penalties';

// Push taps already routed (by notification id), so the cold-start response
// is not replayed when the tabs remount.
const handled = new Set<string>();

/**
 * Tapping a penalty push (charged, free-allowance warning or waived) opens
 * the penalties list, both while the app runs and when the tap launched it.
 * Penalties are owner-only, so staff logins skip this (they never get the
 * push either, but a shared device may still show an old one).
 */
export function usePenaltyNotificationTaps(enabled: boolean) {
  const qc = useQueryClient();

  useEffect(() => {
    if (!enabled) return;
    let active = true;
    const handle = (response: Notifications.NotificationResponse | null) => {
      if (!response) return;
      const request = response.notification?.request;
      const data = (request?.content?.data ?? {}) as Record<string, unknown>;
      if (!isPenaltyNotification({ data })) return;
      const id = request?.identifier;
      if (id) {
        if (handled.has(id)) return;
        handled.add(id);
      }
      try {
        Notifications.clearLastNotificationResponse?.();
      } catch {
        // Older native module: the id check above still prevents a replay.
      }
      qc.invalidateQueries({ queryKey: ['penalties'] });
      router.push('/penalties');
    };
    const sub = Notifications.addNotificationResponseReceivedListener(handle);
    // App opened from a killed state by tapping the push.
    Notifications.getLastNotificationResponseAsync?.()
      .then((r) => {
        if (active) handle(r);
      })
      .catch(() => undefined);
    // Foreground arrival: refresh the summary and the list.
    const received = Notifications.addNotificationReceivedListener((n) => {
      if (isPenaltyNotification({ data: (n.request.content.data ?? {}) as Record<string, unknown> })) {
        qc.invalidateQueries({ queryKey: ['penalties'] });
      }
    });
    return () => {
      active = false;
      sub.remove();
      received.remove();
    };
  }, [enabled, qc]);
}
