import i18n from '@/i18n';
import { api, ApiError } from './client';
import type { MentionSuggestion } from './mentions';
import { requestScoreCelebration } from '@/lib/celebrationQueue';
import { requestFresh } from '@/lib/freshness';
import type {
  DailyBoard, DailyCompared, DailyRates, DailyTour, HiWorldState, Message,
  NearbyPlace,
  DailyArchive,
  DailyCalendar,
  DailyProposal,
  DailyProof,
  PhotoComment,
  DailyProofInput,
  DailySheet,
  DailyTodayProofs,
  DailyTodayCountries,
  DailyToday,
  DailyTwistProposal,
  DailyTwistProposalScreen,
  DailyUserStats,
  DailyVoteState,
} from '@/types';

// Daily Challenge API (docs/daily-challenge/API.md). City ids are the integer
// form the API uses (City.channelId is that integer as a string). Reads send
// the UI language (`locale`): the API returns the founder's translations of
// challenges and twists in it, with the English original alongside.

function locale(): string {
  return i18n.language || 'en';
}

function cityParam(cityId?: string | number | null): number | undefined {
  const n = Number(cityId);
  return Number.isInteger(n) && n > 0 ? n : undefined;
}

/** `here`: a guest's own city (an account's comes from the server), from GPS or an IP guess. */
export async function fetchDailyToday(cityId?: string | number | null,
                                      here?: { cityId: string | number | null; gps: boolean } | null): Promise<DailyToday> {
  return api.get<DailyToday>('/daily/today', { params: {
    cityId: cityParam(cityId), locale: locale(),
    hereId: here ? cityParam(here.cityId) : undefined, hereSource: here ? (here.gps ? 'gps' : 'ip') : undefined,
  } });
}

/** How the world answered: one row per city (SPEC 10.6). Public. */
export async function fetchDailyBoard(date: string, guestId?: string | null): Promise<DailyBoard> {
  const b = await api.get<DailyBoard>(`/daily/challenges/${date}/compare`, { params: { locale: locale(), guestId: guestId ?? undefined } });
  boardCache.set(`${date}|${locale()}`, b);
  return b;
}

// The last Compare board per date (Today prefetches it): the sheet shows it at once, then refreshes.
const boardCache = new Map<string, DailyBoard>();

/** Yesterday around the world (SPEC 10.7): one slide per city of yesterday's challenge. Public. */
export async function fetchDailyTour(opts: { cityId?: string | number | null; guestId?: string | null; date?: string } = {}): Promise<DailyTour> {
  return api.get<DailyTour>('/daily/tour', {
    params: { cityId: cityParam(opts.cityId), guestId: opts.guestId ?? undefined, date: opts.date, locale: locale() },
  });
}

/** The world, compared (SPEC 10.9): comparisons by shared key, last week (Today's carousel) or all time (the Index screen). */
export async function fetchCompared(scope: 'week' | 'all'): Promise<DailyCompared> {
  return api.get<DailyCompared>('/daily/compared', { params: { scope, locale: locale() } });
}

/** The day's reference exchange rates, EUR base (SPEC 10.5). */
export async function fetchDailyRates(): Promise<DailyRates> {
  return api.get<DailyRates>('/daily/rates');
}

/** Today's stories row and mosaic in one call: a day's players' photos grouped by country (`date`: a past day, default today). */
export async function fetchDailyTodayCountries(
  opts: { cityId?: string | number | null; guestId?: string | null; date?: string | null; answers?: boolean } = {},
): Promise<DailyTodayCountries> {
  return api.get<DailyTodayCountries>('/daily/today/countries', {
    params: { date: opts.date ?? undefined, cityId: cityParam(opts.cityId), guestId: opts.guestId ?? undefined, locale: locale(),
              answers: opts.answers ? 1 : undefined },
  });
}

/** The photos I've just viewed (signed in): at most 100 ids per call. */
export async function markDailyProofsSeen(ids: string[]): Promise<void> {
  await api.post('/daily/proofs/seen', { ids });
}

