import { createPortal } from 'react-dom'
import i18next from 'i18next'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { useTranslation } from 'react-i18next'
import BackButton from '../BackButton'
import AvatarWithFlag from '../AvatarWithFlag'
import Icon from '../Icon'
import HalongArt from './HalongArt'
import { mediumUrl } from '../../lib/imageThumb'
import { fetchContest, fetchContestRanking, fetchCrew, joinContest, notifyContest } from '../../api'
import { shareLink } from '../../lib/shareLink'
import { track } from '../../lib/analytics'
import { ordinal } from '../../lib/ordinal'

const useT = () => useTranslation('profile', { keyPrefix: 'pp' })

// ISO 3166-1 alpha-2, for the join form's country list (names from Intl in the visitor's language).
const COUNTRIES = ('AD AE AF AG AI AL AM AO AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ ' +
  'DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GT GU GW GY HK HN HR HT HU ID IE IL IM IN IQ IR IS IT JE JM JO JP ' +
  'KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ ' +
  'OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TG TH TJ TK TL TM TN TO TR TT TV TW TZ ' +
  'UA UG US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW').split(' ')

// ── Excluded countries (2026-12-09) ───────────────────────────────────────────
// Where this person seems to live is in the season's list (the server's countryGate): "not available in your country"
// instead of Join / "I'm in". "I live elsewhere" brings them back for this page's life; the declaration at join decides.
let livesElsewhere = false
const elsewhereListeners = new Set()
export function useCountryGate(data) {
  const [away, setAway] = useState(livesElsewhere)
  useEffect(() => { elsewhereListeners.add(setAway); return () => { elsewhereListeners.delete(setAway) } }, [])
  const country = data?.countryGate?.country ?? null
  return { gated: !!country && !away, country, liveElsewhere: () => { livesElsewhere = true; elsewhereListeners.forEach(l => l(true)) } }
}

export function CountryGateCard({ country, t, i18n, onElsewhere }) {
  return (
    <section className="tr-card ls-gate" data-testid="trip-country-gate">
      <Icon name="earth-outline" size={28} />
      <h3 className="tr-card-title">{t('trip.gate.title')}</h3>
      <p className="tr-muted">{t('trip.gate.text', { country: countryName(country, i18n.language) })}</p>
      <button type="button" className="ls-link" onClick={onElsewhere}>{t('trip.gate.elsewhere')} <Icon name="chevron-forward" size={14} /></button>
    </section>
  )
}

export function countryName(code, locale) {
  try { return new Intl.DisplayNames([locale], { type: 'region' }).of(code) ?? code } catch { return code }
}

const shortDate = (date, locale) => new Date(`${date}T12:00:00Z`).toLocaleDateString(locale, { day: 'numeric', month: 'short' })
const reduced = () => typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

/** The countdown of a season's phase: start (take-off), final week, end. */
/** The players' goal (the trip unlocks at it), null = none: the prize is unconditional (an older API sends only threshold). */
export function contestGoal(counter) {
  if (!counter) return null
  if (counter.goal !== undefined) return counter.goal
  return counter.threshold > 0 ? counter.threshold : null
}

/** The campaign's one name, from Admin › Launch Season (its season "Name"), everywhere: sign-up, join, share, tab
 *  (critique 2026-11-29). "Launch Trip" only while nothing has loaded. */
export function campaignName(s, t) {
  return s?.name?.trim() || t('contest.title')
}

/** The fallback prize, only when Admin has set one: never the placeholder promised as if it existed
 *  (critique 2026-11-29). An older API (no fallbackSet) keeps its text. */
export function fallbackOf(s) {
  return s.fallbackSet === false ? null : (s.fallbackPrize?.trim() || null)
}

/** The trip's condition, said up front wherever the trip is promised (critique 2026-11-29): null when
 *  the prize is unconditional (no goal) or the goal is reached. */
/**
 * The live count (2026-12-07, the owner's states; the app's liveCount and /join). Before the start, the "I'm in" count: "Be one
 * of the first to sign up", from countFrom (Admin, default 10) "Already 24 signed up for the start. Join them.". During the
 * season, the players counter (players with the required approved photos, never "signed up"): "Be one of the first players",
 * from countFrom "Already 24 players in the race", from showFrom (default 50) the bar and "314 to go to unlock the trip", once
 * reached "500 players: trip unlocked!". goalLine: the goal itself, for titles.
 */
export function liveCount(s, counter, t) {
  const goal = contestGoal(counter)
  const upcoming = s?.phase === 'upcoming'
  const countFrom = counter?.countFrom ?? 10
  const barFrom = counter?.showFrom ?? 50
  const players = counter?.players ?? 0
  const reached = goal !== null && !upcoming && (!!counter?.reached || players >= goal)
  const remaining = goal === null ? 0 : Math.max(0, goal - players)
  const showBar = !upcoming && goal !== null && !reached && players >= countFrom && players >= barFrom
  const signed = counter?.signedUp ?? 0
  const line = upcoming
    ? (signed >= countFrom ? t('trip.live.signedUp', { count: signed }) : t('trip.live.firstSignup'))
    : reached ? t('trip.live.reached', { count: goal })
    : players >= countFrom ? t('trip.live.inRace', { count: players }) : t('trip.board.first')
  const toGo = showBar ? t('trip.live.toGo', { count: remaining }) : null
  const goalLine = goal === null ? null : reached ? t('trip.live.reached', { count: goal }) : t('trip.unlock.at', { goal })
  return { goal, upcoming, reached, showBar, line, toGo, goalLine, pct: goal ? Math.min(1, players / Math.max(1, goal)) : 1, counted: !upcoming && players >= countFrom }
}

/** The goal line for titles and the row under the ticket. */
export function unlockLine(counter, t, s = null) {
  return liveCount(s, counter, t).goalLine
}

