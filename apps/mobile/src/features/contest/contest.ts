import { Platform } from 'react-native';
import { api } from '@/api/client';
import { installReferrer } from '@/features/invites/invite';
import { parseInstallReferrer } from '@/features/invites/installReferrer';

/**
 * The campaign (GET /contest, "Launch Season" in the back office): a separate layer that reads the
 * regular Hilads points (play, podium, friends; not the perfect week) on its challenges, never writes them.
 * Phases: upcoming (teaser) · season (before the final week) · final · over (results being checked)
 * · ended (the winner, shown a few days, then the tab goes).
 */
export type ContestPhase = 'teaser' | 'upcoming' | 'season' | 'final' | 'over' | 'ended';

/** The regular points the campaign counts (config/scoring.php), for the Rules section. */
export interface ContestPoints { play: number; podium: [number, number, number]; week: number; friend: number; crew: number; crewSize: number; friendsPerMonth: number;
  /** The day's places 4 to 10 (the day's top 10, once the server pays them): points each, and the photos a day needs. Absent = top 3 only. */
  top10?: { points: number; minPhotos: number } }

/** Points by kind: play, podium, friends (+ crew bonus); week is always 0 (the perfect week isn't counted). */
export interface ContestBy { play: number; podium: number; week: number; friends: number }

export interface ContestSeason {
  id: number;
  /** The prize, set per season in Admin › Launch Season (in the app's language, else English). */
  prize?: { title: string; subtitle: string; description?: string };
  /** What the #1 wins if the players' goal isn't reached (Admin; a placeholder until set). */
  fallbackPrize?: string;
  /** false while Admin hasn't set a fallback prize (fallbackPrize is then a placeholder); absent on an older API. */
  fallbackSet?: boolean;
  /** The campaign's tab: its label and Ionicons name (Admin; default "Trip" + airplane). */
  tab?: { label: string; icon: string; prizeCta?: string; destination?: string;
          /** The Today banner: full for the first N visits and for H hours at key moments (Admin). */
          banner?: { fullVisits: number; momentHours: number };
          /** The teaser's entrances (2026-12-14, Admin "Show in app"): false = no Trip tab, no Today banner; /trip still opens. */
          entrances?: boolean };
  points?: ContestPoints;
  /** The confirmed winner (Admin › Winner & export), else null. */
  winner?: { userId: string; username: string | null; displayName: string | null; photoUrl: string | null } | null;
  /** Ranks 2..to of the final week each win a souvenir (Admin › Launch Season), null when off. */
  souvenir?: { from: number; to: number; text: string | null } | null;
  /** Real photos from Admin › Launch Season › Photos (Pixabay picks or our own), in order; empty = the illustration. */
  photos?: { url: string; caption: string; credit: string }[];
  /** "Your week in Vietnam", a sample itinerary (Admin › Launch Season), in the app's language. */
  itinerary?: { day: number; title: string; text: string; photo: { url: string; credit: string } | null }[];
  /** "A word from the founder" (Admin), null until a name and a message are saved. */
  founder?: { name: string; role: string; message: string; photo: { url: string } | null } | null;
  name: string;
  isTest: boolean;
  phase: ContestPhase;
  startDate: string;
  endDate: string;
  finalWeekStart: string;
  /** Photos before the final week to play it (0 = no requirement), and the last day to join and still reach them (2026-12-07; absent on an older API). */
  finalWeekMinPhotos?: number;
  lastJoinDate?: string | null;
  /** The current challenge date (the timeline's "day 2 of 2"; older API: absent). */
  today?: string;
  /** The daily drops (ISO UTC) the season starts at, the final week starts at, it ends at (older API: absent). */
  startsAt?: string | null;
  finalAt?: string | null;
  endsAt?: string | null;
  rules: { headstartTopN: number; voteCap: number; referralPoints: number; referralMinPhotos: number; referralCap: number;
           /** 2026-12-09: the head start's points per rank (#1 gets topN × this; absent = 1), the final week's strict voters. */
           headstartPerRank?: number; finalVotesStrict?: boolean };
  /** 2026-12-09: the ranking at the close is provisional until the winner is announced; when that will be (ISO UTC, null = not set). */
  provisional?: boolean;
  resultsAt?: string | null;
  /** Residents of these countries can't take part (ISO codes, 2026-12-09; empty / absent = none). */
  excludedCountries?: string[];
  /** The guessing teaser's reveal (ISO UTC), while the teaser runs (2026-12-09). */
  revealAt?: string | null;
  /** The players' goal, sent with the teaser for "How it works" (2026-12-10); null = no goal. */
  goalPlayers?: number | null;
  rulesUrl: string;
}

