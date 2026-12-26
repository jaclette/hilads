import { api } from './client';
import i18n from '@/i18n';
import type { Member } from './members';

/** Hi: one place for conversations and people (header icon → Hi screen; backend src/Hi.php). */

export interface ChannelState { unread: number; mentions: number; muted: boolean }

export interface HiCounts {
  /** Private chats, joined plans, and the city / World chat when someone mentioned me or replied. */
  count: number;
  /** New messages in the city or World chat (never adds to the number). */
  dot:   boolean;
  dms?:   number;
  plans?: number;
  city?:  ChannelState | null;
  world?: ChannelState;
  muted?: string[];
  /** Newcomers first (2026-12-20): new players I haven't welcomed, waved at or messaged (null for a guest, absent from an older server). */
  newcomers?: number | null;
}

export interface HiChannel extends ChannelState {
  id: string;                 // 'city_20' | 'world' (the mute target too)
  kind: 'city' | 'world';
  channelId: string;          // '20' | 'world'
  name: string | null;
  country: string | null;
  /** The city's page slug (Ask a friend's link: hilads.live/city/<slug>). */
  slug?: string | null;
  here: number;
  /** Today's question (null: questions off, or an older server). */
  question?: HiQuestion | null;
  line: { kind: 'question'; text: string } | { kind: 'latest'; nickname: string; text: string } | null;
  /** Chats v2 (2026-12-19; absent from an older server): members of the chat's scope ("{n} people"), the latest message, whether I ever opened it. */
  members?: number;
  latest?: { nickname: string; text: string; image: boolean; at?: number } | null;
  opened?: boolean;
  /** Who wrote since my last visit (2026-12-26): the three latest people and how many in all; only with something unread. */
  writers?: { list: HiWriter[]; total: number } | null;
}
export interface HiWriter { id: string; name: string; photoUrl: string | null }

/** The newest reply or mention to me in my city or World chat that I haven't read (2026-12-26): the card above the list. */
export interface HiReplyCard {
  id: string; kind: 'reply' | 'mention'; scope: 'city' | 'world'; at: number;
  from: { id: string | null; name: string; photoUrl: string | null; country: string | null };
  text: string; image: boolean;
  /** The others waiting in both chats ("and N more"). */
  more: number;
}
/** "Say hi to someone" (Chats v2): my DM partners latest first, then my city's people online or new, then the world's. */
/** A new player in the Chats row (2026-12-20): `mine` = in my city. */
export interface HiNewcomer { id: string; name: string | null; photoUrl: string | null; country: string | null; cityName: string | null; mine: boolean }
export interface HiRowPerson { id: string; name: string | null; photoUrl: string | null; country: string | null; dm: boolean }

export interface HiPlan {
  channelId: string; title: string; startsAt: number | null; place: string | null;
  /** The next time it happens (a recurring plan: its next occurrence). */
  nextAt?: number | null; recurring?: boolean;
  /** How it repeats (2026-12-02); null or absent for a one-off plan (older servers: absent). */
  repeat?: PlanRepeat | null;
  last: { nickname: string; content: string; image: boolean; at: number } | null;
  unread: number; muted: boolean;
}
export interface HiNearbyPlan { channelId: string; title: string; startsAt: number | null; place: string | null; going: number; repeat?: PlanRepeat | null }
export interface PlanRepeat { type: 'daily' | 'weekly' | 'every_n_days'; weekdays: number[]; intervalDays: number | null }
export interface HiDm {
  conversationId: string; userId: string; name: string; photoUrl: string | null; online: boolean;
  last: { content: string; mine: boolean; at: number | null } | null;
  unread: number; muted: boolean;
  /** A label for the sender's own list (2026-12-26: 'Welcome' on @jaclette's welcome chats); absent otherwise. */
  tag?: string;
}
/** A person in the bubbles row: here now (green dot) or just landed this week. */
export interface HiBubble { id: string; name: string | null; photoUrl: string | null; here: boolean; new: boolean;
  /** The country of their current city (2026-12-07: the flag on the bubble). */
  country?: string | null }
