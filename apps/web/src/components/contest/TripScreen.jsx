import { dayMonth } from './bannerText'
import i18next from 'i18next'
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { createPortal } from 'react-dom'
import Icon from '../Icon'
import AvatarWithFlag from '../AvatarWithFlag'
import HalongArt from './HalongArt'
import { mediumUrl } from '../../lib/imageThumb'
import { authSendVerifyEmail, fetchContest, fetchContestRanking, fetchCrew, guessContest, notifyContest } from '../../api'
import { shareLink } from '../../lib/shareLink'
import { track, trackBeacon } from '../../lib/analytics'
import { funnelTags, webSurface } from '../../lib/utm'
import { getLastToday, RankMedal } from '../daily/dailyShared'
import { ordinal } from '../../lib/ordinal'
import TeaserCard, { StartStamp } from './TeaserCard'
import { longDateYear } from '../../../api/_stamp-date.mjs'
import { Confetti } from '../ranks/parts'
import { CountdownBoard, campaignName, contestGoal, fallbackOf, prizeCondition, countdownTarget, shortLeft, useLiveNow, useNow, headstartOf, useCountryGate, CountryGateCard, countryName, SouvenirLine, Podium, JoinForm, ContestPrize, HowToWin, liveCount } from './ContestScreen'
import { pendingInvite } from '../../lib/invite'
import { ackRankTab } from './raceSignals'
import { storeForAgent, storeLink, withAttribution } from '../../lib/storeLinks.mjs'
import { visitorAttribution } from '../../lib/utm'

/**
 * The campaign's destination, the "Trip" tab (the app's app/(tabs)/trip.tsx, same sections and
 * states): the prize photo (tap: the prize details) collapsing to a slim header, a sticky sub-menu
 * (Overview · Ranking · Friends · Rules, tap or swipe), one section at a time. Every value from
 * GET /contest (the back office); the points are the regular Hilads points.
 */
const SECTIONS = ['overview', 'ranking', 'friends', 'rules']
const SLIM = 52
const useT = () => useTranslation('profile', { keyPrefix: 'pp' })
const shortDate = (date, locale) => dayMonth(date, locale, 'short')
const shift = (date, days) => { const d = new Date(`${date}T12:00:00Z`); d.setUTCDate(d.getUTCDate() + days); return d.toISOString().slice(0, 10) }
const isOver = s => s.phase === 'over' || s.phase === 'ended'
// The boarding row only while boarding still means something (critique 2026-11-29): never after the end, nor in
// the final week while the players' goal isn't reached (the app's showBoardingRow).
const showBoardingRow = (s, counter) => {
  if (isOver(s)) return false
  const goal = contestGoal(counter)
  const reached = goal === null || (counter.reached ?? counter.players >= goal)
  return !(s.phase === 'final' && !reached)
}

export default function TripScreen({ account, inbox = null, cityName = null, initialSection = 'overview', onOpenToday, onOpenProfile, onSignUp, onOpenInvite }) {
  const { t, i18n } = useT()
  const [data, setData] = useState(null)
  const [failed, setFailed] = useState(false)
  const [ranking, setRanking] = useState(null)
  const [crew, setCrew] = useState(null)
  const [section, setSection] = useState(SECTIONS.includes(initialSection) ? initialSection : 'overview')
  const [collapsed, setCollapsed] = useState(false)
  // 'prize' | 'join'; the Today banner's Join opens the join form straight away (initialSection 'join', 2026-12-09).
  const [overlay, setOverlay] = useState(initialSection === 'join' && account ? 'join' : null)
  const scroller = useRef(null)
  const hero = useRef(null)

  const load = useCallback(() => {
    setFailed(false)
    return fetchContest(i18n.language).then(setData).catch(() => setFailed(true))
  }, [i18n.language])
  useEffect(() => { load() }, [load])
  const s = data?.season ?? null
  const part = s && ['final', 'over', 'ended'].includes(s.phase) ? 'final' : 'season'
  useEffect(() => {
    if (!s) return
    fetchContestRanking(part).then(setRanking).catch(() => {})
    if (account) fetchCrew().then(setCrew).catch(() => {})
  }, [s?.id, part, account?.id]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (!s) return
    ackRankTab()   // opened: the tab's "rank changed" dot is seen
    track('trip_viewed', { section, phase: s.phase, test: !!s.isTest, platform_surface: 'web' })
  }, [s?.id]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (SECTIONS.includes(initialSection)) setSection(initialSection); else if (initialSection === 'join' && account) setOverlay('join') }, [initialSection]) // eslint-disable-line react-hooks/exhaustive-deps

  const onScroll = () => {
    const el = scroller.current
    const h = hero.current?.offsetHeight ?? 0
    if (!el) return
    const c = el.scrollTop >= h - SLIM - 8
    setCollapsed(prev => (prev === c ? prev : c))
  }
  const go = (next, via) => {
    if (next === section) return
    track('trip_section_viewed', { section: next, via, phase: s?.phase ?? null, platform_surface: 'web' })
    const el = scroller.current
    const h = (hero.current?.offsetHeight ?? 0) - SLIM
    if (el && el.scrollTop > h) el.scrollTop = h
    setSection(next)
  }
  // Swipe left / right on the section to change it (phones).
  const touch = useRef(null)
  const onTouchStart = e => { const p = e.touches[0]; touch.current = { x: p.clientX, y: p.clientY } }
  const onTouchEnd = e => {
    const a = touch.current; touch.current = null
    if (!a) return
    const p = e.changedTouches[0]
    const dx = p.clientX - a.x, dy = p.clientY - a.y
    if (Math.abs(dx) < 60 || Math.abs(dy) > 40) return
    const i = SECTIONS.indexOf(section)
    if (dx < 0 && i < SECTIONS.length - 1) go(SECTIONS[i + 1], 'swipe')
    if (dx > 0 && i > 0) go(SECTIONS[i - 1], 'swipe')
  }
  const cta = (name, extra) => track('trip_cta', { cta: name, section, phase: s?.phase ?? null, platform_surface: 'web', ...extra })

  if (overlay === 'prize') {
    return <ContestPrize account={account} onBack={() => setOverlay(null)} onOpenHome={() => setOverlay(null)} onSignUp={onSignUp}
                         onOpenRules={() => { cta('prize_rules'); setOverlay(null); go('rules', 'cta') }} />
  }
  if (overlay === 'join' && s) {
    return (
      <div className="full-page full-page--tab tr-page">
        <JoinForm season={s} suggested={data.me?.suggestedCountry} canStillWin={data.me?.canStillWin} goal={contestGoal(data.counter)} onBack={() => setOverlay(null)} onDone={() => { setOverlay(null); load() }} />
      </div>
    )
  }

  // The guessing teaser (2026-12-09): the whole page until the reveal.
  if (s?.phase === 'teaser' && data.teaser) return <Teaser data={data} setData={setData} account={account} t={t} i18n={i18n} onInvite={onOpenInvite} />

  if (!s) {
    return (
      <div className="full-page full-page--tab tr-page">
        <div className="tr-empty">
          {!data && !failed ? <span className="spinner" aria-label="…" /> : (
            <>
              <Icon name="airplane-outline" size={40} />
              <h2>{t('trip.noneTitle')}</h2>
              <p>{t('trip.noneText')}</p>
              <button type="button" className="btn-secondary" onClick={onOpenToday}>{t('trip.toToday')}</button>
            </>
          )}
        </div>
      </div>
    )
  }

  const cover = s.photos?.[0]
  const prizeCta = s.tab?.prizeCta || t('trip.prizeCta')
  const openPrize = () => { cta('prize'); setOverlay('prize') }
  return (
    <div className="full-page full-page--tab tr-page">
      <div className="tr-scroll" ref={scroller} onScroll={onScroll}>
        {/* The whole photo opens the prize, and so does its "See the prize" button. */}
        <div className="tr-hero" ref={hero} role="button" tabIndex={0} onClick={openPrize}
             onKeyDown={e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openPrize() } }}
             aria-label={`${s.name}. ${s.prize?.title || s.name}. ${t('trip.forFirst')}. ${t('trip.a11yPrize')}`}>
          <span className="tr-hero-art">{cover ? <img src={mediumUrl(cover.url) ?? cover.url} alt="" /> : <HalongArt />}</span>
          <span className="tr-hero-shade" aria-hidden="true" />
          <span className="tr-hero-top">
            <span className="tr-tag">{s.name.toUpperCase()}</span>
            {s.isTest && <span className="ls-test">{t('contest.test')}</span>}
            {inbox && <span className="tr-hero-inbox" onClick={e => e.stopPropagation()}>{inbox}</span>}
          </span>
          <span className="tr-hero-bottom">
            <span className="tr-hero-text">
              <strong className="tr-hero-title">{s.prize?.title || s.name}</strong>
              <span className="tr-hero-sub">{isOver(s) && s.winner ? t('trip.over.winnerKnown') : t('trip.forFirst')}</span>
              {/* The condition, up front where the trip is promised (critique 2026-11-29). */}
              {!isOver(s) && prizeCondition(s, data.counter, t) && <span className="tr-hero-cond">{prizeCondition(s, data.counter, t)}</span>}
              <button type="button" className="tr-prize-btn" onClick={e => { e.stopPropagation(); openPrize() }}>
                {prizeCta}<Icon name="chevron-forward" size={14} />
              </button>
            </span>
            <Chip s={s} />
          </span>
        </div>

        <div className="tr-stick">
          <div className={`tr-slim${collapsed ? ' is-on' : ''}`} aria-hidden={!collapsed}>
            <button type="button" className="tr-slim-row" onClick={openPrize} tabIndex={collapsed ? 0 : -1}>
              <span className="tr-slim-thumb">{cover ? <img src={mediumUrl(cover.url) ?? cover.url} alt="" /> : <HalongArt />}</span>
              <span className="tr-slim-text"><span className="tr-slim-title">{s.prize?.title || s.name}</span>
                <small className="tr-slim-link">{prizeCta.replace(/\s*🎁\s*$/u, '')} ›</small></span>
              <Chip s={s} small />
            </button>
          </div>
          <div className="tr-menu" role="tablist">
            {SECTIONS.map((k, i) => (
              <button key={k} type="button" role="tab" aria-selected={k === section} className={`tr-menu-item${k === section ? ' is-on' : ''}`}
                      aria-label={t('trip.a11ySection', { name: t(`trip.sections.${k}`), index: i + 1, count: SECTIONS.length })}
                      onClick={() => go(k, 'tap')}>{t(`trip.sections.${k}`)}</button>
            ))}
          </div>
        </div>

        <div className="tr-body" onTouchStart={onTouchStart} onTouchEnd={onTouchEnd} key={section}>
          {section === 'overview' && data.reveal && <Reveal reveal={data.reveal} t={t} />}
          {section === 'overview' && <Overview data={data} ranking={ranking} crew={crew} account={account} cityName={cityName} t={t} i18n={i18n} onCta={cta}
                                               onSection={k => go(k, 'cta')} onJoin={() => { cta('join'); setOverlay('join') }} onSignUp={onSignUp}
                                               onOpenToday={onOpenToday} onOpenProfile={onOpenProfile} setData={setData} />}
          {section === 'ranking' && <Ranking s={s} ranking={ranking} meId={account?.id ?? null} t={t} i18n={i18n} onOpenProfile={onOpenProfile}
                                             passPhotos={data.counter?.finalPhotos ?? 0} onRules={() => { cta('zone_legend'); go('rules', 'cta') }} />}
          {section === 'friends' && <Friends s={s} crew={crew} account={account} invite={data.inviteBonus ?? null} t={t} i18n={i18n} onCta={cta} onSignUp={onSignUp} />}
          {section === 'rules' && <Rules s={s} counter={data.counter} invite={data.inviteBonus ?? null} t={t} i18n={i18n} onCta={cta} onSection={k => go(k, 'cta')} />}
        </div>
        {/* Trip › Ranking before the final week: where I stand, pinned above the tab bar (real data only). */}
        {section === 'ranking' && (() => {
          const st = raceStatus(s, ranking, !!data.me?.joined)
          if (!st) return null
          const onClick = st.kind === 'out' ? () => { cta('status_join'); if (account) setOverlay('join'); else onSignUp?.() }
            : st.kind === 'zero' ? () => { cta('status_play'); onOpenToday?.() } : undefined
          return <div className="tr-status-dock"><RaceStatusBubble status={st} t={t} onClick={onClick} /></div>
        })()}
      </div>
    </div>
  )
}

