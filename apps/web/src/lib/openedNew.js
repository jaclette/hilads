/**
 * The new players I opened from the Hi bubbles row (2026-12-07, the owner's choice: in this browser only). An opened new
 * player loses the NEW badge and moves after the unseen ones; the ones I welcomed come from the server. Kept 30 days, 200 at most.
 */
const KEY = 'hilads_hi_new_opened_v1'
const KEEP_MS = 30 * 86400000

export function openedNew() {
  try { return JSON.parse(localStorage.getItem(KEY) || '{}') || {} } catch { return {} }
}

export function markNewOpened(id) {
  const now = Date.now()
  const kept = Object.entries({ ...openedNew(), [id]: now }).filter(([, at]) => now - at < KEEP_MS).sort((a, b) => b[1] - a[1]).slice(0, 200)
  try { localStorage.setItem(KEY, JSON.stringify(Object.fromEntries(kept))) } catch { /* storage off */ }
}
