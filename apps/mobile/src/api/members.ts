import { api } from './client';

/** The Members screen (docs/mockups/hilads_members_mockup.html) and Wave 👋. */

export type WaveState = 'none' | 'sent' | 'received' | 'mutual';
export type MemberFilter = 'all' | 'here' | 'locals' | 'travelers' | 'friends' | 'new';
export type WaveSource = 'members' | 'here_now' | 'welcome' | 'profile' | 'plan' | 'likes' | 'notification' | 'push';

export interface MemberCity { id: number; name: string; country: string | null; /** World rows: no current city, the city they last opened. */ last?: boolean }

export interface Member {
  id:          string;
  username:    string | null;
  displayName: string;
  photo:       string | null;
  mode:        'local' | 'traveler' | null;
  here:        boolean;
  friend:      boolean;
  streak:      number;
  photos:      number;
  duels:       number;
  /** Days since they joined Hilads; 0 = today. */
  joinedDays:  number | null;
  /** Joined Hilads in the last 7 days (the NEW tag). */
  isNew?:      boolean;
  /** The country of their current city (2026-12-07: the flag on the avatar). */
  country?:    string | null;
  /** World rows only. */
  city:        MemberCity | null;
  /** World rows: no city at all ("No city yet"). */
  noCity?:     boolean;
  /** Just landed only: how many people welcomed them. */
  welcomes?:   number;
  /** Just landed (recent): a sign-up from elsewhere, topping up a small city's row (shows its city and flag). */
  fill?:       boolean;
  /** Just landed: a newcomer I haven't seen in this scope yet (2026-12-20; they come first, with the NEW tag). */
  unseen?:     boolean;
  canWave:     boolean;
  wave:        WaveState;
}

export type SpotlightCard =
  | { kind: 'top_local' | 'streak' | 'newest'; user: { id: string; displayName: string; photo: string | null }; value: number }
  | { kind: 'top_player'; user: { id: string; displayName: string; photo: string | null }; value: number; city: MemberCity | null }
  | { kind: 'city_week' | 'new_city'; city: MemberCity; value: number };

export interface MembersSummary {
  counts:    { here: number; members: number; cities?: number };
  hereNow:   Member[];
  /** Joined Hilads in the last 7 days, newest first (absent from an older server). */
  justLanded?: Member[];
  /** Just landed v2 (2026-12-19): the scope's 10 latest sign-ups (never me), a small city topped up from the world; absent from an older server. */
  recent?:     Member[];
  /** New people (2026-12-20): this scope's unseen newcomers (up to 10) for an account; null/absent otherwise. */
  newcomers?: { count: number; since: string } | null;
  /** The viewer (an account): a newcomer gets a friendly line; no current city → pick one. */
  me?:       { isNew: boolean; hasCity: boolean } | null;
  spotlight: SpotlightCard[];
  /** World only: members per city, most first. */
  cities?:   (MemberCity & { members: number })[];
}

export type MembersScope = { scope: 'city'; cityId: string | number } | { scope: 'world'; cityId?: number | null };

const scopeQuery = (s: MembersScope) =>
  `scope=${s.scope}` + (s.cityId != null && s.cityId !== '' ? `&cityId=${String(s.cityId).replace(/^city_/, '')}` : '');

export function fetchMembersSummary(s: MembersScope): Promise<MembersSummary> {
  return api.get<MembersSummary>(`/members/summary?${scopeQuery(s)}`);
}

export function fetchMembers(s: MembersScope, opts: { filter?: MemberFilter; q?: string; offset?: number } = {}): Promise<{ members: Member[]; nextOffset: number | null }> {
  const q = new URLSearchParams();
  if (opts.filter && opts.filter !== 'all') q.set('filter', opts.filter);
  if (opts.q) q.set('q', opts.q);
  if (opts.offset) q.set('offset', String(opts.offset));
  const extra = q.toString();
  return api.get(`/members?${scopeQuery(s)}${extra ? `&${extra}` : ''}`);
}

/** Wave at someone. Errors: not_found, self, waves_off, already, limit (ApiError body.error). */
export function sendWave(userId: string, source: WaveSource): Promise<{ state: WaveState; back: boolean }> {
  return api.post('/waves', { userId, source });
}

/** The wave state with each of these people (profiles, plan attendees, like lists). */
export function fetchWaveStates(ids: string[]): Promise<Record<string, WaveState>> {
  return api.get<{ states: Record<string, WaveState> }>(`/waves/state?ids=${ids.map(encodeURIComponent).join(',')}`).then(r => r.states ?? {});
}

export function savePrivacy(p: { allowWaves?: boolean; showInMembers?: boolean; showProfileViews?: boolean }): Promise<{ allowWaves: boolean; showInMembers: boolean; showProfileViews?: boolean }> {
  return api.post('/me/privacy', p);
}

/** Profile visitors (2026-12-20): someone who checked my profile in the last 30 days, their latest visit. */
export interface ProfileVisitor {
  id: string; username: string | null; displayName: string; photo: string | null; isNew: boolean;
  country: string | null; cityName: string | null; viewedAt: number; wave: WaveState; dm: boolean;
}
/** hidden: my "Show when I check a profile" is off; week: distinct visitors in 7 days (first page only). */
export function fetchProfileVisitors(offset = 0): Promise<{ hidden: boolean; week: number | null; items: ProfileVisitor[]; nextOffset: number | null }> {
  return api.get(`/me/profile-visitors?offset=${offset}&limit=40`);
}
