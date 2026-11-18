import Pusher from 'pusher-js';
import type { Channel } from 'pusher-js';
import { BROADCAST_AUTH_URL, REVERB } from './config';
import { getToken } from './tokenStorage';

/**
 * Laravel Reverb client over the pusher protocol (contract C3).
 * Disabled (returns null) when EXPO_PUBLIC_REVERB_APP_KEY is not set, in which
 * case screens rely on polling.
 */
let client: Pusher | null = null;
const listeners = new Set<(connected: boolean) => void>();
let connected = false;

function setConnected(v: boolean) {
  if (connected === v) return;
  connected = v;
  listeners.forEach((l) => l(v));
}

export const isRealtimeConnected = () => connected;

export function onRealtimeConnection(listener: (connected: boolean) => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

export async function getRealtime(): Promise<Pusher | null> {
  if (!REVERB.key) return null;
  if (client) return client;
  const token = await getToken();
  if (!token) return null;
  const tls = REVERB.scheme === 'https';
  client = new Pusher(REVERB.key, {
    cluster: 'mt1',
    wsHost: REVERB.host,
    wsPort: REVERB.port,
    wssPort: REVERB.port,
    forceTLS: tls,
    enabledTransports: ['ws', 'wss'],
    disableStats: true,
    channelAuthorization: {
      endpoint: BROADCAST_AUTH_URL,
      transport: 'ajax',
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
    },
  });
  client.connection.bind('state_change', (s: { current: string }) => setConnected(s.current === 'connected'));
  return client;
}

/** Subscribe to a private channel (name without the `private-` prefix). */
export async function subscribePrivate(
  name: string,
  events: Record<string, (payload: unknown) => void>,
): Promise<() => void> {
  const pusher = await getRealtime();
  if (!pusher) return () => undefined;
  const channel: Channel = pusher.subscribe(`private-${name}`);
  Object.entries(events).forEach(([event, handler]) => channel.bind(event, handler));
  return () => {
    Object.entries(events).forEach(([event, handler]) => channel.unbind(event, handler));
    pusher.unsubscribe(`private-${name}`);
  };
}

export function disconnectRealtime(): void {
  if (client) {
    client.disconnect();
    client = null;
  }
  setConnected(false);
}