/** Today's proof strip: the scope's proofs (most voted, then newest), total and countries. A city with none falls back to World. order 'new': Today's photos (newest first, players only, up to 60). */
export async function fetchDailyTodayProofs(
  opts: { scope?: 'world' | 'city' | 'cities'; cityId?: string | number | null; limit?: number; guestId?: string | null; order?: 'new' } = {},
): Promise<DailyTodayProofs> {
  return api.get<DailyTodayProofs>('/daily/today/proofs', {
    params: {
      scope:   opts.scope ?? 'world',
      order:   opts.order,
      cityId:  cityParam(opts.cityId),
      limit:   opts.limit ?? 12,
      guestId: opts.guestId ?? undefined,
      locale:  locale(),
    },
  });
}

export async function fetchDailySheet(
  date: string,
  opts: { scope?: 'world' | 'city'; cityId?: string | number | null; before?: number | null; limit?: number; guestId?: string | null } = {},
): Promise<DailySheet> {
  return api.get<DailySheet>(`/daily/challenges/${date}`, {
    params: {
      scope:   opts.scope ?? 'world',
      cityId:  cityParam(opts.cityId),
      before:  opts.before ?? undefined,
      limit:   opts.limit ?? 20,
      guestId: opts.guestId ?? undefined,
      locale:  locale(),
    },
  });
}

export async function fetchDailyArchive(
  opts: { scope?: 'world' | 'city'; cityId?: string | number | null; before?: string | null; limit?: number; guestId?: string | null; theme?: string | null } = {},
): Promise<DailyArchive> {
  return api.get<DailyArchive>('/daily/archive', {
    params: {
      scope:   opts.scope ?? undefined,
      cityId:  cityParam(opts.cityId),
      theme:   opts.theme ?? undefined,
      before:  opts.before ?? undefined,
      limit:   opts.limit ?? 20,
      guestId: opts.guestId ?? undefined,
      locale:  locale(),
    },
  });
}

/** Week strip / month calendar: days from..to (at most 62) with my status, and my streak. */
export async function fetchDailyCalendar(from: string, to: string): Promise<DailyCalendar> {
  return api.get<DailyCalendar>('/daily/calendar', { params: { from, to } });
}

export async function fetchDailyProof(id: string): Promise<DailyProof> {
  return (await api.get<{ proof: DailyProof }>(`/daily/proofs/${id}`, { params: { locale: locale() } })).proof;
}

/** cityFirstToday: no other proof from its city today yet ("You put Saigon on the world map today."). */
export async function createDailyProof(input: DailyProofInput): Promise<{ proof: DailyProof; cityFirstToday: boolean }> {
  const r = await api.post<{ proof: DailyProof; cityFirstToday?: boolean }>('/daily/proofs', input);
  // Its points: the reward screen shows once the photo flow is closed (it waits for a tab).
  requestScoreCelebration();
  // Today's photos, the sheets and the ranks fetch again: back on Today, the new photo is there.
  requestFresh('post');
  return { proof: r.proof, cityFirstToday: !!r.cityFirstToday };
}

/** Hilads places within 100 m of the device, nearest first (the proof's place step). */
export async function fetchNearbyPlaces(lat: number, lng: number): Promise<NearbyPlace[]> {
  return (await api.get<{ items: NearbyPlace[] }>('/daily/places/nearby', { params: { lat: lat.toFixed(6), lng: lng.toFixed(6) } })).items;
}

export async function updateDailyProof(id: string, input: DailyProofInput): Promise<DailyProof> {
  return (await api.patch<{ proof: DailyProof }>(`/daily/proofs/${id}`, input)).proof;
}

export async function deleteDailyProof(id: string): Promise<void> {
  await api.delete(`/daily/proofs/${id}`);
}

/**
 * The device's IANA timezone, sent at each launch (Daily pushes at local time),
 * with the Android channel this build created for Daily pushes (signature sound).
 */
