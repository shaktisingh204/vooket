import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Crypto from 'expo-crypto';
import { apiClient } from '@/shared/services/client';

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
let cachedDeviceId: string | null = null;

/**
 * A random id for this install, kept in storage. Guests vote per device, so
 * the backend can count one vote per phone without an account. Only a hash
 * of it is stored server-side.
 */
export async function getDeviceId(): Promise<string> {
  if (cachedDeviceId) return cachedDeviceId;
  try {
    const stored = await AsyncStorage.getItem(DEVICE_ID_KEY);
    if (stored) {
      cachedDeviceId = stored;
      return stored;
    }
  } catch {
    // Storage unavailable: fall through to a per-session id.
  }
  let id: string;
  try {
    id = Crypto.randomUUID();
  } catch {
    id = `dev-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
  }
  cachedDeviceId = id;
  try {
    await AsyncStorage.setItem(DEVICE_ID_KEY, id);
  } catch {
    // Not persisted; the id still works for this session.
  }
  return id;
}

export const serviceAreas = {
  /** Votes already cast for the area holding this coordinate. */
  async getVotes(location: ZonePoint): Promise<AreaVoteSummary> {
    const qs = new URLSearchParams({ latitude: String(location.latitude), longitude: String(location.longitude) });
    return apiClient.get(`/service-area-votes?${qs.toString()}`, { 'X-Device-Id': await getDeviceId() });
  },
  /** Add this customer's vote for the area (one per customer/device per area). */
  async vote(location: ZonePoint, service: AreaVoteService): Promise<AreaVoteSummary> {
    return apiClient.post(
      '/service-area-votes',
      { latitude: location.latitude, longitude: location.longitude, service },
      { 'X-Device-Id': await getDeviceId() },
    );
  },
  /** Backend serviceability verdict for one service at a coordinate (rides home). */
  checkServiceability(location: ZonePoint, service: 'food' | 'grocery' | 'ride'): Promise<{ serviceable: boolean; reason: string | null }> {
    const qs = new URLSearchParams({ latitude: String(location.latitude), longitude: String(location.longitude), service });
    return apiClient.get(`/serviceability?${qs.toString()}`);
  },
  /** Geometry of every active service zone, for the "where we deliver" map. */
  async getZones(): Promise<ServedZone[]> {
    const result = await apiClient.get<{ zones?: ServedZone[] } | null>('/service-areas/zones');
    return result?.zones ?? [];
  },
};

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
