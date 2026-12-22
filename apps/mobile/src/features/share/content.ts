import i18n from '@/i18n';
import { BASE_URL, sharePrefix } from '@/constants';
import { localizeCityName, shortCityName } from '@/i18n/cityName';
import { themeName } from '@/features/daily/themes';
import { answerText } from '@/features/compare/format';
import type { Spot } from '@/api/spots';
import type { DailyChallenge, DailyProof, DailyThemeKey } from '@/types';
import { eventFeatureNow } from '@/features/event/seasonal';

type City = { name: string | null; country?: string | null } | null;

/**
 * What a share sends (SPEC 9.14): the card's content and the link.
 * proof = my proof (hilads.live/p/{id}), spot = a place (/s/{id}),
 * today = today's challenge, "Challenge a friend" (/today).
 */
type ThemeKey = DailyThemeKey | 'special';

export type ShareContent =
  | { type: 'proof'; id: string; photoUrl: string; theme: ThemeKey | null; themeLabel?: string | null; text: string; city: City; username: string | null;
      /** Dual photo: the selfie drawn as an inset in a corner of the photo. */
      selfieUrl?: string | null;
      /** Event mode: a photo of the live event's days gets its share frame (e.g. "halloween"). */
      eventKey?: string | null;
      rank: { rank: number; city: string | null } | null;
      /** The card's rank line instead of "#1 in Saigon" (the points reward: "I'm #1 in Saigon today"). */
      rankText?: string | null;
      /** The photo's challenge date, votes and the share card's question (the challenge's, else the apps' default). */
      date?: string; voteCount?: number; shareQuestion?: string | null;
      /** Today's question and my answer, for the share line (COPY.md). */
      question?: string | null; answer?: string | null;
      /** The challenge is over (its results are out): the Result card is offered (else not). */
      resultsOut?: boolean;
      /** My caption (the card's big line when there is no answer) and when the challenge closes (unix s: "9h left"). */
      caption?: string | null; endsAt?: number | null;
      /** My invite code: the shared link carries it (?ref=), so a friend who signs up from it counts for me. */
      refCode?: string | null }
  | { type: 'spot'; id: string; photoUrl: string | null; theme: ThemeKey | null; name: string; city: City; by: string | null }
  | { type: 'today'; photoUrl: string | null; theme: ThemeKey | null; themeLabel?: string | null; date?: string; text: string; city: City;
      /** "Answer for Saigon with me on Hilads." (SPEC 9.16) instead of the challenge line. */
      represent?: boolean;
      /** A day's winner's challenge (2026-12-22): "Challenge by @anh · 14 photos so far" under the challenge. */
      byline?: string | null }
  /** My passport (V3 polish 6): my photo, @username, my city, my stamps there and my stats; links to Hilads. */
  | { type: 'passport'; photoUrl: string | null; theme: null; themeLabel?: null; text: string; city: City; username: string | null;
      stamps: DailyThemeKey[]; earned: boolean; stats: { cities: number; photos: number; likes: number };
      /** The postcard (2026-12-03): my three most-liked public photos with their theme, Local / Exploring. */
      photos: { url: string; theme: string | null; label: string | null }[]; local: boolean;
      /** The link: my public passport (hilads.live/pp/<username>), or the city's page when I'm hidden from member lists. */
      link: string | null;
      /** One extra line for the viewer above the footer ("How many can you get in your city?"). */
      ask?: boolean;
      /** The card city's Local Pass tier key (2026-12-03): its short word on the card. */
      tier?: string | null }
  /** The Launch Season (contest): the prize, my rank / points or "I'm in", the deadline; links to my invite link (a friend who joins counts for me). */
  | { type: 'contest'; photoUrl: string | null; theme: null; themeLabel?: null; text: string; city: null; link: string; isTest: boolean;
      /** The campaign's name (Admin), in every share line. */
      name?: string;
      subtitle: string; when: string; username: string | null; rank: number | null; points: number | null;
      /** The Boarding share (the players' goal as seats on a flight): "186 / 500 seats taken. Grab yours"; null = my rank card. */
      boarding?: { players: number; threshold: number; showCount: boolean; reached?: boolean } | null }
  /** The guessing teaser (2026-12-10): my guess (before the reveal) or "I guessed it" (after); links to /join. */
  | { type: 'teaser'; photoUrl: null; theme: null; themeLabel?: null; city: null; text: string; guess: string | null;
      answer: string | null; right: boolean | null; date: string | null }
  /** A comparison of the Hilads Index (SPEC 10.9): its question, then one line per city ("Saigon · €1.20"); links to its latest day. */
  | { type: 'index'; photoUrl: string | null; theme: ThemeKey | null; themeLabel?: string | null; date: string; text: string; city: null;
      lines: { country: string | null; city: string; value: string }[] };

