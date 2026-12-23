import { useEffect, useSyncExternalStore } from 'react';
import { AppState } from 'react-native';
import { fetchFriendsToday, nudgeFriend, type FriendsToday } from '@/api/friendsToday';
import { sendFriendRequest } from '@/api/friendRequests';
import { track } from '@/services/analytics';
import { refreshFriends } from './store';

/**
 * Friends today and streaks (2026-12-23): one store for the Today bar, the side-by-side screen and the
 * profile's Nudge. null = not loaded (or the server doesn't know the endpoint yet: everything hides).
 */
type State = { data: FriendsToday | null; failed: boolean; at: number; sent: Record<string, true> };
let state: State = { data: null, failed: false, at: 0, sent: {} };
const listeners = new Set<() => void>();
const emit = () => listeners.forEach(l => l());
const set = (next: Partial<State>) => { state = { ...state, ...next }; emit(); };
let inflight: Promise<void> | null = null;

export function refreshFriendsToday(): Promise<void> {
  if (inflight) return inflight;
  inflight = fetchFriendsToday()
    .then(data => set({ data, failed: false, at: Date.now() }))
    .catch(() => set({ failed: true, at: Date.now() }))
    .finally(() => { inflight = null; });
  return inflight;
}

export function useFriendsToday(enabled: boolean): State {
  const s = useSyncExternalStore(l => { listeners.add(l); return () => listeners.delete(l); }, () => state);
  useEffect(() => {
    if (!enabled) return;
    if (Date.now() - state.at > 30_000) refreshFriendsToday();
    const sub = AppState.addEventListener('change', st => { if (st === 'active' && Date.now() - state.at > 30_000) refreshFriendsToday(); });
    return () => sub.remove();
  }, [enabled]);
  return s;
}

/** Signed out: forget the last account's friends. */
export function clearFriendsToday() { set({ data: null, failed: false, at: 0, sent: {} }); }

/** "Nudge": optimistic (the bubble and the row switch to "Nudged" at once). Resolves false if it didn't go out. */
export async function nudge(friendId: string, where: string): Promise<boolean> {
  const before = state.data;
  const f = before?.friends.find(x => x.user.id === friendId);
  if (!before || !f || !f.canNudge) return false;
  set({ data: { ...before, friends: before.friends.map(x => x.user.id === friendId ? { ...x, canNudge: false, nudged: true } : x) } });
  try {
    await nudgeFriend(friendId);
    track('friend_nudge_sent', { where, streak: f.streak });
    return true;
  } catch {
    // Already nudged today (another device) stays "Nudged"; anything else goes back.
    refreshFriendsToday();
    return false;
  }
}

/** A suggestion's "Add" (reads "Sent" after, kept for the session). */
export async function addSuggestion(userId: string, where: string, reason: string): Promise<boolean> {
  set({ sent: { ...state.sent, [userId]: true } });
  track('friend_suggestion_add_tapped', { where, reason });
  try {
    await sendFriendRequest(userId, where === 'passport_stamp' ? 'stamp_suggestion' : 'friends_suggestion');
    refreshFriends();
    return true;
  } catch {
    const { [userId]: _, ...rest } = state.sent;
    set({ sent: rest });
    return false;
  }
}

export function useSuggestionSent(): Record<string, true> {
  return useSyncExternalStore(l => { listeners.add(l); return () => listeners.delete(l); }, () => state.sent);
}
