import { Platform } from 'react-native';
import Constants from 'expo-constants';
import * as Device from 'expo-device';
import * as Notifications from 'expo-notifications';
import { APP_ID } from './config';
import { pushApi } from '@/repositories/vendor';

export const NEW_ORDER_CHANNEL = 'new-orders';
/** Order updates other than new orders (backend PushChannels routes by event). */
export const DEFAULT_CHANNEL = 'default';

let registeredToken: string | null = null;

Notifications.setNotificationHandler({
  handleNotification: async () => ({
    shouldShowAlert: true,
    shouldShowBanner: true,
    shouldShowList: true,
    shouldPlaySound: true,
    shouldSetBadge: true,
  }),
});

/**
 * Ask for notification permission, obtain the Expo push token and register it
 * with the backend (contract C2). Silently no-ops on simulators, on web, or
 * when the EAS project id is not configured.
 */
export async function registerForPush(): Promise<string | null> {
  if (Platform.OS === 'web' || !Device.isDevice) return null;

  if (Platform.OS === 'android') {
    await Notifications.setNotificationChannelAsync(NEW_ORDER_CHANNEL, {
      name: 'New orders',
      importance: Notifications.AndroidImportance.MAX,
      sound: 'new_order.wav',
      vibrationPattern: [0, 400, 200, 400],
      lockscreenVisibility: Notifications.AndroidNotificationVisibility.PUBLIC,
    }).catch(() => undefined);
    await Notifications.setNotificationChannelAsync(DEFAULT_CHANNEL, {
      name: 'Order updates',
      importance: Notifications.AndroidImportance.HIGH,
    }).catch(() => undefined);
  }

  const existing = await Notifications.getPermissionsAsync();
  let status = existing.status;
  if (status !== 'granted') status = (await Notifications.requestPermissionsAsync()).status;
  if (status !== 'granted') return null;

  const projectId =
    (Constants.expoConfig?.extra as { eas?: { projectId?: string } } | undefined)?.eas?.projectId ??
    Constants.easConfig?.projectId;
  if (!projectId) return null;

  const { data: token } = await Notifications.getExpoPushTokenAsync({ projectId });
  if (!token) return null;
  try {
    await pushApi.register(token, Platform.OS === 'ios' ? 'ios' : 'android', APP_ID);
    registeredToken = token;
  } catch {
    // Backend endpoint unavailable — realtime + polling still deliver alerts.
  }
  return token;
}

export async function unregisterPush(): Promise<void> {
  if (!registeredToken) return;
  const token = registeredToken;
  registeredToken = null;
  await pushApi.revoke(token).catch(() => undefined);
}
