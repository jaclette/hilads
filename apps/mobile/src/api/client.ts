import * as Localization from 'expo-localization';
import { API_URL } from '@/constants';
import { appHeaders } from '@/lib/appVersion';
import { installId } from '@/lib/installId';
import { guestKeyHeaders } from '@/lib/guestKey';
import i18n from '@/i18n';

// ── Token store ───────────────────────────────────────────────────────────────
// React Native fetch doesn't handle cookies automatically.
// We intercept Set-Cookie on login and replay it on subsequent requests.
// For guest-only flows the token is not needed (guestId goes in the body).

let authToken: string | null = null;

export function setAuthToken(token: string | null): void {
  authToken = token;
}

export function getAuthToken(): string | null {
  return authToken;
}

// ── Core fetch wrapper ────────────────────────────────────────────────────────

interface FetchOptions extends RequestInit {
  params?: Record<string, string | number | undefined>;
  /** Read response headers (e.g. ETag) before the body is parsed. */
  onHeaders?: (headers: Headers) => void;
}

/** Set by features/review (kept as a hook so the client imports nothing of it). */
let reviewBlocker: ((r: 'error') => void) | null = null;
export function setReviewBlocker(fn: (r: 'error') => void) { reviewBlocker = fn; }

export class ApiError extends Error {
  constructor(public status: number, message: string, public body: any = null) {
    super(message);
    this.name = 'ApiError';
  }
}

/**
 * A failure that says nothing about the request itself: no network, a timeout, a 5xx
 * (502 / 503 while Render swaps instances on a deploy) or a 429. Never a reason to sign
 * anyone out or to give up for good: retry, keep showing what's cached.
 */
export function isTransient(err: unknown): boolean {
  if (!(err instanceof ApiError)) return true;           // fetch threw: offline, DNS, abort (timeout)
  return err.status >= 500 || err.status === 429;
}

/** The session is really gone: the server said so (401). The only reason to sign out. */
export function isAuthFailure(err: unknown): boolean {
  return err instanceof ApiError && err.status === 401;
}

// Reads retry a transient failure twice (0.6 s, then 1.8 s): a deploy's swap or a dropped
// connection rarely outlasts that. Writes never retry here (not idempotent).
const RETRY_DELAYS_MS = [600, 1800];

async function request<T = unknown>(path: string, options: FetchOptions = {}): Promise<T> {
  const method = (options.method ?? 'GET').toUpperCase();
  for (let attempt = 0; ; attempt++) {
    try {
      return await requestOnce<T>(path, options);
    } catch (err) {
      const delay = RETRY_DELAYS_MS[attempt];
      // A 15 s timeout isn't retried (3 × 15 s is too long to wait): callers fall back to their cache.
      const timedOut = err instanceof Error && err.name === 'AbortError';
      if (method !== 'GET' || delay === undefined || timedOut || !isTransient(err)) throw err;
      await new Promise(r => setTimeout(r, delay));
    }
  }
}

