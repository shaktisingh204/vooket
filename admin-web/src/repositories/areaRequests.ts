import { apiBlob, apiPayload } from '@/lib/api';

/**
 * "Area requests" (backend: service_area_votes, /admin/area-requests).
 *
 * Customers outside every service zone can vote to bring Vooket to their
 * area. Votes are grouped by area (pincode, locality or a ~5 km grid cell)
 * and ranked so operations can see where to open next.
 */
export type AreaService = 'food' | 'grocery' | 'ride' | 'all';

export const AREA_SERVICES: AreaService[] = ['food', 'grocery', 'ride', 'all'];

export interface AreaRequest {
  area_key: string;
  area_label: string | null;
  locality: string | null;
  district: string | null;
  state: string | null;
  pincode: string | null;
  votes: number;
  /** Distinct devices/accounts that voted. */
  unique_voters: number;
  signed_in_voters: number;
  /** Average of the voters' coordinates: the area's centre. */
  latitude: number;
  longitude: number;
  first_vote_at: string | null;
  last_vote_at: string | null;
  services: Record<AreaService, number>;
}

export interface AreaRequestFilters {
  page?: number;
  per_page?: number;
  state?: string;
  district?: string;
  service?: AreaService | '';
  search?: string;
  from?: string;
  to?: string;
  sort?: 'votes' | 'last_vote';
}

export interface AreaRequestList {
  data: AreaRequest[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  summary: { total_votes: number; areas: number };
}

const num = (v: unknown): number => {
  const n = Number(v);
  return Number.isFinite(n) ? n : 0;
};

function normalize(raw: Record<string, unknown>): AreaRequest {
  const services = (raw.services ?? {}) as Record<string, unknown>;
  return {
    area_key: String(raw.area_key ?? ''),
    area_label: (raw.area_label as string | null) ?? null,
    locality: (raw.locality as string | null) ?? null,
    district: (raw.district as string | null) ?? null,
    state: (raw.state as string | null) ?? null,
    pincode: (raw.pincode as string | null) ?? null,
    votes: num(raw.votes),
    unique_voters: num(raw.unique_voters),
    signed_in_voters: num(raw.signed_in_voters),
    latitude: num(raw.latitude),
    longitude: num(raw.longitude),
    first_vote_at: (raw.first_vote_at as string | null) ?? null,
    last_vote_at: (raw.last_vote_at as string | null) ?? null,
    services: {
      food: num(services.food),
      grocery: num(services.grocery),
      ride: num(services.ride),
      all: num(services.all),
    },
  };
}

export function areaRequestQuery(filters: AreaRequestFilters): string {
  const q = new URLSearchParams();
  for (const [key, value] of Object.entries(filters)) {
    if (value !== undefined && value !== null && value !== '') q.set(key, String(value));
  }
  const qs = q.toString();
  return qs ? `?${qs}` : '';
}

type Pagination = { current_page: number; last_page: number; per_page: number; total: number };

export const areaRequestsApi = {
  list: async (filters: AreaRequestFilters = {}): Promise<AreaRequestList> => {
    const payload = await apiPayload<unknown>(`/admin/area-requests${areaRequestQuery(filters)}`);
    const rows = (Array.isArray(payload.data) ? payload.data : []) as Record<string, unknown>[];
    const meta = (payload.meta ?? {}) as { pagination?: Partial<Pagination>; summary?: Record<string, unknown> };
    const pg = meta.pagination ?? {};
    return {
      data: rows.map(normalize),
      current_page: pg.current_page ?? 1,
      last_page: pg.last_page ?? 1,
      per_page: pg.per_page ?? rows.length,
      total: pg.total ?? rows.length,
      summary: { total_votes: num(meta.summary?.total_votes), areas: num(meta.summary?.areas) },
    };
  },
  filterOptions: async (state?: string): Promise<{ states: string[]; districts: string[] }> => {
    const payload = await apiPayload<{ states?: string[]; districts?: string[] }>(
      `/admin/area-requests/filters${areaRequestQuery({ state })}`,
    );
    return { states: payload.data?.states ?? [], districts: payload.data?.districts ?? [] };
  },
  async download(filters: AreaRequestFilters): Promise<void> {
    const { page: _page, per_page: _perPage, ...rest } = filters;
    const blob = await apiBlob(`/admin/area-requests/export${areaRequestQuery(rest)}`);
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `vooket-area-requests-${new Date().toISOString().slice(0, 10)}.csv`;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  },
};

/** Query string that opens the zone form prefilled with an area's centre. */
export function createZoneLink(area: AreaRequest): string {
  const q = new URLSearchParams({
    new: '1',
    lat: area.latitude.toFixed(6),
    lng: area.longitude.toFixed(6),
  });
  const name = area.locality ?? area.district ?? area.area_label;
  if (name) q.set('name', name);
  if (area.district ?? area.locality) q.set('city', (area.district ?? area.locality) as string);
  if (area.state) q.set('state', area.state);
  return `/zones?${q.toString()}`;
}
