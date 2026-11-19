export interface ApiCall {
  method: string;
  path: string;
  body: any;
  query: Record<string, string>;
}

export interface RawResponse {
  __raw: true;
  status: number;
  body: unknown;
}

type RouteCall = { method: string; path: string; body: ApiCall['body']; query: URLSearchParams };
/** A static `data` payload, a `respond()` result, or a function of the request. */
type Handler = ((call: RouteCall) => unknown) | object | string | number | boolean | null;

export function mockApi(routes?: Record<string, Handler>): { calls: ApiCall[]; fetch: jest.Mock };

/** Answer a route with a non-2xx status (e.g. a validation error). */
export function respond(status: number, body: unknown): RawResponse;
