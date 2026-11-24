/**
 * State -> District -> Zone location of a store, picked at registration and
 * on the business profile from the public /geo lists (only places with an
 * active service zone). The three levels always agree: changing one clears
 * the levels below it, and picking a zone fills in its district and state.
 *
 * Dark stores are platform-run and created by admins only, so nothing here
 * (or in the registration form) ever offers that store type.
 */
import type { VendorKind } from './onboarding';

export interface GeoState {
  id: number;
  name: string;
  code?: string | null;
}

export interface GeoDistrict {
  id: number;
  state_id: number;
  name: string;
}

export interface GeoZone {
  id: number;
  name: string;
  city?: string | null;
  state_id: number | null;
  district_id: number | null;
  food_enabled?: boolean;
  grocery_enabled?: boolean;
}

export interface GeographyValue {
  state_id: number | null;
  district_id: number | null;
  zone_id: number | null;
}

export const EMPTY_GEOGRAPHY: GeographyValue = { state_id: null, district_id: null, zone_id: null };

export const GEOGRAPHY_REQUIRED_MESSAGE = 'Pick the state, district and zone where your business is.';

/** A new state clears the district and zone; re-picking the same state keeps them. */
export function pickState(value: GeographyValue, stateId: number): GeographyValue {
  if (value.state_id === stateId) return value;
  return { state_id: stateId, district_id: null, zone_id: null };
}

/** A new district clears the zone; re-picking the same district keeps it. */
export function pickDistrict(value: GeographyValue, districtId: number): GeographyValue {
  if (value.district_id === districtId) return value;
  return { ...value, district_id: districtId, zone_id: null };
}

/** The zone is the source of truth: its own district and state win. */
export function pickZone(value: GeographyValue, zone: GeoZone): GeographyValue {
  return {
    state_id: zone.state_id ?? value.state_id,
    district_id: zone.district_id ?? value.district_id,
    zone_id: zone.id,
  };
}

/** The saved location of a vendor (GET /vendor/me). */
export function geographyFrom(vendor: { state_id?: number | null; district_id?: number | null; zone_id?: number | null } | null | undefined): GeographyValue {
  return {
    state_id: vendor?.state_id ?? null,
    district_id: vendor?.district_id ?? null,
    zone_id: vendor?.zone_id ?? null,
  };
}

/** A store must sit in a zone; the zone implies its district and state. */
export function geographyError(value: GeographyValue): string | null {
  return value.zone_id === null ? GEOGRAPHY_REQUIRED_MESSAGE : null;
}

export function sameGeography(a: GeographyValue, b: GeographyValue): boolean {
  return a.state_id === b.state_id && a.district_id === b.district_id && a.zone_id === b.zone_id;
}

/** Request fields for registration / profile; levels not picked are left out. */
export function geographyPayload(value: GeographyValue): Partial<Record<keyof GeographyValue, number>> {
  const out: Partial<Record<keyof GeographyValue, number>> = {};
  (['state_id', 'district_id', 'zone_id'] as const).forEach((key) => {
    if (value[key] !== null) out[key] = value[key] as number;
  });
  return out;
}

/** Zones are narrowed to the ones that run the store's service. */
export const geoServiceFor = (kind: VendorKind | string | null | undefined): 'food' | 'grocery' =>
  kind === 'restaurant' ? 'food' : 'grocery';