async function requestOnce<T = unknown>(
  path: string,
  options: FetchOptions = {},
): Promise<T> {
  const { params, headers: extraHeaders, onHeaders, ...rest } = options;

  // Build URL with optional query params
  let url = `${API_URL}${path}`;
  if (params) {
    const qs = Object.entries(params)
      .filter(([, v]) => v !== undefined)
      .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(String(v))}`)
      .join('&');
    if (qs) url += `?${qs}`;
  }

  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
    // X-Platform (arrivals' platform, /app/config's versions) and X-App-Version
    // (update prompts; a call without it is an old app and can be blocked).
    ...appHeaders(),
    // Themes v2 keys (hidden_gem, taste...): without it the API answers with the v1 keys.
    'X-Themes': '2',
    // The app's language (the phone's, or the one picked in Settings), 2026-12-24: the API answers in it everywhere and
    // saves it on the account, so pushes, the bell and emails come in it too.
    ...(i18n.language ? { 'X-App-Locale': i18n.language } : {}),
    // ...and the keys since (get_around): without it the API answers an older Wednesday key.
    'X-Themes-Rev': '4',
    // V4: this build asks the comparison question, so the API requires the answer on new proofs.
    'X-Compare': '1',
    // Scoring v2: this build shows the Perfect week / friends / crew sources and goals; 3: the day's top 10 (2026-12-09).
    'X-Scoring': '3',
    // Scoring v2: this install, for one credited invite per phone (lib/installId).
    ...(installId() ? { 'X-Install-Id': installId() as string } : {}),
    // Security audit C1: this guest's key (never in a body); the API derives the public id from it.
    ...guestKeyHeaders(),
    // Launch Season excluded countries (2026-12-09): the phone's region from its settings, one hint of where it lives.
    ...deviceRegionHeader(),
    // Launch Season: a dev build can only join a test season (never a real contest).
    ...(__DEV__ ? { 'X-App-Build': 'dev' } : {}),
    ...(extraHeaders as Record<string, string>),
  };

  // Send auth via BOTH Cookie and Authorization: Bearer headers.
  //
  // iOS NSURLSession owns its own NSHTTPCookieStorage and will silently
  // strip manually-set Cookie headers in some configurations (notably
  // POSTs that reuse connections after the login response set a cookie).
  // /auth/me happened to work because NSURLSession's cookie jar caught
  // the Set-Cookie from the login response, but that jar empties under
  // conditions we can't reliably control - leading to "Authentication
  // required" failures on later POSTs even though the JS-side token is
  // perfectly fine.
  //
  // The PHP backend's AuthService::currentUser() reads $_COOKIE first,
  // then falls back to Authorization: Bearer (AuthService.php:158-162).
  // Sending both headers makes auth work regardless of which one iOS
  // decides to forward.
  if (authToken) {
    headers['Cookie']         = `hilads_token=${authToken}`;
    headers['Authorization']  = `Bearer ${authToken}`;
  }

  if (__DEV__) {
    console.log('[api]', (rest.method ?? 'GET').padEnd(6), url);
  }

  // 15s timeout - prevents indefinite hangs when the server is unreachable.
  // The OS TCP timeout can be 75s+; this gives the caller a predictable failure.
  const controller = new AbortController();
  const timeoutId = setTimeout(() => controller.abort(), 15_000);

  let res: Response;
  try {
    res = await fetch(url, { headers, signal: controller.signal, ...rest });
  } catch (err) {
    const msg = err instanceof Error ? err.message : String(err);
    console.error('[api] fetch failed:', (rest.method ?? 'GET'), url, '→', msg);
    throw err;
  } finally {
    clearTimeout(timeoutId);
  }

  // Capture auth token from Set-Cookie header (login response)
  const setCookie = res.headers.get('set-cookie');
  if (setCookie) {
    const match = setCookie.match(/hilads_token=([^;]+)/);
    if (match) authToken = match[1];
  }

  onHeaders?.(res.headers);

  if (res.status === 204) return undefined as T;

  const body = await res.json().catch(() => ({}));

  if (!res.ok) {
    // A server error this session: no store review request (features/review, 2026-12-24).
    if (res.status >= 500) reviewBlocker?.('error');
    throw new ApiError(res.status, body?.error ?? `HTTP ${res.status}`, body);
  }

  return body as T;
}

// Convenience methods
export const api = {
  get: <T>(path: string, options?: FetchOptions) =>
    request<T>(path, { method: 'GET', ...options }),

  /** GET with If-None-Match; a 304 throws ApiError(304). Returns the new ETag. */
  getWithEtag: async <T>(path: string, etag: string | null, options?: FetchOptions) => {
    let next: string | null = null;
    const data = await request<T>(path, {
      method: 'GET', ...options,
      headers: etag ? { 'If-None-Match': etag } : undefined,
      onHeaders: h => { next = h.get('etag'); },
    });
    return { data, etag: next as string | null };
  },

  post: <T>(path: string, body?: unknown, options?: FetchOptions) =>
    request<T>(path, {
      method: 'POST',
      body: body !== undefined ? JSON.stringify(body) : undefined,
      ...options,
    }),

  put: <T>(path: string, body?: unknown, options?: FetchOptions) =>
    request<T>(path, {
      method: 'PUT',
      body: body !== undefined ? JSON.stringify(body) : undefined,
      ...options,
    }),

  delete: <T>(path: string, body?: unknown, options?: FetchOptions) =>
    request<T>(path, {
      method: 'DELETE',
      body: body !== undefined ? JSON.stringify(body) : undefined,
      ...options,
    }),

  patch: <T>(path: string, body?: unknown, options?: FetchOptions) =>
    request<T>(path, {
      method: 'PATCH',
      body: body !== undefined ? JSON.stringify(body) : undefined,
      ...options,
    }),
};

/** X-Device-Region: the phone's region (settings), when it has one. */
function deviceRegionHeader(): Record<string, string> {
  try {
    const r = Localization.getLocales()[0]?.regionCode;
    return r && /^[A-Za-z]{2}$/.test(r) ? { 'X-Device-Region': r.toUpperCase() } : {};
  } catch {
    return {};
  }
}