export type ContestFriendStatus = 'active' | 'pending' | 'before_season' | 'invited_after_join' | 'same_device' | 'disqualified';

export interface ContestMeJoined {
  joined: true;
  disqualified: boolean;
  excluded?: boolean;
  /** Out because the country they declared was added to the excluded countries (2026-12-09). */
  excludedCountry?: string;
  /** Security audit H3: points count once the account's email is confirmed (absent from older servers). */
  emailVerified?: boolean;
  seasonRank?: number | null;
  finalRank?: number | null;
  points?: { votes: number; finalVotes: number; referral: number; headstart: number; season: number; final: number };
  photos?: number;
  days?: number;
  referrals?: { active: number; cap: number; minPhotos: number; friends: { username: string | null; photos: number; status: ContestFriendStatus }[] };
  /** Approved photos before the final week, and where I stand for it (2026-12-07; absent on an older API). */
  seasonPhotos?: number;
  finalEligible?: boolean;
  final?: ContestFinalStatus;
  /** My place in the current race (before the final week, or the final week's). */
  /** My seat on the boarding pass (my place in the order players joined). */
  seat?: number | null;
  race?: { part: 'season' | 'final'; rank: number | null; prevRank: number | null; points: number; by: ContestBy; headstart: number;
           likes: number; gap: number | null; ranked: number };
}

export interface ContestMeNotJoined {
  joined: false;
  canJoin: boolean;
  reason: string | null;
  suggestedCountry?: string | null;
  /** The Upcoming phase's "Notify me": already tapped (an older API: absent). */
  notified?: boolean;
  /** false after the last day to join: joining still counts toward the players' goal, but can't win (absent: true). */
  canStillWin?: boolean;
}

/**
 * Where a player stands for the final week (2026-12-07): none (no requirement), ok (qualified), open (photos to go),
 * tight (photos to go = days left), impossible (can't make it before the final week), out (the final week started without them).
 */
export interface ContestFinalStatus {
  state: 'none' | 'ok' | 'open' | 'tight' | 'impossible' | 'out';
  min: number;
  photos: number;
  toGo: number;
  daysLeft: number;
}

export interface ContestOverview {
  season: ContestSeason | null;
  /** The players' goal, told as boarding a flight: seats taken / seats; showFrom = below it the app says "Be among the first to board" (never "0"). */
  counter?: { players: number; threshold: number; photos: number; reached?: boolean; showFrom?: number;
              /** The live count's threshold (Admin, default 10) and, before the start, the "I'm in" count (2026-12-07). */
              countFrom?: number; signedUp?: number | null;
              /** Photos before the final week to play it (0 = none) and the last day to join for it. */
              finalPhotos?: number; lastJoinDate?: string | null;
              /** The players' goal (the trip unlocks at it), null = no goal: the prize is unconditional (older API: absent = threshold). */
              goal?: number | null;
              /** The next free seat on the boarding pass (players in the race + 1). */
              seatNext?: number;
              /** The latest players on board (stacked avatars). */
              recent?: { userId: string; name: string | null; photoUrl: string | null }[] };
  participants?: number;
  me?: ContestMeJoined | ContestMeNotJoined | null;
  /** Excluded countries (2026-12-09): where this person seems to live is excluded (not joined yet), else null. */
  countryGate?: { country: string } | null;
  /** The guessing teaser while it runs (2026-12-09, ContestTeaser): never the right answer. */
  teaser?: ContestTeaser;
  /** The teaser's answer, 7 days after the reveal (2026-12-10). */
  reveal?: ContestReveal | null;
  /** The Today banner (2026-12-09, Contest::bannerState); with a country gate, ungated is the state after "I live elsewhere". */
  banner?: ContestBanner & { ungated?: ContestBanner };
  /** The early guess bonus (2026-12-14): null / absent while Admin has it off (show nothing). */
  guessBonus?: GuessBonus | null;
  /** The invite bonus (2026-12-17): null / absent while Admin has it off (show nothing). */
  inviteBonus?: InviteBonus | null;
}