/** The Trip line under the prize (hero): the live count, and "314 to go to unlock the trip" from the bar threshold. */
export function prizeCondition(s, counter, t) {
  if (!counter || (contestGoal(counter) === null && s?.phase !== 'upcoming')) return null
  const l = liveCount(s, counter, t)
  return [l.line, l.toGo].filter(Boolean).join('. ').replace(/\.\./g, '.')
}

export function countdownTarget(s) {
  const pick = s.phase === 'upcoming' ? { at: Date.parse(s.startsAt ?? ''), label: 'cdStarts' }
    : s.phase === 'season' ? { at: Date.parse(s.finalAt ?? ''), label: 'cdFinal' }
    : s.phase === 'final' ? { at: Date.parse(s.endsAt ?? ''), label: 'cdEnds' } : null
  return pick && Number.isFinite(pick.at) ? pick : null
}

export function useNow(ms) {
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => { const id = setInterval(() => setNow(Date.now()), ms); return () => clearInterval(id) }, [ms])
  return now
}

export function shortLeft(msLeft, t) {
  const m = Math.max(0, Math.floor(msLeft / 60000))
  const d = Math.floor(m / 1440), h = Math.floor((m % 1440) / 60), mm = m % 60
  if (d > 0) return t('contest.dur.dh', { d, h })
  if (h > 0) return t('contest.dur.hm', { h, m: mm })
  return t('contest.dur.m', { m: Math.max(1, mm) })
}

/**
 * "now" for a live countdown: every second while the tab is visible; with reduced motion, no
 * ticking seconds (every 30 s, `seconds` false: days / hours / minutes only); paused when hidden.
 */
export function useLiveNow() {
  const [now, setNow] = useState(() => Date.now())
  const [visible, setVisible] = useState(() => typeof document === 'undefined' || document.visibilityState !== 'hidden')
  const still = reduced()
  useEffect(() => {
    const on = () => setVisible(document.visibilityState !== 'hidden')
    document.addEventListener('visibilitychange', on)
    return () => document.removeEventListener('visibilitychange', on)
  }, [])
  useEffect(() => {
    if (!visible) return undefined
    setNow(Date.now())
    const id = setInterval(() => setNow(Date.now()), still ? 30000 : 1000)
    return () => clearInterval(id)
  }, [visible, still])
  return { now, seconds: !still }
}

/** The departure-board countdown, ticking live while visible; `compact` (the Today banner): no label, smaller tiles. */
export function CountdownBoard({ target, compact = false }) {
  const { t } = useT()
  const { now, seconds } = useLiveNow()
  const left = Math.max(0, Math.floor((target.at - now) / 1000))
  const parts = [[Math.floor(left / 86400), t('contest.cdDays')], [Math.floor((left % 86400) / 3600), t('contest.cdHours')],
                 [Math.floor((left % 3600) / 60), t('contest.cdMin')]]
  if (seconds) parts.push([left % 60, t('contest.cdSec')])
  return (
    <div className={`ls-countdown${compact ? ' ls-countdown--compact' : ''}`} role="timer" aria-label={`${t(`contest.${target.label}`)} ${shortLeft(target.at - now, t)}`}>
      {!compact && <small>{t(`contest.${target.label}`)}</small>}
      <div className="ls-tiles">{parts.map(([v, u], i) => <span key={i} className="ls-tile"><b>{String(v).padStart(2, '0')}</b><small>{u}</small></span>)}</div>
    </div>
  )
}

/** Ranks 2..N of the final week each win a souvenir, when the season has it on (Admin › Launch Season). */
export function SouvenirLine({ souvenir }) {
  const { t } = useT()
  if (!souvenir) return null
  return <p className="ls-souvenir"><Icon name="gift" size={18} /><span>{souvenir.text || t('contest.souvenirLine', { to: souvenir.to })}</span></p>
}

/** Share: my invite link (a friend who joins counts for me) and the line; the web shares the link. */
function useShare(data, account) {
  const { t } = useT()
  return async () => {
    const s = data?.season
    if (!s) return
    let path = '/today'
    if (account) { try { path = `/today?ref=${(await fetchCrew()).code}` } catch { /* plain link */ } }
    path += `${path.includes('?') ? '&' : '?'}utm_campaign=launch_season`
    const me = data.me?.joined ? data.me : null
    const final = ['final', 'over'].includes(s.phase)
    const rank = final ? me?.finalRank : me?.seasonRank
    const prize = s.prize?.title || s.name
    shareLink({ type: 'contest', path, source: 'launch_season',
      text: rank ? t('contest.shareRank', { rank, prize, name: campaignName(s, t) }) : t('contest.shareJoin', { prize, name: campaignName(s, t) }) })
  }
}

const dayBefore = (date) => { const d = new Date(`${date}T12:00:00Z`); d.setUTCDate(d.getUTCDate() - 1); return d.toISOString().slice(0, 10) }

/**
 * "How to win" (2026-12-07, the owner's three steps; the app's HowToWin and /join): 1. Play every day. 2. Qualify for the final
 * week (only with a final-week photo requirement). 3. Finish first, with what the prize includes (the season's prize subtitle).
 * Then two boxes of the same size: the players' goal with what the winner gets below it, and "Join by {{date}}" while possible.
 */
