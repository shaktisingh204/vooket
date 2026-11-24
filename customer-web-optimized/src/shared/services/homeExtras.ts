import { apiClient } from '@/shared/services/apiClient';

/** A live Food / Grocery order or ride, as the home "Track order" card shows it. */
export interface ActiveOrderCard {
  kind: 'food' | 'grocery' | 'ride';
  id: number;
  status: string;
  /** Plain-English status line from the API ("Preparing your order"). */
  status_text: string;
  /** Restaurant / store name, or "Ride to …". */
  title: string;
  image?: string | null;
  vehicle?: string | null;
  vehicle_code?: string | null;
}

export interface ActiveOrders {
  orders: ActiveOrderCard[];
  ride: ActiveOrderCard | null;
}

export type ZoneWeatherMode = 'normal' | 'rain' | 'heavy_rain' | 'extreme_heat';

/** Weather mode of the zone holding the delivery location (Admin sets it). */
export interface ZoneWeather {
  mode: ZoneWeatherMode;
  label: string;
  is_active: boolean;
  message: string | null;
  eta_buffer_minutes: number;
  surcharge: { food: number; grocery: number };
  zone_id: number | null;
}

export async function getActiveOrders(): Promise<ActiveOrders> {
  const result = await apiClient.get<Partial<ActiveOrders> | null>('/active-orders');
  return { orders: result?.orders ?? [], ride: result?.ride ?? null };
}

export function getZoneWeather(location: { latitude: number; longitude: number }): Promise<ZoneWeather> {
  const qs = new URLSearchParams({ latitude: String(location.latitude), longitude: String(location.longitude) });
  return apiClient.get<ZoneWeather>(`/zone-weather?${qs.toString()}`);
}

/** The AI assistant chat (POST /ai/assistant). */
export async function askAssistant(
  message: string,
  context: 'food' | 'grocery' | 'rides' | 'general' = 'general'
): Promise<string> {
  const result = await apiClient.post<{ response?: string; reply?: string; message?: string } | string>('/ai/assistant', {
    message,
    context,
  });
  if (typeof result === 'string') return result;
  return result?.response ?? result?.reply ?? result?.message ?? '';
}

/** The card a home shows: its own service's live record first, else the newest. */
export function pickActiveOrder(
  data: ActiveOrders | undefined,
  service: 'food' | 'grocery' | 'rides'
): { card: ActiveOrderCard; more: number } | null {
  if (!data) return null;
  const all = [...(data.ride ? [data.ride] : []), ...data.orders];
  if (all.length === 0) return null;
  const kind = service === 'rides' ? 'ride' : service;
  const card = all.find((c) => c.kind === kind) ?? data.orders[0] ?? data.ride!;
  return { card, more: all.length - 1 };
}

export function trackingRoute(card: ActiveOrderCard): string {
  return card.kind === 'ride' ? `/ride/${card.id}` : `/order/${card.id}`;
}