/**
 * +points per friend whose first photo is approved, whatever the date, until lastDay (the day before the final week);
 * at most cap friends for the whole contest and crewPoints more at the cap-th (max in all). For an account: friends
 * counted, points earned, the crew bonus won, friends credited who don't count yet (an account under 3 days old, an
 * unconfirmed email...). Null fields for a guest.
 */
export type InviteBonus = { points: number; cap: number; crewPoints: number; max: number; lastDay: string; open: boolean;
  friends: number | null; earned: number | null; crewDone: boolean | null; pending: number | null };

/** An account with a guess before the deadline starts the contest with N points, whatever it guessed. */
export type GuessBonus = { points: number; deadline: string; open: boolean; banked: boolean };

/** The guessing teaser: the question, three options, my guess, how everyone guessed (once I guessed). */
export interface ContestTeaser {
  headline: string;
  /** The headline with its key word marked "*word*" (2026-12-10), for the cards that draw the marker. */
  headlineMarked?: string;
  question: string;
  options: { key: string; emoji: string; label: string }[];
  revealAt: string | null;
  comingSoon: boolean;
  myGuess: string | null;
  /** unlockAt / left (2026-12-10): the guesses the percentages need, and how many are still missing (older servers: absent). */
  results: { total: number; many: boolean; pct: Record<string, number> | null; unlockAt?: number; left?: number } | null;
  /** The clues out (2026-12-10; from the daily drop of their date), the next one's date (never its text), one out today. */
  clues?: { n: number; date: string; text: string }[];
  nextClue?: string | null;
  newClue?: boolean;
}

/** The teaser's answer, for 7 days after the reveal (2026-12-10): the answer, my guess (right or not), the final results. */
export interface ContestReveal {
  answer: { key: string; emoji: string; label: string } | null;
  options: { key: string; emoji: string; label: string }[];
  myGuess: string | null;
  right: boolean | null;
  results: { total: number; many: boolean; pct: Record<string, number> | null };
  revealAt: string;
}

/** The device for Admin's teaser guest list (2026-12-10): iPhone or iPad (Android doesn't tell, so no type), and the OS
 *  version (iOS: 18.2; Android: its API level). */
function deviceInfo(): { type?: 'phone' | 'tablet'; os: string } {
  return { ...(Platform.OS === 'ios' ? { type: Platform.isPad ? 'tablet' as const : 'phone' as const } : {}), os: String(Platform.Version) };
}

/** Guess, or change the guess (POST /contest/guess): the overview, now with the results. */
export async function guessContest(seasonId: number, option: string, locale?: string): Promise<ContestOverview & { result: 'new' | 'changed' | 'same' }> {
  return api.post('/contest/guess', { seasonId, option, device: deviceInfo(), utm: await guessUtm() }, { params: locale ? { locale } : undefined });
}

/**
 * The ad set that led to this install (Android's Play referrer, kept at first launch), for the guess (2026-12-18, owner):
 * utm_source, utm_medium, utm_campaign, utm_content, utm_term. Undefined when none yet (the first launch may guess before
 * the referrer is read: the server then takes the account's at sign-up).
 */
