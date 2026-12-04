import { api } from '@/lib/api';

/**
 * A single time-of-day band attached to a zone. Mirrors the payload returned
 * by {@link https://../../backend/app/Http/Controllers/API/Admin/ZoneTimeBandController.php}.
 */
export interface ZoneTimeBand {
  id: number;
  zone_id: number;
  service: string;
  day_of_week: number | null;
  starts_at: string | null;
  ends_at: string | null;
  radius_km: number;
  cod_enabled: boolean;
  online_enabled: boolean;
  label: string | null;
  priority: number;
  is_active: boolean;
  updated_at: string | null;
}

export interface ZoneTimeBandPayload {
  service: string;
  day_of_week?: number | null;
  starts_at: string;
  ends_at: string;
  radius_km: number;
  cod_enabled?: boolean;
  online_enabled?: boolean;
  label?: string | null;
  priority?: number;
  is_active?: boolean;
}

/** List every band configured for the given zone. */
export function listTimeBands(zoneId: number): Promise<{ bands: ZoneTimeBand[] }> {
  return api<{ bands: ZoneTimeBand[] }>(`/admin/zones/${zoneId}/time-bands`);
}

/** Create a new band on the given zone. */
export function createTimeBand(zoneId: number, payload: ZoneTimeBandPayload): Promise<ZoneTimeBand> {
  return api<ZoneTimeBand>(`/admin/zones/${zoneId}/time-bands`, {
    method: 'POST',
    body: payload,
  });
}

/** Replace the configuration of an existing band. */
export function updateTimeBand(
  zoneId: number,
  bandId: number,
  payload: ZoneTimeBandPayload,
): Promise<ZoneTimeBand> {
  return api<ZoneTimeBand>(`/admin/zones/${zoneId}/time-bands/${bandId}`, {
    method: 'PUT',
    body: payload,
  });
}

/** Remove a band from the zone. */
export function deleteTimeBand(zoneId: number, bandId: number): Promise<{ deleted: boolean } | null> {
  return api<{ deleted: boolean } | null>(`/admin/zones/${zoneId}/time-bands/${bandId}`, {
    method: 'DELETE',
  });
}
