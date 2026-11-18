import Pusher from 'pusher-js';
import type { Channel } from 'pusher-js';
import { useEffect, useRef, useSyncExternalStore } from 'react';

/**
 * Realtime client for Laravel Reverb (pusher protocol).
 *
 * Disabled when VITE_REVERB_APP_KEY is empty; every consumer must keep its
 * polling fallback and only treat `connected === true` as "live".
 */

export type RealtimeState = 'disabled' | 'connecting' | 'connected' | 'unavailable';

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL || 'http://localhost:8000/api/v1';
const APP_KEY = (import.meta.env.VITE_REVERB_APP_KEY as string | undefined) ?? '';
const HOST = (import.meta.env.VITE_REVERB_HOST as string | undefined) || window.location.hostname;
const PORT = Number(import.meta.env.VITE_REVERB_PORT || 8080);
const SCHEME = (import.meta.env.VITE_REVERB_SCHEME as string | undefined) || 'http';

let client: Pusher | null = null;
let state: RealtimeState = APP_KEY ? 'connecting' : 'disabled';
const listeners = new Set<() => void>();

function setState(next: RealtimeState) {
  if (next === state) return;
  state = next;
  listeners.forEach((l) => l());
}

function getClient(): Pusher | null {
  if (!APP_KEY) return null;
  if (client) return client;

  try {
    client = new Pusher(APP_KEY, {
      cluster: 'mt1',
      wsHost: HOST,
      wsPort: PORT,
      wssPort: PORT,
      forceTLS: SCHEME === 'https',
      enabledTransports: ['ws', 'wss'],
      disableStats: true,
      channelAuthorization: {
        endpoint: `${API_BASE_URL}/broadcasting/auth`,
        transport: 'ajax',
        headersProvider: () => {
          const token = window.localStorage.getItem('sa-token');
          return {
            Accept: 'application/json',
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
          };
        },
      },
    });

    client.connection.bind('state_change', ({ current }: { current: string }) => {
      if (current === 'connected') setState('connected');
      else if (current === 'connecting' || current === 'initialized') setState('connecting');
      else setState('unavailable');
    });
  } catch {
    client = null;
    setState('unavailable');
  }

  return client;
}

export function useRealtimeState(): RealtimeState {
  return useSyncExternalStore(
    (cb) => {
      listeners.add(cb);
      getClient();
      return () => listeners.delete(cb);
    },
    () => state
  );
}

/**
 * Subscribe to a private channel (name without the `private-` prefix) and
 * bind the given broadcastAs event names. Returns the realtime state so the
 * caller can decide whether to keep polling.
 */
export function usePrivateChannel(
  channelName: string | null,
  events: string[],
  handler: (event: string, payload: unknown) => void
): RealtimeState {
  const realtime = useRealtimeState();
  const handlerRef = useRef(handler);
  handlerRef.current = handler;
  const eventsKey = events.join('|');

  useEffect(() => {
    const pusher = getClient();
    if (!pusher || !channelName) return;

    const fullName = `private-${channelName}`;
    let channel: Channel;
    try {
      channel = pusher.subscribe(fullName);
    } catch {
      return;
    }

    const names = eventsKey.split('|').filter(Boolean);
    const bound = names.map((name) => {
      // Laravel prefixes events with a dot when broadcastAs is used.
      const fn = (payload: unknown) => handlerRef.current(name, payload);
      channel.bind(name, fn);
      channel.bind(`.${name}`, fn);
      return [name, fn] as const;
    });

    return () => {
      bound.forEach(([name, fn]) => {
        channel.unbind(name, fn);
        channel.unbind(`.${name}`, fn);
      });
      pusher.unsubscribe(fullName);
    };
  }, [channelName, eventsKey]);

  return realtime;
}