function Chip({ s, small }) {
  const { t } = useT()
  const { now } = useLiveNow()
  const target = countdownTarget(s)
  const label = target ? t(`trip.chip.${target.label}`) : t('trip.chip.over')
  const value = target ? shortLeft(target.at - now, t) : null
  // Before the start: "Starts in" over the time left.
  const before = target?.label === 'cdStarts' && !!value
  return (
    <span className={`tr-chip${small ? ' tr-chip--small' : ''}`} role="timer" aria-label={value ? (before ? `${label} ${value}` : `${value} ${label}`) : label}>
      {before && <small>{label}</small>}
      {value && <b>{s.phase === 'final' && <i className="tr-live-dot" aria-hidden="true" />}{value}</b>}
      {!before && <small className={value ? '' : 'tr-chip-only'}>{label}</small>}
    </span>
  )
}

// Security audit H3: a participant's points count once their email is confirmed; this sends a new link. Since 2026-12-20
// (owner) unconfirmed accounts play: the card says plainly that their Launch Trip points don't count yet (the app's
// PendingEmailCard), for any unconfirmed account, before the start too (the teaser).
function ConfirmEmail({ t }) {
  const [state, setState] = useState('idle')
  const send = () => { setState('sending'); authSendVerifyEmail().then(() => setState('sent')).catch(() => setState('error')) }
  return (
    <div className="tr-test-note" role="alert" style={{ flexDirection: 'column', alignItems: 'flex-start', gap: 'var(--sp-8)' }}>
      <strong>{t('trip.confirm.pointsTitle')}</strong>
      <span>{t('trip.confirm.pointsLine')}</span>
      {state === 'sent' ? <span>{t('trip.confirmEmail.sent')}</span>
        : <button className="btn-primary" onClick={send} disabled={state === 'sending'}>{t('trip.confirmEmail.send')}</button>}
      {state === 'error' && <span>{t('trip.confirmEmail.error')}</span>}
    </div>
  )
}

// ── Overview ──────────────────────────────────────────────────────────────────

function Overview({ data, ranking, crew, account, cityName, t, i18n, onCta, onSection, onJoin, onSignUp, onOpenToday, onOpenProfile, setData }) {
  const s = data.season
  const [sheet, setSheet] = useState(false)
  // Excluded countries (2026-12-09): "not available in your country" instead of the join / "I'm in" buttons.
  const gate = useCountryGate(data)
  return (
    <div className="tr-stack">
      {s.isTest && <p className="tr-test-note" role="alert"><Icon name="warning-outline" size={16} />{t('trip.testNote')}</p>}
      {((account && account.email_verified === false) || (data.me?.joined && data.me.emailVerified === false)) && <ConfirmEmail t={t} />}
      {isOver(s) && <Winner data={data} ranking={ranking} t={t} onOpenProfile={onOpenProfile} />}
      <Timeline s={s} t={t} i18n={i18n} />
      {data.counter && showBoardingRow(s, data.counter) && <BoardingRow s={s} counter={data.counter} t={t} onOpen={() => { onCta('boarding_open'); setSheet(true) }} />}
      {sheet && <BoardingSheet s={s} counter={data.counter} me={data.me} account={account} cityName={cityName} t={t} i18n={i18n} onSignUp={onSignUp} onClose={() => setSheet(false)} />}
      {!isOver(s) && gate.gated && gate.country && <CountryGateCard country={gate.country} t={t} i18n={i18n} onElsewhere={() => { onCta('country_elsewhere'); gate.liveElsewhere() }} />}
      {!isOver(s) && !gate.gated && data.counter && <TicketBlock data={data} account={account} cityName={cityName} t={t} i18n={i18n} onCta={onCta}
                                                   onGrab={() => { onCta('grab_seat'); onSignUp() }} onJoin={onJoin} onOpen={() => { onCta('ticket'); setSheet(true) }} />}
      {!isOver(s) && <FinalQualify data={data} t={t} i18n={i18n} />}
      {!isOver(s) && <MyStatus data={data} account={account} t={t} i18n={i18n} onSignUp={() => { onCta('sign_up'); onSignUp() }} />}
      {(isOver(s) || !gate.gated) && <PrimaryCta data={data} crew={crew} account={account} t={t} i18n={i18n} onCta={onCta} onSection={onSection} onJoin={onJoin}
                  onSignUp={onSignUp} onOpenToday={onOpenToday} setData={setData} />}
      {!account && <GetTheApp t={t} onCta={onCta} />}
    </div>
  )
}

// The race → Final week → Winner, with dates; the current one with "Now · day 2 of 2" (before the start: none, the header counts down).
function Timeline({ s, t, i18n }) {
  const d = x => shortDate(x, i18n.language)
  const now = s.phase === 'season' ? 0 : s.phase === 'final' ? 1 : isOver(s) ? 2 : -1
  const raceEnd = shift(s.finalWeekStart, -1)
  const steps = [
    { icon: 'flag-outline', title: t('trip.phases.race'), when: raceEnd >= s.startDate ? `${d(s.startDate)} – ${d(raceEnd)}` : d(s.startDate), from: s.startDate, to: raceEnd },
    { icon: 'flash-outline', title: t('trip.phases.final'), when: `${d(s.finalWeekStart)} – ${d(s.endDate)}`, from: s.finalWeekStart, to: s.endDate },
    { icon: 'trophy-outline', title: t('trip.phases.winner'), when: d(shift(s.endDate, 1)) },
  ]
  return (
    <ol className="tr-timeline">
      {steps.map((st, i) => {
        const on = i === now
        const day = on && st.from ? phaseDay(s.today, st.from, st.to) : null
        const nowText = day ? t('trip.phases.nowDay', { day: day.day, days: day.days }) : t('trip.phases.now')
        return (
          <li key={i} className={`tr-phase${on ? ' is-now' : ''}${i < now ? ' is-done' : ''}`}
              aria-label={`${st.title}, ${st.when}${on ? `, ${nowText}` : i < now ? `, ${t('trip.phases.done')}` : ''}`}>
            <Icon name={i < now ? 'checkmark-circle' : st.icon} size={20} />
            <b>{st.title}</b>
            <small>{st.when}</small>
            {on && <em className="tr-phase-now">{nowText}</em>}
          </li>
        )
      })}
    </ol>
  )
}

function phaseDay(today, from, to) {
  if (!today) return null
  const n = (a, b) => Math.round((Date.parse(`${b}T12:00:00Z`) - Date.parse(`${a}T12:00:00Z`)) / 86400000)
  const days = n(from, to) + 1, day = n(from, today) + 1
  return day >= 1 && day <= days ? { day, days } : null
}

function boardingState(counter) {
  const goal = contestGoal(counter)
  const reached = goal === null || (counter.reached ?? counter.players >= goal)
  const showCount = counter.players > 0 && (counter.players >= (counter.showFrom ?? 0) || (goal !== null && reached))
  return { goal, reached, showCount }
}

// Boarding, one row: the latest players' faces, "186 players on board" (below showFrom: "Be among the first to board"), Invite.
// With a players' goal: one short line "Trip unlocks at 500 players · details". The row and Invite open the Boarding sheet.
function BoardingRow({ s, counter, t, onOpen }) {
  const { goal, reached } = boardingState(counter)
  // The live count (2026-12-07): "Be one of the first players" / "Already 24 players in the race" / "500 players: trip unlocked!".
  const live = liveCount(s, counter, t)
  const showCount = live.counted || reached
  const status = live.line
  const faces = (counter.recent ?? []).slice(0, 4)
  return (
    <section className="tr-card tr-brow-card">
      <div className="tr-brow" role="button" tabIndex={0} aria-label={`${status}. ${t('trip.board.a11yOpen')}`} onClick={onOpen}
           onKeyDown={e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onOpen() } }}>
        {faces.length > 0 && showCount ? (
          <span className="tr-faces" aria-hidden="true">{faces.map(f => (
            <span key={f.userId} className="tr-face">{f.photoUrl ? <img src={f.photoUrl} alt="" /> : <b>{(f.name ?? '?').slice(0, 1).toUpperCase()}</b>}</span>))}</span>
        ) : <span className="tr-plane-dot" aria-hidden="true"><Icon name="people-outline" size={16} /></span>}
        <b className={`tr-brow-status${showCount ? '' : ' is-first'}`}>{status}</b>
        <button type="button" className="tr-invite-chip" onClick={e => { e.stopPropagation(); onOpen() }}><Icon name="person-add-outline" size={16} />{t('trip.board.invite')}</button>
      </div>
      {goal !== null && !isOver(s) && (
        <button type="button" className="tr-unlock" onClick={onOpen}>
          <Icon name={reached ? 'lock-open-outline' : 'lock-closed-outline'} size={14} />
          <span>{live.goalLine}<b> · {t('trip.board.details')}</b></span>
        </button>
      )}
    </section>
  )
}

