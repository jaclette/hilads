// This guest's KEY (security audit C1): the secret the API knows this browser by, issued by POST /guest/session.
// Sent only as the X-Guest-Key header (and as guestKey to the WebSocket server); 'hilads_guest_id' holds the guest's
// PUBLIC id, the one every payload shows and "is it mine" compares. A browser that only has an older id (32 hex, from
// before this version) exchanges it once (App.jsx join): the API moves its rows to the new identity.
const KEY = 'hilads_guest_key'
const API = (import.meta.env.VITE_API_URL ?? '') + '/api/'

export function loadGuestKey() {
  try {
    const k = localStorage.getItem(KEY)
    return k && /^gk1_[a-f0-9]{64}$/.test(k) ? k : null
  } catch {
    return null
  }
}

export function saveGuestKey(key) {
  try {
    if (key) localStorage.setItem(KEY, key)
    else localStorage.removeItem(KEY)
  } catch { /* private mode: the key lives for this page only */ }
}

/**
 * Every call to the API carries the key, whatever code makes it (api.js has ~200 fetch calls, components a few more):
 * window.fetch is wrapped once at start for URLs on the API's own origin, never for any other site.
 */
export function installGuestKeyFetch() {
  if (typeof window === 'undefined' || window.__hiladsGuestKeyFetch) return
  window.__hiladsGuestKeyFetch = true
  const original = window.fetch.bind(window)
  window.fetch = (input, init) => {
    const key = loadGuestKey()
    const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input?.url ?? ''
    const local = url.startsWith('/') && !url.startsWith('//')
    const api = API.startsWith('/') ? (local && url.startsWith(API)) : url.startsWith(API)
    if (!key || !api) return original(input, init)
    const headers = new Headers(init?.headers ?? (input instanceof Request ? input.headers : undefined))
    headers.set('X-Guest-Key', key)
    return original(input, { ...init, headers })
  }
}