export async function sendDeviceTimezone(timezone: string, guestId?: string | null, pushToken?: string | null,
                                         dailyChannel?: string | null): Promise<void> {
  await api.post('/daily/device', {
    timezone, guestId: guestId ?? undefined, pushToken: pushToken ?? undefined, dailyChannel: dailyChannel ?? undefined,
  });
}

/** The API's machine error code ("already_posted", "moderation_blocked"…), if any. */
export function dailyErrorCode(err: unknown): string | null {
  return err instanceof ApiError && typeof err.body?.code === 'string' ? err.body.code : null;
}

export type DailyReportReason = 'inappropriate' | 'person_without_consent' | 'dangerous' | 'spam' | 'other';

/** Report a visible proof (guests pass their guestId). 409 = already reported. */
export async function reportDailyProof(proofId: string, reasonCode: DailyReportReason, guestId?: string | null): Promise<void> {
  await api.post(`/daily/proofs/${proofId}/report`, { reasonCode, guestId: guestId ?? undefined });
}

// ── Comments on photos ─────────────────────────────────────────────────────

export interface PhotoCommentsPage {
  items:        PhotoComment[];
  hasMore:      boolean;
  commentCount: number;
}

/** A page of a photo's comments, oldest first: the latest, or the ones before a comment id. */
export async function fetchPhotoComments(proofId: string, before?: number | null, guestId?: string | null): Promise<PhotoCommentsPage> {
  return api.get(`/daily/proofs/${proofId}/comments`, { params: { before: before ?? undefined, guestId: guestId ?? undefined } });
}

/** Comment a photo (signed in). Errors: invalid_body, moderation_blocked, invalid_reply, rate_limited, signup_required. */
export async function postPhotoComment(proofId: string, body: string, replyToId?: number | null): Promise<{ comment: PhotoComment; commentCount: number }> {
  return api.post(`/daily/proofs/${proofId}/comments`, { body, replyToId: replyToId ?? undefined });
}

/** @ autocomplete in a photo's comments: its author and thread first. Never throws. */
export async function fetchPhotoMentionSuggestions(proofId: string, q: string): Promise<MentionSuggestion[]> {
  try {
    const data = await api.get<{ suggestions?: MentionSuggestion[] }>(`/daily/proofs/${proofId}/mention-suggestions`, { params: { q } });
    return data.suggestions ?? [];
  } catch {
    return [];
  }
}

export async function deletePhotoComment(commentId: number): Promise<{ commentCount: number }> {
  return api.delete(`/daily/comments/${commentId}`);
}

/** Edit my comment: same checks as a new one (422 moderation_blocked / invalid_body, 429, 404 when hidden or gone). */
export async function editPhotoComment(commentId: number, body: string): Promise<{ comment: PhotoComment }> {
  return api.patch(`/daily/comments/${commentId}`, { body });
}

export async function likePhotoComment(commentId: number, on: boolean): Promise<{ likeCount: number; myLike: boolean }> {
  return on ? api.post(`/daily/comments/${commentId}/like`, {}) : api.delete(`/daily/comments/${commentId}/like`);
}

export type PhotoCommentReportReason = 'inappropriate' | 'harassment' | 'spam' | 'other';

/** Report a comment (guests pass their guestId). 409 = already reported. */
export async function reportPhotoComment(commentId: number, reasonCode: PhotoCommentReportReason, guestId?: string | null): Promise<void> {
  await api.post(`/daily/comments/${commentId}/report`, { reasonCode, guestId: guestId ?? undefined });
}

export interface DailyVoteResult {
  voted:            boolean;
  votesLeft:        number;
  voteCount:        number;
  validatedByLocal: boolean;
}

/** Vote for a proof (3 per challenge). Voting twice is a no-op. */
/** Share my approved photo of today in Hi World (2026-12-26): one World message, once a day, accounts only. */
export async function shareDailyProofInHiWorld(proofId: string): Promise<{ message: Message; state: HiWorldState }> {
  return api.post<{ message: Message; state: HiWorldState }>(`/daily/proofs/${proofId}/hi-world`, {});
}