// The Boarding sheet: the whole explanation (the goal and its progress, my boarding pass or the locked one, the fallback),
// then the invite: a preview of the Boarding card, my link (?ref=, a friend who joins counts for me), WhatsApp / Messenger / Copy / Share.
function BoardingSheet({ s, counter, me, account, cityName, t, i18n, onSignUp, onClose }) {
  const { goal, reached, showCount } = boardingState(counter)
  const [code, setCode] = useState(null)
  const [copied, setCopied] = useState(false)
  useEffect(() => { if (account) fetchCrew().then(c => setCode(c.code)).catch(() => {}) }, [account])
  useEffect(() => { track('share_started', { content_type: 'trip_boarding', source: 'trip_boarding', platform_surface: 'web' }) }, [])
  useEffect(() => {
    const onKey = e => { if (e.key === 'Escape') onClose() }
    window.addEventListener('keydown', onKey); return () => window.removeEventListener('keydown', onKey)
  }, [onClose])
  // The live count (2026-12-07, the same as /join and the app): the goal as the title, the count, the bar and "N to go".
  const live = liveCount(s, counter, t)
  const pct = reached ? 1 : live.pct
  const status = live.line
  const name = campaignName(s, t)
  const text = !showCount ? t('trip.board.shareTextFirst', { name })
    : goal !== null ? t('trip.board.shareText', { name, players: counter.players, threshold: goal }) : t('trip.board.shareTextOnBoard', { name, count: counter.players })
  // The link opens the Trip page (the campaign page for people without the app), with my invite code.
  const path = `/trip${code ? `?ref=${code}&` : '?'}utm_campaign=launch_trip`
  const link = ch => `${window.location.origin}${path}&utm_source=${ch}&utm_medium=share`
  const done = channel => track('share_completed', { content_type: 'trip_boarding', channel, platform_surface: 'web' })
  const go = ch => {
    track('share_target', { content_type: 'trip_boarding', channel: ch, platform_surface: 'web' })
    if (ch === 'copy_link') {
      navigator.clipboard?.writeText(`${text}\n${link(ch)}`).then(() => { setCopied(true); setTimeout(() => setCopied(false), 2000); done(ch) }).catch(() => {})
      return
    }
    if (ch === 'share_sheet') { shareLink({ type: 'trip_boarding', path, text, source: 'trip_boarding' }); return }
    const url = ch === 'whatsapp' ? `https://wa.me/?text=${encodeURIComponent(`${text}\n${link(ch)}`)}` : `fb-messenger://share?link=${encodeURIComponent(link(ch))}`
    window.open(url, '_blank', 'noopener'); done(ch)
  }
  const cover = s.photos?.[0]
  const targets = [['whatsapp', 'chatbubble-ellipses-outline', 'WhatsApp'], ['messenger', 'chatbubbles-outline', 'Messenger'],
                   ['copy_link', copied ? 'checkmark' : 'link-outline', copied ? t('invite.copied') : t('invite.channel.copy_link')], ['share_sheet', 'share-outline', t('invite.share')]]
  // In a portal: the page itself is transformed (a fixed sheet inside it would sit under the tab bar).
  return createPortal(
    <div className="tr-share-scrim" role="dialog" aria-modal="true" aria-label={t('trip.board.title')} onClick={onClose}>
      <div className="tr-share tr-bsheet" onClick={e => e.stopPropagation()}>
        <h3 className="tr-card-title">{live.goalLine ?? t('trip.board.title')}</h3>
        {!reached && <p className={live.counted ? 'tr-seats' : 'tr-seats is-first'}>{status}</p>}
        {goal !== null && (live.showBar || reached) && (
          <div className="tr-track" aria-hidden="true">
            <span className="tr-track-bg" /><span className="tr-track-fill" style={{ width: `${pct * 100}%` }} />
            <span className="tr-track-dot" style={{ left: `${pct * 100}%` }} />
            <span className="tr-track-gift"><Icon name="gift" size={22} /></span>
          </div>
        )}
        {live.toGo && <p className="tr-muted"><b>{live.toGo}</b></p>}
        <p className="tr-muted">{goal === null ? t('trip.board.noGoalText')
          : reached ? t('trip.board.fullText') : t('trip.unlock.line', { destination: s.tab?.destination || '' })}</p>
        {!isOver(s) && <TripTicket s={s} counter={counter} me={me} account={account} cityName={cityName} t={t} i18n={i18n}
                                   onClick={account ? undefined : () => { onClose(); onSignUp() }} />}
        {goal !== null && !reached && fallbackOf(s) && (
          <p className="tr-fallback"><Icon name="gift-outline" size={16} />
            <span>{isOver(s) ? t('trip.board.notFullText', { prize: fallbackOf(s) })
              : t('trip.unlock.below', { prize: fallbackOf(s) })}</span>
          </p>
        )}
        <h4 className="tr-bsheet-sub">{t('trip.board.inviteTitle')}</h4>
        <p className="tr-muted">{account ? t('trip.board.inviteText') : t('trip.board.inviteTextGuest', { name })}</p>
        <div className="tr-share-card" aria-hidden="true">
          <span className="tr-share-art">{cover ? <img src={mediumUrl(cover.url) ?? cover.url} alt="" /> : <HalongArt />}</span>
          <span className="tr-share-body"><small>Hilads · Launch Trip</small>
            <b>{status}</b>
            <em>{t('trip.board.cardGrab')} ✈️</em></span>
        </div>
        <div className="tr-share-targets">{targets.map(([ch, icon, label]) => (
          <button key={ch} type="button" onClick={() => go(ch)}><span><Icon name={icon} size={22} /></span>{label}</button>))}</div>
        <button type="button" className="tr-cta is-secondary" onClick={onClose}>{i18next.t('a11y.close', { ns: 'common' })}</button>
      </div>
    </div>,
    document.body,
  )
}

// My place in the race (2026-12-07, was the boarding-pass ticket; the app's TripTicket): "Player no. 12", the order players
// joined, and the start date. A guest or a member who hasn't joined: the number they would get, the card leads to joining.
// Never a photo count: the final week's photos have their own card (FinalQualify).
function TripTicket({ s, counter, me, account, t, i18n, onClick }) {
  const joined = account && me?.joined && !me.excluded && !me.disqualified ? me : null
  const n = joined?.seat ?? counter.seatNext ?? null
  const date = t(s.phase !== 'upcoming' ? 'trip.place.started' : 'trip.place.starts', { date: shortDate(s.startDate, i18n.language) })
  const big = n === null ? null : joined ? t('trip.place.player', { n }) : t('trip.place.next', { n })
  const Tag = onClick ? 'button' : 'div'
  return (
    <Tag type={onClick ? 'button' : undefined} className={`tr-place${onClick ? ' is-tap' : ''}`} onClick={onClick}
         aria-label={n !== null ? t('trip.place.a11y', { n, date }) : t('trip.place.title')}>
      <span className="tr-place-icon" aria-hidden="true"><Icon name={joined ? 'flag' : 'flag-outline'} size={20} /></span>
      <span className="tr-place-text">
        <small>{t('trip.place.title')}</small>
        {big && <b>{big}</b>}
        <span>{date}</span>
      </span>
      {!joined && onClick && <Icon name="chevron-forward" size={18} />}
    </Tag>
  )
}

// The final week's photos (2026-12-07; the app's FinalQualify): final_week_min_photos approved photos before the final week
// to play it and win, one a day at most. From the server's me.final: open / tight ("7 photos to go, 9 days left" + the bar),
// impossible, ok ("You're in the final week ✓"), out (the final week started without them). Nothing without a requirement.
function FinalQualify({ data, t, i18n }) {
  const s = data.season
  const me = data.me?.joined ? data.me : null
  const f = me && !me.disqualified && !me.excluded ? me.final : null
  if (!s || !f || f.state === 'none' || !['season', 'final', 'upcoming'].includes(s.phase)) return null
  const goal = contestGoal(data.counter)
  if (f.state === 'ok') {
    return (
      <div className="tr-qualify is-ok">
        <span className="tr-qualify-icon" aria-hidden="true"><Icon name="checkmark" size={20} /></span>
        <span><b>{t('trip.qualify.ok')}</b>{s.phase !== 'final' && <small>{t('trip.qualify.okText', { date: shortDate(s.finalWeekStart, i18n.language) }).replace(/\.\.$/, '.')}</small>}</span>
      </div>
    )
  }
  if (f.state === 'out' || f.state === 'impossible') {
    const text = f.state === 'out' ? t('trip.qualify.out', { photos: f.min })
      : goal !== null ? t('trip.qualify.impossible', { photos: f.min, goal }) : t('trip.qualify.impossibleNoGoal', { photos: f.min })
    return (
      <div className="tr-qualify">
        <span className="tr-qualify-icon is-muted" aria-hidden="true"><Icon name="information-circle-outline" size={20} /></span>
        <span><small className="tr-qualify-kick">{t('trip.qualify.title')}</small><p>{text}</p></span>
      </div>
    )
  }
  const tight = f.state === 'tight'
  const line = `${t('trip.qualify.toGo', { count: f.toGo })}, ${t('trip.qualify.daysLeft', { count: f.daysLeft })}`
  const pct = Math.min(1, f.photos / Math.max(1, f.min))
  return (
    <div className={`tr-qualify${tight ? ' is-tight' : ''}`}>
      <span className="tr-qualify-icon" aria-hidden="true"><Icon name={tight ? 'alert-circle-outline' : 'camera-outline'} size={20} /></span>
      <span className="tr-qualify-body">
        <b>{t('trip.qualify.rule', { photos: f.min })}</b>
        <span className="tr-qualify-bar" role="img" aria-label={t('trip.qualify.progress', { n: f.photos, photos: f.min })}>
          <i style={{ width: `${pct * 100}%` }} /></span>
        <span className="tr-qualify-count">{f.photos} / {f.min}</span>
        <p className="tr-qualify-line">{line}</p>
        {tight && <p className="tr-qualify-tight">{t('trip.qualify.tight')}</p>}
      </span>
    </div>
  )
}

// The boarding pass on the overview. A guest: the ticket waiting for its passenger, "🎟️ Grab my seat" (sign-up, the invite code
// kept), the honest helper line, and before the start "🔔 Remind me when it starts" (outlined; on the web it asks for an email).
// A member: the same ticket as my boarding pass; joining / notify stay in the primary button below.
function TicketBlock({ data, account, cityName, t, i18n, onCta, onGrab, onJoin, onOpen }) {
  const s = data.season
  const me = data.me
  const [remind, setRemind] = useState(false)
  if (!account) {
    return (
      <div className="tr-ticket-block">
        <TripTicket s={s} counter={data.counter} me={null} account={null} cityName={cityName} t={t} i18n={i18n} onClick={onGrab} />
        <button type="button" className="tr-cta tr-grab" onClick={onGrab}>{t('trip.ticket.grab')}</button>
        <p className="tr-ticket-help">{t('trip.ticket.helper')}</p>
        {s.phase === 'upcoming' && (remind
          ? <NotifyEmail s={s} t={t} i18n={i18n} onCta={onCta} />
          : <button type="button" className="tr-cta is-secondary tr-remind" onClick={() => setRemind(true)}>{t('trip.ticket.remind')}</button>)}
      </div>
    )
  }
  const joinable = me?.joined === false && me.canJoin
  return <TripTicket s={s} counter={data.counter} me={me} account={account} cityName={cityName} t={t} i18n={i18n}
                     onClick={joinable ? () => { onCta('join'); onJoin() } : onOpen} />
}

// "Create your account to get your boarding pass": the friendly locked card for people without an account.
/**
 * The invite bonus on Trip (2026-12-17, owner, the app's InviteProgress): the rule (Admin's values), and for an account its
 * progress (a slot per friend up to the cap, the last with the crew bonus), the friends not counting yet, the last day.
 */
function InviteProgress({ b, t, lastDay, signedIn, onInvite }) {
  const friends = b.friends ?? 0
  return (
    <section className="tr-card" data-testid="invite-progress">
      <h3 className="tr-card-title">{t('trip.inviteBonus.title')}</h3>
      <p>{t('trip.inviteBonus.rule', { n: b.points, cap: b.cap, crew: b.crewPoints, max: b.max })}</p>
      {signedIn && (
        <>
          <div className="tr-slots" aria-hidden="true">
            {Array.from({ length: b.cap }).map((_, i) => (
              <span key={i} className={`tr-slot${i < friends ? ' is-on' : ''}`}>
                {i < friends ? <Icon name="checkmark" size={20} /> : i === b.cap - 1 && b.crewPoints > 0 ? <b>+{b.crewPoints}</b> : <Icon name="add" size={18} />}
              </span>
            ))}
          </div>
          <p><b>{t('trip.inviteBonus.progress', { friends, cap: b.cap, points: b.earned ?? 0 })}</b></p>
          {(b.pending ?? 0) > 0 && <p className="tr-muted">{t('trip.inviteBonus.pending', { n: b.pending })}</p>}
        </>
      )}
      <p className="tr-muted">{b.open ? t('trip.inviteBonus.until', { date: lastDay }) : t('trip.inviteBonus.closed')}</p>
      {onInvite && b.open && friends < b.cap && (
        <button type="button" className="tr-cta" onClick={onInvite}><Icon name="share-outline" size={20} />{t('trip.friends.share')}</button>
      )}
    </section>
  )
}