/** The live event's key when its share frame is on and the photo is of its days (else null). */
function eventShareKey(date: string): string | null {
  const ev = eventFeatureNow('shareFrame');
  return ev && date >= ev.event.start && date <= ev.event.end ? ev.key : null;
}

/** My proof: its photo, the challenge, its city, my username and its podium rank (world first, else city). */
export function proofShare(proof: DailyProof, challenge: DailyChallenge): ShareContent {
  const world = proof.worldRank !== null && proof.worldRank <= 3 ? proof.worldRank : null;
  const city = proof.cityRank !== null && proof.cityRank <= 3 ? proof.cityRank : null;
  return {
    type: 'proof', id: proof.id, photoUrl: proof.photoUrl, selfieUrl: proof.selfieUrl ?? null, theme: challenge.theme?.key ?? null, text: challenge.text,
    eventKey: eventShareKey(proof.date),
    date: proof.date, voteCount: proof.voteCount, shareQuestion: challenge.shareQuestion ?? null,
    themeLabel: challenge.theme ? themeName(challenge.theme.key, { special: challenge.special, city: proof.city?.name }) : null,
    city: proof.city, username: proof.user.username ?? null,
    rank: world ? { rank: world, city: null } : city && proof.city?.name ? { rank: city, city: proof.city.name } : null,
    question: challenge.compare?.question ?? null,
    answer: proof.answer ? answerText(proof.answer, i18n.language) : null,
    resultsOut: !challenge.isActive,
    caption: proof.caption?.trim() || null,
    endsAt: challenge.isActive ? challenge.endsAt : null,
  };
}

export function spotShare(spot: Spot): ShareContent {
  return {
    type: 'spot', id: spot.id, photoUrl: spot.cover.photoUrl ?? spot.cover.thumbUrl, theme: spot.themes[0] ?? null,
    name: spot.name, city: spot.city, by: spot.cover.by ?? null,
  };
}

export function todayShare(challenge: DailyChallenge, city: City): ShareContent {
  return {
    type: 'today', photoUrl: challenge.coverUrl ?? null, theme: challenge.theme?.key ?? null, date: challenge.date, text: challenge.text, city,
    themeLabel: challenge.theme ? themeName(challenge.theme.key, { special: challenge.special, city: city?.name }) : null,
  };
}

/** Invite to answer for a city (SPEC 9.16): today's card and link, "Answer for Saigon with me on Hilads." */
export function representShare(challenge: DailyChallenge, city: NonNullable<City>): ShareContent {
  return { ...todayShare(challenge, city), represent: true } as ShareContent;
}

/**
 * The link, in the sharer's language (/fr/p/..., English unprefixed). My
 * photo's link names who shared it and their city (?from=anh&city=Saigon):
 * the landing page says "@anh played for Saigon".
 */
