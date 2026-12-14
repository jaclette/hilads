import TeaserCard, { StartStamp } from './TeaserCard'
import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { fetchContest, notifyContest } from '../../api'
import HalongArt from './HalongArt'
import { mediumUrl } from '../../lib/imageThumb'
import { useCountryGate, useNow } from './ContestScreen'
import { ACTION_ICON, bannerText } from './bannerText'
import { track } from '../../lib/analytics'
import Icon from '../Icon'
import { bannerSize, countTodayVisit, noteRank, useRaceSignals } from './raceSignals'

/**
 * The campaign on Today (the app's LaunchSeasonCard), always in the same slot, in two sizes: the full postcard for the
 * first N Today visits and for H hours at each key moment (N and H from Admin), else the slim strip. Since 2026-12-09 both
 * always say three things: one status line, one progress along the bottom edge (a bar or one tick per day) and one
 * action that does it at once. The state comes from the server (GET /contest banner, Contest::bannerState: the same as
 * the app). Tapping elsewhere opens the Trip tab. Fixed colors in every theme; the excluded-country version is neutral.
 */
const TAPPED = 'hilads_trip_banner_tapped'  // seasonId
const read = k => { try { return localStorage.getItem(k) } catch { return null } }

// One GET /contest shared by the Today slot's remounts, kept 30 s.
let cache = null
function loadContest(locale) {
  if (cache && cache.locale === locale && Date.now() - cache.at < 30000) return cache.promise
  const promise = fetchContest(locale)
  cache = { locale, at: Date.now(), promise }
  promise.catch(() => { cache = null })
  return promise
}

