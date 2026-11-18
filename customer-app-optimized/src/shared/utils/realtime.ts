import { useCallback, useEffect, useRef, useState } from 'react';
import { repositories } from '@/shared/repositories';
import { queryClient } from '@/shared/query/queryClient';
import { isReverbConnected, onReverbConnectionChange, subscribePrivate } from '@/shared/services/reverb';
import type { Order, OrderTracking, Ride } from '@/shared/types/models';

/**
 * Realtime architecture (native).
 *
 * Hooks subscribe to the Laravel Reverb private channels `order.{id}` and
 * `ride.{id}` (see `@/shared/services/reverb`). A status event triggers an
 * immediate refetch and invalidates the matching React Query cache; a
 * `location` event patches the rider/driver position in place.
 *
 * Polling always stays on as a fallback: every POLL_INTERVAL_MS while the
 * socket is down (or Reverb is not configured), slowed to
 * CONNECTED_POLL_INTERVAL_MS while it is connected.
 *
 * A custom provider can still be injected with setChannelProvider() (tests,
 * other transports); it takes precedence over Reverb.
 */
export interface ChannelProvider {
  subscribe(channel: string, handler: (data: unknown) => void): () => void;
}

let channelProvider: ChannelProvider | null = null;

export function setChannelProvider(provider: ChannelProvider): void {
  channelProvider = provider;
}

export function getChannelProvider(): ChannelProvider | null {
  return channelProvider;
}

export const POLL_INTERVAL_MS = 5000;
export const CONNECTED_POLL_INTERVAL_MS = 30000;

export interface LocationEvent {
  lat: number;
  lng: number;
  heading?: number | null;
  at?: string | null;
}

type EventName = 'order.status' | 'ride.status' | 'location';

interface RealtimeSpec<T> {
  channel: string;
  events: EventName[];
  poll: (id: number) => Promise<T>;
  /** Query keys to invalidate when a status event arrives. */
  invalidate: (id: number) => unknown[][];
  /** Apply a location event to the current data; return null to refetch instead. */
  applyLocation?: (current: T | null, loc: LocationEvent) => T | null;
}

function useReverbConnected(): boolean {
  const [connected, setConnected] = useState(isReverbConnected());
  useEffect(() => onReverbConnectionChange(setConnected), []);
  return connected;
}

function asLocation(raw: unknown): LocationEvent | null {
  if (!raw || typeof raw !== 'object') return null;
  const r = raw as Record<string, unknown>;
  const lat = Number(r.lat ?? r.latitude);
  const lng = Number(r.lng ?? r.longitude);
  if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;
  const heading = r.heading == null ? null : Number(r.heading);
  return { lat, lng, heading: Number.isFinite(heading) ? heading : null, at: (r.at as string | undefined) ?? null };
}

function useRealtime<T>(
  targetId: number | undefined,
  spec: RealtimeSpec<T>
): { data: T | null; isPolling: boolean } {
  const [data, setData] = useState<T | null>(null);
  const [isPolling, setIsPolling] = useState(false);
  const dataRef = useRef<T | null>(null);
  const specRef = useRef(spec);
  specRef.current = spec;
  const connected = useReverbConnected();
  const refreshRef = useRef<() => void>(() => undefined);

  const update = useCallback((next: T | null) => {
    dataRef.current = next;
    setData(next);
  }, []);

  // Polling (always on; slower while the socket is connected).
  useEffect(() => {
    if (targetId === undefined) return;
    let active = true;

    const refresh = async () => {
      if (!active) return;
      setIsPolling(true);
      try {
        const fresh = await specRef.current.poll(targetId);
        if (active) update(fresh);
      } catch {
        // keep last known state on transient errors
      } finally {
        if (active) setIsPolling(false);
      }
    };
    refreshRef.current = () => void refresh();

    refresh();
    const interval = setInterval(refresh, connected ? CONNECTED_POLL_INTERVAL_MS : POLL_INTERVAL_MS);

    return () => {
      active = false;
      refreshRef.current = () => undefined;
      clearInterval(interval);
    };
  }, [targetId, connected, update]);

  // Socket subscription.
  useEffect(() => {
    if (targetId === undefined) return;
    const { channel, events } = specRef.current;

    const onEvent = (event: string, raw: unknown) => {
      const current = specRef.current;
      if (event === 'location' && current.applyLocation) {
        const loc = asLocation(raw);
        if (loc) {
          const patched = current.applyLocation(dataRef.current, loc);
          if (patched) {
            update(patched);
            return;
          }
        }
      }
      current.invalidate(targetId).forEach((queryKey) => {
        void queryClient.invalidateQueries({ queryKey });
      });
      refreshRef.current();
    };

    const custom = getChannelProvider();
    if (custom) {
      return custom.subscribe(channel, (raw) => onEvent('order.status', raw));
    }
    return subscribePrivate(channel, events, onEvent);
  }, [targetId, update]);

  return { data, isPolling };
}

export function useRealtimeOrder(orderId: number | undefined): { data: Order | null; isPolling: boolean } {
  return useRealtime<Order>(orderId, {
    channel: `order.${orderId}`,
    events: ['order.status'],
    poll: (id) => repositories.orders.getOrder(id),
    invalidate: (id) => [['order', id], ['orders']],
  });
}

export function useRealtimeRide(rideId: number | undefined): { data: Ride | null; isPolling: boolean } {
  return useRealtime<Ride>(rideId, {
    channel: `ride.${rideId}`,
    events: ['ride.status', 'location'],
    poll: (id) => repositories.rides.getRide(id),
    invalidate: (id) => [['ride', id]],
    applyLocation: (current, loc) => {
      if (!current?.driver) return null;
      return {
        ...current,
        driver: {
          ...current.driver,
          latitude: String(loc.lat),
          longitude: String(loc.lng),
          last_location_at: loc.at ?? new Date().toISOString(),
        },
      };
    },
  });
}

export function useRealtimeTracking(
  orderId: number | undefined
): { data: OrderTracking | null; isPolling: boolean } {
  return useRealtime<OrderTracking>(orderId, {
    channel: `order.${orderId}`,
    events: ['order.status', 'location'],
    poll: (id) => repositories.orders.getOrderTracking(id),
    invalidate: (id) => [['order', id]],
    applyLocation: (current, loc) => {
      if (!current) return null;
      const recordedAt = loc.at ?? new Date().toISOString();
      return {
        ...current,
        location: {
          lat: loc.lat,
          lng: loc.lng,
          heading: loc.heading ?? current.location?.heading ?? null,
          speed: current.location?.speed ?? null,
          accuracy: current.location?.accuracy ?? null,
          recorded_at: recordedAt,
          is_stale: false,
        },
        tracking: {
          ...current.tracking,
          source: 'realtime',
          last_updated_at: recordedAt,
          location_stale: false,
        },
      };
    },
  });
}
