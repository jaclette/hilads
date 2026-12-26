import { api } from './client';

/** Who reacted to a chat message (GET /reactions/{kind}/{messageId}, 2026-12-23). */
export type Reactor = {
  id: string | null; guest: boolean; username: string | null; displayName: string | null; photoUrl: string | null;
  city: string | null; country: string | null; isMe: boolean; emojis: string[]; at: number;
};
export type Reactors = { total: number; summary: { emoji: string; count: number }[]; items: Reactor[] };

/** A Daily photo's 🔥 😍 😂 (2026-12-26, PhotoReactions): the counts and mine. */
export type PhotoReactionState = { counts: Record<string, number>; mine: string[] };
export async function togglePhotoReaction(proofId: string, emoji: string): Promise<PhotoReactionState> {
  return (await api.post<{ reactions: PhotoReactionState }>(`/daily/proofs/${encodeURIComponent(proofId)}/reactions`, { emoji })).reactions;
}

export function fetchReactors(kind: 'chat' | 'dm' | 'photo', messageId: string, guestId?: string | null): Promise<Reactors> {
  return api.get<Reactors>(`/reactions/${kind}/${encodeURIComponent(messageId)}`, { params: { guestId: guestId ?? undefined } });
}
