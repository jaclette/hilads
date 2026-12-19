import { useEffect, useSyncExternalStore } from 'react';
import { AppState } from 'react-native';
import { fetchHiCounts, markPeopleSeen, type HiCounts } from '@/api/hi';
import { socket } from '@/lib/socket';

/**
 * The header Hi icon's state, one shared store (backend Hi::counts is the one source of truth):
 *   count = private chats + joined plans with unread messages + the city / World chat when someone
 *           mentioned me or replied to me;
 *   dot   = new messages in the city or World chat since my last visit.
 * Muted chats never count. Refreshed on launch, when the app comes back, every minute while it's
 * open, soon after a message arrives over the socket, and right after I read something (refreshHi).
 */

export const EMPTY_HI: HiCounts = { count: 0, dot: false };

let state: HiCounts = EMPTY_HI;
let who: { guestId: string | null; cityId: string | null } = { guestId: null, cityId: null };
const listeners = new Set<() => void>();
const set = (c: HiCounts) => { state = c; listeners.forEach(l => l()); };

let inflight: Promise<HiCounts> | null = null;
let again = false;
/** Ask the server now (one request at a time; a call during a request asks once more after it). */
export function refreshHi(): Promise<HiCounts> {
  if (inflight) { again = true; return inflight; }
  inflight = fetchHiCounts(who.guestId, who.cityId)
    .then(c => { set({ ...EMPTY_HI, ...c }); return state; })
    .catch(() => state)
    .finally(() => { inflight = null; if (again) { again = false; void refreshHi(); } });
  return inflight;
}

let soon: ReturnType<typeof setTimeout> | null = null;
/** Refresh shortly (a burst of messages → one request). */
export function refreshHiSoon(ms = 1200): void {
  if (soon) clearTimeout(soon);
  soon = setTimeout(() => { soon = null; void refreshHi(); }, ms);
}

/**
 * New people (2026-12-20): unseen newcomers in a scope. A scope's Just landed row came on screen: its indicators go
 * at once (here), the server keeps it for the account (every device), then the counts are asked again.
 */
export function newPeopleIn(c: HiCounts, scope: 'city' | 'world'): number {
  return (scope === 'city' ? c.newPeople?.city : c.newPeople?.world) ?? 0;
}
export function hasNewPeople(c: HiCounts): boolean {
  return newPeopleIn(c, 'city') > 0 || newPeopleIn(c, 'world') > 0;
}
export function seePeople(scope: 'city' | 'world', cityId?: string | number | null): void {
  if (state.newPeople) set({ ...state, newPeople: { ...state.newPeople, [scope]: scope === 'city' ? (state.newPeople.city === null ? null : 0) : 0 } });
  markPeopleSeen(scope, cityId).then(() => refreshHi()).catch(() => {});
}
/** "9+" past 9. */
export const peopleCount = (n: number) => (n > 9 ? '9+' : String(n));

export function useHiCounts(): HiCounts {
  return useSyncExternalStore(l => { listeners.add(l); return () => { listeners.delete(l); }; }, () => state);
}

const POLL_MS = 60_000;

/** Mounted once at the root, for members and guests alike. */
export function useHiCountsSync(guestId: string | null, cityId: string | null, enabled: boolean): void {
  useEffect(() => {
    who = { guestId, cityId };
    if (!enabled) { set(EMPTY_HI); return; }
    void refreshHi();
    let timer: ReturnType<typeof setInterval> | null = setInterval(refreshHi, POLL_MS);
    const sub = AppState.addEventListener('change', s => {
      if (s === 'active') {
        void refreshHi();
        timer ??= setInterval(refreshHi, POLL_MS);
      } else if (timer) {
        clearInterval(timer);
        timer = null;
      }
    });
    const onMsg = () => refreshHiSoon();
    const offs = ['newConversationMessage', 'newEventMessage', 'newMessage', 'connected'].map(e => socket.on(e, onMsg));
    return () => { sub.remove(); if (timer) clearInterval(timer); offs.forEach(off => off()); };
  }, [guestId, cityId, enabled]);
}
