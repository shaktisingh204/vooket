import { Linking, Platform } from 'react-native';

export interface NavTarget {
  lat?: number | string | null;
  lng?: number | string | null;
  label?: string | null;
  address?: string | null;
}

function num(v: number | string | null | undefined): number | null {
  if (v === null || v === undefined || v === '') return null;
  const n = typeof v === 'number' ? v : Number(v);
  return Number.isFinite(n) ? n : null;
}

/**
 * Opens turn-by-turn navigation to the target. Google Maps app first (both
 * platforms), Apple Maps on iOS, then the Google Maps web URL as last resort.
 * Coordinates win over the address when both are present.
 */
export async function openNavigation(target: NavTarget): Promise<void> {
  const lat = num(target.lat);
  const lng = num(target.lng);
  const hasCoords = lat !== null && lng !== null;
  const dest = hasCoords ? `${lat},${lng}` : encodeURIComponent(target.address ?? target.label ?? '');
  if (!dest) return;

  const candidates: string[] = [];
  if (Platform.OS === 'android') {
    candidates.push(`google.navigation:q=${dest}&mode=d`);
  } else {
    candidates.push(`comgooglemaps://?daddr=${dest}&directionsmode=driving`);
    candidates.push(`maps://?daddr=${dest}&dirflg=d`);
  }
  candidates.push(`https://www.google.com/maps/dir/?api=1&destination=${dest}&travelmode=driving`);

  for (const url of candidates) {
    try {
      if (url.startsWith('https://') || (await Linking.canOpenURL(url))) {
        await Linking.openURL(url);
        return;
      }
    } catch {
      // try the next one
    }
  }
}

export function callPhone(phone?: string | null): void {
  if (phone) void Linking.openURL(`tel:${phone}`);
}
