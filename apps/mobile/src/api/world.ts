import { api } from './client';
import { refreshHiSoon } from '@/features/hi/counts';
import type { Message } from '@/types';
import type { MentionInput } from './mentions';
import type { HiHeader } from './channels';

// ── World channel (global companion channel) ────────────────────────────────

export async function fetchWorldMessages(
  opts: { beforeId?: string; limit?: number; city?: string | number | null } = {},
): Promise<{ messages: Message[]; hasMore: boolean; hi?: HiHeader | null }> {
  // chat=1: the Hi chat's rows only and today's question; hi = the header's live counts.
  // city: my city's question of the day, shown in World (2026-12-20: World has no question of its own).
  // wn=1: this app draws @hilads's winner lines (event winner_news, 2026-12-23); older apps never get them.
  const q = new URLSearchParams({ limit: String(opts.limit ?? 50), chat: '1', wn: '1' });
  if (opts.beforeId) q.set('before_id', opts.beforeId);
  if (opts.city) q.set('city', String(opts.city));
  const data = await api.get<{ messages: Message[]; hasMore?: boolean; hi?: HiHeader | null }>(`/world/messages?${q}`);
  return { messages: data.messages ?? [], hasMore: data.hasMore ?? false, hi: data.hi ?? null };
}

export async function sendWorldMessage(
  guestId: string,
  nickname: string,
  content: string,
  mentions?: MentionInput[],
  replyToMessageId?: string | null,
): Promise<Message> {
  const body: Record<string, unknown> = { guestId, nickname, content };
  if (mentions && mentions.length) body.mentions = mentions;
  if (replyToMessageId) body.replyToMessageId = replyToMessageId;
  const r = await api.post<{ message: Message }>('/world/messages', body);
  return r.message;
}

// Toggle an emoji reaction on a World message (own endpoint; same shape as city).
export async function toggleWorldReaction(
  messageId: string,
  emoji: string,
  guestId: string,
): Promise<import('@/types').Reaction[]> {
  const data = await api.post<{ reactions: import('@/types').Reaction[] }>(
    `/world/messages/${messageId}/reactions`,
    { emoji, guestId },
  );
  return data.reactions ?? [];
}

export interface WorldArrival {
  nickname: string;
  guestId: string | null;
  userId: string | null;
  city: string | null;
  country: string | null;
  createdAt: number;
  thumbAvatarUrl: string | null;
}

export async function fetchWorldArrivals(): Promise<WorldArrival[]> {
  try {
    const data = await api.get<{ arrivals?: WorldArrival[] }>('/world/arrivals');
    return data.arrivals ?? [];
  } catch {
    return [];
  }
}

// Mark a channel (city integer id or 'world') read up to now. Non-fatal.
export async function markChannelRead(channelId: string, guestId: string): Promise<void> {
  try {
    await api.post('/read', { channelId, guestId });
    refreshHiSoon(300);   // the header icon's dot
  } catch { /* unread is a convenience, never blocks the UI */ }
}

// Batch unread counts. channelIds = [cityChannelId, 'world']. → { [id]: count }
/**
 * Unread counts and, from a 2026-12-25 server, the oldest unread message per chat (where it opens). Same rules as the
 * Hi screen: a shared answer counts once, where it was written.
 */
export async function fetchUnreadState(channelIds: string[], guestId: string): Promise<{ unread: Record<string, number>; first: Record<string, string | null> }> {
  const q = new URLSearchParams();
  for (const c of channelIds) q.append('channels[]', String(c));
  if (guestId) q.set('guestId', guestId);
  try {
    const data = await api.get<{ unread?: Record<string, number>; first?: Record<string, string | null> }>(`/unread?${q}`);
    return { unread: data.unread ?? {}, first: data.first ?? {} };
  } catch {
    return { unread: {}, first: {} };
  }
}

export async function fetchUnread(channelIds: string[], guestId: string): Promise<Record<string, number>> {
  const q = new URLSearchParams();
  for (const c of channelIds) q.append('channels[]', String(c));
  if (guestId) q.set('guestId', guestId);
  try {
    const data = await api.get<{ unread?: Record<string, number> }>(`/unread?${q}`);
    return data.unread ?? {};
  } catch {
    return {};
  }
}
