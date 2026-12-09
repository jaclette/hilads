import { shortLeft } from './ContestScreen'

/**
 * The Today banner's words (2026-12-09), the app's bannerText.ts: the server decides the state (GET /contest banner,
 * Contest::bannerState); this turns it into the status line (title + sub), the progress and the action's label, with
 * the countdowns computed here so they tick. Keys: pp.trip.bn.* (+ a few existing pp.trip.* strings).
 */
/** The action's icon: the slim strip shows the action as a round icon button (its words as the label), so the status line stays whole. */
export const ACTION_ICON = {
  notify: 'notifications-outline', invite: 'person-add-outline', join: 'rocket-outline', signup: 'person-add-outline', post: 'camera-outline',
  ranking: 'podium-outline', vote: 'heart-outline', result: 'trophy-outline', elsewhere: 'earth-outline', guess: 'help-circle-outline', seeTrip: 'airplane-outline',
}

const TITLE = { gateTitle: 'trip.gate.title' }
const SUB = { startsIn: 'trip.banner.starts', finalIn: 'trip.banner.finalIn' }
const ACTION = {
  notify: 'trip.cta.notify', invite: 'trip.cta.invite', ranking: 'trip.cta.ranking', elsewhere: 'trip.gate.elsewhere',
  join: 'trip.bn.act.join', signup: 'trip.bn.act.signup', post: 'trip.bn.act.post', vote: 'trip.bn.act.vote', result: 'trip.bn.act.result',
  guess: 'trip.bn.act.guess', seeTrip: 'trip.bn.act.seeTrip',
}
/**
 * "1 February" in the reader's language (YYYY-MM-DD, UTC), with the first of the month as an ordinal where the language
 * writes it so (2026-12-10): French "1er février", Italian "1º febbraio", Brazilian Portuguese "1º de fevereiro".
 */
export function dayMonth(date, locale, month = 'long') {
  const d = new Date(`${date}T12:00:00Z`)
  const s = d.toLocaleDateString(locale, { day: 'numeric', month, timeZone: 'UTC' })
  if (d.getUTCDate() !== 1) return s
  const l = String(locale).toLowerCase()
  if (l.startsWith('fr')) return s.replace(/^1(?=\s)/, '1er')
  if (l.startsWith('it') || l === 'pt-br' || l === 'pt') return s.replace(/^1(?=\s)/, '1º')
  return s
}
const shortDate = (date, locale) => dayMonth(date, locale, 'short')

export function bannerText(b, s, t, lang, now) {
  const prize = s.prize?.title || s.name
  const at = iso => (iso ? Date.parse(iso) : NaN)
  const target = b.countdown === 'start' ? at(s.startsAt) : b.countdown === 'final' ? at(s.finalAt)
    : b.countdown === 'end' ? at(s.endsAt) : b.countdown === 'results' ? at(s.resultsAt) : b.countdown === 'reveal' ? at(s.revealAt) : NaN
  const vars = { ...b.params, prize, time: Number.isFinite(target) ? shortLeft(target - now, t) : '',
                 date: typeof b.params?.date === 'string' ? shortDate(b.params.date, lang) : '' }
  // 'text': a text the server already wrote in my language (the teaser's headline).
  const title = b.title === 'prize' ? prize : b.title === 'text' ? String(b.params?.text ?? '') : t(TITLE[b.title] ?? `trip.bn.${b.title}`, vars)
  const sub = b.sub ? t(SUB[b.sub] ?? `trip.bn.${b.sub}`, vars) : null
  const p = b.progress
  let progress = null
  let count = null
  if (p?.kind === 'bar') progress = { kind: 'bar', fraction: p.max > 0 ? p.value / p.max : 0 }
  else if (p?.kind === 'days') progress = { kind: 'days', day: p.day, total: p.total }
  else if (p?.kind === 'time') {
    // From the close to the announcement; the teaser: from its start to the reveal.
    const from = p.from ? at(p.from) : at(s.endsAt), to = p.to === 'reveal' ? at(s.revealAt) : at(s.resultsAt)
    if (Number.isFinite(from) && Number.isFinite(to) && to > from) progress = { kind: 'bar', fraction: (now - from) / (to - from) }
  } else if (p?.kind === 'count') count = t('trip.live.signedUp', { count: p.count })
  return { title, sub, count, progress, action: b.action ? t(ACTION[b.action]) : null }
}