export function HowToWin({ s, goal = null, reached = false }) {
  const { t, i18n } = useT()
  const d = x => shortDate(x, i18n.language)
  const min = s.finalWeekMinPhotos ?? 0
  const p = s.points
  const dest = (s.tab?.destination || '').trim()
  let summary = (s.prize?.subtitle || '').trim()
  if (summary && !/[.!?。！？]$/.test(summary)) summary += '.'
  const steps = [
    ['camera-outline', t('trip.how.playTitle'), t('trip.how.playText', { play: p?.play ?? 10, top1: p?.podium?.[0] ?? 30, top2: p?.podium?.[1] ?? 20, top3: p?.podium?.[2] ?? 10 }), false],
    min > 0 ? ['images-outline', t('trip.how.qualifyTitle'), t('trip.how.qualifyText', { photos: t('trip.how.photos', { count: min }), date: d(s.finalWeekStart) }).replace(/\.\.$/, '.'), false] : null,
    ['trophy-outline', t('trip.how.winTitle'), dest ? (summary ? t('trip.how.winText', { destination: dest, summary }) : t('trip.how.winTextShort', { destination: dest })) : '', true],
  ].filter(Boolean)
  const fallback = fallbackOf(s)
  const unlock = goal === null ? null : reached ? t('trip.unlock.reached')
    : fallback ? t('trip.how.unlockBox', { goal, prize: fallback }) : t('trip.how.unlockBoxShort', { goal })
  const joinBy = min > 0 && s.lastJoinDate && (!s.today || s.today <= s.lastJoinDate) && s.phase !== 'final' ? t('contest.joinBy', { date: d(s.lastJoinDate) }) : null
  return (
    <>
      <ol className="ls-steps">
        {steps.map(([icon, title, text, win], i) => (
          <li key={i} className={win ? 'win' : ''}>
            <span className="ls-step-num">{i + 1}</span>
            <span className="ls-step-body"><strong><Icon name={icon} size={16} /> {title}</strong>{text && <span>{text}</span>}</span>
          </li>
        ))}
      </ol>
      {unlock && <p className="ls-join-by"><Icon name={reached ? 'lock-open-outline' : 'lock-closed-outline'} size={16} /> {unlock}</p>}
      {joinBy && <p className="ls-join-by"><Icon name="calendar-outline" size={16} /> {joinBy}</p>}
    </>
  )
}

/** "Your week in Vietnam": the sample itinerary as a timeline (Admin › Launch Season). */
function SampleItinerary({ days }) {
  const { t } = useT()
  if (!days?.length) return null
  return (
    <section className="ls-trip">
      <h2>{t('contest.itTitle')}</h2>
      <p className="dc-muted ls-trip-sample"><Icon name="information-circle-outline" size={16} /> {t('contest.itSample')}</p>
      <ol className="ls-timeline">
        {days.map(d => (
          <li key={d.day}>
            <span className="ls-tl-dot" aria-hidden="true" />
            <article className="ls-tl-card">
              {d.photo && <figure><img src={d.photo.url} alt="" loading="lazy" />{d.photo.credit && <figcaption>© {d.photo.credit}</figcaption>}</figure>}
              <div><small>{t('contest.itDay', { n: d.day })}</small><strong>{d.title}</strong>{d.text && <p>{d.text}</p>}</div>
            </article>
          </li>
        ))}
      </ol>
    </section>
  )
}

/** "A word from the founder": a personal note (the founder's photo as a tilted print, a letter, the signature). */
function FounderWord({ f }) {
  const { t } = useT()
  const sign = f.role ? `${f.name}, ${f.role}` : t('contest.founderSign', { name: f.name })
  return (
    <section className="ls-founder">
      <h2>{t('contest.founderTitle')}</h2>
      {f.photo && <figure className="ls-founder-print"><img src={mediumUrl(f.photo.url) ?? f.photo.url} alt={f.name} loading="lazy" /></figure>}
      <p className="ls-founder-letter">{f.message}</p>
      <p className="ls-founder-sign">{!f.photo && <AvatarWithFlag userId={null} displayName={f.name} photoUrl={null} size={40} />}<span>{sign}</span></p>
    </section>
  )
}

/** The head start a ranking row brings into the final week (season: what its rank would earn; final: what it has). */
const bonusOf = (row, tab, topN, per = 1) => tab === 'final' ? row.headstart : row.points > 0 && row.rank <= topN ? (topN - row.rank + 1) * Math.max(1, per) : 0

/** The season's head start (2026-12-09): the top N, the points per rank, the most (#1) and the least (#N). */
export function headstartOf(s) {
  const topN = s.rules.headstartTopN
  const per = Math.max(1, s.rules.headstartPerRank ?? 1)
  return { topN, per, max: topN * per, min: per }
}

/** The season's photos (Admin › Launch Season › Photos) with page dots, else the illustration. */
function PrizePhotos({ photos, children, short }) {
  const [page, setPage] = useState(0)
  const [full, setFull] = useState(null)   // a photo full screen (a tap)
  const cur = photos?.[page]
  return (
    <div className={`ls-photos${short ? ' ls-photos--short' : ''}`}>
      {photos?.length ? (
        <div className="ls-photos-track" onScroll={e => setPage(Math.round(e.currentTarget.scrollLeft / Math.max(1, e.currentTarget.clientWidth)))}>
          {photos.map((p, i) => <img key={p.url + i} src={p.url} alt={p.caption || ''} loading={i ? 'lazy' : 'eager'} onClick={() => setFull(i)} style={{ cursor: 'zoom-in' }} />)}
        </div>
      ) : <HalongArt />}
      <div className="ls-photos-shade" aria-hidden="true" />
      <div className="ls-photos-bottom">
        {children}
        {photos?.length > 1 && <span className="ls-dots" aria-hidden="true">{photos.map((_, i) => <i key={i} className={i === page ? 'on' : ''} />)}</span>}
        {cur && (cur.caption || cur.credit) && <small className="ls-credit">{[cur.caption, cur.credit ? `© ${cur.credit}` : ''].filter(Boolean).join(' · ')}</small>}
      </div>
      {full !== null && photos?.[full] && createPortal(
        <div className="ls-full" role="dialog" aria-modal="true" onClick={() => setFull(null)}>
          <img src={photos[full].url} alt={photos[full].caption || ''} />
          {photos.length > 1 && <>
            <button type="button" className="ls-full-nav prev" aria-label="‹" onClick={e => { e.stopPropagation(); setFull((full + photos.length - 1) % photos.length) }}><Icon name="chevron-back" size={24} /></button>
            <button type="button" className="ls-full-nav next" aria-label="›" onClick={e => { e.stopPropagation(); setFull((full + 1) % photos.length) }}><Icon name="chevron-forward" size={24} /></button>
          </>}
          <button type="button" className="ls-full-close" aria-label="✕" onClick={() => setFull(null)}><Icon name="close" size={24} /></button>
          {(photos[full].caption || photos[full].credit) && <small>{[photos[full].caption, photos[full].credit ? `© ${photos[full].credit}` : ''].filter(Boolean).join(' · ')}</small>}
        </div>, document.body)}
    </div>
  )
}