/** A new player from any city (2026-12-07): welcomed = I already sent them a welcome wave (after the others, no NEW). */
export interface HiFresh { id: string; name: string | null; photoUrl: string | null; country: string | null; welcomed: boolean }
/** Today's question in a channel (the posted message): its answers, one answer from someone else, mine. */
export interface HiQuestion {
  id: string; text: string; answers: number;
  /** The question in every app language (2026-12-20); absent from an older server. */
  textI18n?: Record<string, string>;
  preview: { name: string; photoUrl: string | null; text: string } | null;
  mine: { text: string } | null;
  /** The answered card's bubbles (2026-12-02): up to three real answers, mine among them, others from different cities first. */
  sample?: { name: string | null; text: string; mine: boolean; city: string | null; country: string | null }[];
  /** How many cities answered (World's footer). */
  cities?: number;
  /** The new question format (2026-12-24): comparable or tip; absent = the old question (reply in the chat). */
  kind?: 'comparable' | 'tip' | null;
}

export interface HiWave { userId: string; name: string; photoUrl: string | null; at: number }

export interface HiHub {
  counts:   { count: number; dot: boolean };
  people:   { here: number; new: number; cityMembers: number | null; worldMembers: number;
              avatars: { id: string; name: string | null; photoUrl: string | null }[]; suggest?: Member[];
              bubbles?: { list: HiBubble[]; more: boolean;
                          /** Since 2026-12-07: the new players from every city (my city first, newest first), the total and the row's cap. */
                          fresh?: HiFresh[]; freshTotal?: number; freshMax?: number };
              /** Chats v2 (2026-12-19): the people row, 12 at most (absent from an older server). */
              row?: HiRowPerson[];
              /** Newcomers first (2026-12-20): the ones I haven't welcomed, waved at or messaged, 8 at most, and how many in all. */
              newcomers?: { list: HiNewcomer[]; total: number } };
  channels: HiChannel[];
  /** Absent from an older server. */
  replyCard?: HiReplyCard | null;
  plans:    HiPlan[];
  nearby:   HiNearbyPlan[];
  dms:      HiDm[];
  waves:    HiWave[];
}

const q = (guestId: string | null | undefined, cityId: string | number | null | undefined): string => {
  const p: string[] = [];
  if (guestId) p.push(`guestId=${encodeURIComponent(guestId)}`);
  if (cityId != null && cityId !== '' && /^\d+$/.test(String(cityId))) p.push(`cityId=${cityId}`);
  return p.length ? `?${p.join('&')}` : '';
};

export const fetchHiCounts = (guestId?: string | null, cityId?: string | number | null) =>
  api.get<HiCounts>(`/hi/counts${q(guestId, cityId)}`);

/** The scope's Just landed row has been on screen: its newcomers are seen (accounts only). */
export const markPeopleSeen = (scope: 'city' | 'world', cityId?: string | number | null) =>
  api.post<{ ok: boolean }>('/hi/people-seen', { scope, ...(scope === 'city' ? { cityId: Number(String(cityId).replace(/^city_/, '')) } : {}) });

// The question of the day in the app language (textI18n, 2026-12-20), else as posted.
export const fetchHiHub = (guestId?: string | null, cityId?: string | number | null) =>
  api.get<HiHub>(`/hi${q(guestId, cityId)}`).then(h => {
    const lang = i18n.language;
    for (const c of h.channels ?? []) {
      const tr = c.question?.textI18n?.[lang];
      if (c.question && tr) c.question = { ...c.question, text: tr };
    }
    return h;
  });

/** target: 'city_<n>' | 'world' | 'event:<channelId>' | 'dm:<conversationId>' */
export const setChatMute = (target: string, muted: boolean, guestId?: string | null) =>
  api.post<{ ok: boolean; muted: string[] }>('/hi/mute', { target, muted, ...(guestId ? { guestId } : {}) });

export const markPlanRead = (channelId: string, guestId?: string | null) =>
  api.post(`/events/${channelId}/mark-read`, guestId ? { guestId } : {});

/** The question of the day on screen ('seen') or its reply box opened ('started', 2026-12-23): the server counts the
 *  first of the day per place (and entry) and gives back the question's day and city for the analytics event. */
export interface HiQuestionEventResult { first: boolean; day?: string; cityId?: string | null; city?: string | null; country?: string | null }
export const postHiQuestionEvent = (body: { questionId: string; kind: 'seen' | 'started'; place: string; entry?: string }, guestId?: string | null) =>
  api.post<HiQuestionEventResult>('/hi/question/event', { ...body, ...(guestId ? { guestId } : {}) });
