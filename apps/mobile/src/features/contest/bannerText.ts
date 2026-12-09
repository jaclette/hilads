import type { TFunction } from 'i18next';
import type { ContestBanner, ContestSeason } from './contest';
import { contestDate } from './contest';
import { shortLeft } from './Countdown';

/**
 * The Today banner's words (2026-12-09): the server decides the state (Contest::bannerState, the same on the web);
 * this turns it into the status line (title + sub), the progress and the action's label, in the app's language, with
 * the countdowns computed here so they tick. Keys: trip.bn.* (+ a few existing trip.* strings).
 */
/** The action's icon: the slim strip shows the action as a round icon button (its words as the label), so the status line stays whole. */
export const ACTION_ICON: Record<string, string> = {
  notify: 'notifications-outline', invite: 'person-add-outline', join: 'rocket-outline', signup: 'person-add-outline', post: 'camera-outline',
  ranking: 'podium-outline', vote: 'heart-outline', result: 'trophy-outline', elsewhere: 'earth-outline', guess: 'help-circle-outline', seeTrip: 'airplane-outline',
}

export type BannerProgress = { kind: 'bar'; fraction: number } | { kind: 'days'; day: number; total: number };

const TITLE: Record<string, string> = { gateTitle: 'trip.gate.title' };
const SUB: Record<string, string> = { startsIn: 'trip.banner.starts', finalIn: 'trip.banner.finalIn' };
const ACTION: Record<string, string> = {
  notify: 'trip.cta.notify', invite: 'trip.cta.invite', ranking: 'trip.cta.ranking', elsewhere: 'trip.gate.elsewhere',
  join: 'trip.bn.act.join', signup: 'trip.bn.act.signup', post: 'trip.bn.act.post', vote: 'trip.bn.act.vote', result: 'trip.bn.act.result',
  guess: 'trip.bn.act.guess', seeTrip: 'trip.bn.act.seeTrip',
};

export function bannerText(b: ContestBanner, s: ContestSeason, t: TFunction, lang: string, now: number): {
  title: string; sub: string | null; count: string | null; progress: BannerProgress | null; action: string | null;
} {
  const prize = s.prize?.title || s.name;
  const at = (iso?: string | null) => (iso ? Date.parse(iso) : NaN);
  const target = b.countdown === 'start' ? at(s.startsAt) : b.countdown === 'final' ? at(s.finalAt)
    : b.countdown === 'end' ? at(s.endsAt) : b.countdown === 'results' ? at(s.resultsAt) : b.countdown === 'reveal' ? at(s.revealAt) : NaN;
  const vars: Record<string, unknown> = {
    ...b.params, prize,
    time: Number.isFinite(target) ? shortLeft(target - now, t) : '',
    date: typeof b.params.date === 'string' ? contestDate(b.params.date, lang) : '',
  };
  // 'text': a text the server already wrote in my language (the teaser's headline).
  const title = b.title === 'prize' ? prize : b.title === 'text' ? String(b.params.text ?? '') : t(TITLE[b.title] ?? `trip.bn.${b.title}`, vars);
  const sub = b.sub ? t(SUB[b.sub] ?? `trip.bn.${b.sub}`, vars) : null;
  const p = b.progress;
  let progress: BannerProgress | null = null;
  let count: string | null = null;
  if (p?.kind === 'bar') progress = { kind: 'bar', fraction: p.max > 0 ? p.value / p.max : 0 };
  else if (p?.kind === 'days') progress = { kind: 'days', day: p.day, total: p.total };
  else if (p?.kind === 'time') {
    // From the close to the announcement; the teaser: from its start to the reveal.
    const from = p.from ? at(p.from) : at(s.endsAt), to = p.to === 'reveal' ? at(s.revealAt) : at(s.resultsAt);
    if (Number.isFinite(from) && Number.isFinite(to) && to > from) progress = { kind: 'bar', fraction: (now - from) / (to - from) };
  } else if (p?.kind === 'count') count = t('trip.live.signedUp', { count: p.count });
  return { title, sub, count, progress, action: b.action ? t(ACTION[b.action]) : null };
}