function useContest() {
  const { i18n } = useT()
  const [data, setData] = useState(null)
  const [failed, setFailed] = useState(false)
  const load = useCallback(() => {
    setFailed(false)
    fetchContest(i18n.language).then(setData).catch(() => setFailed(true))
  }, [i18n.language])
  useEffect(() => { load() }, [load])
  return { data, failed, load, setData }
}

function Header({ title, sub, onBack }) {
  return (
    <div className="page-header">
      <BackButton onClick={onBack} />
      <span className="ls-head"><span className="page-title">{title}</span>{sub && <small>{sub}</small>}</span>
    </div>
  )
}

function Empty({ data, failed, load, onBack }) {
  const { t } = useT()
  const name = campaignName(data?.season, t)
  return (
    <div className="full-page dc-page">
      <Header title={name} onBack={onBack} />
      <div className="page-body dc-body dc-center">
        {failed ? <><p className="dc-muted">{t('contest.error', { name })}</p><button type="button" className="btn-secondary" onClick={load}>{t('contest.retry')}</button></>
          : data ? <p className="dc-muted">{t('contest.closed')}</p> : <span className="wm-spinner" aria-hidden="true" />}
      </div>
    </div>
  )
}

/**
 * The Launch Season's prize (the app's /contest-prize): the real photos, the prize and its
 * description, the countdown, the dates, the launch-gift line, the rules, Share; a sticky Join
 * (or "You're in", to the home).
 */
