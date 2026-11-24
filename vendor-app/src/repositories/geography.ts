/**
 * Public State -> District -> Zone lists (GET /geo/*). Only places with an
 * active service zone are returned, so a store can never pick an area Vooket
 * does not serve. No sign-in needed: registration uses them too.
 */
import { api } from '@/lib/api';
import type { GeoDistrict, GeoState, GeoZone } from '@/lib/geography';

export const geoApi = {
  states: () => api<GeoState[]>('/geo/states', { noRefresh: true }),
  districts: (stateId: number) => api<GeoDistrict[]>(`/geo/districts?state_id=${stateId}`, { noRefresh: true }),
  zones: (districtId: number, service?: 'food' | 'grocery') =>
    api<GeoZone[]>(`/geo/zones?district_id=${districtId}${service ? `&service=${service}` : ''}`, { noRefresh: true }),
};
