import type { ServedZone, ZonePoint } from '@/shared/repositories/serviceAreas';

/** Odisha, where Vooket launched: shown when no zone geometry is available. */
export const ODISHA_REGION = { latitude: 20.5, longitude: 84.6, latitudeDelta: 5.2, longitudeDelta: 6.2 };

export interface Bounds {
  minLat: number;
  maxLat: number;
  minLng: number;
  maxLng: number;
}

const KM_PER_DEG_LAT = 111.32;

/** Points approximating a zone's circle (centre + radius) as a polygon. */
export function circlePoints(center: ZonePoint, radiusKm: number, steps = 24): ZonePoint[] {
  const latR = radiusKm / KM_PER_DEG_LAT;
  const lngR = radiusKm / (KM_PER_DEG_LAT * Math.max(0.2, Math.cos((center.latitude * Math.PI) / 180)));
  return Array.from({ length: steps }, (_, i) => {
    const a = (2 * Math.PI * i) / steps;
    return { latitude: center.latitude + latR * Math.sin(a), longitude: center.longitude + lngR * Math.cos(a) };
  });
}

/** The outline of a zone: its polygon, else its radius circle. */
export function zoneOutline(zone: ServedZone): ZonePoint[] {
  if (zone.polygon.length >= 3) return zone.polygon;
  if (zone.center && (zone.radius_km ?? 0) > 0) return circlePoints(zone.center, zone.radius_km as number);
  return [];
}

function valid(p: ZonePoint | null | undefined): p is ZonePoint {
  return !!p && Number.isFinite(p.latitude) && Number.isFinite(p.longitude) && !(p.latitude === 0 && p.longitude === 0);
}

/**
 * Bounds that frame every served zone and the customer's pin, padded so
 * nothing sits on the edge. Falls back to Odisha.
 */
export function boundsFor(zones: ServedZone[], pin: ZonePoint | null): Bounds {
  const points = zones.flatMap(zoneOutline).filter(valid);
  if (valid(pin)) points.push(pin);
  if (points.length === 0) {
    return {
      minLat: ODISHA_REGION.latitude - ODISHA_REGION.latitudeDelta / 2,
      maxLat: ODISHA_REGION.latitude + ODISHA_REGION.latitudeDelta / 2,
      minLng: ODISHA_REGION.longitude - ODISHA_REGION.longitudeDelta / 2,
      maxLng: ODISHA_REGION.longitude + ODISHA_REGION.longitudeDelta / 2,
    };
  }
  const lats = points.map((p) => p.latitude);
  const lngs = points.map((p) => p.longitude);
  let minLat = Math.min(...lats);
  let maxLat = Math.max(...lats);
  let minLng = Math.min(...lngs);
  let maxLng = Math.max(...lngs);
  const padLat = Math.max(0.05, (maxLat - minLat) * 0.2);
  const padLng = Math.max(0.05, (maxLng - minLng) * 0.2);
  minLat -= padLat;
  maxLat += padLat;
  minLng -= padLng;
  maxLng += padLng;
  return { minLat, maxLat, minLng, maxLng };
}

export function regionFor(bounds: Bounds) {
  return {
    latitude: (bounds.minLat + bounds.maxLat) / 2,
    longitude: (bounds.minLng + bounds.maxLng) / 2,
    latitudeDelta: Math.max(0.1, bounds.maxLat - bounds.minLat),
    longitudeDelta: Math.max(0.1, bounds.maxLng - bounds.minLng),
  };
}

/** Project a coordinate into a width x height box for the SVG fallback map. */
export function project(p: ZonePoint, bounds: Bounds, width: number, height: number): { x: number; y: number } {
  const x = ((p.longitude - bounds.minLng) / Math.max(1e-6, bounds.maxLng - bounds.minLng)) * width;
  const y = ((bounds.maxLat - p.latitude) / Math.max(1e-6, bounds.maxLat - bounds.minLat)) * height;
  return { x, y };
}

export { valid as validPoint };