export function ContestPrize({ account, onBack, onOpenHome, onSignUp, onOpenRules }) {
  const { t, i18n } = useT()
  const { data, failed, load, setData } = useContest()
  const [joining, setJoining] = useState(false)
  const share = useShare(data, account)
  const { now } = useLiveNow()
  useEffect(() => { track('contest_prize_viewed', {}) }, [])
  const s = data?.season
  const name = campaignName(s, t)
  const gate = useCountryGate(data)
  if (!s) return <Empty data={data} failed={failed} load={load} onBack={onBack} />
  // The guessing teaser (2026-12-09): no prize page (it would show the prize's art).
  if (s.phase === 'teaser') return <Empty data={{ season: null }} failed={false} load={load} onBack={onBack} />
  if (joining) return <JoinForm season={s} suggested={data.me?.suggestedCountry} canStillWin={data.me?.canStillWin} goal={contestGoal(data.counter)} onBack={() => setJoining(false)} onDone={() => { setJoining(false); onOpenHome() }} />
  const me = data.me
  const target = countdownTarget(s)
  const final = ['final', 'over'].includes(s.phase)
  // The Upcoming phase (teaser): nothing playable for the contest yet, "Notify me" instead of Join.
  const upcoming = s.phase === 'upcoming'
  const notified = me?.joined === true || !!me?.notified
  const notify = () => { if (!notified) notifyContest(s.id, i18n.language).then(setData).catch(() => {}) }   // "I'm in"
  const goal = contestGoal(data.counter)
  const condition = prizeCondition(s, data.counter, t)
  const cta = gate.gated ? null
    : upcoming
    // Without an account: back to the Trip page, whose "Notify me" takes an email.
    ? !account ? { label: t('trip.cta.notify'), go: onBack, icon: 'notifications-outline' }
      : { label: t(notified ? 'trip.cta.notifyOn' : 'trip.cta.notify'), go: notify, icon: notified ? 'checkmark-circle-outline' : 'notifications-outline', done: notified }
    : !account ? { label: t('contest.join', { name }), go: onSignUp }
    : me?.joined ? { label: t('contest.prizeYoureIn'), go: onOpenHome }
    : me?.canJoin ? { label: t('contest.join', { name }), go: () => setJoining(true) } : null
  return (
    <div className="full-page dc-page ls-prize-page">
      <div className="page-body dc-body ls-body ls-body--flush">
        <div className="ls-prize-top">
          <BackButton onClick={onBack} />
          {s.isTest && <span className="ls-test">{t('contest.test')}</span>}
        </div>
        <PrizePhotos photos={s.photos}>
          <small className="ls-kicker">{upcoming ? t('contest.teaserTitle', { name }) : s.name}</small>
          <h1 className="ls-photo-title">{s.prize?.title || s.name}</h1>
          <p className="ls-photo-win">🏆 {t('contest.winLine')}</p>
          {condition && <p className="ls-photo-cond">{condition}</p>}
        </PrizePhotos>
        <div className="ls-prize-body">
          {s.prize?.subtitle && <p className="ls-prize-sub">{s.prize.subtitle}</p>}
          {s.prize?.description && <p className="ls-desc">{s.prize.description}</p>}
          <SouvenirLine souvenir={s.souvenir} />
          {target && <CountdownBoard target={target} />}
          {upcoming && target && (
            <section className="pp-v2-card ls-card ls-warm">
              <strong className="ls-howwin-title"><Icon name="barbell-outline" size={20} /> {t('contest.teaserTrainTitle')}</strong>
              <p>{t('contest.teaserTraining', { time: shortLeft(target.at - now, t) })}</p>
              <a className="ls-link" href="/world">{t('contest.teaserRanks')} <Icon name="chevron-forward" size={14} /></a>
            </section>
          )}
          <div className="ls-meta-boxes">
            <span><small>{t('contest.passFinal')}</small><b>{final ? t('contest.passNow') : shortDate(s.finalWeekStart, i18n.language)}</b></span>
            <span><small>{t('contest.passEnds')}</small><b>{shortDate(s.endDate, i18n.language)}</b></span>
          </div>
          {/* Dates and conditions in plain words, then the Trip tab's Rules section. */}
          <section className="pp-v2-card ls-card ls-howwin"><strong className="ls-howwin-title">{t('trip.prize.conditionsTitle')}</strong>
            <ul className="tr-who">{[
              t('trip.rules.final1', { date: shortDate(s.finalWeekStart, i18n.language) }),
              s.finalWeekMinPhotos > 0 ? t('trip.rules.final0', { photos: s.finalWeekMinPhotos }) : null,
              t('trip.rules.how3', { count: s.rules.headstartTopN }),
              // The players' goal and the fallback only when the campaign has a goal (empty = unconditional).
              goal !== null ? t('trip.rules.goalText', { players: goal }) : null,
              goal !== null && fallbackOf(s) ? t('trip.rules.fallbackText', { goal, date: shortDate(s.endDate, i18n.language), prize: fallbackOf(s) }) : null,
              `${t('trip.rules.who1')} ${t('trip.rules.who2')} ${t('trip.rules.who3')} ${t('trip.rules.who5')}`,
            ].filter(Boolean).map((line, i) => <li key={i}><Icon name="checkmark" size={16} />{line}</li>)}</ul>
            {onOpenRules && <button type="button" className="ls-link ls-link-btn" onClick={onOpenRules}>{t('trip.prize.rulesLink')} ›</button>}
          </section>
          <section className="pp-v2-card ls-card ls-howwin"><strong className="ls-howwin-title">{t('contest.howWinTitle')}</strong><HowToWin s={s} goal={goal} reached={!!data.counter?.reached} /></section>
          <SampleItinerary days={s.itinerary} />
          {s.founder && <FounderWord f={s.founder} />}
          <p className="ls-giftline"><Icon name="gift-outline" size={18} /> {t('contest.launchGift')}</p>
          <div className="ls-links">
            <a className="ls-link" href={s.rulesUrl.replace('https://hilads.live', '')} target="_blank" rel="noopener">{t('contest.rules')} <Icon name="open-outline" size={14} /></a>
            <button type="button" className="ls-link ls-link-btn" onClick={share}><Icon name="share-outline" size={16} /> {t('contest.share')}</button>
          </div>
        </div>
      </div>
      {gate.gated && gate.country && <div className="inv-footer"><CountryGateCard country={gate.country} t={t} i18n={i18n} onElsewhere={gate.liveElsewhere} /></div>}
      {cta && <div className="inv-footer"><button type="button" className={`today-cta dc-full ${cta.done ? 'btn-secondary' : 'btn-primary'}`} onClick={cta.go} disabled={cta.done}><Icon name={cta.icon || (me?.joined ? 'trophy-outline' : 'rocket-outline')} size={18} />{cta.label}</button>
        {upcoming && account && <p className="ls-cta-line">{t(notified ? 'trip.cta.notifyOnLine' : 'trip.cta.notifyConsent')}</p>}</div>}
    </div>
  )
}

/**
 * Launch Season home (the app's /contest), the essentials: the prize in one row, the countdown,
 * the unlock, my score + Share, the invites, the top 3 + "See full ranking", How it works / Rules.
 */