export async function voteDailyProof(proofId: string): Promise<DailyVoteResult> {
  return api.post<DailyVoteResult>(`/daily/proofs/${proofId}/vote`, {});
}

export interface DailyVoter {
  id:          string;
  username:    string;
  displayName: string | null;
  photoUrl:    string | null;
  city:        string | null;
  isLocal:     boolean;
  /** 2026-12-21: the flag, my own like, my wave state with them (absent on an older backend). */
  country?:    string | null;
  isMe?:       boolean;
  wave?:       import('./members').WaveState;
}

export interface DailyLikers { total: number; items: (DailyVoter & { wave: import('./members').WaveState })[] }

/** Who liked a photo, newest first (any photo since 2026-12-21; guests pass their guest id for their blocks). */
export async function fetchDailyLikers(proofId: string, guestId?: string | null): Promise<DailyLikers> {
  const r = await api.get<{ total?: number; items: DailyVoter[] }>(`/daily/proofs/${proofId}/voters`, { params: { guestId: guestId ?? undefined } });
  const items = r.items.map(v => ({ ...v, wave: v.wave ?? 'none' as const }));
  return { total: r.total ?? items.length, items };
}

/** Withdraw my vote (gives it back) while the challenge is open. */
export async function unvoteDailyProof(proofId: string): Promise<DailyVoteResult> {
  return api.delete<DailyVoteResult>(`/daily/proofs/${proofId}/vote`);
}

/** Up to 50 approved proofs in the order given (a group card's gallery). */
export async function fetchDailyProofsByIds(ids: string[], guestId?: string | null): Promise<DailyProof[]> {
  return (await api.get<{ items: DailyProof[] }>('/daily/proofs', {
    params: { ids: ids.join(','), guestId: guestId ?? undefined, locale: locale() },
  })).items;
}

/** Live vote state of up to 50 proofs (channel cards), plus my votes left today. */
export async function fetchDailyProofStates(ids: string[], guestId?: string | null): Promise<{
  items: Record<string, DailyVoteState>; myVotes: { used: number; left: number } | null;
}> {
  return api.get('/daily/proofs/state', { params: { ids: ids.join(','), guestId: guestId ?? undefined } });
}

/** Propose a Daily Challenge (signed in; one pending at a time). */
export async function proposeChallenge(input: { text: string; theme: string; why?: string; twistText?: string }): Promise<DailyProposal> {
  return (await api.post<{ proposal: DailyProposal }>('/daily/proposals', input)).proposal;
}

/** My challenge and Local Twist proposals, newest first. */
export async function fetchMyProposals(): Promise<{ items: DailyProposal[]; maxPending: number }> {
  return api.get('/daily/proposals/mine', { params: { locale: locale() } });
}

/** Withdraw my pending challenge proposal. */
export async function withdrawProposal(id: string): Promise<void> {
  await api.delete(`/daily/proposals/${id}`);
}

/** Daily Challenge profile stats (signed-in viewers only). */
/** My Daily Challenge photos, newest first (Passport's "My photos"). */
export async function fetchMyDailyPhotos(): Promise<DailyProof[]> {
  return (await api.get<{ items: DailyProof[] }>('/me/daily-photos', { params: { locale: locale() } })).items;
}

export async function fetchUserDaily(userId: string): Promise<DailyUserStats> {
  return api.get<DailyUserStats>(`/users/${userId}/daily`, { params: { locale: locale() } });
}

/** A face-off (V6): every challenge a user and a city both played, my photo vs the city's best. */
export interface RivalDuel { date: string; challenge: { text: string; theme: string | null }; mine: DailyProof; theirs: DailyProof; winner: 'me' | 'them' | 'tie' }
export interface RivalFaceoff {
  city: { id: number; name: string; country: string | null };
  score: { me: number; them: number };
  duels: RivalDuel[];
  playedToday: boolean;
  date: string;
}
export async function fetchRivalFaceoff(userId: string, cityId: number): Promise<RivalFaceoff> {
  return api.get<RivalFaceoff>(`/users/${userId}/daily/rivals/${cityId}`, { params: { locale: locale() } });
}

