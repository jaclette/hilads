import { useSyncExternalStore } from 'react'
import { fetchHiHub } from '../api'

/**
 * The Hi hub kept (2026-12-21, as the app's src/features/hi/hubStore.ts): per account (or guest) and city, in
 * memory and in this browser, so Hi shows the last loaded content at once and refreshes in the background.
 * Today preloads it shortly after opening.
 */
const mem = new Map()          // key → { data, at }
const inflight = new Map()     // key → Promise
const listeners = new Set()
const LS = (k) => `hilads_hi_hub_${k}`
const keyOf = (owner, cityId) => `${owner}|${cityId ?? ''}`

function read(key) {
  if (!mem.has(key)) {
    try { const raw = localStorage.getItem(LS(key)); if (raw) mem.set(key, JSON.parse(raw)) } catch { /* private mode or a broken value */ }
  }
  return mem.get(key) ?? null
}

export function loadHub({ owner, guestId, cityId }) {
  const key = keyOf(owner, cityId)
  if (inflight.has(key)) return inflight.get(key)
  const p = fetchHiHub(guestId ?? null, cityId).then(data => {
    const v = { data, at: Date.now() }
    mem.set(key, v)
    try { localStorage.setItem(LS(key), JSON.stringify(v)) } catch { /* full or private mode: memory only */ }
    listeners.forEach(l => l())
    return data
  }).finally(() => inflight.delete(key))
  inflight.set(key, p)
  return p
}

/** Today's preload: skipped when what is kept is under 20 s old. */
export function prefetchHub(w) {
  const v = read(keyOf(w.owner, w.cityId))
  if (v && Date.now() - v.at < 20_000) return
  loadHub(w).catch(() => {})
}

export function useKeptHub({ owner, cityId }) {
  const key = keyOf(owner, cityId)
  return useSyncExternalStore(l => { listeners.add(l); return () => listeners.delete(l) }, () => read(key)?.data ?? null)
}