function Locked({ t, onClick, text }) {
  return (
    <button type="button" className="tr-locked" onClick={onClick}>
      <span className="tr-locked-icon"><Icon name="flag-outline" size={20} /></span>
      <span className="tr-locked-text"><b>{text ?? t('trip.board.locked')}</b><small>{t('trip.board.lockedText')}</small></span>
      <Icon name="chevron-forward" size={18} />
    </button>
  )
}

// People without an account who came from a share: the stores, with the invite code for Google Play (Install Referrer).
function GetTheApp({ t, onCta }) {
  const ref = pendingInvite()
  const ctx = { action: 'trip', surface: 'trip_landing', medium: 'trip_landing', source: 'hilads_web', campaign: 'launch_trip', ref }
  return (
    <section className="tr-card tr-getapp">
      <b>{t('trip.landing.getApp')}</b>
      <p className="tr-muted">{t('trip.landing.text')}</p>
      <div className="tr-stores">
        <a href={storeLink('ios', ctx)} target="_blank" rel="noopener" onClick={() => onCta('store', { store: 'ios' })}><Icon name="download-outline" size={18} />App Store</a>
        <a href={storeLink('android', ctx)} target="_blank" rel="noopener" onClick={() => onCta('store', { store: 'android' })}><Icon name="download-outline" size={18} />Google Play</a>
      </div>
    </section>
  )
}

function MyStatus({ data, account, t, i18n, onSignUp }) {
  const s = data.season
  const me = data.me
  const board = (title, text) => <section className="tr-board"><b>{title}</b>{text && <p>{text}</p>}</section>
  // No account: how to win, in one line (critique 2026-11-29); the ticket block has the sign-up.
  if (!account) return board(t('trip.me.joinTitle'), t('trip.me.guestHow'))
  if (s.phase === 'upcoming') return board(t('trip.me.upcomingTitle'), t('trip.me.upcomingText', { date: shortDate(s.startDate, i18n.language) }))
  if (!me) return board(t('trip.me.joinTitle'), t('trip.me.joinText'))
  if (me.joined === false) return board(t('trip.me.joinTitle'), me.canJoin ? t('trip.me.joinText') : me.reason === 'closed' ? t('trip.me.closed') : t('trip.me.cantJoin'))
  if (me.disqualified) return board(t('contest.dq'))
  // The country they declared was excluded after they joined (2026-12-09): one line, no push.
  if (me.excluded) return board(me.excludedCountry ? t('trip.countryOut', { country: countryName(me.excludedCountry, i18n.language) }) : t('contest.excluded'))
  const race = me.race
  // Not qualified for the final week: no final rank (the FinalQualify card says why).
  if (race?.part === 'final' && me.finalEligible === false) return null
  if (!race || !race.rank || race.points <= 0) {
    return (
      <section className="tr-board">
        <span className="tr-board-top"><span className="tr-rank-empty"><Icon name="flag-outline" size={20} /></span>
          <span><b>{t('trip.me.notScored')}</b><p>{t(race?.part === 'final' ? 'trip.me.notScoredFinal' : 'trip.me.notScoredText')}</p></span></span>
      </section>
    )
  }
  const moved = race.prevRank != null ? race.prevRank - race.rank : null
  const line = race.rank === 1 ? t('trip.me.leading') : race.gap === 0 ? t('trip.me.tie', { rank: race.rank - 1 }) : t('trip.me.gap', { count: race.gap ?? 0, rank: race.rank - 1 })
  const above = race.gap != null ? race.points + race.gap : race.points
  const pct = race.rank === 1 ? 1 : Math.max(0.04, Math.min(1, race.points / Math.max(1, above)))
  return (
    <section className="tr-board" aria-label={`${t('trip.me.rank', { rank: race.rank })}. ${t('contest.pts', { count: race.points })}. ${line}`}>
      <span className="tr-board-top">
        <span className="tr-rank">{race.rank}</span>
        <span className="tr-board-text">{race.part === 'final' && <small className="tr-board-kicker">{t('trip.me.finalLive')}</small>}
          <b>{t('trip.me.rank', { rank: race.rank })}</b>
          <p>{t('contest.pts', { count: race.points })} · {line}</p></span>
        {moved ? <span className={`tr-move ${moved > 0 ? 'up' : 'down'}`}>{moved > 0 ? `▲${moved}` : `▼${-moved}`}</span> : null}
      </span>
      <span className="tr-board-bar"><i style={{ width: `${pct * 100}%` }} /></span>
      {race.part === 'final' && race.headstart > 0 && <p>{t('trip.me.headstart', { count: race.headstart })}</p>}
    </section>
  )
}

function PrimaryCta({ data, crew, account, t, i18n, onCta, onSection, onJoin, onSignUp, onOpenToday, setData }) {
  const s = data.season
  const me = data.me
  const [busy, setBusy] = useState(false)
  const btn = (icon, label, onClick, secondary) => (
    <button type="button" className={`tr-cta${secondary ? ' is-secondary' : ''}`} onClick={onClick} disabled={busy}><Icon name={icon} size={20} />{label}</button>
  )
  if (isOver(s)) return btn('podium-outline', t('trip.cta.ranking'), () => { onCta('see_ranking'); onSection('ranking') }, true)
  if (!account) return null   // guests: "Grab my seat" and "Remind me" sit under the ticket
  if (s.phase === 'upcoming') {
    // "I'm in" (members; people without an account leave an email under the ticket). Before the tap, the consent line
    // for the one start-day email; after it, the promise.
    const notified = me?.joined === true || !!me?.notified
    return (
      <div className="tr-played">
        {btn(notified ? 'checkmark-circle-outline' : 'notifications-outline', t(notified ? 'trip.cta.notifyOn' : 'trip.cta.notify'), () => {
          if (notified) return
          onCta('notify'); setBusy(true)
          notifyContest(s.id, i18n.language).then(setData).catch(() => {}).finally(() => setBusy(false))
        }, notified)}
        <p className="tr-ticket-help">{t(notified ? 'trip.cta.notifyOnLine' : 'trip.cta.notifyConsent')}</p>
      </div>
    )
  }
  if (!me) return null
  if (me.joined === false) return me.canJoin ? btn('rocket-outline', t('trip.cta.join'), onJoin) : null
  if (me.disqualified || me.excluded) return null
  const played = !!getLastToday()?.myProof
  if (!played) return btn('camera-outline', t('trip.cta.play'), () => { onCta('play'); onOpenToday() })
  return (
    <div className="tr-played">
      <p><Icon name="checkmark-circle" size={20} />{t('trip.cta.played')}</p>
      {btn('person-add-outline', t('trip.cta.invite'), () => { onCta('invite', { friends: crew?.count ?? null }); onSection('friends') })}
    </div>
  )
}

/**
 * The guessing teaser (2026-12-09, the app's TeaserScreen): 1. the question and three big options; 2. how everyone guessed
 * (only once I guessed) and the countdown to the answer; 3. "I'm in" (a guest: an email), then "You're in", the Early
 * player stamp and "Invite a friend". The guess can change until the reveal; it never chooses the prize.
 */
