/**
 * Sharing helpers for the "Invite friends" and "Offers" sheets: the public
 * web link of a restaurant, a WhatsApp hand-off and a clipboard copy. Only
 * React Native core APIs are used (no extra native module).
 */
import { Clipboard, Linking, Share } from 'react-native';

/** The customer web app, where a shared restaurant link opens. */
export const PUBLIC_WEB_URL = 'https://new.vooket.com';

/** https://new.vooket.com/restaurant/<id> */
export function restaurantShareUrl(id: number | string): string {
  return `${PUBLIC_WEB_URL}/restaurant/${id}`;
}

/** Copy text to the clipboard; false when the platform refused. */
export function copyToClipboard(text: string): boolean {
  try {
    Clipboard.setString(text);
    return true;
  } catch {
    return false;
  }
}

/**
 * Open WhatsApp with the message prefilled (the user picks a friend or a
 * group). Falls back to wa.me, which opens the app or WhatsApp Web.
 */
export async function shareOnWhatsApp(message: string): Promise<boolean> {
  const text = encodeURIComponent(message);
  try {
    await Linking.openURL(`whatsapp://send?text=${text}`);
    return true;
  } catch {
    try {
      await Linking.openURL(`https://wa.me/?text=${text}`);
      return true;
    } catch {
      return false;
    }
  }
}

/** The system share sheet (any other app). */
export async function shareViaSystem(message: string, url: string): Promise<void> {
  try {
    await Share.share({ message, url });
  } catch {
    // Dismissed or unsupported: nothing to do.
  }
}