export default function ContestScreen({ account, onBack, onOpenProfile, onOpenInvite, onSignUp, onOpenPrize, onOpenRanking }) {
  const { t, i18n } = useT()
  const { data, failed, load } = useContest()
  const [ranking, setRanking] = useState(null)
  const [joining, setJoining] = useState(false)
  const [how, setHow] = useState(false)
  const share = useShare(data, account)
  const s = data?.season
  const name = campaignName(s, t)
  const final = s ? ['final', 'over'].includes(s.phase) : false
  useEffect(() => { track('contest_viewed', {}) }, [])
  useEffect(() => { if (s) fetchContestRanking(final ? 'final' : 'season').then(setRanking).catch(() => {}) }, [s, final])

  if (!s) return <Empty data={data} failed={failed} load={load} onBack={onBack} />
  // The guessing teaser (2026-12-09): no prize page (it would show the prize's art).
  if (s.phase === 'teaser') return <Empty data={{ season: null }} failed={false} load={load} onBack={onBack} />
  if (joining) return <JoinForm season={s} suggested={data.me?.suggestedCountry} canStillWin={data.me?.canStillWin} goal={contestGoal(data.counter)} onBack={() => setJoining(false)} onDone={() => { setJoining(false); load() }} />

  const r = s.rules
  const me = data.me
  const joined = me?.joined ? me : null
  const pts = joined?.points
  const rank = final ? joined?.finalRank : joined?.seasonRank
  const target = countdownTarget(s)
  const phaseLine = t(`contest.phase.${s.phase}`, { date: shortDate(s.phase === 'upcoming' ? s.startDate : s.endDate, i18n.language) })
  const mine = ranking?.me ?? null
  const above = mine && mine.rank > 1 ? ranking?.rows.find(x => x.rank === mine.rank - 1) : null
  const behind = mine && above ? above.points - mine.points : null

  return (
    <div className="full-page dc-page">
      <Header title={s.name} sub={phaseLine} onBack={onBack} />
      <div className="page-body dc-body ls-body">
        <button type="button" className="ls-prize-row" onClick={onOpenPrize}>
          <span className="ls-prize-row-art">{s.photos?.[0] ? <img src={s.photos[0].url} alt="" /> : <HalongArt />}</span>
          <span className="ls-prize-row-body"><strong>{s.prize?.title || s.name}</strong><span className="ls-prize-row-win">{t('contest.winLine')}</span><small>{t('contest.seePrize')}</small></span>
          {s.isTest && <span className="ls-test">{t('contest.test')}</span>}
          <Icon name="chevron-forward" size={18} />
        </button>

        {me && me.joined === false && (
          <div className="pp-v2-card ls-card">
            <p>{t('contest.joinText')}</p>
            {me.canJoin
              ? <button type="button" className="today-cta dc-full btn-primary" onClick={() => setJoining(true)}><Icon name="rocket-outline" size={18} />{t('contest.join', { name })}</button>
              : <p className="dc-muted">{me.reason === 'closed' ? t('contest.closed') : t('contest.cantJoin')}</p>}
          </div>
        )}
        {!account && (
          <div className="pp-v2-card ls-card">
            <p>{t('contest.joinText')}</p>
            <button type="button" className="today-cta dc-full btn-primary" onClick={onSignUp}><Icon name="rocket-outline" size={18} />{t('contest.join', { name })}</button>
          </div>
        )}

        {target && <CountdownBoard target={target} />}
        {data.counter && contestGoal(data.counter) !== null && <Unlock {...data.counter} t={t} />}

        {joined?.disqualified && <div className="pp-v2-card ls-card"><p>{t('contest.dq')}</p></div>}
        {joined?.excluded && <div className="pp-v2-card ls-card"><p>{t('contest.excluded')}</p></div>}

        {pts && !joined.disqualified && (
          <section className="ls-board">
            <div className="ls-board-head">
              <strong>{t(final ? 'contest.myFinalScore' : 'contest.myScore')}</strong>
              {rank ? <span className="ls-tag"><i />{rank}</span> : <small>{t('contest.notRanked')}</small>}
            </div>
            <div className="ls-tiles">
              <Tile label={t('contest.votes')} value={final ? pts.finalVotes : pts.votes} />
              <Tile label={t('contest.referral')} value={pts.referral} />
              {final && <Tile label={t('contest.headstart')} value={pts.headstart} />}
              <Tile label={t('contest.total')} value={final ? pts.final : pts.season} total />
            </div>
            <div className="ls-board-foot">
              <small>{t('contest.photosDays', { photos: joined.photos ?? 0, days: joined.days ?? 0 })}{behind !== null && above ? ` · ${t('contest.behind', { count: behind, rank: above.rank })}` : ''}</small>
              <button type="button" className="ls-share-btn" onClick={share}><Icon name="share-outline" size={14} />{t('contest.share')}</button>
            </div>
          </section>
        )}

        {joined?.referrals && !joined.disqualified && (
          <div className="pp-v2-card ls-card">
            <div className="ls-invite">
              <span className="ls-stamp" aria-hidden="true"><b>+{r.referralPoints}</b><small>{t('contest.inviteStamp')}</small></span>
              <span><strong>{t('contest.inviteTitle')}</strong><span className="dc-muted">{t('contest.inviteText', { points: r.referralPoints, count: r.referralMinPhotos })}</span></span>
            </div>
            <div className="ls-segments" aria-hidden="true">
              {Array.from({ length: Math.min(joined.referrals.cap, 20) }).map((_, i) => <i key={i} className={i < joined.referrals.active ? 'on' : ''} />)}
            </div>
            <p className="dc-muted">{t('contest.inviteProgress', { active: Math.min(joined.referrals.active, joined.referrals.cap), cap: joined.referrals.cap })}</p>
            {joined.referrals.friends.slice(0, 3).map((f, i) => (
              <div key={(f.username ?? '') + i} className="ls-friend">
                <span>@{f.username}</span>
                <span className={`dc-muted${f.status === 'active' ? ' ls-ok' : ''}`}>{t(`contest.friend.${f.status}`, { photos: f.photos, min: joined.referrals.minPhotos })}</span>
              </div>
            ))}
            <button type="button" className="today-cta dc-full btn-primary" onClick={onOpenInvite}><Icon name="person-add-outline" size={18} />{t('contest.inviteCta')}</button>
          </div>
        )}

        <div className="pp-v2-card ls-card">
          <strong>{t(final ? 'contest.tabFinal' : 'trip.ranking.before')}</strong>
          {!ranking ? <div className="dc-center"><span className="wm-spinner" aria-hidden="true" /></div>
            : ranking.rows.length === 0 ? <p className="dc-muted">{t('contest.empty')}</p> : (
              <>
                <Podium rows={ranking.rows.slice(0, 3)} meId={account?.id} t={t} onOpenProfile={onOpenProfile} bonusFor={row => bonusOf(row, final ? 'final' : 'season', r.headstartTopN, r.headstartPerRank)} />
                {mine && mine.rank > 3 && <RankRow row={mine} me t={t} onOpenProfile={onOpenProfile} bonus={bonusOf(mine, final ? 'final' : 'season', r.headstartTopN, r.headstartPerRank)} />}
              </>
            )}
          <button type="button" className="ls-see-all" onClick={() => onOpenRanking(final ? 'final' : 'season')}>{t('contest.seeRanking')} <Icon name="chevron-forward" size={16} /></button>
        </div>

        <div className="ls-links ls-links--center">
          <button type="button" className="ls-link ls-link-btn" onClick={() => setHow(v => !v)} aria-expanded={how}><Icon name="help-circle-outline" size={16} /> {t('contest.howWinTitle')}</button>
          <a className="ls-link" href={s.rulesUrl.replace('https://hilads.live', '')} target="_blank" rel="noopener">{t('contest.rulesShort')} <Icon name="open-outline" size={14} /></a>
        </div>
        {how && <div className="pp-v2-card ls-card"><HowToWin s={s} goal={contestGoal(data.counter)} reached={!!data.counter?.reached} /></div>}
      </div>
    </div>
  )
}

