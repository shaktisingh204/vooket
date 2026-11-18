/**
 * Expo push notifications.
 *
 * After sign-in the app asks for notification permission, fetches an Expo
 * push token (EAS projectId from the app config) and registers it with the
 * API (`POST /push-tokens`, provider `expo`). On logout the token is revoked
 * (`DELETE /push-tokens`) while the session is still valid.
 *
 * Every step is best-effort: web, simulators, Expo Go (no remote push on
 * Android since SDK 53) and a denied permission simply skip registration.
 */
import { Platform } from 'react-native';
import Constants from 'expo-constants';
import * as Device from 'expo-device';
import * as Notifications from 'expo-notifications';
import { apiClient } from './client';

const APP_ID = 'customer_app';

let registeredToken: string | null = null;
let handlerConfigured = false;

export function configureNotificationHandler(): void {
  if (handlerConfigured || Platform.OS === 'web') return;
  handlerConfigured = true;
  try {
    Notifications.setNotificationHandler({
      handleNotification: async () => ({
        shouldShowBanner: true,
        shouldShowList: true,
        shouldPlaySound: true,
        shouldSetBadge: false,
      }),
    });
  } catch {
    // module unavailable (e.g. unsupported runtime)
  }
}

function resolveProjectId(): string | undefined {
  const extra = Constants.expoConfig?.extra as { eas?: { projectId?: string } } | undefined;
  return extra?.eas?.projectId ?? Constants.easConfig?.projectId ?? undefined;
}

/** Requests permission, obtains the Expo token and registers it. Returns the token or null. */
export async function registerForPushNotifications(): Promise<string | null> {
  if (Platform.OS === 'web' || !Device.isDevice) return null;
  try {
    if (Platform.OS === 'android') {
      await Notifications.setNotificationChannelAsync('default', {
        name: 'Order & ride updates',
        importance: Notifications.AndroidImportance.HIGH,
        vibrationPattern: [0, 250, 250, 250],
      });
    }

    const existing = await Notifications.getPermissionsAsync();
    let granted = existing.granted;
    if (!granted && existing.canAskAgain) {
      const requested = await Notifications.requestPermissionsAsync();
      granted = requested.granted;
    }
    if (!granted) return null;

    const projectId = resolveProjectId();
    const { data: token } = await Notifications.getExpoPushTokenAsync(projectId ? { projectId } : undefined);
    if (!token) return null;

    await apiClient.post('/push-tokens', {
      token,
      platform: Platform.OS === 'ios' ? 'ios' : 'android',
      provider: 'expo',
      app_id: APP_ID,
    });
    registeredToken = token;
    return token;
  } catch {
    return null;
  }
}

/** Revokes the registered token. Call before the auth token is cleared. */
export async function unregisterPushNotifications(): Promise<void> {
  const token = registeredToken;
  registeredToken = null;
  if (!token) return;
  try {
    await apiClient.delete('/push-tokens', { token });
  } catch {
    // best-effort
  }
}

export interface PushPayload {
  type?: string;
  order_id?: number | string;
  ride_id?: number | string;
}

/** Maps notification data to an in-app route, or null when it has no target. */
export function routeForPushData(data: unknown): string | null {
  if (!data || typeof data !== 'object') return null;
  const d = data as PushPayload;
  const rideId = Number(d.ride_id);
  if (Number.isFinite(rideId) && rideId > 0) return `/ride/${rideId}`;
  const orderId = Number(d.order_id);
  if (Number.isFinite(orderId) && orderId > 0) return `/order/${orderId}`;
  return null;
}
