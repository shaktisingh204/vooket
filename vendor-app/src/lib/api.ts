import { API_BASE_URL } from './config';
import { getToken, setToken } from './tokenStorage';
import type { ApiEnvelope, Paginated } from './types';

export class ApiError extends Error {
  status: number;
  errors?: Record<string, string[]>;
  constructor(message: string, status: number, errors?: Record<string, string[]>) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.errors = errors;
  }
}

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

interface RequestOptions {
  method?: Method;
  body?: unknown;
  headers?: Record<string, string>;
  /** Internal: set on the single retry after a token refresh. */
  _retried?: boolean;
  /** Skip the refresh-and-retry dance (used by auth endpoints themselves). */
  noRefresh?: boolean;
}

let unauthorizedHandler: (() => void) | null = null;

/** Registered by the auth store: called when the session cannot be recovered. */
export function onUnauthorized(handler: () => void): void {
  unauthorizedHandler = handler;
}

let refreshInFlight: Promise<string | null> | null = null;

/**
 * Rotate the bearer token via POST /auth/refresh (contract C9). Concurrent
 * 401s share one refresh call. Returns the new token or null.
 */
async function refreshToken(): Promise<string | null> {
  if (refreshInFlight) return refreshInFlight;
  refreshInFlight = (async () => {
    const current = await getToken();
    if (!current) return null;
    try {
      const res = await fetch(`${API_BASE_URL}/auth/refresh`, {
        method: 'POST',
        headers: { Accept: 'application/json', Authorization: `Bearer ${current}` },
      });
      if (!res.ok) return null;
      const json = (await res.json()) as ApiEnvelope<{ token?: string; access_token?: string }>;
      const next = json?.data?.token ?? json?.data?.access_token ?? null;
      if (next) await setToken(next);
      return next;
    } catch {
      return null;
    } finally {
      setTimeout(() => {
        refreshInFlight = null;
      }, 0);
    }
  })();
  return refreshInFlight;
}

async function send(path: string, init: RequestInit, options: RequestOptions): Promise<Response> {
  const token = await getToken();
  const headers: Record<string, string> = { Accept: 'application/json', ...(options.headers ?? {}) };
  if (token) headers.Authorization = `Bearer ${token}`;
  return fetch(`${API_BASE_URL}${path}`, { ...init, headers: { ...headers, ...(init.headers as Record<string, string>) } });
}

async function parse<T>(res: Response): Promise<ApiEnvelope<T> | null> {
  try {
    return (await res.json()) as ApiEnvelope<T>;
  } catch {
    return null;
  }
}

async function request<T>(path: string, init: RequestInit, options: RequestOptions): Promise<ApiEnvelope<T>> {
  let res: Response;
  try {
    res = await send(path, init, options);
  } catch {
    throw new ApiError('Network error. Check your connection and try again.', 0);
  }

  if (res.status === 401 && !options.noRefresh && !options._retried) {
    const next = await refreshToken();
    if (next) return request<T>(path, init, { ...options, _retried: true });
    await setToken(null);
    unauthorizedHandler?.();
    throw new ApiError('Session expired. Please log in again.', 401);
  }

  const payload = await parse<T>(res);
  if (!res.ok) {
    if (res.status === 401 && options._retried) {
      await setToken(null);
      unauthorizedHandler?.();
    }
    const firstFieldError = payload?.errors ? Object.values(payload.errors)[0]?.[0] : undefined;
    throw new ApiError(
      firstFieldError || payload?.message || (res.status === 404 ? 'Not available yet.' : 'Something went wrong.'),
      res.status,
      payload?.errors,
    );
  }
  return payload ?? ({ success: true, message: '', data: {} as T } as ApiEnvelope<T>);
}

export async function apiPayload<T>(path: string, options: RequestOptions = {}): Promise<ApiEnvelope<T>> {
  const { method = 'GET', body } = options;
  const init: RequestInit = { method };
  if (body !== undefined) {
    init.body = JSON.stringify(body);
    init.headers = { 'Content-Type': 'application/json' };
  }
  return request<T>(path, init, options);
}

export async function api<T>(path: string, options: RequestOptions = {}): Promise<T> {
  return (await apiPayload<T>(path, options)).data as T;
}

/** Multipart upload (FormData). React Native sets the boundary itself. */
export async function upload<T>(path: string, form: FormData): Promise<T> {
  const payload = await request<T>(path, { method: 'POST', body: form }, {});
  return (payload.data ?? {}) as T;
}

export const http = {
  get: <T>(path: string) => api<T>(path),
  post: <T>(path: string, body?: unknown, headers?: Record<string, string>) => api<T>(path, { method: 'POST', body, headers }),
  put: <T>(path: string, body?: unknown) => api<T>(path, { method: 'PUT', body }),
  patch: <T>(path: string, body?: unknown) => api<T>(path, { method: 'PATCH', body }),
  delete: <T>(path: string, body?: unknown) => api<T>(path, { method: 'DELETE', body }),
};

type PaginatorShape<T> = { data: T[]; current_page: number; last_page: number; per_page: number; total: number };

const isPaginator = <T,>(v: unknown): v is PaginatorShape<T> =>
  typeof v === 'object' && v !== null && Array.isArray((v as { data?: unknown }).data);

/** Normalise both Laravel paginator payloads and `meta.pagination` envelopes. */
export async function list<T>(path: string, params: Record<string, string | number | null | undefined> = {}): Promise<Paginated<T>> {
  const qs = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v !== null && v !== undefined && v !== '') qs.set(k, String(v));
  });
  const q = qs.toString();
  const payload = await apiPayload<unknown>(`${path}${q ? `${path.includes('?') ? '&' : '?'}${q}` : ''}`);
  const raw = payload.data;
  const pag = isPaginator<T>(raw) ? raw : null;
  const items: T[] = pag ? pag.data : Array.isArray(raw) ? (raw as T[]) : [];
  const meta = ((payload.meta as { pagination?: Partial<PaginatorShape<T>> } | undefined)?.pagination ?? {}) as Partial<
    PaginatorShape<T>
  >;
  return {
    data: items,
    current_page: meta.current_page ?? pag?.current_page ?? 1,
    last_page: meta.last_page ?? pag?.last_page ?? 1,
    per_page: meta.per_page ?? pag?.per_page ?? items.length,
    total: meta.total ?? pag?.total ?? items.length,
  };
}

export const errorMessage = (e: unknown): string =>
  e instanceof Error ? e.message : typeof e === 'string' ? e : 'Something went wrong.';