// place: 'top' (under Today's hero, while the campaign runs) or 'below' (under the world's photos, once it
// is over: "See the winner", until the server stops sending it). Owner decision, critique 2026-11-29.
export default function LaunchSeasonCard({ onOpen, onAction, account, posted = false, place = 'top' }) {
  const { t, i18n } = useTranslation('profile', { keyPrefix: 'pp' })
  const [data, setData] = useState(null)
  const [tapped, setTapped] = useState(false)
  const [visit, setVisit] = useState(0)
  const [busy, setBusy] = useState(false)
  useEffect(() => { loadContest(i18n.language).then(d => { setData(d); noteRank(d) }).catch(() => {}) }, [i18n.language])
  const now = useNow(30000)
  const gate = useCountryGate(data)
  const s = data?.season
  const { change } = useRaceSignals(s?.id ?? null)
  const here = !!s && ((s.phase === 'over' || s.phase === 'ended') ? place === 'below' : place === 'top')
  // One Today visit per mount of Today, once the campaign is known (only the card that shows counts it).
  useEffect(() => { if (s?.id && !visit && here) setVisit(countTodayVisit(s.id)) }, [s?.id, here]) // eslint-disable-line react-hooks/exhaustive-deps
  if (!s || !here || !data.banner || !['teaser', 'upcoming', 'season', 'final', 'over', 'ended'].includes(s.phase)) return null
  // The teaser's entrances hidden in Admin (2026-12-14): the server sends no banner then; this guards a cached answer.
  if (s.phase === 'teaser' && s.tab?.entrances === false) return null
  // The guessing teaser (2026-12-10): the size follows the step, not the visits: large until I've guessed, then small.
  const raw = gate.gated || !data.banner.ungated ? data.banner : data.banner.ungated
  const size = raw.tone === 'teaser' ? (raw.state === 'teaserGuess' ? 'full' : 'slim')
    : raw.state === 'revealed' ? 'full'
    : visit > 0 ? bannerSize(s, visit, change?.at ?? null, now) : 'full'

  // The server's banner (Contest::bannerState), with what this page knows sooner: "I live elsewhere", today's photo posted.
  let b = gate.gated || !data.banner.ungated ? data.banner : data.banner.ungated
  if (b.action === 'post' && posted) b = { ...b, action: 'ranking' }
  const text = bannerText(b, s, t, i18n.language, now)
  const neutral = b.tone === 'neutral'
  // The guessing teaser: the "?" art, never the prize's photo or drawing (2026-12-09).
  const teaser = b.tone === 'teaser'
  const pulse = !neutral && !tapped && read(TAPPED) !== String(s.id)
  const cover = s.photos?.[0]
  const markTapped = () => {
    try { localStorage.setItem(TAPPED, String(s.id)) } catch { /* storage off */ }
    setTapped(true)
  }
  const open = () => { markTapped(); onOpen() }
  const act = (e) => {
    e.stopPropagation()
    markTapped()
    track('trip_banner_action', { action: b.action, state: b.state })
    if (b.action === 'elsewhere') { gate.liveElsewhere(); return }
    if (b.action === 'guess' || b.action === 'seeTrip') { onOpen(); return }
    // "I'm in" (signed in): at once here, then the server's answer ("You're in ✓").
    if (b.action === 'notify' && account) {
      if (busy) return
      setBusy(true)
      setData(d => ({ ...d, banner: { ...d.banner, state: 'teaserIn', title: 'youreIn', action: 'invite' } }))
      notifyContest(s.id, i18n.language).then(d => { cache = null; setData(d) }).catch(() => {}).finally(() => setBusy(false))
      return
    }
    onAction?.(b.action)
  }
  const label = [s.name, text.title, text.sub, text.count, s.isTest ? t('contest.test') : null].filter(Boolean).join('. ')
  const onKey = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open() } }
  // The full postcard: the action in words; the slim strip: a round icon button (its words as the label), so the
  // status line stays whole; the neutral version: a text link.
  const iconOnly = size === 'slim' && !neutral
  const button = text.action ? (
    iconOnly
      ? <button type="button" className="ls-act is-icon" onClick={act} aria-label={text.action} title={text.action}><Icon name={ACTION_ICON[b.action] ?? 'chevron-forward'} size={20} /></button>
      : <button type="button" className={`ls-act${neutral ? ' is-link' : ''}${pulse && size === 'full' ? ' is-pulse' : ''}`} onClick={act}>{text.action}</button>
  ) : null
  const progress = neutral || !text.progress ? null : text.progress.kind === 'days'
    ? <span className="ls-ticks" aria-hidden="true">{Array.from({ length: text.progress.total }, (_, i) => (
        <i key={i} className={i + 1 < text.progress.day ? 'is-done' : i + 1 === text.progress.day ? 'is-now' : ''} />))}</span>
    : <span className="ls-bar" aria-hidden="true"><i style={{ width: `${Math.round(Math.max(0, Math.min(1, text.progress.fraction)) * 100)}%` }} /></span>
  // The guessing teaser: its own card (the Trip page header's design), the action always in words.
  if (teaser) {
    const words = size === 'slim' && b.action === 'invite' ? t('trip.bn.act.inviteShort') : text.action
    return (
      <TeaserCard size={size === 'full' ? 'large' : 'small'} tag={size === 'full' ? t('trip.teaser.tag') : null}
                  stamp={size === 'full' && s.startDate ? <StartStamp date={s.startDate} size="sm" t={t} locale={i18n.language} /> : null} test={s.isTest ? t('contest.test') : null}
                  title={text.title} marked={b.title === 'text' && typeof b.params?.marked === 'string' ? b.params.marked : null} chip={text.sub}
                  flags={data.teaser?.options?.map(o => o.emoji) ?? null} progress={text.progress?.kind === 'bar' ? text.progress.fraction : null}
                  action={words ? <button type="button" className={`tzc-pill${pulse ? ' is-pulse' : ''}`} onClick={act}>{words}</button> : null}
                  role="button" tabIndex={0} onClick={open} onKeyDown={onKey} aria-label={label} data-state={b.state} />
    )
  }
  if (size === 'slim' || neutral) {
    return (
      <div role="button" tabIndex={0} className={`ls-slim${neutral ? ' is-neutral' : ''}`} onClick={open} onKeyDown={onKey} aria-label={label} data-state={b.state}>
        <span className="ls-slim-thumb" aria-hidden="true">{neutral ? <Icon name="earth-outline" size={22} /> : cover ? <img src={mediumUrl(cover.url) ?? cover.url} alt="" /> : <HalongArt />}</span>
        <span className="ls-slim-texts">
          <b className="ls-slim-text">{text.title}</b>
          {!neutral && (text.sub || text.count) && <small className="ls-slim-sub">{text.sub ?? text.count}</small>}
        </span>
        {s.isTest && <span className="ls-test">{t('contest.test')}</span>}
        {button ?? <Icon name="chevron-forward" size={18} />}
        {progress}
      </div>
    )
  }
  return (
    <div role="button" tabIndex={0} className="ls-card2" onClick={open} onKeyDown={onKey} aria-label={label} data-state={b.state}>
      <span className="ls-card2-art" aria-hidden="true">{cover ? <img src={mediumUrl(cover.url) ?? cover.url} alt="" /> : <HalongArt />}</span>
      <span className="ls-card2-shade" aria-hidden="true" />
      <span className="ls-card2-top">
        <span className="ls-card2-tags"><span className="ls-card2-tag">{s.name.toUpperCase()}</span>{s.isTest && <span className="ls-test">{t('contest.test')}</span>}</span>
      </span>
      <span className="ls-card2-mid">
        <b className="ls-card2-title">{text.title}</b>
        {text.sub && <span className="ls-card2-sub">{text.sub}</span>}
      </span>
      <span className="ls-card2-bottom">
        <span className="ls-card2-board">{text.count ?? ''}</span>
        {button}
      </span>
      {progress}
    </div>
  )
}
