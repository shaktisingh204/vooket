/**
 * Push notifications (contract C2): registers the Expo push token with
 * POST /push-tokens and configures the high-priority "offers" channel.
 */
import * as Device from 'expo-device';
import * as Notifications from 'expo-notifications';
import Constants from 'expo-constants';
import { Platform } from 'react-native';
import { pushApi } from '@/api/auth';
import type { PartnerRole } from '@/api/types';

export const OFFER_CHANNEL = 'offers';
/** Everything except offers (backend PushChannels routes by event). */
export const DEFAULT_CHANNEL = 'default';
let registeredToken: string | null = null;
let registeredRole: PartnerRole | null = null;

/** Backend app ids (PushTokenController::APP_IDS): one per role this app serves. */
function appIdFor(role: PartnerRole): 'driver_app' | 'partner_app' {
  return role === 'driver' ? 'driver_app' : 'partner_app';
}

Notifications.setNotificationHandler({
  handleNotification: async () => ({
    shouldShowBanner: true,
    shouldShowList: true,
    shouldPlaySound: true,
    shouldSetBadge: false,
  }),
});

export async function ensureNotificationChannels(): Promise<void> {
  if (Platform.OS !== 'android') return;
  await Notifications.setNotificationChannelAsync(OFFER_CHANNEL, {
    name: 'New orders & rides',
    importance: Notifications.AndroidImportance.MAX,
    sound: 'offer.wav',
    vibrationPattern: [0, 400, 200, 400],
    lockscreenVisibility: Notifications.AndroidNotificationVisibility.PUBLIC,
  }).catch(() => undefined);
  await Notifications.setNotificationChannelAsync(DEFAULT_CHANNEL, {
    name: 'Job updates',
    importance: Notifications.AndroidImportance.HIGH,
  }).catch(() => undefined);
}

/** Best effort: never throws. Returns the token registered, if any. */
export async function registerForPush(role: PartnerRole): Promise<string | null> {
  try {
    await ensureNotificationChannels();
    if (!Device.isDevice) return null;
    const current = await Notifications.getPermissionsAsync();
    let status = current.status;
    if (status !== 'granted') status = (await Notifications.requestPermissionsAsync()).status;
    if (status !== 'granted') return null;

    const projectId =
      (Constants.expoConfig?.extra as { eas?: { projectId?: string } } | undefined)?.eas?.projectId ??
      Constants.easConfig?.projectId;
    if (!projectId) return null; // EAS project id is required for Expo push tokens
    const { data } = await Notifications.getExpoPushTokenAsync({ projectId });
    if (data && (data !== registeredToken || role !== registeredRole)) {
      await pushApi.register(data, 'expo', appIdFor(role));
      registeredToken = data;
      registeredRole = role;
    }
    return data;
  } catch (err) {
    console.warn('[push] registration failed', err);
    return null;
  }
}

export async function unregisterPush(): Promise<void> {
  if (!registeredToken) return;
  const token = registeredToken;
  registeredToken = null;
  registeredRole = null;
  await pushApi.revoke(token).catch(() => undefined);
}