function Teaser({ data, setData, account, t, i18n, onInvite }) {
  const s = data.season
  const tz = data.teaser
  const [changing, setChanging] = useState(false)
  const [busy, setBusy] = useState(null)
  // A guess taking more than half a second: a spinner in the tapped option's arrow (2026-12-12, owner).
  const [slow, setSlow] = useState(false)
  useEffect(() => { if (!busy) { setSlow(false); return undefined } const id = setTimeout(() => setSlow(true), 500); return () => clearTimeout(id) }, [busy])
  const [justIn, setJustIn] = useState(false)
  const [copied, setCopied] = useState(false)
  const [barOpen, setBarOpen] = useState(false)
  const [burst, setBurst] = useState(0)
  // The burst is gone once it has fallen (2026-12-10): nothing left on the page.
  useEffect(() => { if (!burst) return undefined; const id = setTimeout(() => setBurst(0), 1800); return () => clearTimeout(id) }, [burst])
  // The "I'm in" bar is fixed above the tab bar; the page keeps its height (+ the tab bar's) free under the last line.
  const pageRef = useRef(null)
  const barRef = useRef(null)
  useLayoutEffect(() => {
    const page = pageRef.current
    const bar = barRef.current
    if (!page || !bar) return undefined
    const measure = () => {
      const under = document.elementFromPoint(window.innerWidth / 2, window.innerHeight - 2)?.closest?.('.bottom-nav')
      const nav = under ? Math.max(0, window.innerHeight - under.getBoundingClientRect().top) : 0
      page.style.setProperty('--tz-nav-h', `${Math.round(nav)}px`)
      page.style.setProperty('--tz-bar-h', `${Math.ceil(bar.getBoundingClientRect().height)}px`)
    }
    measure()
    const ro = typeof ResizeObserver === 'function' ? new ResizeObserver(measure) : null
    ro?.observe(bar)
    window.addEventListener('resize', measure)
    return () => { ro?.disconnect(); window.removeEventListener('resize', measure) }
  }, [])
  const [guestDone] = useState(() => { try { return !account && localStorage.getItem(NOTIFY_KEY) === String(s.id) } catch { return false } })
  const now = useNow(30_000)
  // The guess tapped on /join (/trip?guess=a, 2026-12-10): shown as mine at once, the results block instead of the question,
  // while it is saved; the percentages come with the answer (they are only sent once guessed).
  const [joinGuess, setJoinGuess] = useState(() => {
    try {
      const g = new URLSearchParams(window.location.search).get('guess')
      return g && g !== tz.myGuess && tz.options.some(o => o.key === g) ? g : null
    } catch { return null }
  })
  const myKey = joinGuess ?? tz.myGuess
  const guessed = !!myKey && !changing
  const notified = justIn || !!data.me?.notified
  const seen = useRef(false)
  useEffect(() => { if (!seen.current) { seen.current = true; track('teaser_viewed', { guessed: !!tz.myGuess, test: s.isTest, platform_surface: 'web', ...funnelTags() }) } }, []) // eslint-disable-line react-hooks/exhaustive-deps
  const resultsSeen = useRef(false)
  useEffect(() => { if (guessed && !resultsSeen.current) { resultsSeen.current = true; track('teaser_results_viewed', { option: myKey, unlocked: !!tz.results?.pct, platform_surface: 'web', ...funnelTags() }) } }, [guessed, myKey])
  // Leaving the teaser page (2026-12-12): time on it and whether a guess was made, once, by beacon (tab hidden, page
  // gone, or another tab of the app opened).
  const guessedRef = useRef(guessed)
  guessedRef.current = guessed
  useEffect(() => {
    const t0 = Date.now()
    let left = false
    const leave = () => {
      if (left) return
      left = true
      trackBeacon('trip_leave', { seconds: Math.round((Date.now() - t0) / 1000), guessed: guessedRef.current, platform_surface: 'web', ...funnelTags() })
    }
    const onHide = () => { if (document.visibilityState === 'hidden') leave() }
    document.addEventListener('visibilitychange', onHide)
    window.addEventListener('pagehide', leave)
    return () => { document.removeEventListener('visibilitychange', onHide); window.removeEventListener('pagehide', leave); leave() }
  }, [])
  const revealAt = tz.revealAt ? Date.parse(tz.revealAt) : NaN
  const answerLine = tz.comingSoon || !Number.isFinite(revealAt) ? t('trip.bn.answerSoon') : t('trip.bn.answerIn', { time: shortLeft(revealAt - now, t) })
  const guess = (option, source = 'trip') => {
    if (busy) return
    setBusy(option)
    guessContest(s.id, option, i18n.language).then(d => {
      setData(d); setChanging(false)
      // A guess made: a confetti burst (none with reduce motion), not when changing an earlier one.
      if (d.result === 'new') setBurst(n => n + 1)
      track('teaser_guess', { option, changed: d.result === 'changed', source, platform_surface: 'web', ...funnelTags() })
    }).catch(() => {}).finally(() => { setBusy(null); setJoinGuess(null) })
  }
  // The guess tapped on /join (2026-12-10): /trip?guess=a places it once, then the address loses the parameter.
  const fromJoin = useRef(false)
  useEffect(() => {
    if (fromJoin.current) return
    fromJoin.current = true
    let g = null
    try { g = new URLSearchParams(window.location.search).get('guess') } catch { /* no URL */ }
    if (!g || !tz.options.some(o => o.key === g)) return
    try {
      const u = new URL(window.location.href)
      u.searchParams.delete('guess')
      window.history.replaceState(window.history.state, '', u.pathname + u.search + u.hash)
    } catch { /* the address stays */ }
    if (tz.myGuess !== g) guess(g, 'join')
  }, []) // eslint-disable-line react-hooks/exhaustive-deps
  const imIn = () => {
    if (notified || busy) return
    setJustIn(true)
    track('teaser_in_open', { guest: false, platform_surface: 'web', ...funnelTags() })
    // teaser_in once the server has it (2026-12-12), not on the tap.
    notifyContest(s.id, i18n.language).then(d => { setData(d); track('teaser_in', { guest: false, confirmed: true, platform_surface: 'web', ...funnelTags() }) })
      .catch(() => { setJustIn(false); track('teaser_email_error', { reason: 'network', guest: false, platform_surface: 'web', ...funnelTags() }) })
  }
  const longDate = (d) => dayMonth(d, i18n.language, 'long')
  const answerLong = tz.revealAt ? longDate(tz.revealAt.slice(0, 10)) : ''
  const startLong = s.startDate ? longDate(s.startDate) : ''
  // The first mention of the start date carries its year (2026-12-10).
  const startYear = s.startDate ? longDateYear(s.startDate, i18n.language) : ''
  const soon = tz.comingSoon || !answerLong
  // The clues (2026-12-10): the ones out, numbered, then the next one's date; nothing before the first.
  const shortDay = (d) => dayMonth(d, i18n.language, 'short')
  // The clues are app-only (2026-12-12, owner): the web says when the next one comes, in the app, never a clue's text
  // (the API doesn't send it to the web).
  const out = tz.clues?.length ?? 0
  const clueText = tz.nextClue ? t(out ? 'trip.teaser.clueAppNext' : 'trip.teaser.clueAppFirst', { date: shortDay(tz.nextClue) })
    : out ? t('trip.teaser.clueAppAll', { count: out }) : null
  const clues = clueText ? <p className="tz-clue-app" data-testid="teaser-clues"><Icon name="search-outline" size={16} />{clueText}</p> : null
  return (
    <div className="full-page full-page--tab tr-page" ref={pageRef}>
      <div className={`page-body tz-body${guessed ? ' is-guessed' : ''}`} data-testid="teaser-screen">
        {/* Under the headline (2026-12-10): the contest's start, the prize and its condition. */}
        {/* After a guess (2026-12-12, owner): the postcards collapse into the guess itself, so the bars and the app button show. */}
        {guessed ? (
          <h1 className="tz-ghead" data-testid="teaser-guessed-head">
            {(() => { const o = tz.options.find(x => x.key === myKey); return t('trip.teaser.guessedTitle', { option: o ? `${o.emoji}\u00a0${o.label}` : '' }) })()}
          </h1>
        ) : <TeaserCard size="large" tall title={tz.headline} marked={tz.headlineMarked} flags={tz.options.map(o => o.emoji)}
                    stamp={s.startDate ? <StartStamp date={s.startDate} t={t} locale={i18n.language} /> : null}
                    sub={s.goalPlayers ? t('trip.teaser.line', { date: startYear, count: s.goalPlayers }) : t('trip.teaser.lineNoGoal', { date: startYear })} />}
        {burst > 0 && <span className="tz-confetti" key={burst}><Confetti run /></span>}
        {!guessed ? (
          <section className="tz-block" data-testid="teaser-guess">
            {/* How it works (2026-12-10): what the guess is for; dates and the goal from the season, no destination, no prize. */}
            <div className="tz-how" data-testid="teaser-how">
              <b>{t('trip.teaser.howTitle')}</b>
              {/* Three steps, then the condition as a note (2026-12-10). */}
              <ol>
                {[startLong ? t('trip.teaser.how1', { date: startLong }) : t('trip.teaser.how1Soon'), t('trip.teaser.how2'), t('trip.teaser.how3')]
                  .map((line, i) => <li key={i}><i>{i + 1}</i><span>{line}</span></li>)}
              </ol>
              <small className="tz-how-note">{s.goalPlayers ? t('trip.teaser.how4', { count: s.goalPlayers }) : t('trip.teaser.how4NoGoal')}</small>
            </div>
            {clues}
            <div>
              <h2 className="tz-question">{tz.question}</h2>
              {/* "Answer on January 1", secondary, next to the question (2026-12-10). */}
              <p className="tz-answer-sub">{soon ? t('trip.bn.answerSoon') : t('trip.teaser.answerOn', { date: answerLong })}</p>
            </div>
            <p className="tz-tap">{t('trip.teaser.tapAnswer')}</p>
            {/* Buttons that read as buttons (2026-12-12, owner): an arrow, a darker bottom edge, a lift on load, orange
                and pressed in once tapped, a spinner in the arrow after half a second. */}
            {tz.options.map(o => (
              <button key={o.key} type="button" className={`tz-option${tz.myGuess === o.key ? ' is-mine' : ''}${busy === o.key ? ' is-on' : ''}${busy === o.key && slow ? ' is-wait' : ''}`}
                      disabled={!!busy} aria-pressed={tz.myGuess === o.key} aria-busy={busy === o.key} onClick={() => guess(o.key)}>
                <span className="tz-emoji" aria-hidden="true">{o.emoji}</span><span className="tz-olabel">{o.label}</span>
                <span className="tz-go" aria-hidden="true"><Icon name="arrow-forward" size={17} /><i className="tz-spin" /></span>
              </button>
            ))}
            <p className="tr-muted" data-testid="teaser-next">{t('trip.teaser.note')}{tz.results?.many ? ` ${t('trip.teaser.total', { count: tz.results.total })}` : ''}</p>
          </section>
        ) : (
          <section className="tz-block" data-testid="teaser-results">
            <span className="tz-kicker">{t('trip.teaser.resultsTitle')}</span>
            {tz.options.map(o => {
              const mine = myKey === o.key
              const pct = tz.results?.pct?.[o.key]
              return (
                <div key={o.key} className={`tz-result${mine ? ' is-mine' : ''}`}>
                  {pct != null && <i style={{ width: `${pct}%` }} />}
                  <span>{o.emoji} {o.label}{mine ? ` · ${t('trip.teaser.yourGuess')}` : ''}</span>
                  {pct != null ? <b>{pct}%</b> : <b className="tz-pct-none" aria-hidden="true">–</b>}
                </div>
              )
            })}
            {/* Below the threshold (2026-12-10): three empty bars and "Results unlock at 20 guesses · 15 to go". */}
            <p className="tr-muted" data-testid="teaser-unlock">{!tz.results ? '\u00a0'
              : !tz.results.pct ? t('trip.teaser.unlockAt', { n: tz.results.unlockAt ?? 20, left: tz.results.left ?? Math.max(0, (tz.results.unlockAt ?? 20) - tz.results.total) })
              : tz.results.many ? t('trip.teaser.total', { count: tz.results.total }) : '\u00a0'}</p>
            {/* The app first, then the answer by email, both right under the bars, never in a pinned bar (2026-12-12, owner). */}
            <LockInApp t={t} i18n={i18n} guess={myKey} season={s.id} start={startLong} />
            {notified || guestDone
              ? <p className="tr-notify-done" role="status"><Icon name="checkmark-circle" size={20} />{t('trip.teaser.inFor', { date: startLong })}</p>
              : <AnswerByEmail s={s} t={t} i18n={i18n} account={account} date={answerLong} onDone={() => setJustIn(true)} />}
            {/* Share my guess under the results (2026-12-10). */}
            <button type="button" className="btn-secondary tz-sharebtn" data-testid="teaser-share" onClick={() => {
              const mine = tz.options.find(o => o.key === myKey)
              track('teaser_share', { option: myKey, platform_surface: 'web' })
              shareLink({ type: 'teaser', path: '/join?utm_campaign=launch_season', text: t('trip.teaser.shareText', { guess: mine ? `${mine.emoji} ${mine.label}` : '' }), source: 'teaser' })
                .then(r => { if (r === 'copied') setCopied(true) })
            }}><Icon name="share-outline" size={18} />{copied ? t('trip.teaser.copied') : t('trip.teaser.shareBtn')}</button>
            <button type="button" className="ls-link-btn tz-change" onClick={() => setChanging(true)}>{t('trip.teaser.change')}</button>
            {clues}
            {tz.comingSoon || !Number.isFinite(revealAt) ? <p className="tz-answer">{answerLine}</p> : <CountdownBoard target={{ at: revealAt, label: 'cdAnswer' }} />}
            {notified && account && <span className="tz-stamp">{t('trip.teaser.early')}</span>}
          </section>
        )}
        {/* The invite bonus (2026-12-17): for an account (older web accounts), the rule and its progress, as in the app. */}
        {account && account.email_verified === false && <ConfirmEmail t={t} />}
        {account && data.inviteBonus && <InviteProgress b={data.inviteBonus} t={t} lastDay={longDate(data.inviteBonus.lastDay)} signedIn onInvite={onInvite} />}
        {/* "I'm in for February 1", always there, guess or not (2026-12-10): then "You're in ✓ · See you on February 1" + Invite.
            A guest gives an email (one on the answer day, one on the start day). */}
        {!guessed && <div className="tz-bar" ref={barRef} data-testid={notified || guestDone ? 'teaser-in-done' : 'teaser-in'}>
          {notified || guestDone ? (
            <div className="tz-bar-row">
              <b>{t('trip.teaser.inFor', { date: startLong })}</b>
              {account && onInvite && <button type="button" className="tzc-pill tz-bar-invite" onClick={onInvite}><Icon name="person-add-outline" size={16} />{t('trip.bn.act.inviteShort')}</button>}
            </div>
          ) : account ? (
            <>
              <button type="button" className="today-cta dc-full btn-primary" onClick={imIn}><Icon name="notifications-outline" size={18} />{t('trip.teaser.imInFor', { date: startLong })}</button>
              <small>{t('trip.teaser.consent')}</small>
            </>
          ) : barOpen ? (
            <NotifyEmail s={s} t={t} i18n={i18n} noteKey="trip.teaser.emailNote" doneText={t('trip.teaser.inFor', { date: startLong })}
                         onDone={() => track('teaser_in', { guest: true, confirmed: true, platform_surface: 'web', ...funnelTags() })}
                         onCta={(name, extra) => { track('trip_cta', { cta: name, phase: 'teaser', platform_surface: 'web', ...extra }) }} />
          ) : (
            <>
              <button type="button" className="today-cta dc-full btn-primary" onClick={() => { setBarOpen(true); track('teaser_in_open', { guest: true, platform_surface: 'web', ...funnelTags() }) }}><Icon name="notifications-outline" size={18} />{t('trip.teaser.imInFor', { date: startLong })}</button>
              <small>{t('trip.teaser.emailNote')}</small>
            </>
          )}
        </div>}
      </div>
    </div>
  )
}

