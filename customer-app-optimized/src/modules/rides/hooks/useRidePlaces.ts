import { useMemo } from 'react';
import { useQuery } from '@tanstack/react-query';
import { repositories } from '@/shared/repositories';
import { useAuthStore } from '@/features/auth/store/authStore';
import type { Address } from '@/shared/types/catalog';

/**
 * One place a rider can pick as pickup or drop.
 *
 * `source` says where it came from: the profile address book (`/addresses`,
 * the same records Food and Grocery checkout use) or a ride-only starred place
 * (`/saved-places`, filled by starring a recent trip).
 */
export interface RidePlace {
  key: string;
  source: 'address' | 'saved';
  id: number;
  label: string;
  address: string;
  latitude: number;
  longitude: number;
  kind: 'home' | 'work' | 'other';
}

function toNumber(v: unknown): number | null {
  if (v === null || v === undefined || v === '') return null;
  const n = typeof v === 'number' ? v : parseFloat(String(v));
  return Number.isFinite(n) ? n : null;
}

function kindOf(label: string | null | undefined): RidePlace['kind'] {
  const l = (label ?? '').trim().toLowerCase();
  if (l === 'home') return 'home';
  if (l === 'work' || l === 'office') return 'work';
  return 'other';
}

function addressText(a: Address): string {
  return (
    a.formatted_address?.trim() ||
    [a.address_line_1, a.address_line_2, a.landmark, a.city].filter(Boolean).join(', ')
  );
}

/** Same spot when both coordinates agree to ~11 m. */
export function samePlace(a: { latitude: number; longitude: number }, b: { latitude: number; longitude: number }) {
  return Math.abs(a.latitude - b.latitude) < 0.0001 && Math.abs(a.longitude - b.longitude) < 0.0001;
}

const KIND_ORDER: Record<RidePlace['kind'], number> = { home: 0, work: 1, other: 2 };

/**
 * §3 / §3.1: the address book is established once and shared across Food,
 * Grocery and Ride. Ride booking reads the same `['addresses']` query the
 * checkout and the location selector use, so a Home/Work address saved in the
 * profile is offered as a ride pickup or drop, and an edit made anywhere shows
 * up here. Ride-only starred places are merged in (deduplicated by
 * coordinates) so nothing saved earlier disappears.
 */
export function useRidePlaces() {
  const signedIn = useAuthStore((s) => !!s.user);

  const addresses = useQuery({
    queryKey: ['addresses'],
    queryFn: () => repositories.user.getAddresses(),
    enabled: signedIn,
  });

  const savedPlaces = useQuery({
    queryKey: ['saved-places'],
    queryFn: () => repositories.rides.getSavedPlaces().catch(() => []),
    enabled: signedIn,
  });

  const places = useMemo<RidePlace[]>(() => {
    const list: RidePlace[] = [];
    for (const a of addresses.data ?? []) {
      const lat = toNumber(a.latitude);
      const lng = toNumber(a.longitude);
      if (lat == null || lng == null) continue;
      list.push({
        key: `address-${a.id}`,
        source: 'address',
        id: a.id,
        label: a.label || 'Saved address',
        address: addressText(a),
        latitude: lat,
        longitude: lng,
        kind: kindOf(a.label),
      });
    }
    list.sort((x, y) => KIND_ORDER[x.kind] - KIND_ORDER[y.kind]);

    for (const s of savedPlaces.data ?? []) {
      const lat = toNumber(s.latitude);
      const lng = toNumber(s.longitude);
      if (lat == null || lng == null) continue;
      const point = { latitude: lat, longitude: lng };
      if (list.some((p) => samePlace(p, point))) continue;
      list.push({
        key: `saved-${s.id}`,
        source: 'saved',
        id: s.id,
        label: s.label,
        address: s.address,
        latitude: lat,
        longitude: lng,
        kind: kindOf(s.label),
      });
    }
    return list;
  }, [addresses.data, savedPlaces.data]);

  const home = places.find((p) => p.source === 'address' && p.kind === 'home') ?? null;
  const work = places.find((p) => p.source === 'address' && p.kind === 'work') ?? null;

  return {
    places,
    home,
    work,
    /** Ride-only starred places, for the star toggle on recent trips. */
    savedPlaces: savedPlaces.data ?? [],
    isLoading: addresses.isLoading || savedPlaces.isLoading,
  };
}