/** The full ranking (the app's /contest-ranking): Season / Final week, podium, everyone, my row pinned. */
export function ContestRanking({ account, onBack, onOpenProfile, initialTab = 'season' }) {
  const { t, i18n } = useT()
  const { data } = useContest()
  const [tab, setTab] = useState(initialTab)
  const [ranking, setRanking] = useState(null)
  useEffect(() => { setRanking(null); fetchContestRanking(tab).then(setRanking).catch(() => setRanking({ rows: [], me: null, frozen: true })) }, [tab])
  useEffect(() => { track('contest_ranking_viewed', { tab }) }, [tab])
  const s = data?.season
  const topN = s?.rules.headstartTopN ?? 0
  return (
    <div className="full-page dc-page">
      <Header title={t('contest.rankingTitle')} sub={s?.name} onBack={onBack} />
      <div className="page-body dc-body ls-body">
        <div className="leaderboard-seg leaderboard-seg--primary" role="tablist">
          {['season', 'final'].map(k => (
            <button key={k} type="button" role="tab" aria-selected={tab === k} className={`leaderboard-seg-item${tab === k ? ' is-active' : ''}`}
              onClick={() => setTab(k)}>{t(k === 'season' ? 'trip.ranking.before' : 'contest.tabFinal')}</button>
          ))}
        </div>
        {tab === 'final' && ranking && !ranking.frozen && s && (
          <p className="dc-muted">{t('contest.finalNotYet', { date: shortDate(s.finalWeekStart, i18n.language), count: s.rules.headstartTopN })}</p>
        )}
        {tab === 'season' && s && s.rules.headstartTopN > 0 && <p className="dc-muted">{t('contest.hsHint', { count: s.rules.headstartTopN })}</p>}
        {s && <SouvenirLine souvenir={s.souvenir} />}
        <div className="pp-v2-card ls-card">
          {!ranking && <div className="dc-center"><span className="wm-spinner" aria-hidden="true" /></div>}
          {ranking && ranking.rows.length === 0 && <p className="dc-muted">{t('contest.empty')}</p>}
          {ranking && ranking.rows.length > 0 && <Podium rows={ranking.rows.slice(0, 3)} meId={account?.id} t={t} onOpenProfile={onOpenProfile} bonusFor={row => bonusOf(row, tab, topN, s?.rules.headstartPerRank)} />}
          {ranking?.rows.slice(3).map(row => <RankRow key={row.userId} row={row} me={row.userId === account?.id} t={t} onOpenProfile={onOpenProfile} bonus={bonusOf(row, tab, topN, s?.rules.headstartPerRank)} />)}
        </div>
      </div>
      {ranking?.me && <div className="ls-pinned"><RankRow row={ranking.me} me t={t} onOpenProfile={onOpenProfile} bonus={bonusOf(ranking.me, tab, topN, s?.rules.headstartPerRank)} /></div>}
    </div>
  )
}

/** "212 / 500 players" and the plane flying along the route to the prize (once). */
function Unlock({ players, threshold, photos, t }) {
  const pct = Math.min(1, players / Math.max(1, threshold))
  const [w, setW] = useState(reduced() ? pct : 0)
  useEffect(() => { const id = setTimeout(() => setW(pct), reduced() ? 0 : 60); return () => clearTimeout(id) }, [pct])
  return (
    <div className="pp-v2-card ls-card">
      <p className="ls-unlock-win"><Icon name="trophy" size={20} /> {t('contest.unlockWin')}</p>
      <p className="ls-unlock"><b>{players} / {threshold}</b> <span>{t('contest.unlockPlayers')}</span></p>
      <div className="ls-flight" aria-hidden="true">
        <span>🏙️</span>
        <span className="ls-flight-track"><i className="ls-flight-done" style={{ width: `${w * 100}%` }} /><span className="ls-plane" style={{ left: `${w * 100}%` }}><Icon name="airplane-outline" size={22} /></span></span>
        <span>🎁</span>
      </div>
      <p className="dc-muted">{players >= threshold ? t('contest.unlocked') : t('contest.unlockHint', { max: threshold, photos })}</p>
    </div>
  )
}

function Tile({ label, value, total }) {
  return <span className={`ls-tile${total ? ' total' : ''}`}><b>{value}</b><small>{label}</small></span>
}

export function Podium({ rows, meId, t, onOpenProfile, bonusFor }) {
  const order = [rows[1], rows[0], rows[2]]
  const cls = ['gold', 'silver', 'bronze']
  return (
    <div className="ls-podium">
      {order.map((row, i) => {
        if (!row) return <span key={i} />
        const place = row.rank - 1
        const name = row.username ? '@' + row.username : row.displayName ?? ''
        return (
          <button key={row.userId} type="button" className={`ls-step ${cls[place] ?? ''}${place === 0 ? ' first' : ''}`} onClick={() => onOpenProfile(row.userId, row.displayName ?? row.username)}
            aria-label={`${ordinal(row.rank, i18next.language)}, ${name}, ${t('contest.pts', { count: row.points })}`}>
            {place === 0 && <svg className="ls-crown" width="26" height="21" viewBox="0 0 30 24" aria-hidden="true"><path d="M3 8.5 L8.5 14 L15 4.5 L21.5 14 L27 8.5 L25 21 L5 21 Z" fill="var(--medal-gold)" stroke="var(--on-medal)" strokeWidth="1.8" strokeLinejoin="round" /><circle cx="3" cy="7.5" r="2.2" fill="var(--medal-gold)" stroke="var(--on-medal)" strokeWidth="1.5" /><circle cx="15" cy="3.5" r="2.2" fill="var(--medal-gold)" stroke="var(--on-medal)" strokeWidth="1.5" /><circle cx="27" cy="7.5" r="2.2" fill="var(--medal-gold)" stroke="var(--on-medal)" strokeWidth="1.5" /></svg>}
            <span className="ls-ring"><AvatarWithFlag userId={row.userId} displayName={row.displayName ?? row.username} photoUrl={row.photoUrl} size={place === 0 ? 58 : 48} /></span>
            <span className="ls-step-name">{name}</span>
            <span className="dc-muted">{t('contest.pts', { count: row.points })} · {t('contest.votesN', { count: (row.votes ?? row.likes ?? 0) })}</span>
            {row.userId === meId && <span className="ls-you">{t('contest.youLabel')}</span>}
            {bonusFor && bonusFor(row) > 0 && <span className="ls-hs">{t('contest.hsBadge', { count: bonusFor(row) })}</span>}
            <span className="ls-block">{row.rank}</span>
          </button>
        )
      })}
    </div>
  )
}