async function guessUtm(): Promise<Record<string, string> | undefined> {
  const raw = await installReferrer();
  if (!raw) return undefined;
  const a = parseInstallReferrer(raw);
  const out: Record<string, string> = {};
  for (const k of ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term']) if (a[k]) out[k] = a[k];
  return Object.keys(out).length ? out : undefined;
}

/** The Today banner: trip.bn.* keys, their values, the progress, the action, the countdown (start | final | end | results). */
export interface ContestBanner {
  state: string;
  title: string;
  sub: string | null;
  params: Record<string, string | number | null>;
  progress: { kind: 'bar'; value: number; max: number } | { kind: 'days'; day: number; total: number }
    | { kind: 'time'; to: 'results' | 'reveal'; from?: string } | { kind: 'count'; count: number } | null;
  action: 'notify' | 'invite' | 'join' | 'signup' | 'post' | 'ranking' | 'vote' | 'result' | 'elsewhere' | 'guess' | 'seeTrip' | null;
  countdown: 'start' | 'final' | 'end' | 'results' | 'reveal' | null;
  tone: 'prize' | 'neutral' | 'teaser';
}

export interface ContestRow {
  rank: number;
  /** The rank before today's challenge (null: not ranked then), for the movement arrows. */
  prevRank?: number | null;
  likes?: number;
  by?: ContestBy;
  userId: string;
  username: string | null;
  displayName: string | null;
  photoUrl: string | null;
  points: number;
  votes: number;
  referral: number;
  headstart: number;
  days: number;
  photos: number;
  /** Qualified for the final week (absent on an older API: true). */
  finalEligible?: boolean;
}

export interface ContestRanking {
  phase: 'season' | 'final';
  frozen: boolean;
  rows: ContestRow[];
  me: ContestRow | null;
  total: number;
}

export function fetchContest(locale?: string): Promise<ContestOverview> {
  return api.get<ContestOverview>('/contest', { params: { locale } });
}

export function fetchContestRanking(phase: 'season' | 'final'): Promise<ContestRanking> {
  return api.get<ContestRanking>('/contest/ranking', { params: { phase } });
}

export function joinContest(seasonId: number, country: string): Promise<ContestOverview & { result: 'joined' | 'already' }> {
  // eligibilityConfirmed: "18 or older and not living in an excluded country" (the one checkbox, 2026-12-09).
  return api.post('/contest/join', { seasonId, country, ageConfirmed: true, eligibilityConfirmed: true, rulesAccepted: true });
}

/**
 * The Upcoming phase's "I'm in" (no age / country / rules yet): one push when the season starts, and for a signed-in
 * user one email (emailOk: the tap was made under the consent line). preregistered: this tap is new.
 */
export function notifyContest(seasonId: number, locale?: string, guestId?: string | null): Promise<ContestOverview & { ok: true; preregistered?: boolean }> {
  return api.post('/contest/notify', guestId ? { seasonId, guestId, device: deviceInfo() } : { seasonId, emailOk: true }, { params: locale ? { locale } : undefined });
}

/** The fallback prize, only when Admin has set one: never the placeholder "a prize to be announced" promised as
 *  if it existed (critique 2026-11-29). An older API (no fallbackSet) keeps its text. */
export function fallbackOf(s: ContestSeason): string | null {
  return s.fallbackSet === false ? null : s.fallbackPrize?.trim() || null;
}

/**
 * The live count (2026-12-07, the owner's states, the same as /join). Before the start, the "I'm in" count: "Be one of the first
 * to sign up", from countFrom (Admin, default 10) "Already 24 signed up for the start. Join them.". During the season, the players
 * counter (players with the required approved photos, never "signed up"): "Be one of the first players", from countFrom
 * "Already 24 players in the race", from showFrom (default 50) the bar and "314 to go to unlock the trip", once reached
 * "500 players: trip unlocked!". goalLine: the goal itself ("The trip unlocks at 500 players"), for titles.
 */
export function liveCount(s: Pick<ContestSeason, 'phase'> | null | undefined, counter: ContestOverview['counter'] | null | undefined,
  t: (key: string, o?: Record<string, unknown>) => string) {
  const goal = contestGoal(counter);
  const upcoming = s?.phase === 'upcoming';
  const countFrom = counter?.countFrom ?? 10;
  const barFrom = counter?.showFrom ?? 50;
  const players = counter?.players ?? 0;
  const reached = goal !== null && !upcoming && (!!counter?.reached || players >= goal);
  const remaining = goal === null ? 0 : Math.max(0, goal - players);
  const showBar = !upcoming && goal !== null && !reached && players >= countFrom && players >= barFrom;
  const signed = counter?.signedUp ?? 0;
  const line = upcoming
    ? (signed >= countFrom ? t('trip.live.signedUp', { ns: 'me', count: signed }) : t('trip.live.firstSignup', { ns: 'me' }))
    : reached ? t('trip.live.reached', { ns: 'me', count: goal })
    : players >= countFrom ? t('trip.live.inRace', { ns: 'me', count: players }) : t('trip.board.first', { ns: 'me' });
  const toGo = showBar ? t('trip.live.toGo', { ns: 'me', count: remaining }) : null;
  const goalLine = goal === null ? null : reached ? t('trip.live.reached', { ns: 'me', count: goal }) : t('trip.unlock.at', { ns: 'me', goal });
  return { goal, upcoming, reached, showBar, line, toGo, goalLine, pct: goal ? Math.min(1, players / Math.max(1, goal)) : 1,
           counted: !upcoming && players >= countFrom };
}

/** The Trip line under the prize (hero): the live count, and "314 to go to unlock the trip" from the bar threshold. */
export function prizeCondition(s: ContestSeason, counter: ContestOverview['counter'] | null | undefined,
  t: (key: string, o?: Record<string, unknown>) => string): string | null {
  if (!counter || (contestGoal(counter) === null && s.phase !== 'upcoming')) return null;
  const l = liveCount(s, counter, t);
  return [l.line, l.toGo].filter(Boolean).join('. ').replace(/\.\./g, '.');
}

/** The goal line for titles and the row under the ticket (kept name for its callers). */
export function unlockLine(counter: ContestOverview['counter'] | null | undefined,
  t: (key: string, o?: Record<string, unknown>) => string, s?: Pick<ContestSeason, 'phase'> | null): string | null {
  return liveCount(s, counter, t).goalLine;
}

/** The campaign's one name, from Admin › Launch Season (its season "Name"), everywhere: sign-up, join, share, tab
 *  (critique 2026-11-29). "Launch Trip" only while nothing has loaded. */
export function campaignName(s: { name?: string | null } | null | undefined, t: (key: string, o?: Record<string, unknown>) => string): string {
  return s?.name?.trim() || t('contest.title', { ns: 'me' });
}

/** The players' goal: a number, or null when the prize is unconditional (an older API sends only threshold). */
export function contestGoal(counter: ContestOverview['counter'] | null | undefined): number | null {
  if (!counter) return null;
  if (counter.goal !== undefined) return counter.goal;
  return counter.threshold > 0 ? counter.threshold : null;
}

/** Day n of a phase (1-based) and its length, from the server's challenge date. */
export function phaseDay(today: string | undefined, from: string, to: string): { day: number; days: number } | null {
  if (!today) return null;
  const n = (a: string, b: string) => Math.round((Date.parse(`${b}T12:00:00Z`) - Date.parse(`${a}T12:00:00Z`)) / 86_400_000);
  const days = n(from, to) + 1;
  const day = n(from, today) + 1;
  return day >= 1 && day <= days ? { day, days } : null;
}

/** Days left until a season's end date closes (its next drop), at least 0. */
export function daysLeft(endDate: string): number {
  const end = new Date(`${endDate}T23:59:59Z`).getTime();
  return Math.max(0, Math.ceil((end - Date.now()) / 86_400_000));
}

/** A challenge date (YYYY-MM-DD) as a short day in the app's language. */
export function contestDate(date: string, locale: string): string {
  return dayMonth(date, locale, 'short');
}

/**
 * "1 February" in the reader's language (YYYY-MM-DD, UTC), with the first of the month as an ordinal where the language
 * writes it so (2026-12-10): French "1er février", Italian "1º febbraio", Brazilian Portuguese "1º de fevereiro".
 */
export function dayMonth(date: string, locale: string, month: 'long' | 'short' = 'long'): string {
  const d = new Date(`${date}T12:00:00Z`);
  const s = d.toLocaleDateString(locale, { day: 'numeric', month, timeZone: 'UTC' });
  if (d.getUTCDate() !== 1) return s;
  const l = locale.toLowerCase();
  if (l.startsWith('fr')) return s.replace(/^1(?=\s)/, '1er');
  if (l.startsWith('it') || l === 'pt-br' || l === 'pt') return s.replace(/^1(?=\s)/, '1º');
  return s;
}