export function shareUrl(c: ShareContent): string {
  if (c.type === 'contest') return c.link;
  if (c.type === 'teaser') return `${BASE_URL}${sharePrefix()}/join?utm_source=share&utm_medium=guess&utm_campaign=launch_season`;
  const path = c.type === 'proof' ? `/p/${c.id}` : c.type === 'spot' ? `/s/${c.id}` : c.type === 'index' ? `/d/${c.date}`
    : c.type === 'passport' ? '/' : '/today';
  if (c.type === 'passport' && c.link) return c.link;
  const url = `${BASE_URL}${sharePrefix()}${path}`;
  if (c.type !== 'proof') return url;
  const q = [c.username ? `from=${encodeURIComponent(c.username)}` : null,
             c.city?.name ? `city=${encodeURIComponent(shortCityName(c.city.name))}` : null,
             c.refCode ? `ref=${encodeURIComponent(c.refCode)}` : null].filter(Boolean);
  return q.length ? `${url}?${q.join('&')}` : url;
}

/** Any approved photo's public page (hilads.live/p/{id}), in the sharer's language. */
export function proofUrl(id: string): string {
  return `${BASE_URL}${sharePrefix()}/p/${id}`;
}

/** The line that goes with the link (never containing it). */
export function shareText(c: ShareContent): string {
  const t = (key: string, opts?: Record<string, unknown>) => i18n.t(`share.${key}`, { ns: 'daily', ...opts });
  if (c.type === 'contest') {
    const name = c.name || i18n.t('contest.title', { ns: 'me' });
    if (c.boarding) {
      if (!c.boarding.showCount) return i18n.t('trip.board.shareTextFirst', { ns: 'me', name });
      return c.boarding.threshold > 0
        ? i18n.t('trip.board.shareText', { ns: 'me', name, players: c.boarding.players, threshold: c.boarding.threshold })
        : i18n.t('trip.board.shareTextOnBoard', { ns: 'me', name, count: c.boarding.players });
    }
    return c.rank
      ? i18n.t('contest.shareRank', { ns: 'me', name, rank: c.rank, prize: c.text })
      : i18n.t('contest.shareJoin', { ns: 'me', name, prize: c.text });
  }
  if (c.type === 'teaser') {
    return c.right && c.answer
      ? i18n.t('trip.teaser.shareTextWon', { ns: 'me', answer: c.answer })
      : i18n.t('trip.teaser.shareText', { ns: 'me', guess: c.guess ?? '' });
  }
  if (c.type === 'proof' && c.rankText) {
    // The points reward: "I'm #1 in Saigon today 🏆" before the usual line.
    return `${c.rankText} 🏆 ${shareText({ ...c, rankText: null })}`;
  }
  if (c.type === 'proof') {
    // "How do locals say cheers? In Saigon: Một, hai, ba, dzô! And in your city? Play local. Compare global."
    const city = c.city?.name ? shortCityName(c.city.name) : null;
    if (!city) return c.text;
    if (c.question && c.answer) return t('textProof', { question: c.question, city, answer: c.answer });
    // "I played for Saigon on Hilads: Find a fruit locals love. What's YOUR city's answer?"
    return t('textProofAsk', { city, challenge: c.text, question: c.shareQuestion || t('card.question') });
  }
  if (c.type === 'spot') {
    return c.city?.name ? t('textSpotCity', { name: c.name, city: localizeCityName(c.city.name) }) : t('textSpot', { name: c.name });
  }
  if (c.type === 'passport') {
    return c.city?.name ? t('textPassport', { city: shortCityName(c.city.name) }) : t('textPassportNoCity');
  }
  if (c.type === 'index') {
    // "How much is a drink? Saigon ₫30,000 · Lisbon ₫49,400"
    return `${c.text} ${c.lines.map(l => `${l.city} ${l.value}`).join(' · ')}`;
  }
  if (c.represent && c.city?.name) {
    return i18n.t('represent.share', { ns: 'daily', city: shortCityName(c.city.name) });
  }
  return t('textToday', { challenge: c.text });
}