/** Apple has its own App Store badge in these locales (public/badges/app-store); the others show the English one. */
const APPLE_BADGES = ['en', 'fr', 'vi', 'es', 'it', 'pt-br', 'pt-pt', 'de', 'nl', 'zh-hans', 'zh-hant', 'ja', 'ko', 'th', 'id', 'ru']
/** Android: "Lock in your guess in the app" once a store build places the web guess on its first launch (2.2.3+). */
const ANDROID_CARRY_LIVE = false

/**
 * The app as the obvious next step after a guess (2026-12-12, owner): "This trip is won in the app.", "Get the free app"
 * to this phone's store with the visit's attribution and the guess, "One photo a day from February 1...", then the
 * official badges, this phone's store first (both on a computer, where the badges are the buttons).
 */
function LockInApp({ t, i18n, guess, season, start }) {
  const store = storeForAgent(navigator.userAgent || '')
  const href = (st) => withAttribution(storeLink(st, { action: 'teaser', surface: webSurface(), medium: 'trip', campaign: 'launch_season', guess, season }), visitorAttribution(), import.meta.env.VITE_APPSTORE_PT)
  const os = /android/i.test(navigator.userAgent || '') ? 'android' : /iphone|ipad|ipod/i.test(navigator.userAgent || '') ? 'ios' : 'desktop'
  const tap = (st, via) => () => {
    track('trip_cta', { cta: 'store', store: st, via, device_os: os, phase: 'teaser', platform_surface: 'web', ...funnelTags() })
    // The store tap per place (2026-12-12, Admin's funnel: /join's first page, its "Get the app" page, Trip).
    track('getapp_store', { place: 'trip', via, store: st, platform: os, platform_surface: 'web', ...funnelTags() })
  }
  const lang = i18n.language || 'en'
  // This phone's badge only; both on a computer (2026-12-12, owner).
  const order = store ? [store] : ['ios', 'android']
  // "Get the app" seen: once, when half of it is on screen.
  const box = useRef(null)
  useEffect(() => {
    const el = box.current
    if (!el || !window.IntersectionObserver) return
    const io = new IntersectionObserver(es => {
      if (es.some(e => e.isIntersecting)) { io.disconnect(); track('getapp_seen', { place: 'trip', platform: os, platform_surface: 'web', ...funnelTags() }) }
    }, { threshold: 0.5 })
    io.observe(el)
    return () => io.disconnect()
  }, [os])
  return (
    <div className="tz-app" data-testid="teaser-app" ref={box}>
      <p className="tz-app-line">{t('trip.teaser.wonInApp')}</p>
      {store && <a className="today-cta dc-full btn-primary tz-lock" href={href(store)} target="_blank" rel="noopener" onClick={tap(store, 'button')}>
        <Icon name="download-outline" size={18} />{t(store === 'android' && ANDROID_CARRY_LIVE ? 'trip.teaser.lockApp' : 'trip.teaser.freeApp')}</a>}
      <small className="tz-lock-line">{start ? t('trip.teaser.appSub', { date: start }) : t('trip.teaser.appSubSoon')}</small>
      <div className="tz-badges">
        {order.map(st => (
          <a key={st} className="tz-badge" href={href(st)} target="_blank" rel="noopener" onClick={tap(st, 'badge')}>
            {st === 'ios'
              ? <img src={`/badges/app-store/${APPLE_BADGES.includes(lang) ? lang : 'en'}.svg`} alt="App Store" height="40" />
              : <img src={`/badges/google-play/${lang}.png`} alt="Google Play" height="40" />}
          </a>
        ))}
      </div>
    </div>
  )
}

/** "Or get the answer by email on January 1" (2026-12-12): the field shown at once; an error says so and keeps the text. */
function AnswerByEmail({ s, t, i18n, account, date, onDone }) {
  const [email, setEmail] = useState('')
  const [state, setState] = useState('idle')
  // A quiet fallback under the badges (2026-12-12, owner): a link that opens the field, focused.
  const [open, setOpen] = useState(false)
  const inputRef = useRef(null)
  useEffect(() => { if (open) inputRef.current?.focus() }, [open])
  const label = t('trip.teaser.emailOr', { date })
  const focused = useRef(false)
  const onFocus = () => { if (!focused.current) { focused.current = true; track('teaser_email_focus', { guest: !account, platform_surface: 'web', ...funnelTags() }) } }
  const send = (value) => {
    setState('busy')
    if (account) track('teaser_in_open', { guest: false, platform_surface: 'web', ...funnelTags() })
    notifyContest(s.id, i18n.language, value).then(() => {
      if (value) try { localStorage.setItem(NOTIFY_KEY, String(s.id)) } catch { /* storage off */ }
      track('teaser_in', { guest: !account, confirmed: true, after_guess: true, platform_surface: 'web', ...funnelTags() })
      onDone()
    }).catch(err => {
      const invalid = err?.message === 'invalid_email'
      track('teaser_email_error', { reason: invalid ? 'invalid' : 'network_or_server', guest: !account, platform_surface: 'web', ...funnelTags() })
      setState(invalid ? 'invalid' : 'failed')
    })
  }
  const note = state === 'invalid' ? t('trip.notify.emailInvalid') : state === 'failed' ? t('trip.teaser.emailFailed') : t('trip.teaser.emailOrNote')
  const noteEl = <small className={state === 'invalid' || state === 'failed' ? 'tr-notify-err' : 'tr-muted'} role={state === 'failed' ? 'alert' : undefined}>{note}</small>
  if (!open) {
    return <button type="button" className="ls-link-btn tz-email-link" data-testid="teaser-email-link"
                   onClick={() => { setOpen(true); track('teaser_email_open', { guest: !account, platform_surface: 'web', ...funnelTags() }) }}>{t('trip.teaser.emailLink')}</button>
  }
  if (account) {
    return (
      <div className="tz-email">
        <button type="button" className="btn-secondary tz-email-one" disabled={state === 'busy'} onClick={() => send()}><Icon name="mail-outline" size={18} />{label}</button>
        {noteEl}
      </div>
    )
  }
  return (
    <form className="tz-email" noValidate onSubmit={e => { e.preventDefault(); const v = email.trim(); if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) { setState('invalid'); return } send(v) }}>
      <label htmlFor="tz-email-in">{label}</label>
      <div className="tr-notify-row">
        <input id="tz-email-in" ref={inputRef} type="email" inputMode="email" autoComplete="email" enterKeyHint="send" placeholder={t('trip.notify.emailPlaceholder')}
               value={email} onFocus={onFocus} onChange={e => { setEmail(e.target.value); if (state !== 'busy') setState('idle') }} aria-invalid={state === 'invalid'} />
        <button type="submit" className="tr-cta is-secondary" disabled={state === 'busy'}>{t('trip.teaser.emailSend')}</button>
      </div>
      {noteEl}
    </form>
  )
}


/**
 * The teaser's answer (2026-12-10, the app's RevealCard), on top of the Trip page for 7 days after the reveal: "It's
 * Vietnam 🇻🇳", my guess right or not, how everyone guessed with the answer marked; a right guess shares "I guessed it!".
 */
function Reveal({ reveal, t }) {
  const [copied, setCopied] = useState(false)
  const seen = useRef(false)
  useEffect(() => { if (!seen.current) { seen.current = true; track('teaser_reveal_viewed', { right: reveal.right, platform_surface: 'web' }) } }, []) // eslint-disable-line react-hooks/exhaustive-deps
  const a = reveal.answer
  if (!a) return null
  const answer = `${a.label} ${a.emoji}`
  const mine = reveal.options.find(o => o.key === reveal.myGuess)
  const pctRight = reveal.results.pct?.[a.key]
  return (
    <section className="tz-reveal" data-testid="teaser-reveal">
      <span className="tz-kicker">{t('trip.reveal.kicker')}</span>
      <h2>{t('trip.bn.itsAnswer', { answer })}</h2>
      {reveal.right === true ? <p className="tz-you is-right">✓ {t('trip.reveal.right')}</p>
        : mine ? <p className="tz-you">{t('trip.reveal.wrong', { guess: `${mine.emoji} ${mine.label}` })}</p> : null}
      {pctRight != null && <p className="tr-muted">{t('trip.reveal.found', { pct: pctRight })}</p>}
      {reveal.options.map(o => {
        const isMine = o.key === reveal.myGuess, isRight = o.key === a.key
        const pct = reveal.results.pct?.[o.key]
        return (
          <div key={o.key} className={`tz-result${isMine ? ' is-mine' : ''}${isRight ? ' is-right' : ''}`}>
            {pct != null && <i style={{ width: `${pct}%` }} />}
            <span>{o.emoji} {o.label}{isRight ? ' ✓' : ''}{isMine ? ` · ${t('trip.teaser.yourGuess')}` : ''}</span>
            {pct != null && <b>{pct}%</b>}
          </div>
        )
      })}
      {reveal.right === true && (
        <button type="button" className="btn-secondary tz-sharebtn" onClick={() => {
          track('teaser_share', { won: true, platform_surface: 'web' })
          shareLink({ type: 'teaser', path: '/join?utm_campaign=launch_season', text: t('trip.teaser.shareTextWon', { answer }), source: 'teaser_reveal' })
            .then(r => { if (r === 'copied') setCopied(true) })
        }}><Icon name="share-outline" size={18} />{copied ? t('trip.teaser.copied') : t('trip.reveal.share')}</button>
      )}
    </section>
  )
}

