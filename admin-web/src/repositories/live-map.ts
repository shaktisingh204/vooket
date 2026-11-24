import { api } from '@/lib/api';

/**
 * Live operations map (backend: LiveMapController, module `live_map`).
 * Online delivery partners and ride drivers at their last location, customers
 * with an active order and the pickup / drop of every active ride.
 */
export type LiveMapLayer = 'partners' | 'drivers' | 'orders' | 'rides';

export const LIVE_MAP_LAYERS: LiveMapLayer[] = ['partners', 'drivers', 'orders', 'rides'];

export interface LiveMapPartner {
  id: number;
  name: string | null;
  phone: string | null;
  vehicle_type: string | null;
  latitude: number;
  longitude: number;
  heading: number | null;
  zone_id: number | null;
  last_location_at: string | null;
  status: 'idle' | 'on_order';
  orders: { id: number; order_number: string; status: string }[];
}

export interface LiveMapDriver {
  id: number;
  name: string | null;
  phone: string | null;
  latitude: number;
  longitude: number;
  heading: number | null;
  zone_id: number | null;
  last_location_at: string | null;
  status: 'idle' | 'on_ride';
  ride: { id: number; ride_number: string; status: string } | null;
}

export interface LiveMapOrder {
  id: number;
  order_number: string;
  order_type: string;
  status: string;
  customer_name: string | null;
  zone_id: number | null;
  delivery_latitude: number;
  delivery_longitude: number;
  delivery_address: string | null;
  partner_id: number | null;
  live_latitude: number | null;
  live_longitude: number | null;
  live_updated_at: string | null;
  /** The ordering customer's own device position, while their app shares it and it is fresh. */
  customer_live_latitude?: number | null;
  customer_live_longitude?: number | null;
  customer_live_accuracy?: number | null;
  customer_live_updated_at?: string | null;
  created_at: string | null;
}

export interface LiveMapPoint {
  latitude: number;
  longitude: number;
  address: string | null;
}

export interface LiveMapRide {
  id: number;
  ride_number: string;
  status: string;
  customer_name: string | null;
  driver_id: number | null;
  zone_id: number | null;
  pickup: LiveMapPoint;
  drop: LiveMapPoint | null;
  /** The rider's own device position, while their app shares it and it is fresh. */
  customer_live_latitude?: number | null;
  customer_live_longitude?: number | null;
  customer_live_accuracy?: number | null;
  customer_live_updated_at?: string | null;
}

export interface LiveMapSnapshot {
  partners: LiveMapPartner[];
  drivers: LiveMapDriver[];
  orders: LiveMapOrder[];
  rides: LiveMapRide[];
  zones: { id: number; name: string; latitude: number | null; longitude: number | null }[];
  counts: {
    partners_online: number;
    partners_on_order: number;
    drivers_online: number;
    drivers_on_ride: number;
    active_orders: number;
    active_rides: number;
  };
  generated_at: string;
}

export const liveMapApi = {
  snapshot: (filters: { zone_id?: number | null; types?: LiveMapLayer[] } = {}) => {
    const q = new URLSearchParams();
    if (filters.zone_id) q.set('zone_id', String(filters.zone_id));
    for (const type of filters.types ?? []) q.append('types[]', type);
    const s = q.toString();
    return api<LiveMapSnapshot>(`/admin/live-map${s ? `?${s}` : ''}`);
  },
};
