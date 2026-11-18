import Pusher from 'pusher-js';
import type { Channel } from 'pusher-js';
import { BROADCAST_AUTH_URL, REVERB } from './config';
import { getCachedToken, getToken } from './tokenStorage';

/**
 * Laravel Reverb client over the pusher protocol (contract C3).
 * Disabled (returns null) when EXPO_PUBLIC_REVERB_APP_KEY is not set, in which
 * case screens rely on polling.
 */
let client: Pusher | null = null;
const listeners = new Set<(connected: boolean) => void>();
let connected = false;
let socketConnected = false;
/** Private channels whose authorization failed (e.g. stale token): treat realtime as down so polling resumes. */
const failedChannels = new Set<string>();
const SUBSCRIBE_RETRY_MS = 30_000;

function setConnected(v: boolean) {
  if (connected === v) return;
  connected = v;
  listeners.forEach((l) => l(v));
}

function recompute() {
  setConnected(socketConnected && failedChannels.size === 0);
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
      // Read the token on every auth request: /auth/refresh rotates it and
      // deletes the old one, so a token captured here would break every
      // re-subscription after a reconnect.
      headersProvider: () => ({ Authorization: `Bearer ${getCachedToken() ?? token}`, Accept: 'application/json' }),
    },
  });
  client.connection.bind('state_change', (s: { current: string }) => {
    socketConnected = s.current === 'connected';
    recompute();
  });
  return client;
}

/** Subscribe to a private channel (name without the `private-` prefix). */
export async function subscribePrivate(
  name: string,
  events: Record<string, (payload: unknown) => void>,
): Promise<() => void> {
  const pusher = await getRealtime();
  if (!pusher) return () => undefined;
  const channelName = `private-${name}`;
  const channel: Channel = pusher.subscribe(channelName);
  let active = true;
  let retry: ReturnType<typeof setTimeout> | null = null;
  const onSucceeded = () => {
    failedChannels.delete(channelName);
    recompute();
  };
  const onError = () => {
    failedChannels.add(channelName);
    recompute();
    // Retry the authorization later (with the then-current token).
    if (retry) clearTimeout(retry);
    retry = setTimeout(() => {
      retry = null;
      if (active && !channel.subscribed && socketConnected) channel.subscribe();
    }, SUBSCRIBE_RETRY_MS);
  };
  channel.bind('pusher:subscription_succeeded', onSucceeded);
  channel.bind('pusher:subscription_error', onError);
  Object.entries(events).forEach(([event, handler]) => channel.bind(event, handler));
  return () => {
    active = false;
    if (retry) clearTimeout(retry);
    channel.unbind('pusher:subscription_succeeded', onSucceeded);
    channel.unbind('pusher:subscription_error', onError);
    Object.entries(events).forEach(([event, handler]) => channel.unbind(event, handler));
    pusher.unsubscribe(channelName);
    failedChannels.delete(channelName);
    recompute();
  };
}

export function disconnectRealtime(): void {
  if (client) {
    client.disconnect();
    client = null;
  }
  socketConnected = false;
  failedChannels.clear();
  setConnected(false);
}
