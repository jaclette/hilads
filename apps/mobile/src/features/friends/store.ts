import { useEffect, useSyncExternalStore } from 'react';
import { Alert, AppState } from 'react-native';
import i18n from '@/i18n';
import {
  acceptFriendRequest, cancelFriendRequest, declineFriendRequest, fetchMyFriends,
  type Friend, type FriendReq, type MyFriends,
} from '@/api/friendRequests';
import { socket } from '@/lib/socket';
import { track } from '@/services/analytics';
import { clearFriendsToday, refreshFriendsToday } from './today';

/**
 * Friends and friend requests, one shared store (2026-12-23, docs/mockups/friend-requests.html): the Hi People card,
 * the notifications strip, row buttons and Friends filter, the Passport tile, row and tab dot, and the Friends screen
 * all read it. One source for the count: accepting or declining anywhere updates every badge at once.
 * Refreshed at launch, when the app comes back, on the per-user socket events, and after each change.
 * (No app icon badge: the app never sets one.)
 */

export type FriendsWhere = 'hi' | 'notifications' | 'notification_row' | 'passport' | 'friends_screen' | 'push' | 'profile';
export interface FriendsState extends MyFriends { loaded: boolean }

const EMPTY: FriendsState = { friends: [], incoming: [], outgoing: [], loaded: false };
let state: FriendsState = EMPTY;
const listeners = new Set<() => void>();
const set = (s: FriendsState) => { state = s; listeners.forEach(l => l()); };

/** The last accept, for the "You're friends · Say hi" confirmation (whoever shows it clears it). */
let justFriends: { person: Friend; at: number } | null = null;
const justListeners = new Set<() => void>();
const setJust = (j: typeof justFriends) => { justFriends = j; justListeners.forEach(l => l()); };

let inflight: Promise<FriendsState> | null = null;
let me: string | null = null;
export function refreshFriends(): Promise<FriendsState> {
  inflight ??= fetchMyFriends(me)
    .then(d => { set({ ...d, loaded: true }); return state; })
    .catch(() => state)
    .finally(() => { inflight = null; });
  return inflight;
}

export function useFriends(): FriendsState {
  return useSyncExternalStore(l => { listeners.add(l); return () => { listeners.delete(l); }; }, () => state);
}
export function useJustFriends() {
  return useSyncExternalStore(l => { justListeners.add(l); return () => { justListeners.delete(l); }; }, () => justFriends);
}
export const clearJustFriends = () => setJust(null);

/** Pending requests I received: the one count every badge shows. */
export const pendingCount = (s: FriendsState) => s.incoming.length;
/** A request still open (a notification row's buttons), else null. */
export const pendingRequest = (id: string | undefined | null): FriendReq | null => (id ? state.incoming.find(r => r.id === id) ?? null : null);

const failed = (key: string) => Alert.alert(i18n.t(`friendReq.${key}`, { ns: 'misc' }), i18n.t('connectionHint', { ns: 'common' }));

export async function acceptRequest(id: string, where: FriendsWhere): Promise<boolean> {
  const prev = state;
  const req = prev.incoming.find(r => r.id === id);
  const friend: Friend | null = req ? { ...req.user, lastActiveAt: null } : null;
  set({ ...prev, incoming: prev.incoming.filter(r => r.id !== id), friends: friend ? [friend, ...prev.friends.filter(f => f.id !== friend.id)] : prev.friends });
  try {
    await acceptFriendRequest(id);
    track('friends_request_accepted', { where });
    if (friend) setJust({ person: friend, at: Date.now() });
    refreshFriends();
    return true;
  } catch {
    set(prev); failed('acceptFailed');
    return false;
  }
}

export async function declineRequest(id: string, where: FriendsWhere): Promise<boolean> {
  const prev = state;
  set({ ...prev, incoming: prev.incoming.filter(r => r.id !== id) });
  try {
    await declineFriendRequest(id);
    track('friends_request_declined', { where });
    return true;
  } catch {
    set(prev); failed('declineFailed');
    return false;
  }
}

export async function cancelRequest(id: string, where: FriendsWhere): Promise<boolean> {
  const prev = state;
  set({ ...prev, outgoing: prev.outgoing.filter(r => r.id !== id) });
  try {
    await cancelFriendRequest(id);
    track('friends_request_cancelled', { where });
    return true;
  } catch {
    set(prev); failed('cancelFailed');
    return false;
  }
}

/** Mounted once at the root, for members: keeps the store fresh. */
export function useFriendsSync(enabled: boolean, userId: string | null): void {
  useEffect(() => {
    me = userId;
    clearFriendsToday();
    if (!enabled) { set(EMPTY); setJust(null); return; }
    refreshFriends();
    const sub = AppState.addEventListener('change', s => { if (s === 'active') refreshFriends(); });
    let soon: ReturnType<typeof setTimeout> | null = null;
    const later = () => { if (soon) clearTimeout(soon); soon = setTimeout(() => { refreshFriends(); void refreshFriendsToday(); }, 400); };
    const offs = ['friendRequestReceived', 'friendRequestAccepted', 'friendRequestCancelled', 'friendRequestDeclined'].map(e => socket.on(e, later));
    return () => { sub.remove(); if (soon) clearTimeout(soon); offs.forEach(off => off()); };
  }, [enabled, userId]);
}
