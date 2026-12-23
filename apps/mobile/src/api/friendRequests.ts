import { api } from './client';
import type { FriendRequest } from '@/types';

/**
 * Friend-request API wrappers - one per endpoint. The server handles the
 * mutual-add short-circuit, so `sendFriendRequest` may return either a fresh
 * `request` (status: pending) OR `friend: true` (auto-accepted because the
 * other user had already sent us a pending request). Callers should branch on
 * `friend === true` to flip straight to "Friends" without going through
 * "Request sent".
 */

export interface SendFriendRequestResult {
  ok:       true;
  friend?:  boolean;
  request?: FriendRequest;
}

/** source: the screen the profile was opened from (lib/profileSource), kept for Admin › Friends. */
export async function sendFriendRequest(userId: string, source?: string): Promise<SendFriendRequestResult> {
  return api.post<SendFriendRequestResult>(`/users/${userId}/friends`, source ? { source } : {});
}

export async function acceptFriendRequest(requestId: string): Promise<void> {
  await api.post(`/friend-requests/${requestId}/accept`, {});
}

export async function declineFriendRequest(requestId: string): Promise<void> {
  await api.post(`/friend-requests/${requestId}/decline`, {});
}

export async function cancelFriendRequest(requestId: string): Promise<void> {
  await api.delete(`/friend-requests/${requestId}`);
}

export async function fetchIncomingFriendRequests(): Promise<FriendRequest[]> {
  const data = await api.get<{ requests: FriendRequest[] }>('/friend-requests/incoming');
  return data.requests ?? [];
}

export async function fetchOutgoingFriendRequests(): Promise<FriendRequest[]> {
  const data = await api.get<{ requests: FriendRequest[] }>('/friend-requests/outgoing');
  return data.requests ?? [];
}

export async function fetchIncomingFriendRequestCount(): Promise<number> {
  const data = await api.get<{ count: number }>('/friend-requests/incoming-count');
  return data.count ?? 0;
}

// ── Friends screen (2026-12-23): GET /me/friends, everything in one call ─────

export interface FriendPerson {
  id: string;
  username: string | null;
  displayName: string;
  photo: string | null;
  country: string | null;
  cityName: string | null;
}
export interface Friend extends FriendPerson { lastActiveAt: number | null }
export interface FriendReq { id: string; createdAt: number; user: FriendPerson }
export interface MyFriends {
  friends:  Friend[];
  incoming: FriendReq[];
  outgoing: FriendReq[];
}

export async function fetchMyFriends(userId?: string | null): Promise<MyFriends> {
  try {
    const d = await api.get<Partial<MyFriends>>('/me/friends');
    return { friends: d.friends ?? [], incoming: d.incoming ?? [], outgoing: d.outgoing ?? [] };
  } catch (e) {
    // An API without /me/friends yet (the update before the server): the older calls, without cities.
    if (!userId) throw e;
    const person = (id: string, name: string | null | undefined, photo: string | null | undefined): FriendPerson =>
      ({ id, username: null, displayName: name ?? '?', photo: photo ?? null, country: null, cityName: null });
    const req = (r: FriendRequest): FriendReq => ({ id: r.id, createdAt: Math.floor(Date.parse(r.created_at) / 1000) || 0,
      user: person(r.other_user_id ?? '', r.other_display_name, r.other_photo_url) });
    const [inc, out, fr] = await Promise.all([
      fetchIncomingFriendRequests(), fetchOutgoingFriendRequests(),
      api.get<{ friends: { id: string; displayName: string; avatarUrl?: string | null; thumbAvatarUrl?: string | null }[] }>(`/users/${userId}/friends?limit=50`),
    ]);
    return { incoming: inc.map(req), outgoing: out.map(req),
             friends: (fr.friends ?? []).map(f => ({ ...person(f.id, f.displayName, f.thumbAvatarUrl ?? f.avatarUrl), lastActiveAt: null })) };
  }
}
