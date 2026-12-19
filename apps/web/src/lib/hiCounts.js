import { useEffect, useSyncExternalStore } from 'react'
import { fetchHiCounts, markPeopleSeen } from '../api'

/**
 * The header Hi icon's state, one shared store, like the app's (backend Hi::counts is the one source
 * of truth): count = private chats + joined plans with unread messages + the city / World chat when
 * someone mentioned me or replied; dot = new messages in the city or World chat. Muted chats never
 * count. Refreshed when the page shows, every 30 s while it's visible, soon after a live message,
 * and right after something is read (bumpHi).
 */
export const EMPTY_HI = { count: 0, dot: false }

let state = EMPTY_HI
let who = { guestId: null, cityId: null }
const listeners = new Set()
const set = (c) => { state = c; listeners.forEach(l => l()) }

let inflight = null
let again = false
export function refreshHi() {
  if (inflight) { again = true; return inflight }
  if (!who.guestId && !who.member) return Promise.resolve(state)
  inflight = fetchHiCounts(who.member ? null : who.guestId, who.cityId)
    .then(c => { set({ ...EMPTY_HI, ...c }); return state })
    .catch(() => state)
    .finally(() => { inflight = null; if (again) { again = false; refreshHi() } })
  return inflight
}

let soon = null
/** Refresh shortly (a burst of messages → one request). */
export function bumpHi(ms = 1200) {
  if (soon) clearTimeout(soon)
  soon = setTimeout(() => { soon = null; refreshHi() }, ms)
}

/**
 * New people (2026-12-20, as the app): unseen newcomers per scope (Hi::counts newPeople, null for a guest). A scope's
 * Just landed row came on screen: its indicators go at once, the server keeps it for the account, then a refresh.
 */
export const newPeopleIn = (c, scope) => (scope === 'city' ? c.newPeople?.city : c.newPeople?.world) ?? 0
export const hasNewPeople = (c) => newPeopleIn(c, 'city') > 0 || newPeopleIn(c, 'world') > 0
export const peopleCount = (n) => (n > 9 ? '9+' : String(n))
export function seePeople(scope, cityId) {
  if (state.newPeople) set({ ...state, newPeople: { ...state.newPeople, [scope]: scope === 'city' && state.newPeople.city === null ? null : 0 } })
  markPeopleSeen(scope, cityId).then(() => refreshHi()).catch(() => {})
}

export function useHiCounts() {
  return useSyncExternalStore(l => { listeners.add(l); return () => listeners.delete(l) }, () => state)
}

/** Mounted once in App, for members and guests. */
export function useHiCountsSync({ member, guestId, cityId, enabled }) {
  useEffect(() => {
    who = { member: !!member, guestId: guestId ?? null, cityId: cityId ?? null }
    if (!enabled) { set(EMPTY_HI); return undefined }
    const first = setTimeout(refreshHi, 1500)   // after join + messages (the critical path)
    const timer = setInterval(() => { if (document.visibilityState === 'visible') refreshHi() }, 30_000)
    const onVis = () => { if (document.visibilityState === 'visible') refreshHi() }
    document.addEventListener('visibilitychange', onVis)
    return () => { clearTimeout(first); clearInterval(timer); document.removeEventListener('visibilitychange', onVis) }
  }, [member, guestId, cityId, enabled])
}
