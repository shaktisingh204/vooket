/**
 * Laravel Reverb (Pusher protocol) client for realtime order/ride updates.
 *
 * Everything is driven by EXPO_PUBLIC_REVERB_* env vars. When the key or host
 * is missing, or the user is signed out, `getReverb()` returns null and the
 * realtime hooks keep polling — the app works the same without a socket.
 *
 * Private channels (`private-order.{id}`, `private-ride.{id}`, ...) are
 * authorised against the API's `POST /broadcasting/auth` endpoint with the
 * Sanctum bearer token.
 */
import Pusher from 'pusher-js/react-native';
import type { Channel } from 'pusher-js/react-native';
import { API_BASE_URL } from './client';
import { getCachedToken } from './token';

const REVERB_KEY = process.env.EXPO_PUBLIC_REVERB_APP_KEY?.trim() ?? '';
const REVERB_HOST = process.env.EXPO_PUBLIC_REVERB_HOST?.trim() ?? '';
const REVERB_PORT = Number(process.env.EXPO_PUBLIC_REVERB_PORT ?? '') || undefined;
const REVERB_SCHEME = (process.env.EXPO_PUBLIC_REVERB_SCHEME?.trim() || 'https').toLowerCase();

export const REVERB_ENABLED = Boolean(REVERB_KEY && REVERB_HOST);

let client: Pusher | null = null;
let clientToken: string | null = null;
let connected = false;
const connectionListeners = new Set<(connected: boolean) => void>();
const refCounts = new Map<string, number>();

function setConnected(next: boolean) {
  if (connected === next) return;
  connected = next;
  connectionListeners.forEach((l) => l(next));
}

export function isReverbConnected(): boolean {
  return connected;
}

export function onReverbConnectionChange(listener: (connected: boolean) => void): () => void {
  connectionListeners.add(listener);
  return () => {
    connectionListeners.delete(listener);
  };
}

function createClient(token: string): Pusher {
  const useTLS = REVERB_SCHEME === 'https';
  const port = REVERB_PORT ?? (useTLS ? 443 : 80);
  const pusher = new Pusher(REVERB_KEY, {
    cluster: 'mt1', // required by the type; ignored when wsHost is set
    wsHost: REVERB_HOST,
    wsPort: port,
    wssPort: port,
    forceTLS: useTLS,
    enabledTransports: ['ws', 'wss'],
    disableStats: true,
    channelAuthorization: {
      customHandler: ({ socketId, channelName }, callback) => {
        const bearer = getCachedToken() ?? token;
        fetch(`${API_BASE_URL}/broadcasting/auth`, {
          method: 'POST',
          headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            Authorization: `Bearer ${bearer}`,
          },
          body: JSON.stringify({ socket_id: socketId, channel_name: channelName }),
        })
          .then(async (res) => {
            if (!res.ok) throw new Error(`Channel auth failed (${res.status})`);
            callback(null, await res.json());
          })
          .catch((err: unknown) => callback(err instanceof Error ? err : new Error(String(err)), null));
      },
    },
  });

  pusher.connection.bind('state_change', (states: { current: string }) => {
    setConnected(states.current === 'connected');
  });
  return pusher;
}

/**
 * Returns a connected-or-connecting client for the current session, or null
 * when realtime is not configured / the user is signed out. Rebuilds the
 * client when the auth token changes so a new session never inherits the
 * previous user's private subscriptions.
 */
export function getReverb(): Pusher | null {
  if (!REVERB_ENABLED) return null;
  const token = getCachedToken();
  if (!token || token === 'mock-token') {
    disconnectReverb();
    return null;
  }
  if (client && clientToken === token) return client;
  disconnectReverb();
  try {
    client = createClient(token);
    clientToken = token;
  } catch {
    client = null;
    clientToken = null;
  }
  return client;
}

export function disconnectReverb(): void {
  if (client) {
    try {
      client.disconnect();
    } catch {
      // ignore
    }
  }
  client = null;
  clientToken = null;
  refCounts.clear();
  setConnected(false);
}

/**
 * Subscribe to `event` names on a private channel (name without the
 * `private-` prefix, e.g. `order.12`). Returns an unsubscribe function; a
 * no-op when realtime is unavailable.
 */
export function subscribePrivate(
  channelName: string,
  events: string[],
  handler: (event: string, data: unknown) => void
): () => void {
  const pusher = getReverb();
  if (!pusher) return () => undefined;
  const fullName = `private-${channelName}`;
  let channel: Channel;
  try {
    channel = pusher.subscribe(fullName);
  } catch {
    return () => undefined;
  }
  const bound = events.map((event) => {
    // Laravel sends broadcastAs() names verbatim on the wire.
    const fn = (data: unknown) => handler(event, data);
    channel.bind(event, fn);
    return { event, fn };
  });
  refCounts.set(fullName, (refCounts.get(fullName) ?? 0) + 1);
  return () => {
    bound.forEach(({ event, fn }) => channel.unbind(event, fn));
    const remaining = (refCounts.get(fullName) ?? 1) - 1;
    if (remaining > 0) {
      refCounts.set(fullName, remaining);
      return;
    }
    refCounts.delete(fullName);
    try {
      pusher.unsubscribe(fullName);
    } catch {
      // ignore
    }
  };
}
