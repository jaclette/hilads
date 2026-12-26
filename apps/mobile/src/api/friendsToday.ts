import { api } from './client';
import type { DailyProof } from '@/types';

/** Friends today and streaks (GET /me/friends/today, 2026-12-23). */
export type FriendsTodayPerson = {
  id: string; username: string | null; displayName: string; photo: string | null;
  country: string | null; cityName: string | null;
};
export type FriendsTodayProof = {
  id: string; photoUrl: string | null; thumbUrl: string | null; selfieUrl: string | null; selfieThumbUrl: string | null;
  cityName: string | null; country: string | null;
};
export type FriendToday = {
  user: FriendsTodayPerson;
  posted: boolean;
  streak: number;
  isNew: boolean;
  nudged: boolean;
  canNudge: boolean;
  /** Only once I posted too (the server never sends it before). */
  proof: FriendsTodayProof | null;
  /** Their public photo in the usual format, before I post too (2026-12-26: no lock); absent from older servers. */
  photo?: DailyProof | null;
  /** Their photo is public (approved): Share is offered. */
  shareable: boolean;
};
export type Suggestion = { user: FriendsTodayPerson; reason: 'liked_you' | 'commented' | 'you_liked' | 'active_today' | 'posted_there' };
export type FriendsToday = {
  date: string;
  challengeId: string | null;
  me: { posted: boolean; proof: FriendsTodayProof | null };
  friends: FriendToday[];
  posted: number;
  waiting: number;
  suggestions: Suggestion[];
};

export function fetchFriendsToday(): Promise<FriendsToday> {
  return api.get<FriendsToday>('/me/friends/today');
}

export function nudgeFriend(userId: string): Promise<{ ok: true }> {
  return api.post<{ ok: true }>(`/friends/${userId}/nudge`, {});
}

/** The Passport's Friends tab (GET /me/friends/countries, 2026-12-23). */
export type FriendStamp = { country: string; name: string; friends: number; stamped: boolean; stampedAt: string | null };
export type FindCountry = { country: string; name: string; postedToday: number };
export type FriendCountries = {
  countries: number;
  stamped: number;
  played: number;
  myCountry: string | null;
  stamps: FriendStamp[];
  find: FindCountry[];
  next: FindCountry | null;
  plus: { shown: boolean; interested: boolean; countries: string[] };
};
export type CountrySuggestion = { country: string; name: string; postedToday: number;
  suggestion: { user: FriendsTodayPerson; reason: 'posted_there'; sent: boolean } | null };

export function fetchFriendCountries(): Promise<FriendCountries> {
  return api.get<FriendCountries>('/me/friends/countries');
}

export function fetchCountrySuggestion(country: string): Promise<CountrySuggestion> {
  return api.get<CountrySuggestion>(`/me/friends/countries/${country}/suggestion`);
}

/** The Plus interest test: shown, a country chip, the button (no price, no payment). */
export function recordPlusInterest(kind: 'shown' | 'chip' | 'button', country?: string): Promise<unknown> {
  return api.post('/me/plus-interest', { kind, ...(country ? { country } : {}) });
}
