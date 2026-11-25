import { apiClient } from '@/shared/services/apiClient';

/** What the customer wants Vooket to bring to their area. */
export type AreaVoteService = 'food' | 'grocery' | 'ride' | 'all';

export interface VoteArea {
  key: string;
  label: string;
  locality: string | null;
  district: string | null;
  state: string | null;
  pincode: string | null;
  source: 'pincode' | 'locality' | 'grid';
}

export interface AreaVoteSummary {
  area: VoteArea;
  votes: number;
  has_voted: boolean;
  is_served: boolean;
  already_voted?: boolean;
}

export interface ZonePoint {
  latitude: number;
  longitude: number;
}

/** An active service zone: a drawn polygon, else a centre + radius circle. */
export interface ServedZone {
  id: number;
  name: string;
  city: string | null;
  state: string | null;
  services: { food: boolean; grocery: boolean; ride: boolean };
  center: ZonePoint | null;
  radius_km: number | null;
  polygon: ZonePoint[];
}

const DEVICE_ID_KEY = 'vooket-device-id';
let sessionDeviceId: string | null = null;

/**
 * A random id for this browser, kept in localStorage. Guests vote per device,
 * so the backend can count one vote per browser without an account. Only a
 * hash of it is stored server-side.
 */
export function getDeviceId(): string {
  try {
    const stored = localStorage.getItem(DEVICE_ID_KEY);
    if (stored) return stored;
  } catch {
    // Storage blocked: fall back to a per-session id.
  }
  if (!sessionDeviceId) {
    sessionDeviceId =
      typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
        ? crypto.randomUUID()
        : `web-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
  }
  try {
    localStorage.setItem(DEVICE_ID_KEY, sessionDeviceId);
  } catch {
    // Not persisted; the id still works for this session.
  }
  return sessionDeviceId;
}

export function getAreaVotes(location: ZonePoint): Promise<AreaVoteSummary> {
  const qs = new URLSearchParams({ latitude: String(location.latitude), longitude: String(location.longitude) });
  return apiClient.get(`/service-area-votes?${qs.toString()}`, { 'X-Device-Id': getDeviceId() });
}

export function voteForArea(location: ZonePoint, service: AreaVoteService): Promise<AreaVoteSummary> {
  return apiClient.post(
    '/service-area-votes',
    { latitude: location.latitude, longitude: location.longitude, service },
    { 'X-Device-Id': getDeviceId() },
  );
}

export async function getServedZones(): Promise<ServedZone[]> {
  const result = await apiClient.get<{ zones?: ServedZone[] } | null>('/service-areas/zones');
  return result?.zones ?? [];
}

/** Backend serviceability verdict for one service at a coordinate (rides home). */
export function checkServiceability(
  location: ZonePoint,
  service: 'food' | 'grocery' | 'ride',
): Promise<{ serviceable: boolean; reason: string | null }> {
  const qs = new URLSearchParams({ latitude: String(location.latitude), longitude: String(location.longitude), service });
  return apiClient.get(`/serviceability?${qs.toString()}`);
}

/** Serviceability reasons that mean "outside every service zone". */
export const OUTSIDE_ZONE_REASONS = ['OUTSIDE_SERVICE_AREA', 'NO_ZONE_DEFINED'];

export function isOutsideEveryZone(reason: string | null | undefined): boolean {
  return !!reason && OUTSIDE_ZONE_REASONS.includes(reason);
}

/** Zero-padded digits for the vote counter boxes (at least 4: 11 -> 0 0 1 1). */
export function voteDigits(votes: number, minDigits = 4): string[] {
  const safe = Math.max(0, Math.floor(Number.isFinite(votes) ? votes : 0));
  return String(safe).padStart(minDigits, '0').split('');
}

/** Odisha, where Vooket launched: the map's view before any zone loads. */
export const ODISHA_CENTER = { lat: 20.5, lng: 84.6 };