function RankRow({ row, me, t, onOpenProfile, bonus = 0 }) {
  const name = row.username ? '@' + row.username : row.displayName ?? ''
  const detail = [row.votes > 0 ? `${t('contest.votes')} ${row.votes}` : null, row.referral > 0 ? `${t('contest.referral')} ${row.referral}` : null,
                  ].filter(Boolean).join(' · ')
  return (
    <button type="button" className={`ls-row${me ? ' is-me' : ''}`} onClick={() => onOpenProfile(row.userId, row.displayName ?? row.username)}>
      <span className="ls-row-n">{row.rank}</span>
      <AvatarWithFlag userId={row.userId} displayName={row.displayName ?? row.username} photoUrl={row.photoUrl} size={38} />
      <span className="ls-row-body">
        <span className="ls-row-name">{name}{me && <span className="ls-you">{t('contest.youLabel')}</span>}{bonus > 0 && <span className="ls-hs">{t('contest.hsBadge', { count: bonus })}</span>}</span>
        {detail && <span className="dc-muted">{detail}</span>}
      </span>
      <b className="ls-row-pts">{row.points}</b>
    </button>
  )
}

export function JoinForm({ season, suggested, canStillWin = true, goal = null, onBack, onDone }) {
  const { t, i18n } = useT()
  const name = campaignName(season, t)
  const [age, setAge] = useState(false)
  const [rules, setRules] = useState(false)
  const [country, setCountry] = useState(suggested && COUNTRIES.includes(suggested) ? suggested : '')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const options = useMemo(() => COUNTRIES.map(c => ({ code: c, label: countryName(c, i18n.language) }))
    .sort((a, b) => a.label.localeCompare(b.label, i18n.language)), [i18n.language])
  const ready = age && rules && country && !busy

  const submit = async () => {
    if (!ready) return
    setBusy(true); setError(null)
    try {
      await joinContest(season.id, country)
      track('contest_joined', { test: season.isTest })
      onDone()
    } catch (e) {
      setError(e.message === 'closed' ? t('contest.closed')
        : e.message === 'country_excluded' ? t('contest.countryExcluded', { country: countryName(country, i18n.language) })
        : t('contest.cantJoin'))
    } finally { setBusy(false) }
  }

  return (
    <div className="full-page dc-page">
      <Header title={t('contest.join', { name })} onBack={onBack} />
      <div className="page-body dc-body ls-body">
        <PrizePhotos photos={season.photos} short>
          <h1 className="ls-photo-title">{season.prize?.title || season.name}</h1>
        </PrizePhotos>
        <p>{t('contest.joinText')}</p>
        {/* The final week's photos (2026-12-07): until the last day to join, the date; after it, said before joining, never after. */}
        {season.lastJoinDate && season.finalWeekMinPhotos > 0 && (canStillWin === false
          ? <p className="ls-too-late" role="alert"><Icon name="information-circle-outline" size={18} />
              <span>{goal !== null ? t('contest.tooLate', { photos: season.finalWeekMinPhotos, goal }) : t('contest.tooLateNoGoal', { photos: season.finalWeekMinPhotos })}</span></p>
          : <p className="ls-join-by"><Icon name="calendar-outline" size={16} /> {t('contest.joinBy', { date: shortDate(season.lastJoinDate, i18n.language) })}</p>)}
        <div className="pp-v2-card ls-form">
          {/* With excluded countries (2026-12-09): one declaration, 18+ and not living in one of them (listed). */}
          <label className="ls-check"><input type="checkbox" checked={age} onChange={e => setAge(e.target.checked)} /> {(season.excludedCountries ?? []).length > 0
            ? t('contest.eligibility', { countries: season.excludedCountries.map(c => countryName(c, i18n.language)).join(', ') }) : t('contest.age')}</label>
          <label className="ls-field">{t('contest.country')}
            <select value={country} onChange={e => setCountry(e.target.value)}>
              <option value="">{t('contest.countryPick')}</option>
              {options.map(o => <option key={o.code} value={o.code}>{o.label}</option>)}
            </select>
          </label>
          <label className="ls-check"><input type="checkbox" checked={rules} onChange={e => setRules(e.target.checked)} /> {t('contest.accept')}</label>
          <a className="ls-link" href={season.rulesUrl.replace('https://hilads.live', '')} target="_blank" rel="noopener">{t('contest.rules')} <Icon name="open-outline" size={14} /></a>
        </div>
        {error && <p className="ls-error">{error}</p>}
      </div>
      <div className="inv-footer">
        <button type="button" className="today-cta dc-full btn-primary" disabled={!ready} onClick={submit}><Icon name="rocket-outline" size={18} />{t('contest.join', { name })}</button>
      </div>
    </div>
  )
}
