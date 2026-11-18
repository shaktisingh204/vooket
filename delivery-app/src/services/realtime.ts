/**
 * Minimal Laravel Reverb client (Pusher protocol v7) over React Native's
 * built-in WebSocket — contract C3. Private channels are authorised through
 * POST /api/v1/broadcasting/auth with the Sanctum bearer token.
 *
 * It is deliberately small: subscribe to private channels, receive events,
 * answer pings, reconnect with backoff. Callers keep their polling fallback
 * and consult `isConnected()` to decide the poll cadence.
 */
import { API_BASE_URL, REVERB } from '@/config';
import { getCachedToken, loadToken } from '@/api/token';

type Handler = (data: unknown) => void;

interface Subscription {
  channel: string; // e.g. "private-partner.12"
  handlers: Map<string, Set<Handler>>;
}

let socket: WebSocket | null = null;
let socketId: string | null = null;
let connected = false;
let reconnectAttempts = 0;
let reconnectTimer: ReturnType<typeof setTimeout> | null = null;
let manuallyClosed = false;
const subs = new Map<string, Subscription>();
const statusListeners = new Set<(connected: boolean) => void>();

export function isRealtimeEnabled(): boolean {
  return REVERB.key.length > 0;
}

export function isConnected(): boolean {
  return connected;
}

export function onConnectionChange(listener: (connected: boolean) => void): () => void {
  statusListeners.add(listener);
  return () => {
    statusListeners.delete(listener);
  };
}

function setConnected(value: boolean): void {
  if (connected === value) return;
  connected = value;
  statusListeners.forEach((l) => l(value));
}

function url(): string {
  const scheme = REVERB.scheme === 'https' ? 'wss' : 'ws';
  return `${scheme}://${REVERB.host}:${REVERB.port}/app/${REVERB.key}?protocol=7&client=js&version=8.4.0&flash=false`;
}

async function authorize(channel: string): Promise<string | null> {
  if (!socketId) return null;
  const token = getCachedToken() ?? (await loadToken());
  if (!token) return null;
  try {
    const res = await fetch(`${API_BASE_URL}/broadcasting/auth`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
      body: JSON.stringify({ socket_id: socketId, channel_name: channel }),
    });
    if (!res.ok) return null;
    const json = (await res.json()) as { auth?: string; data?: { auth?: string } };
    return json.auth ?? json.data?.auth ?? null;
  } catch {
    return null;
  }
}

function send(event: string, data: unknown): void {
  if (socket && socket.readyState === WebSocket.OPEN) socket.send(JSON.stringify({ event, data }));
}

async function subscribeOnSocket(channel: string): Promise<void> {
  const auth = await authorize(channel);
  if (auth) send('pusher:subscribe', { channel, auth });
}

function connect(): void {
  if (!isRealtimeEnabled() || socket) return;
  manuallyClosed = false;
  try {
    socket = new WebSocket(url());
  } catch {
    socket = null;
    scheduleReconnect();
    return;
  }
  socket.onmessage = (msg) => {
    let parsed: { event?: string; channel?: string; data?: unknown };
    try {
      parsed = JSON.parse(String(msg.data));
    } catch {
      return;
    }
    const data = typeof parsed.data === 'string' ? safeJson(parsed.data) : parsed.data;
    switch (parsed.event) {
      case 'pusher:connection_established':
        socketId = (data as { socket_id?: string })?.socket_id ?? null;
        reconnectAttempts = 0;
        setConnected(true);
        subs.forEach((s) => void subscribeOnSocket(s.channel));
        return;
      case 'pusher:ping':
        send('pusher:pong', {});
        return;
      case 'pusher:error':
      case 'pusher_internal:subscription_succeeded':
        return;
      default: {
        if (!parsed.channel || !parsed.event) return;
        const sub = subs.get(parsed.channel);
        sub?.handlers.get(parsed.event)?.forEach((h) => h(data));
      }
    }
  };
  socket.onclose = () => {
    socket = null;
    socketId = null;
    setConnected(false);
    if (!manuallyClosed) scheduleReconnect();
  };
  socket.onerror = () => {
    // onclose follows and handles reconnection
  };
}

function safeJson(s: string): unknown {
  try {
    return JSON.parse(s);
  } catch {
    return s;
  }
}

function scheduleReconnect(): void {
  if (reconnectTimer || subs.size === 0) return;
  const delay = Math.min(30_000, 1000 * 2 ** reconnectAttempts++);
  reconnectTimer = setTimeout(() => {
    reconnectTimer = null;
    connect();
  }, delay);
}

/**
 * Listen to `event` on private channel `name` (without the "private-" prefix,
 * e.g. "partner.12"). Returns an unsubscribe function.
 */
export function listenPrivate(name: string, event: string, handler: Handler): () => void {
  if (!isRealtimeEnabled()) return () => undefined;
  const channel = `private-${name}`;
  let sub = subs.get(channel);
  const isNew = !sub;
  if (!sub) {
    sub = { channel, handlers: new Map() };
    subs.set(channel, sub);
  }
  if (!sub.handlers.has(event)) sub.handlers.set(event, new Set());
  sub.handlers.get(event)!.add(handler);

  if (!socket) connect();
  else if (isNew && connected) void subscribeOnSocket(channel);

  return () => {
    const current = subs.get(channel);
    if (!current) return;
    current.handlers.get(event)?.delete(handler);
    if (current.handlers.get(event)?.size === 0) current.handlers.delete(event);
    if (current.handlers.size === 0) {
      subs.delete(channel);
      send('pusher:unsubscribe', { channel });
    }
    if (subs.size === 0) disconnect();
  };
}

export function disconnect(): void {
  manuallyClosed = true;
  if (reconnectTimer) clearTimeout(reconnectTimer);
  reconnectTimer = null;
  subs.clear();
  socket?.close();
  socket = null;
  socketId = null;
  setConnected(false);
}
