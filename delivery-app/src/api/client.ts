/**
 * API client — port of partner-web/src/lib/api.ts for React Native.
 * Bearer token from secure storage; on a 401 it tries POST /auth/refresh once
 * (contract C9) and retries the request, otherwise it signs the user out.
 */
import { API_BASE_URL } from '@/config';
import { getCachedToken, loadToken, persistToken } from './token';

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

interface Envelope<T> {
  success?: boolean;
  message?: string;
  data: T;
  errors?: Record<string, string[]>;
  meta?: Record<string, unknown>;
}

export interface RequestOptions {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
  body?: unknown;
  headers?: Record<string, string>;
  /** Internal: set on the retried request so refresh happens at most once. */
  _retried?: boolean;
  /** Skip the refresh-on-401 behaviour (used by auth endpoints). */
  noRefresh?: boolean;
}

type Listener = () => void;
const unauthorizedListeners = new Set<Listener>();

export function onUnauthorized(listener: Listener): () => void {
  unauthorizedListeners.add(listener);
  return () => {
    unauthorizedListeners.delete(listener);
  };
}

function isFormData(body: unknown): body is FormData {
  return typeof FormData !== 'undefined' && body instanceof FormData;
}

let refreshInFlight: Promise<boolean> | null = null;

/** POST /auth/refresh — rotates the token. Resolves true when a new token was stored. */
export function refreshToken(): Promise<boolean> {
  if (refreshInFlight) return refreshInFlight;
  refreshInFlight = (async () => {
    const token = getCachedToken() ?? (await loadToken());
    if (!token) return false;
    try {
      const res = await fetch(`${API_BASE_URL}/auth/refresh`, {
        method: 'POST',
        headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
      });
      if (!res.ok) return false;
      const json = (await res.json()) as Envelope<{ token?: string; access_token?: string }>;
      const next = json?.data?.token ?? json?.data?.access_token;
      if (!next) return false;
      await persistToken(next);
      return true;
    } catch {
      return false;
    }
  })().finally(() => {
    refreshInFlight = null;
  });
  return refreshInFlight;
}

export async function request<T>(path: string, options: RequestOptions = {}): Promise<Envelope<T> | null> {
  const { method = 'GET', body, headers } = options;
  const token = getCachedToken() ?? (await loadToken());
  const multipart = isFormData(body);

  const finalHeaders: Record<string, string> = { Accept: 'application/json', ...headers };
  if (token) finalHeaders.Authorization = `Bearer ${token}`;
  if (body !== undefined && !multipart) finalHeaders['Content-Type'] = 'application/json';

  let response: Response;
  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      method,
      headers: finalHeaders,
      body: body === undefined ? undefined : multipart ? (body as FormData) : JSON.stringify(body),
    });
  } catch {
    throw new ApiError('Network error. Check your connection and try again.', 0);
  }

  let payload: Envelope<T> | null = null;
  try {
    payload = (await response.json()) as Envelope<T>;
  } catch {
    payload = null;
  }

  if (!response.ok) {
    if (response.status === 401 && token && !options._retried && !options.noRefresh) {
      const refreshed = await refreshToken();
      if (refreshed) return request<T>(path, { ...options, _retried: true });
      await persistToken(null);
      unauthorizedListeners.forEach((l) => l());
    }
    const message =
      payload?.message || (response.status === 401 ? 'Session expired. Please log in again.' : 'Something went wrong.');
    throw new ApiError(message, response.status, payload?.errors);
  }

  return payload;
}

export async function api<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const payload = await request<T>(path, options);
  return (payload?.data ?? null) as T;
}

/** Pagination block the backend sends under `meta.pagination` for list endpoints. */
export interface MetaPagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

/**
 * For endpoints that return `data: [rows]` with pagination under
 * `meta.pagination` (instead of a Laravel paginator object inside `data`).
 */
export async function apiList<T>(
  path: string,
  options: RequestOptions = {},
): Promise<{ rows: T[]; pagination: MetaPagination | null }> {
  const payload = await request<T[]>(path, options);
  const rows = Array.isArray(payload?.data) ? payload.data : [];
  const pagination = (payload?.meta?.pagination ?? null) as MetaPagination | null;
  return { rows, pagination };
}

export function queryString(params: Record<string, string | number | null | undefined> = {}): string {
  const parts: string[] = [];
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== null && value !== '') {
      parts.push(`${encodeURIComponent(key)}=${encodeURIComponent(String(value))}`);
    }
  }
  return parts.length ? `?${parts.join('&')}` : '';
}

/** A local file picked on device, appended to FormData the React Native way. */
export interface LocalFile {
  uri: string;
  name: string;
  type: string;
}

export function appendFile(form: FormData, key: string, file: LocalFile): void {
  // React Native's FormData accepts {uri,name,type} objects for file parts.
  form.append(key, file as unknown as Blob);
}

export function errorMessage(err: unknown, fallback = 'Something went wrong.'): string {
  if (err instanceof ApiError) {
    const first = err.errors ? Object.values(err.errors)[0]?.[0] : undefined;
    return first ?? err.message ?? fallback;
  }
  if (err instanceof Error) return err.message || fallback;
  return fallback;
}