// The web's "I'm in" without an account: an email, kept for one message when the race starts.
const NOTIFY_KEY = 'hilads_trip_notify'
function NotifyEmail({ s, t, i18n, onCta, onDone, noteKey = 'trip.notify.emailNote', doneKey = 'trip.notify.emailDone', doneText = null }) {
  const focused = useRef(false)
  const [email, setEmail] = useState('')
  const [state, setState] = useState(() => { try { return localStorage.getItem(NOTIFY_KEY) === String(s.id) ? 'done' : 'idle' } catch { return 'idle' } })
  if (state === 'done') return <p className="tr-notify-done" role="status"><Icon name="checkmark-circle" size={20} />{doneText ?? t(doneKey)}</p>
  const submit = e => {
    e.preventDefault()
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim())) { setState('invalid'); return }
    onCta('notify', { guest: true, channel: 'email' }); setState('busy')
    notifyContest(s.id, i18n.language, email.trim()).then(() => {
      try { localStorage.setItem(NOTIFY_KEY, String(s.id)) } catch { /* storage off */ }
      track('trip_notify', { guest: true, channel: 'email', platform_surface: 'web' })
      onDone?.()
      setState('done')
    }).catch(err => {
      track('teaser_email_error', { reason: err?.message === 'invalid_email' ? 'invalid' : 'network_or_server', guest: true, platform_surface: 'web', ...funnelTags() })
      setState(err?.message === 'invalid_email' ? 'invalid' : 'failed')
    })
  }
  return (
    <form className="tr-notify" onSubmit={submit} noValidate>
      <label htmlFor="tr-notify-email">{t('trip.notify.email')}</label>
      <div className="tr-notify-row">
        <input id="tr-notify-email" type="email" inputMode="email" autoComplete="email" placeholder={t('trip.notify.emailPlaceholder')}
               aria-label={t('trip.notify.email')} value={email}
               onFocus={() => { if (!focused.current) { focused.current = true; track('teaser_email_focus', { guest: true, platform_surface: 'web', ...funnelTags() }) } }} onChange={e => { setEmail(e.target.value); if (state === 'invalid' || state === 'failed') setState('idle') }}
               aria-invalid={state === 'invalid'} />
        <button type="submit" className="tr-cta" disabled={state === 'busy'}><Icon name="notifications-outline" size={18} />{t('trip.notify.emailSend')}</button>
      </div>
      <small className={state === 'invalid' || state === 'failed' ? 'tr-notify-err' : 'tr-muted'} role={state === 'failed' ? 'alert' : undefined}>{state === 'invalid' ? t('trip.notify.emailInvalid') : state === 'failed' ? t('trip.teaser.emailFailed') : t(noteKey)}</small>
    </form>
  )
}

function Winner({ data, ranking, t, onOpenProfile }) {
  const s = data.season
  const w = s.winner
  const me = data.me?.joined ? data.me : null
  const name = w ? (w.username ? '@' + w.username : w.displayName ?? '') : ''
  // The announcement time (Admin), while it is still to come (2026-12-09); past it without a winner: "checking", no countdown.
  const now = useNow(30_000)
  const announceAt = s.resultsAt ? Date.parse(s.resultsAt) : NaN
  const announceLeft = !w && Number.isFinite(announceAt) && announceAt > now ? announceAt - now : null
  return (
    <section className="tr-card is-reached tr-winner">
      {w ? (
        <>
          <AvatarWithFlag userId={w.userId} displayName={w.displayName ?? w.username} photoUrl={w.photoUrl} size={88} />
          <h3 className="tr-card-title">{t('trip.over.winnerTitle', { name })}</h3>
          <p>{contestGoal(data.counter) === null || data.counter?.reached ? t('trip.over.winnerTrip', { name, prize: s.prize?.title || s.name }) : fallbackOf(s) ? t('trip.over.winnerFallback', { name, prize: fallbackOf(s) }) : null}</p>
        </>
      ) : (
        <>
          <Icon name="hourglass-outline" size={34} />
          <h3 className="tr-card-title">{t('trip.over.title')}</h3>
          <p className="tr-muted">{t('trip.over.text')}</p>
          {announceLeft !== null && <p><b>{t('trip.over.announceIn', { time: shortLeft(announceLeft, t) })}</b></p>}
          {s.provisional === true && <span className="tr-provisional">{t('trip.over.provisional')}</span>}
          {ranking?.rows?.length > 0 && <Podium rows={ranking.rows.slice(0, 3)} meId={ranking.me?.userId ?? null} t={t} onOpenProfile={onOpenProfile} />}
        </>
      )}
      {me?.finalRank ? <b className="tr-you-finished">{t('trip.over.yourRank', { rank: me.finalRank })}</b> : null}
    </section>
  )
}

// ── Ranking ───────────────────────────────────────────────────────────────────

// The head start a place in the race would earn at the final week: (N - rank + 1) x per rank, 0 outside the top N (Contest::headstartPoints).
const headstartFor = (rank, topN, per = 1) => (rank != null && rank >= 1 && rank <= topN ? (topN - rank + 1) * Math.max(1, per) : 0)

/** Where I stand in the race, before the final week (the app's raceStatus): from real data only. */
function raceStatus(s, ranking, joined) {
  if (s.phase !== 'season' || !ranking || ranking.phase === 'final') return null
  if (!joined) return { kind: 'out' }
  const me = ranking.me
  if (!me || !me.rank || me.points <= 0) return { kind: 'zero' }
  const { topN: hs, per } = headstartOf(s)
  if (me.rank <= hs) return { kind: 'top', rank: me.rank, headstart: headstartFor(me.rank, hs, per) }
  const last = ranking.rows[hs - 1]
  return { kind: 'chase', rank: me.rank, gap: Math.max(1, (last?.points ?? 0) - me.points) }
}

function RaceStatusBubble({ status, t, onClick }) {
  const lang = i18next.language
  const text = status.kind === 'top' ? t('trip.ranking.statusTop', { place: ordinal(status.rank, lang), count: status.headstart })
    : status.kind === 'chase' ? t('trip.ranking.statusChase', { place: ordinal(status.rank, lang), count: status.gap })
    : status.kind === 'zero' ? t('trip.ranking.statusZero') : t('trip.ranking.statusOut')
  const icon = status.kind === 'top' ? 'flash' : status.kind === 'chase' ? 'trending-up' : status.kind === 'zero' ? 'camera-outline' : 'rocket-outline'
  const Tag = onClick ? 'button' : 'div'
  return (
    <Tag {...(onClick ? { type: 'button', onClick } : {})} className={`tr-status${status.kind === 'top' ? ' is-top' : ''}`} data-testid={`trip-status-${status.kind}`}>
      <Icon name={icon} size={20} /><span>{text}</span>{onClick && <Icon name="chevron-forward" size={16} />}
    </Tag>
  )
}

function Ranking({ s, ranking, meId, t, i18n, onOpenProfile, passPhotos = 0, onRules }) {
  const final = ranking?.phase === 'final'
  const { topN: hs, per, max } = headstartOf(s)
  const mine = ranking?.me ?? null
  const rows = ranking?.rows ?? []
  // The race before the final week: the head-start zone, like qualification places in a football table (2026-11-30).
  const race = !final && s.phase === 'season' && hs > 0
  const fewer = rows.length <= hs
  // Qualified for the final week (the server's finalEligible): a check mark, its legend under the title.
  const hasPass = r => passPhotos > 0 && r.finalEligible === true
  const bonus = r => (final ? r.headstart : race ? headstartFor(r.rank, hs, per) : 0)
  const zoneRows = race ? rows.slice(0, hs) : []
  const restRows = race ? rows.slice(hs) : rows.slice(3)
  return (
    <div className="tr-stack">
      <h3 className="tr-section-title">{t(final ? 'trip.ranking.final' : 'trip.ranking.before')}
        {s.phase === 'final' && <span className="tr-live"><i className="tr-live-dot" aria-hidden="true" />{t('trip.ranking.live')}</span>}
        {s.provisional === true && <span className="tr-provisional">{t('trip.over.provisional')}</span>}</h3>
      {race && rows.length > 0 && (
        <button type="button" className="tr-legend" onClick={onRules} disabled={!onRules} data-testid="trip-zone-legend">
          <span className="tr-legend-line"><i className="tr-swatch" aria-hidden="true" />
            <span>{fewer ? t('trip.ranking.zoneAll', { count: hs }) : t('trip.ranking.zone', { count: hs, max, min: per, first: ordinal(1, i18n.language), last: ordinal(hs, i18n.language) })}</span>
            {onRules && <Icon name="chevron-forward" size={14} />}</span>
          {passPhotos > 0 && <span className="tr-legend-line"><span className="tr-qual-mark"><Icon name="checkmark-circle" size={16} /></span><span>{t('trip.ranking.passLegend')}</span></span>}
        </button>
      )}
      {mine?.rank && <div className="tr-pinned"><small>{t('trip.ranking.you')}</small><RaceRow row={mine} me bonus={bonus(mine)} pass={hasPass(mine)} chip={race} t={t} onOpenProfile={onOpenProfile} /></div>}
      {!ranking ? <p className="tr-muted">…</p> : rows.length === 0 ? (
        <section className="tr-card"><p>{s.phase === 'upcoming' ? t('trip.ranking.emptyUpcoming', { date: shortDate(s.startDate, i18n.language) }) : t('trip.ranking.empty')}</p></section>
      ) : race ? (
        <section className="tr-card">
          <div className="tr-zone" data-testid="trip-zone">
            <Podium rows={zoneRows.slice(0, 3)} meId={meId} t={t} onOpenProfile={onOpenProfile} bonusFor={bonus} />
            <div className="tr-rows">{zoneRows.slice(3).map(r => <RaceRow key={r.userId} row={r} me={r.userId === meId} bonus={bonus(r)} pass={hasPass(r)} chip t={t} onOpenProfile={onOpenProfile} />)}</div>
          </div>
          {!fewer && <div className="tr-cut" role="separator" aria-label={t('trip.ranking.cutLine')}><i /><span>{t('trip.ranking.cutLine')}</span><i /></div>}
          <div className="tr-rows">{restRows.map(r => <RaceRow key={r.userId} row={r} me={r.userId === meId} pass={hasPass(r)} t={t} onOpenProfile={onOpenProfile} />)}</div>
        </section>
      ) : (
        <section className="tr-card">
          <Podium rows={rows.slice(0, 3)} meId={meId} t={t} onOpenProfile={onOpenProfile} bonusFor={bonus} />
          <div className="tr-rows">{restRows.map(r => <RaceRow key={r.userId} row={r} me={r.userId === meId} bonus={bonus(r)} pass={hasPass(r)} t={t} onOpenProfile={onOpenProfile} />)}</div>
        </section>
      )}
      <p className="tr-note"><Icon name="flag-outline" size={20} />
        <span>{final ? t('trip.ranking.noteFinal', { date: shortDate(s.finalWeekStart, i18n.language), count: hs, max, end: shortDate(s.endDate, i18n.language) })
          : t('trip.ranking.noteBefore', { date: shortDate(s.finalWeekStart, i18n.language), count: hs, max })} {t('trip.ranking.ties')}</span></p>
      {/* Same "pts" as World, different totals: said here (critique 2026-11-29). */}
      <p className="tr-muted">{t('trip.ranking.ptsNote', { world: i18next.t('scope.world', { ns: 'common' }) })}</p>
    </div>
  )
}