/** Tomorrow's Local Twist proposal screen (signed in). */
export async function fetchTwistProposal(): Promise<DailyTwistProposalScreen> {
  return api.get<DailyTwistProposalScreen>('/daily/twist-proposal', { params: { locale: locale() } });
}

/** Propose tomorrow's Local Twist for my city (locals of a live city, one per day). */
export async function proposeTwist(text: string): Promise<DailyTwistProposal> {
  return (await api.post<{ proposal: DailyTwistProposal }>('/daily/twist-proposal', { text })).proposal;
}

/** Edit my proposal while open and not picked. */
export async function editTwistProposal(text: string): Promise<DailyTwistProposal> {
  return (await api.patch<{ proposal: DailyTwistProposal }>('/daily/twist-proposal', { text })).proposal;
}

/** Withdraw my proposal while open and not picked. */
export async function withdrawTwistProposal(): Promise<void> {
  await api.delete('/daily/twist-proposal');
}

/** A season (scoring v2): the calendar month of the challenges; ends at the drop of the 1st (endsAt, ISO UTC). */
export type Season = { key: string; startsOn: string; endsOn: string; endsAt: string; daysLeft: number; pre: boolean };
/**
 * The scoring rules (GET /daily/points, config/scoring.php on the server): the "How it works" screen, the
 * Passport's points sheet. The v2 fields are absent on an older server.
 */
export type DailyPoints = {
  proof: number; vote: number; top: [number, number, number]; minVotesToWin: number;
  v2?: boolean; perfectWeek?: number; friendJoined?: number; crewBonus?: number; invitesPerSeason?: number; crewSize?: number;
  /** The day's places 4 to 10, once the server pays them (the day's top 10): points each, photos a day needs. Absent = top 3 only. */
  top10?: { points: number; minPhotos: number };
  season?: Season;
};
export async function fetchDailyPoints(): Promise<DailyPoints> {
  return api.get<DailyPoints>('/daily/points');
}

// ── The day's winner sets a challenge (2026-12-22) ──────────────────────────

export type WinnerRight = {
  id: string;
  status: 'open' | 'redo' | 'sent' | 'approved';
  place: 1 | 2;
  winDate: string;
  targetDate: string;
  /** Unix seconds: the right ends (open / redo). */
  deadline: number | null;
  /** "Ask for another idea": the back office's message. */
  message: string | null;
  /** The sentence I sent (sent / approved). */
  text: string | null;
  /** The full-screen celebration hasn't been shown yet. */
  celebrate: boolean;
  photo: { id: string; thumbUrl: string | null; voteCount: number } | null;
  /** Admin › Proposals' preview on a tester's phone (id 'preview'): nothing is recorded, no events. */
  preview?: boolean;
};
export type WinnerLive = { date: string; challengeId: string; photos: number; countries: number };
export type WinnerState = { right: WinnerRight | null; live: WinnerLive | null };

export function fetchWinner(): Promise<WinnerState> {
  return api.get<WinnerState>('/daily/winner');
}
export async function markWinnerSeen(id: string): Promise<void> {
  await api.post('/daily/winner/seen', { id });
}
/** The form was opened, and from where (Admin › Proposals marks winners who never opened it). */
export async function markWinnerFormOpened(id: string, from: string): Promise<void> {
  await api.post('/daily/winner/opened', { id, from }).catch(() => {});
}
/** locale (2026-12-23): the language the winner wrote in, for the translations at approval. */
export function sendWinnerChallenge(input: { id: string; theme: string; text: string; locale?: string }): Promise<WinnerState> {
  return api.post<WinnerState>('/daily/winner/challenge', input);
}

/** "Remind me later" (Today's how-it-works sheet): today's evening reminder for me, within the push cap. Restored with
 *  the old first-photo path (2026-12-25, revert of 04efb3ec6). */
export async function remindMeLater(): Promise<{ queued: boolean }> {
  return api.post<{ queued: boolean }>('/daily/remind-me', {});
}
