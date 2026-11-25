import { vi } from 'vitest';

export interface ApiCall {
  method: string;
  path: string;
  body: unknown;
  query: Record<string, string>;
}

type Handler = unknown | ((call: ApiCall) => unknown);

interface RawResponse {
  __raw: true;
  status: number;
  body: unknown;
}

/** Answer a route with a non-2xx status (e.g. a validation error). */
export function respond(status: number, body: unknown): RawResponse {
  return { __raw: true, status, body };
}

const isRaw = (v: unknown): v is RawResponse => typeof v === 'object' && v !== null && (v as RawResponse).__raw === true;

/**
 * Mocked backend for the UI smoke tests.
 *
 * Replaces `fetch`. Route keys are `"METHOD /path"` relative to `/api/v1`
 * (query string ignored); values are the `data` payload to wrap in the API
 * envelope, a function of the call, or `respond(status, body)`. Unmatched
 * requests answer 404 so a missing mock is visible; every call is recorded.
 */
export function mockApi(routes: Record<string, Handler> = {}) {
  const calls: ApiCall[] = [];
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init: RequestInit = {}) => {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
    const method = (init.method ?? 'GET').toUpperCase();
    const parsed = new URL(url, 'http://api.test');
    const path = parsed.pathname.replace(/^.*\/api\/v1/, '');
    let body: unknown;
    try {
      body = typeof init.body === 'string' ? JSON.parse(init.body) : init.body;
    } catch {
      body = init.body;
    }
    const call: ApiCall = { method, path, body, query: Object.fromEntries(parsed.searchParams) };
    calls.push(call);

    const key = `${method} ${path}`;
    if (!Object.prototype.hasOwnProperty.call(routes, key)) {
      return json(404, { success: false, message: `No mock for ${key}` });
    }
    const handler = routes[key];
    // A handler may return a promise, to hold a response back in a test.
    const result = await (typeof handler === 'function' ? (handler as (c: ApiCall) => unknown)(call) : handler);
    if (isRaw(result)) return json(result.status, result.body);
    return json(200, { success: true, message: 'OK', data: result });
  });
  vi.stubGlobal('fetch', fetchMock);
  return { calls, fetch: fetchMock };
}

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}