function RaceRow({ row, me, bonus, pass = false, chip = false, t, onOpenProfile }) {
  const name = row.username ? '@' + row.username : row.displayName ?? ''
  const moved = row.prevRank != null ? row.prevRank - row.rank : null
  const move = moved === null ? t('trip.ranking.new') : moved > 0 ? `▲${moved}` : moved < 0 ? `▼${-moved}` : null
  const moveA11y = moved === null ? t('trip.ranking.new') : moved > 0 ? t('trip.ranking.up', { count: moved }) : moved < 0 ? t('trip.ranking.down', { count: -moved }) : ''
  return (
    <button type="button" className={`tr-row${me ? ' is-me' : ''}`} onClick={() => onOpenProfile(row.userId, row.displayName ?? row.username)}
            aria-label={`${ordinal(row.rank, i18next.language)}, ${name}${me ? `, ${t('contest.youLabel')}` : ''}, ${t('contest.pts', { count: row.points })}, ${t('contest.votesN', { count: (row.votes ?? row.likes ?? 0) })}${pass ? `, ${t('trip.ranking.passA11y')}` : ''}${chip && bonus > 0 ? `, ${t('trip.ranking.hsA11y', { count: bonus })}` : ''}${moveA11y ? `, ${moveA11y}` : ''}`}>
      <span className="tr-row-n">{row.rank}</span>
      <AvatarWithFlag userId={row.userId} displayName={row.displayName ?? row.username} photoUrl={row.photoUrl} size={36} />
      <span className="tr-row-name">{me ? t('contest.youLabel') : name}
        {pass && <span className="tr-qual-mark" aria-hidden="true"><Icon name="checkmark-circle" size={14} /></span>}
        {bonus > 0 && !chip && <span className="ls-hs">{t('contest.hsBadge', { count: bonus })}</span>}
        {/* Votes next to points (2026-12-07): most players tie on points, votes rank them. */}
        <small className="tr-row-votes">{t('contest.votesN', { count: (row.votes ?? row.likes ?? 0) })}</small></span>
      {move && <span className={`tr-row-move${moved === null ? ' new' : moved > 0 ? ' up' : ' down'}`} aria-hidden="true">{move}</span>}
      <b className="tr-row-pts">{row.points}</b>
      {chip && bonus > 0 && <span className="tr-hs-chip" aria-hidden="true">+{bonus}</span>}
    </button>
  )
}

// ── Friends ───────────────────────────────────────────────────────────────────

function Friends({ s, crew, account, invite, t, i18n, onCta, onSignUp }) {
  // The contest's invite bonus (2026-12-17) when Admin has it on; else the regular points (the list's statuses).
  const friendPts = invite?.points ?? crew?.points?.friend ?? s.points?.friend ?? 10
  const steps = [['share-social-outline', t('trip.friends.step1')], ['person-add-outline', t('trip.friends.step2')], ['camera-outline', t('trip.friends.step3', { points: friendPts })]]
  const share = () => {
    if (!crew) return
    onCta('share_invite', { friends: crew.count })
    shareLink({ type: 'invite', path: `/today?ref=${crew.code}`, text: t('invite.shareLine'), source: 'trip_friends' })
  }
  return (
    <div className="tr-stack">
      <section className="tr-card">
        <h3 className="tr-card-title">{t('trip.friends.title', { points: friendPts })}</h3>
        <ol className="tr-steps">{steps.map(([icon, text], i) => <li key={i}><i>{i + 1}</i><Icon name={icon} size={26} /><span>{text}</span></li>)}</ol>
      </section>
      {!account ? (
        <Locked t={t} text={t('trip.friends.locked')} onClick={() => { onCta('sign_up'); onSignUp() }} />
      ) : (
        <>
          {/* The invite bonus (2026-12-17): the whole contest's cap, no monthly reset; nothing while Admin has it off. */}
          {invite
            ? <InviteProgress b={invite} t={t} lastDay={dayMonth(invite.lastDay, i18n.language, 'long')} signedIn onInvite={share} />
            : <button type="button" className="tr-cta" onClick={share} disabled={!crew}><Icon name="share-outline" size={20} />{t('trip.friends.share')}</button>}
          <section className="tr-card">
            <h3 className="tr-card-title">{t('trip.friends.list')}</h3>
            {(crew?.clicks ?? 0) > 0 && <div className="tr-friend"><Icon name="eye-outline" size={20} /><span>{t('invite.clicks', { count: crew.clicks })}</span></div>}
            {!crew || crew.friends.length === 0 ? <p className="tr-muted">{t('trip.friends.none')}</p> : crew.friends.map(f => {
              const status = f.status ?? (f.credited ? 'credited' : 'joined')
              return (
                <div key={f.id} className="tr-friend">
                  <AvatarWithFlag userId={f.id} displayName={f.displayName ?? f.username} photoUrl={f.photoUrl} size={36} />
                  <b>{f.username ? '@' + f.username : f.displayName ?? ''}</b>
                  <span className={`tr-friend-status${status === 'credited' ? ' is-ok' : ''}`}>
                    {status === 'credited' ? t('invite.status.credited', { points: friendPts }) : t(`invite.status.${status === 'played' ? 'played' : 'joined'}`)}</span>
                </div>
              )
            })}
          </section>
        </>
      )}
    </div>
  )
}

// ── Rules ─────────────────────────────────────────────────────────────────────

function Rules({ s, counter, invite, t, i18n, onCta, onSection }) {
  const d = x => shortDate(x, i18n.language)
  const p = s.points ?? { play: 10, podium: [30, 20, 10], week: 30, friend: 10, crew: 50, crewSize: 5, friendsPerMonth: 5 }
  const { topN: hs, max, min } = headstartOf(s)
  const goal = contestGoal(counter)
  return (
    <div className="tr-stack">
      <section className="tr-card">
        <h3 className="tr-card-title">{t('trip.rules.howTitle')}</h3>
        {/* The owner's three steps + the goal and "Join by" boxes (2026-12-07): the prize page's HowToWin (and the app's, /join's). */}
        <HowToWin s={s} goal={goal} reached={!!counter?.reached || (goal !== null && (counter?.players ?? 0) >= goal)} />
      </section>
      {/* How points are counted: the main card, then the friends bonus (docs/mockups/hilads_rules_points_mockup.html). */}
      <h3 className="tr-section-label">{t('trip.rules.pointsTitle')}</h3>
      <section className="tr-card pc-card">
        <div className="pc-head"><span className="pc-icon" aria-hidden="true">📸</span><span><b>{t('trip.rules.playTitle')}</b><small>{t('trip.rules.playSub')}</small></span></div>
        <div className="pc-line"><span className="pc-emoji" aria-hidden="true">🎯</span><span className="pc-text">{t('trip.rules.playDaily')}<small>{t('trip.rules.playDailySub')}</small></span><span className="pc-pts">+{p.play}</span></div>
        <div className="pc-line"><span className="pc-emoji" aria-hidden="true">👑</span><span className="pc-text">{t('trip.rules.podiumLine')}<small>{t('trip.rules.podiumSub')}</small></span></div>
        <div className="pc-podium">
          {p.podium.map((pts, i) => (
            <div key={i} className="pc-place"><RankMedal rank={i + 1} podium size={26} /><span>{t('trip.rules.place', { rank: i + 1 })}</span><span className="pc-pts">+{pts}</span></div>
          ))}
        </div>
        {/* The day's places 4 to 10, only once the server pays them (the day's top 10). */}
        {p.top10 && <p className="tr-muted">{t('trip.rules.top10', { points: p.top10.points, photos: p.top10.minPhotos })}</p>}
      </section>
      {/* The invite bonus (2026-12-17): the contest's own rule (whole contest, no month); nothing while Admin has it off. */}
      {invite && <div className="pc-divider" aria-hidden="true"><span>{t('trip.rules.plusBonus')}</span></div>}
      {invite && (
      <section className="pc-bonus">
        <span className="pc-tag">{t('trip.rules.bonusTag')}</span>
        <div className="pc-head"><span className="pc-icon" aria-hidden="true">🎁</span><span><b>{t('trip.rules.bonusTitle')}</b><small>{t('trip.inviteBonus.sub', { cap: invite.cap, max: invite.max })}</small></span></div>
        <div className="pc-line"><span className="pc-emoji" aria-hidden="true">🤝</span><span className="pc-text">{t('trip.rules.bonusFriend')}</span><span className="pc-pts">+{invite.points}</span></div>
        <div className="pc-line"><span className="pc-emoji" aria-hidden="true">🎉</span><span className="pc-text">{t('trip.inviteBonus.crewLine', { cap: invite.cap })}</span><span className="pc-pts">+{invite.crewPoints}</span></div>
        <button type="button" className="pc-btn" onClick={() => { onCta('rules_invite'); onSection('friends') }}>{t('trip.rules.bonusCta')}</button>
      </section>
      )}
      <ul className="pc-notes">
        <li><span aria-hidden="true">✅</span>{t('trip.rules.note1')}</li>
        <li><span aria-hidden="true">📅</span>{t('trip.rules.note2', { date: d(s.startDate) })}</li>
        <li><span aria-hidden="true">🔥</span>{t('trip.rules.note3')}</li>
        {invite && <li><span aria-hidden="true">🤝</span>{t('trip.inviteBonus.notFinal', { date: shortDate(invite.lastDay, i18n.language) })}</li>}
        <li><span aria-hidden="true">⚖️</span>{t('trip.rules.tiesVotes')}</li>
        <li><span aria-hidden="true">🚫</span>{t('trip.rules.fairPlay')}</li>
      </ul>
      <section className="tr-card">
        <h3 className="tr-card-title">{t('trip.rules.finalTitle')}</h3>
        {s.finalWeekMinPhotos > 0 && <p><b>{t('trip.rules.final0', { photos: s.finalWeekMinPhotos })}</b></p>}
        <p>{t('trip.rules.final1', { date: d(s.finalWeekStart) })}</p>
        {hs > 0 && <p>{t('trip.rules.final2', { count: hs, max, min })}</p>}
        {s.rules.finalVotesStrict === true && <p>{t('trip.rules.finalVotes')}</p>}
        <p>{t('trip.rules.final3')}</p>
        {s.resultsAt && <p>{t('trip.rules.provisional')}</p>}
      </section>
      <section className="tr-card">
        <h3 className="tr-card-title">{t('trip.rules.prizeTitle')}</h3>
        <p><b>{s.prize?.title || s.name}</b></p>
        {s.prize?.subtitle && <p>{s.prize.subtitle}</p>}
        {s.prize?.description && <p className="tr-muted">{s.prize.description}</p>}
        <SouvenirLine souvenir={s.souvenir} />
      </section>
      {/* The players' goal only when the campaign has one (Admin; empty = the prize is unconditional). */}
      {goal !== null && (
        <section className="tr-card">
          <h3 className="tr-card-title">{t('trip.rules.goalTitle')}</h3>
          <p>{t('trip.rules.goalText', { players: goal })}</p>
          <p><b>{(counter.reached ?? counter.players >= goal) ? t('trip.rules.goalReached', { goal }) : t('trip.rules.goalProgress', { players: counter.players, goal })}</b></p>
          {fallbackOf(s) && <p>{t('trip.rules.fallbackText', { goal, date: d(s.endDate), prize: fallbackOf(s) })}</p>}
        </section>
      )}
      <section className="tr-card">
        <h3 className="tr-card-title">{t('trip.rules.whoTitle')}</h3>
        <ul className="tr-who">{['who1', 'who2', 'who3', 'who4', 'who5'].map(k => <li key={k}><Icon name="checkmark" size={16} />{t(`trip.rules.${k}`)}</li>)}</ul>
      </section>
      <a className="tr-cta is-secondary" href={s.rulesUrl} target="_blank" rel="noreferrer" onClick={() => onCta('rules_full')}>
        <Icon name="open-outline" size={20} />{t('trip.rules.full')}</a>
    </div>
  )
}
