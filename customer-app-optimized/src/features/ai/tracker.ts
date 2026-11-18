/**
 * Fire-and-forget AI activity tracking (POST /ai/events).
 *
 * Events are queued, de-duplicated and flushed on a short debounce so browsing
 * never waits on (or fails because of) the network. Nothing is sent for guests,
 * and once the endpoint reports it is unavailable the queue is dropped for the
 * rest of the session.
 */
import { useEffect } from 'react';
import { getCachedToken } from '@/shared/services/token';
import { aiApi, isAiAvailable } from './api';

export type AiEventType = 'view' | 'search' | 'add_to_cart';
export type AiEntityType = 'product' | 'restaurant' | 'store' | 'search';

interface QueuedEvent {
  type: AiEventType;
  entity_type: AiEntityType;
  entity_id: number | null;
  meta?: Record<string, unknown>;
}

const FLUSH_DELAY_MS = 2500;
const MAX_BATCH = 10;
const DEDUPE_WINDOW_MS = 60_000;

let queue: QueuedEvent[] = [];
let timer: ReturnType<typeof setTimeout> | null = null;
const recent = new Map<string, number>();

async function flush(): Promise<void> {
  timer = null;
  const batch = queue;
  queue = [];
  if (!batch.length || !isAiAvailable('events') || !getCachedToken()) return;
  for (const event of batch) {
    if (!isAiAvailable('events')) return;
    try {
      await aiApi.event(event);
    } catch {
      // Tracking is best-effort; a failed event is simply dropped.
    }
  }
}

export function trackAiEvent(
  type: AiEventType,
  entityType: AiEntityType,
  entityId: number | null,
  meta?: Record<string, unknown>
): void {
  try {
    if (!isAiAvailable('events') || !getCachedToken()) return;
    // Views and searches are de-duplicated (re-renders / back navigation);
    // every add-to-cart counts.
    if (type !== 'add_to_cart') {
      const key = `${type}:${entityType}:${entityId ?? ''}:${type === 'search' ? String(meta?.query ?? '').toLowerCase() : ''}`;
      const now = Date.now();
      const last = recent.get(key);
      if (last && now - last < DEDUPE_WINDOW_MS) return;
      recent.set(key, now);
      if (recent.size > 200) recent.clear();
    }
    queue.push({ type, entity_type: entityType, entity_id: entityId, ...(meta ? { meta } : {}) });
    if (queue.length >= MAX_BATCH) {
      if (timer) clearTimeout(timer);
      void flush();
      return;
    }
    if (!timer) timer = setTimeout(() => void flush(), FLUSH_DELAY_MS);
  } catch {
    // Never let tracking break the caller.
  }
}

/** Record a detail-page view once the entity id is known. */
export function useTrackAiView(entityType: Exclude<AiEntityType, 'search'>, id: number | null | undefined, meta?: Record<string, unknown>) {
  const vertical = meta?.vertical;
  useEffect(() => {
    if (id && Number.isFinite(id) && id > 0) trackAiEvent('view', entityType, id, vertical ? { vertical } : undefined);
  }, [entityType, id, vertical]);
}
