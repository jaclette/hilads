import { useEffect, useRef, useState } from 'react'
import LaunchSeasonCard from '../contest/LaunchSeasonCard'
import { useTranslation } from 'react-i18next'
import { fetchDailyArchive, fetchDailyBoard, fetchDailyCalendar, fetchDailySheet, fetchDailyToday } from '../../api'
import { shortCityName } from '../../i18n/cityName'
import { track } from '../../lib/analytics'
import { shareLink } from '../../lib/shareLink'
import { deviceStore, themeName } from '../map/spotsShared'
import { openAppModal } from '../AppModal'
import { themeIcon } from '../../lib/icons'
import Icon from '../Icon'
import { useScoringPoints } from '../passport/ScoringCards'
import WhileAwayCard from '../notifications/WhileAwayCard'
import LikesCard from '../notifications/LikesCard'
import { ResultsCard } from '../ranks/ResultsCard'
import TodayCountries, { todayCities, useTodayCountries } from './TodayCountries'
import {
  challengeCover, useDaily, useDc, useCountdown, formatCountdown, isFinalHours, seedProofs, seedVotesLeft, StatusChip, setLastHere, setLastToday, useOriginal,
  useVoteCount, RankMedal,
} from '../daily/dailyShared'
import { openPhotoComments } from '../daily/PhotoCommentsSheet'
import { useCommentSummary } from '../daily/comments'
import { ymd } from '../daily/CalendarScreen'
import { coverImage, thumbUrl } from '../../lib/imageThumb'
import { thumbFallback } from '../../lib/thumbFallback'
import { FlagSticker, Wordmark, themeColor } from '../joy/Joy'
import { SeasonalDayIcon, SeasonalHeroDecor, SeasonalTeaser, isEventDay, setSeasonalEvent, useSeasonal, useSeasonalAttr, useSeasonalLive } from '../event/seasonal'

const ROW = { display: 'inline-flex', alignItems: 'center', gap: 'var(--sp-8)' }
/** Brand term: English in every locale. */
const DAILY_CHALLENGE = 'Daily Challenge'
// The button on the hero's photo (SPEC 9.3): 'white', or the "sun orange" option ('sun').
const HERO_CTA_TONE = 'white'

const addDays = (date, n) => ymd(new Date(Date.parse(`${date}T12:00:00Z`) + n * 86400000))

/**
 * TODAY, the web home (W2, the app's Today tab, SPEC 9.3, V3 polish): the
 * Daily Challenge hero, the seasonal banner, today's photos by city, your week
 * (streak, tomorrow), yesterday with every past challenge, the Index, a slim
 * row to the spots near you and "Got a challenge idea? Propose it". Proofs are
 * posted from the app: "Take the challenge" opens the store.
 */
/**
 * Starts the hero's cover download as soon as Today's data is in (App's boot prefetch), ahead
 * of the feed's thumbnails: the same srcset as the <img>, which then finds it in the cache.
 */
export function preloadTodayHero(data) {
  const cover = coverImage(challengeCover(data?.challenge))
  if (!cover?.src || typeof document === 'undefined' || document.querySelector('link[data-today-hero]')) return
  const link = document.createElement('link')
  link.rel = 'preload'
  link.as = 'image'
  link.href = cover.src
  if (cover.srcSet) link.setAttribute('imagesrcset', cover.srcSet)
  link.setAttribute('fetchpriority', 'high')
  link.dataset.todayHero = '1'
  document.head.appendChild(link)
}

export default function TodayScreen({ header, onOpenContest, onBannerAction }) {
  const { i18n } = useDc()
  // A seasonal event's live look (Halloween...) re-colors the whole tab.
  const seasonalAttr = useSeasonalAttr()
  const { cityId, here, hereVersion, account, openDaily, startWebPlay } = useDaily()
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(true)
  const hereKey = here ? `${here.cityId}:${here.gps}` : ''
  // The campaign banner's action (2026-12-09): "Post today's photo" opens today's challenge (a guest plays on the web);
  // the rest goes up to the app (Trip, invite, sign-up, World photos).
  const bannerAct = (a) => {
    if (a === 'post') { if (!account && startWebPlay) startWebPlay('trip_banner'); else openDaily('challenge', { date: 'today', source: 'trip_banner' }); return }
    onBannerAction?.(a)
  }

  useEffect(() => {
    let alive = true
    setLoading(true)
    fetchDailyToday(cityId, i18n.language, here)
      .then(d => {
        if (!alive) return
        setData(d)
        setLastHere(d.here)
        setLastToday(d)
        setSeasonalEvent(d.event)
        // The sheet's photos and the Compare board, so the hero's tap opens them ready.
        if (d.challenge) {
          fetchDailySheet(d.challenge.date, { scope: 'world', cityId, locale: i18n.language }).catch(() => {})
          if (d.challenge.compare) fetchDailyBoard(d.challenge.date, i18n.language).catch(() => {})
        }
        if (d.challenge?.isActive) { seedProofs([d.myProof], true); seedVotesLeft(d.myVotes?.left ?? null) }
      })
      .catch(() => {})
      .finally(() => { if (alive) setLoading(false) })
    return () => { alive = false }
  }, [cityId, i18n.language, hereKey, hereVersion]) // eslint-disable-line react-hooks/exhaustive-deps
  // Today's cities (the hero knows whether my city is in; block 3 shows them).
  const countries = useTodayCountries(data)

  return (
    <div className="full-page full-page--tab today-page" {...seasonalAttr}>
      {/* The header, fixed: the logo row, then the brand line (stays visible while scrolling). */}
      <div className="tab-app-header">{header}<BrandLine /></div>
      <div className="page-body today-body">
        {/* Since you were away (one card at a time): unseen comments, likes and results, else
            yesterday's unread results on their own (never over the hero). */}
        {/* Rate Hilads (2026-12-24, as the app): "N people loved your photo", with their countries and faces. */}
        <LikesCard account={account} />
        <WhileAwayCard account={account} openTrip={onOpenContest} />
        <ResultsCard account={account} />
        <Ticket data={data} countries={countries} loading={loading} />
        {/* The daily winner trial (2026-12-23, as the app): "Today's winner sets the challenge of [day]", for everyone. */}
        <WinnerTrialLine target={data?.challenge?.winnerSets} />
        {/* The campaign, while one runs: always here, the full postcard or the slim strip. */}
        <LaunchSeasonCard onOpen={onOpenContest} account={account} onAction={bannerAct} posted={!!data?.myProof} />
        {/* A seasonal event's countdown (teaser days). */}
        <SeasonalTeaser />
        {/* Around the world today: one card per city (the mosaic), "See all"; yesterday's best on an empty day. */}
        <TodayCountries today={data} data={countries} />
        {/* An ended campaign's winner, below the world's photos. */}
        <LaunchSeasonCard onOpen={onOpenContest} account={account} onAction={bannerAct} posted={!!data?.myProof} place="below" />
        {/* A quiet footer, set apart: the city's chat (Hi, a screen of the city) and your week
            (the streak, tomorrow's theme, the week strip, every past challenge). The hero and the
            world's photos above stay the screen's two beats. */}
        <div className="today-footer">
          <Week today={data} />
        </div>
      </div>
    </div>
  )
}

/** "Challenge a friend" (SPEC 9.14): shares hilads.live/today (its preview = today's card). */
function ChallengeFriend({ challenge, representCity = null, source = 'today_card' }) {
  const { t } = useTranslation('common')
  const [copied, setCopied] = useState(false)
  const go = async (e) => {
    e.stopPropagation()
    // An unrepresented city (SPEC 9.16): "Help me represent Saigon on Hilads."
    const res = representCity
      ? await shareLink({ type: 'represent', path: '/today', text: t('represent.share', { city: representCity }), source: `represent_${source}` })
      : await shareLink({ type: 'today', path: '/today', text: t('shareLink.textToday', { challenge: challenge.text }), source })
    if (res === 'copied') { setCopied(true); setTimeout(() => setCopied(false), 1800) }
  }
  return (
    <button type="button" className="today-took today-friend" onClick={go}>
      <Icon name="paper-plane-outline" size={16} />
      <span className="today-took-link">{copied ? t('shareLink.copied') : representCity ? t('represent.invite') : t('shareLink.challengeFriend')}</span>
    </button>
  )
}

/** Bundled covers of known special days (public/covers), by id ("halloween-2027" too). */
/**
 * Today's brand line (SPEC 9.3 / 9.9, DESIGN.md): the official "hilads"
 * wordmark (the mark is the header's logo just above), then the tagline in
 * muted Medium, in the header under the logo row, so it stays on screen while
 * the content scrolls. For everyone. One line (the tagline cut with an ellipsis).
 */
function BrandLine() {
  const { t } = useTranslation('common')
  return (
    <p className="brand-line brand-line--joy" aria-label={`Hilads. ${t('firstLaunch')}`}>
      <Wordmark height={16} mark={false} /><span className="brand-line-tag">{t('firstLaunch')}</span>
    </p>
  )
}

/** True while the element is on screen and the tab visible: the "I'm in" pulse runs only then. */
function usePulseVisible(el) {
  const [onScreen, setOnScreen] = useState(true)
  const [tabVisible, setTabVisible] = useState(() => typeof document === 'undefined' || document.visibilityState !== 'hidden')
  useEffect(() => {
    const onVis = () => setTabVisible(document.visibilityState !== 'hidden')
    document.addEventListener('visibilitychange', onVis)
    return () => document.removeEventListener('visibilitychange', onVis)
  }, [])
  useEffect(() => {
    if (!el || typeof IntersectionObserver === 'undefined') return
    const io = new IntersectionObserver(([e]) => setOnScreen(e.isIntersecting))
    io.observe(el)
    return () => io.disconnect()
  }, [el])
  return onScreen && tabVisible
}

/**
 * Today's Daily Challenge, the hero (SPEC 9.3, V3 polish, the app's
 * TodayTicket): the cover photo with the theme chip and the time left; the
 * short headline and, under it, the full ask; for a player who never played,
 * the three steps (Snap it, Name it, Compare) (the cities that played today
 * are the block under it, not a strip here: UX audit 2026-11); "Snap it for [city]"
 * (the web opens the app modal: photos are posted from the app), then "You
 * played · See the world" once my photo is in. Tapping the photo opens the challenge.
 */
/** The daily winner trial's line under the hero (the server sends the day; nothing otherwise). */
function WinnerTrialLine({ target }) {
  const { t, i18n } = useDc()
  const shown = useRef(null)
  useEffect(() => {
    if (!target || shown.current === target) return
    shown.current = target
    track('winner_trial_line_shown', { target, platform_surface: 'web' })
  }, [target])
  if (!target) return null
  let day = target
  try { day = new Date(`${target}T12:00:00Z`).toLocaleDateString(i18n.language, { weekday: 'long', month: 'long', day: 'numeric', timeZone: 'UTC' }) } catch { /* the date as is */ }
  return (
    <p className="today-winner-trial"><Icon name="trophy-outline" size={15} />{t('winnerSets', { day })}</p>
  )
}

/** "Challenge by @username" + flag + city on the hero (a day's winner's challenge); a guest gets the sign-up gate. */
function WinnerBy({ credit }) {
  const { t } = useDc()
  const { account, openProfile, needAccount } = useDaily()
  const u = credit.user ?? {}
  const name = u.username ? `@${u.username}` : (u.displayName ?? '')
  const city = credit.city?.name ? shortCityName(credit.city.name) : null
  const go = (e) => {
    e.stopPropagation()
    if (!account) { needAccount('view_profile'); return }
    openProfile(u.id, u.username ?? u.displayName ?? '')
  }
  return (
    <button type="button" className="today-hero-by" onClick={go} onKeyDown={(e) => e.stopPropagation()}>
      <Icon name="trophy" size={14} />
      <span className="today-hero-by-name">{t('winnerBy', { name })}</span>
      {credit.city?.country && <FlagSticker country={credit.city.country} size={16} />}
      {city && <span className="today-hero-by-city">{city}</span>}
    </button>
  )
}

function Ticket({ data, countries, loading }) {
  const { t } = useDc()
  const seasonal = useSeasonalLive()
  const { scope, openDaily, account, startWebPlay } = useDaily()
  const [showOriginal] = useOriginal()
  const secondsLeft = useCountdown(data?.challenge ? data.nextDropAt : null)
  const [pulseEl, setPulseEl] = useState(null)
  const tracked = useRef(null)
  const challenge = data?.challenge ?? null
  const pulseOn = usePulseVisible(pulseEl)
  useEffect(() => {
    if (!challenge || tracked.current === challenge.id) return
    tracked.current = challenge.id
    track('daily_challenge_viewed', { source: 'today', date: challenge.date, platform_surface: 'web' })
  }, [challenge])

  if (loading && !data) return <div className="today-ticket today-ticket--loading"><span className="wm-spinner" aria-hidden="true" /></div>
  if (!challenge) {
    return (
      <div className="today-ticket today-top">
        <span className="today-kicker" style={ROW}><Icon name="flame-outline" size={14} />{t('kicker')}</span>
        <p className="today-text">{t('nothingLive')}</p>
        {data?.secondsLeft != null && <p className="today-meta">{t('nextIn', { time: formatCountdown(data.secondsLeft) })}</p>}
      </div>
    )
  }

  const city = data.city
  const myProof = data.myProof ?? null
  const store = deviceStore()
  const open = () => openDaily('challenge', { date: 'today', source: 'today' })
  const theme = challenge.theme?.key ?? null
  // A special day without a cover: its bundled one (Halloween), else Only here's; the API sends uploaded covers.
  const cover = challengeCover(challenge)
  // Where I am (never the browsed city): the button's city.
  const here = data.here ?? null
  const cityShort = here?.name ? shortCityName(here.name) : null
  // Today's cities, the same list as the block under the hero (for the tracking).
  const cities = todayCities(countries)
  // The compare view: every city's photos, side by side (the same as the compare section's "See all").
  const openCompare = (source) => {
    track('world_teaser_tapped', { cities: cities.length, source, platform_surface: 'web' })
    openDaily('countries', { source })
  }
  // "Only in Saigon" in city scope, "Only here" in World; a special day's own name.
  const themeLabel = theme ? themeName(theme, { special: challenge.special, city: scope === 'city' ? city?.name : null }) : ''
  // The theme's own color (DESIGN.md): the chip's fill and its text color.
  const hue = themeColor(challenge.special ? 'special' : theme)

  // The hero's photo: a cover, never a player's photo (those are in the mosaic right under it):
  // the challenge's own, else its special day's, else its theme's (uploaded default, else bundled).
  const photo = cover
  const original = showOriginal && challenge.original ? challenge.original.text : null
  const headline = original ?? (challenge.headline || challenge.text)
  // The full ask under a short headline ("...and share its local name"): the subtitle, else the text,
  // unless the text only says the headline again in other words (V6, as in the app).
  const subtitle = challenge.subtitle && !sameAsk(headline, challenge.subtitle) ? challenge.subtitle : null
  const ask = original ? null : subtitle
    || (challenge.headline && challenge.headline !== challenge.text && !sameAsk(challenge.headline, challenge.text) ? challenge.text : null)
  // A seasonal event's live day (Halloween: "Haunt Lisbon 👻") replaces the label.
  const ctaLabel = seasonal ? (cityShort ? t(seasonal.theme.copy.cta, { city: cityShort }) : t(seasonal.theme.copy.ctaNoCity))
    : cityShort ? t('hero.cta', { city: cityShort }) : t('hero.ctaNoCity')
  // Never played (no photo today, no streak; the web posts none): the three steps under the ask.
  const showSteps = !myProof && !data.streak && challenge.isActive

  // Played (in the app): the cover steps aside. A compact ticket with my photo, the day's theme and
  // question, and the way to the world's photos, so the mosaic comes up the screen (the app's own).
  // Played (2026-12-03, as the app's PlayedHero): my photo as a polaroid with the Played stamp, the theme and
  // "+10 points", one headline from the World podium's order, Share my photo, "Next challenge in". The grid's "See
  // all" is the way to the world (the old "See the world" went to the same screen).
  if (myProof) return <PlayedHero data={data} proof={myProof} theme={theme} themeLabel={themeLabel || DAILY_CHALLENGE} hue={hue} secondsLeft={secondsLeft} />

  return (
    <div className="today-hero dc-clickable" role="button" tabIndex={0} onClick={open} onKeyDown={(e) => { if (e.key === 'Enter') open() }}
         aria-label={`${DAILY_CHALLENGE}${theme ? `, ${themeLabel}` : ''}: ${challenge.text}`}>
      {photo && <img className="today-hero-photo" {...coverImage(photo)} onError={thumbFallback(photo)} alt="" fetchPriority="high" decoding="async" />}
      <SeasonalHeroDecor />
      <div className="today-hero-top">
        {/* The theme alone, with its icon (never cut): "Daily Challenge" is the screen's own name. */}
        <span className="today-hero-chip today-hero-chip--theme" style={{ '--c': hue.fill, '--on': hue.onFill }}>
          {theme && <Icon name={themeIcon(theme, challenge.special)} size={15} />}{themeLabel || DAILY_CHALLENGE}
        </span>
        <span className="today-hero-topright">
          {secondsLeft !== null && <span className="today-hero-chip"><Icon name="time-outline" size={14} />{t('timeLeft', { time: formatCountdown(secondsLeft) })}</span>}
        </span>
      </div>
      <div className="today-hero-bottom cover-scrim">
        {/* A day's winner set this challenge (2026-12-22, as the app): "Challenge by @username", flag and city; opens the profile. */}
        {challenge.proposedBy?.kind === 'winner' && <WinnerBy credit={challenge.proposedBy} />}
        <div className="today-hero-titles">
          <p className="today-hero-headline">{headline}</p>
          {!!ask && <p className="today-hero-ask">{ask}</p>}
        </div>
        {showSteps && <Steps compareType={challenge.compare?.type ?? null} price={!!challenge.compare?.priceLabel} />}
        {challenge.isActive ? (
          // White on the photo, pulsing (paused off screen, in a hidden tab, with reduced motion). A guest plays on the web; an account gets the app modal.
          <span ref={setPulseEl} className={`today-cta-pulse${HERO_CTA_TONE === 'sun' ? ' today-cta-pulse--sun' : ''}${isFinalHours(secondsLeft) ? ' today-cta-pulse--fast' : ''}${pulseOn ? '' : ' today-cta-pulse--paused'}`}>
            <button type="button" className="today-cta"
               onClick={(e) => { e.stopPropagation(); navigator.vibrate?.(8); track('web_today_take_clicked', { store: store ?? 'ios', surface: 'today' })
                 // A visitor without an account plays on the web (2026-12-05): the photo picker opens in this tap.
                 // Signed-in visitors keep the app modal, unchanged.
                 if (!account && startWebPlay) { startWebPlay('today_hero'); return }
                 openAppModal({ action: 'play', city: cityShort, cityId: here?.id ?? null, surface: 'today_hero' }) }}>
              <Icon name="camera-outline" size={20} />{ctaLabel}
            </button>
          </span>
        ) : null}
      </div>
    </div>
  )
}

/**
 * How my photo is doing, on the played ticket: its likes and comments (live), shown at zero too;
 * a tap opens its comments (the sheet shows the photo).
 */
function PlayedHero({ data, proof, theme, themeLabel, hue, secondsLeft }) {
  const { t } = useDc()
  const { t: tc } = useTranslation('common')
  const challenge = data.challenge
  const approved = proof.status === 'approved'
  const s = approved ? data.myStanding ?? null : null
  const alone = !!s && s.total <= 1
  const state = !approved ? proof.status : !s ? 'unknown' : alone ? 'first' : s.onPodium ? `podium${s.rank}` : 'off'
  const podiumPoints = s ? [s.points.top1, s.points.top2, s.points.top3][s.rank - 1] ?? 0 : 0
  let headline = null, sub = null
  if (s && alone) { headline = t('heroPlayed.first'); sub = t('heroPlayed.subFirst') }
  else if (s && s.onPodium) {
    headline = t(`heroPlayed.now${s.rank}`)
    sub = s.rank > 1 && s.leader?.city ? t('heroPlayed.subLead', { count: s.likes, city: s.leader.city, leader: s.leader.likes, points: podiumPoints })
      : s.rank === 1 && s.next?.city ? t('heroPlayed.subNext', { count: s.likes, city: s.next.city, next: s.next.likes, points: podiumPoints })
      : t('heroPlayed.subHold', { count: s.likes, points: podiumPoints })
  } else if (s) { headline = t('heroPlayed.toPodium', { count: s.toPodium }); sub = t('heroPlayed.subOff', { count: s.likes, points: s.points.top1 }) }
  const what = approved && !alone ? 'photo' : 'challenge'
  // The stamp lands once per photo (CSS animation), then stays still; reduce motion: still.
  const [landed] = useState(() => { try { const k = `hilads_hero_stamp_${proof.id}`; const seen = localStorage.getItem(k); localStorage.setItem(k, '1'); return !!seen } catch { return true } })
  const share = () => {
    track('today_hero_share', { what, state, rank: s?.rank ?? null, platform_surface: 'web' })
    if (what === 'photo') shareLink({ type: 'proof', path: `/p/${proof.id}`, text: tc('worlds.tagline', { defaultValue: 'Same challenge. Different worlds.' }), source: 'today_hero' })
    else shareLink({ type: 'today', path: '/today', text: tc('shareLink.textToday', { challenge: challenge.text }), source: 'today_hero' })
  }
  return (
    <div className="today-ticket today-played2">
      <div className="tp2-top">
        <span className="tp2-pol" aria-hidden="true">
          <img src={thumbUrl(proof.thumbUrl || proof.photoUrl)} onError={thumbFallback(proof.photoUrl)} alt="" />
          <span className={`tp2-stamp${landed ? '' : ' tp2-stamp--land'}`} style={{ '--ink': hue.tone }}><span><Icon name="checkmark" size={15} />{t('heroPlayed.stamp')}</span></span>
        </span>
        <div className="tp2-body">
          <div className="tp2-chips">
            <span className="today-played-chip" style={{ '--c': hue.fill, '--on': hue.onFill }}>{theme && <Icon name={themeIcon(theme, challenge.special)} size={13} />}{themeLabel}</span>
            {approved && s && <span className="tp2-points">{t('heroPlayed.points', { points: s.points.proof })}</span>}
          </div>
          {!approved && <StatusChip status={proof.status} />}
          {headline && <p className="tp2-headline">{s?.onPodium && !alone && <RankMedal rank={s.rank} podium size={24} />}<span>{headline}</span></p>}
          {sub && <p className="tp2-sub">{sub}</p>}
        </div>
      </div>
      <button type="button" className="btn-primary today-played-cta" onClick={share}>
        <Icon name="share-outline" size={20} />{what === 'photo' ? t('heroPlayed.share') : t('heroPlayed.shareChallenge')}
      </button>
      {secondsLeft !== null && <p className="tp2-next">{t('heroPlayed.next', { time: formatCountdown(secondsLeft) })}</p>}
    </div>
  )
}

function PlayedStats({ proof }) {
  const { t } = useDc()
  const { t: tc } = useTranslation('challenge')
  const likes = useVoteCount(proof) ?? 0
  const { count: comments } = useCommentSummary(proof.id)
  return (
    <button type="button" className="today-played-stats"
            aria-label={[t('myCity.seeMine'), tc('map.votes', { count: likes }), t('comments.count', { count: comments ?? 0 })].join(', ')}
            onClick={(e) => { e.stopPropagation(); track('today_played_stats', { likes, comments }); openPhotoComments({ proofId: proof.id, thumbUrl: proof.thumbUrl, isMine: true }) }}>
      <Icon name={likes > 0 ? 'heart' : 'heart-outline'} size={17} /><span>{likes}</span>
      <Icon name="chatbubble-outline" size={16} /><span>{comments ?? 0}</span>
      <Icon name="chevron-forward" size={15} />
    </button>
  )
}

/**
 * How it works in three steps, for a player who never played: Snap it, then
 * the challenge's own action (Name it for a word, Count it, Time it, Price
 * it; Tell it without a question), then Compare. On the photo, so white.
 */
function Steps({ compareType, price }) {
  const { t } = useDc()
  const second = price ? ['pricetag-outline', 'hero.steps.price']
    : compareType === 'number' ? ['stats-chart-outline', 'hero.steps.count']
    : compareType === 'time' ? ['time-outline', 'hero.steps.time']
    : compareType ? ['create-outline', 'hero.steps.name']
    : ['chatbubble-ellipses-outline', 'hero.steps.tell']
  const steps = [['camera-outline', 'hero.steps.snap'], second, ['earth-outline', 'hero.steps.compare']]
  return (
    <p className="today-steps">
      {steps.map(([icon, key], i) => (
        <span key={key} className="today-step-wrap">
          {i > 0 && <Icon name="chevron-forward" size={13} className="today-step-arrow" />}
          <span className="today-step"><Icon name={icon} size={14} />{t(key)}</span>
        </span>
      ))}
    </p>
  )
}

/** The streak last shown on Today (this page session): a higher one bumps the flame. */
let shownStreak = null

/**
 * "Your week" (SPEC 9.3, V3 polish 3.1), one card: the streak (→ calendar; it
 * bumps when it grows after a photo) and tomorrow's theme in its own color,
 * then Monday to Sunday; "Play today to keep your streak" when a streak of 2+
 * waits for today's photo. A live city's local still finds tomorrow's Local Twist at the bottom.
 */
function Week({ today }) {
  const { t, i18n } = useDc()
  // A seasonal event (teaser, live, recap): its days show its icon (Halloween: a pumpkin).
  const seasonal = useSeasonal()
  const { account, openDaily, needAccount } = useDaily()
  const [cal, setCal] = useState(null)
  const [bump, setBump] = useState(0)
  const now = ymd(new Date())
  // The week's themes are public (the challenges' themes, else the weekday
  // defaults): loaded for everyone; my statuses and streak only come signed in.
  useEffect(() => {
    fetchDailyCalendar(addDays(now, -8), addDays(now, 8)).then(setCal).catch(() => {})
  }, [account?.id, now]) // eslint-disable-line react-hooks/exhaustive-deps
  const streak = today?.streak ?? cal?.streak?.current ?? null
  // The streak grew since Today last showed it (a photo just went in): bump the flame and the number (CSS, none with reduced motion).
  useEffect(() => {
    if (streak === null) return
    const grew = shownStreak !== null && streak > shownStreak
    shownStreak = streak
    if (!grew) return
    navigator.vibrate?.(12)
    setBump(b => b + 1)
  }, [streak])

  const points = useScoringPoints()
  const current = cal?.today ?? today?.challenge?.date ?? null
  if (!current) return null
  const dow = (new Date(`${current}T12:00:00Z`).getUTCDay() + 6) % 7
  const monday = addDays(current, -dow)
  const byDate = new Map((cal?.days ?? []).map(d => [d.date, d]))
  const week = Array.from({ length: 7 }, (_, i) => addDays(monday, i))
  const stateOf = (date, d) => {
    if (date === current) return 'today'
    if (date === addDays(current, 1)) return 'tomorrow'
    if (date > current) return 'later'
    if (!account) return 'none'
    if (d?.myStatus === 'approved') return 'done'
    if (d?.myStatus === 'pending') return 'pending'
    return d?.published && cal?.streak ? 'missed' : 'none'
  }
  // A past day opens its sheet (read-only once closed); tomorrow only shows its theme.
  const openDay = (date, state) => {
    if (state === 'tomorrow' || state === 'later' || (date < current && !byDate.get(date)?.published)) return
    track('daily_week_strip_used', { action: 'day', date, status: state, platform_surface: 'web' })
    openDaily('challenge', state === 'today' ? { date: 'today', source: 'week' } : { date })
  }

  return (
    <>
    <div className="week">
      <div className="week-head">
        <button type="button" className="week-streak" onClick={() => (account ? openDaily('calendar') : needAccount('view_profile'))}>
          <span key={bump} className={`week-streak-inner${bump ? ' week-streak-inner--bump' : ''}`}>
            <Icon name={streak ? 'flame' : 'flame-outline'} size={18} className={streak ? 'week-flame' : undefined} />
            {streak ? t('streak', { count: streak }) : t('week.title')}
          </span>
        </button>
        {/* What the week is for (2026-12-01): the Perfect week bonus, its value from the scoring settings. */}
        {account && points.v2 && <span className="week-badge">{t('week.perfectBadge', { points: points.perfectWeek ?? 30 })}</span>}
      </div>
      <div className="week-row">
        {week.map(date => {
          const d = byDate.get(date)
          const state = stateOf(date, d)
          const weekday = new Date(`${date}T12:00:00Z`).toLocaleDateString(i18n.language, { weekday: 'short', timeZone: 'UTC' })
          const theme = d?.theme?.key ?? (date === current ? today?.challenge?.theme?.key : null)
          const special = d?.special ?? (date === current ? today?.challenge?.special : null)
          // The day's theme color: a fill (done), a ring (today, tomorrow), a tint (in review), the icon's color.
          const c = themeColor(special ? 'special' : theme)
          return (
            <button key={date} type="button" className="week-day" onClick={() => openDay(date, state)}
                    disabled={state === 'later' || state === 'tomorrow'}
                    aria-label={`${weekday}: ${t(`today.day.${state}`)}`}>
              <span className={`week-weekday${state === 'today' ? ' week-weekday--today' : ''}`}>{weekday}</span>
              <span className={`week-dot week-dot--${state}`} style={{ '--c': c.fill, '--cl': c.line ?? c.fill, '--on': c.onFill, '--ct': c.light, '--ctd': c.dark }}>
                {/* No theme icons (2026-12-01): a check when played, a ring on today, a plain dot otherwise. */}
                {state === 'done' ? <Icon name="checkmark" size={18} />
                  : state === 'pending' ? <Icon name="hourglass-outline" size={17} /> : null}
              </span>
            </button>
          )
        })}
      </div>
      {account && <p className="week-progress">{t('week.progress', { n: week.filter(date => byDate.get(date)?.myStatus === 'approved').length })}</p>}
      {/* A real button (2026-12-01): today's challenge, until I've played it. */}
      {account && !today?.myProof && today?.challenge?.isActive && (
        <button type="button" className="btn-primary week-play" onClick={() => { track('today_week_play', { platform_surface: 'web' }); openDaily('challenge', { date: 'today', source: 'week_button' }) }}>
          <Icon name="camera-outline" size={18} />{(streak ?? 0) > 0 ? t('week.keep') : t('all.snap')}
        </button>
      )}
      {/* Locals of a live city only: tomorrow's Local Twist, until its deadline in their local time. */}
      {today?.twistProposal && (today.twistProposal.open || today.twistProposal.status) && (
        <div className="link-rows">
          <LinkRow icon="leaf-outline" accent="#1FB5A8" title={t('today.links.twistTitle')}
                   sub={today.twistProposal.status
                     ? t('twist.heroStatus', { status: t(`twist.status.${today.twistProposal.status}`) })
                     : t('today.links.twistSub', { time: new Date(today.twistProposal.closesAt * 1000).toLocaleTimeString(i18n.language, { hour: '2-digit', minute: '2-digit' }) })}
                   onClick={() => {
                     track('daily_proposal_started', { entry: 'twist_week', type: 'twist', platform_surface: 'web' })
                     openDaily('twist')
                   }} />
        </div>
      )}
    </div>
    <AllChallengesCard openDaily={openDaily} t={t} />
    </>
  )
}

/** Today's door to All challenges (2026-12-01), its own card under the week: three photos of the latest challenge. */
function AllChallengesCard({ openDaily, t }) {
  const [photos, setPhotos] = useState([])
  useEffect(() => {
    let alive = true
    fetchDailyArchive({ scope: 'world', limit: 1 }).then(a => { if (alive) setPhotos((a.items?.[0]?.photos ?? []).map(p => p.thumbUrl).filter(Boolean).slice(0, 3)) }).catch(() => {})
    return () => { alive = false }
  }, [])
  return (
    <button type="button" className="tc-all" onClick={() => { track('today_all_challenges', { platform_surface: 'web' }); openDaily('archive', { source: 'today_week' }) }}>
      {photos.length > 0 && (
        <span className="tc-all-stack" style={{ width: 52 + (photos.length - 1) * 16 }}>
          {photos.map((u, i) => <img key={u} src={thumbUrl(u)} alt="" style={{ left: i * 16, transform: `rotate(${(i - 1) * 6}deg)`, zIndex: i }} />)}
        </span>
      )}
      <span className="tc-all-body"><b>{t('today.allPast')}</b><small>{t('all.cardSub')}</small></span>
      <Icon name="arrow-forward" size={20} />
    </button>
  )
}

/** A Today link row: a circle tinted with its accent and the icon in ink, a bold title, a muted line, a chevron. */
function LinkRow({ icon, title, sub, onClick, accent }) {
  return (
    <button type="button" className="link-row" onClick={onClick}>
      <span className="link-row-icon" style={{ '--a': accent }}><Icon name={icon} size={19} /></span>
      <span className="link-row-body">
        <span className="link-row-title">{title}</span>
        <span className="link-row-sub">{sub}</span>
      </span>
      <Icon name="chevron-forward" size={18} className="link-row-chevron" />
    </button>
  )
}

/** Words every challenge uses, ignored when checking that a subtitle adds something (sameAsk). */
const FILLER = new Set('find snap show share take spot photo picture your you the and for from with that this its their our city cities local locals love loves loved favorite favourite favorites best most one people where what which who how can get here there only every any just like'.split(' '))

/**
 * The subtitle only says the headline again, so it is hidden (it must add context or a local twist):
 * - at least half of the headline's words (3+ letters) are in it and it is barely longer (at most 1.5×);
 * - or, without the words every challenge uses ("find", "your", "city", "locals", "love", "favorite"...),
 *   it shares a word with the headline and adds at most one new one ("Find your city's favorite sweet." /
 *   "Find the sweet treat locals love.": "sweet" shared, only "treat" new).
 * Scripts without spaces (CJK, Thai): the same on characters, 60% shared. Exported for tests.
 */
export function sameAsk(headline, subtitle) {
  const norm = (v) => v.toLocaleLowerCase().normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/[.,!?¡¿;:'"‘’“”«»()…\-–—]/g, ' ')
  const words = (v) => new Set(norm(v).split(/\s+/).filter(w => w.length >= 3))
  const share = (a, b) => { let n = 0; a.forEach(x => { if (b.has(x)) n++ }); return a.size ? n / a.size : 0 }
  const wh = words(headline), ws = words(subtitle)
  if (wh.size >= 2 && ws.size >= 2 && share(wh, ws) >= 0.5 && ws.size <= wh.size * 1.5) return true
  const kh = [...wh].filter(w => !FILLER.has(w)), ks = [...ws].filter(w => !FILLER.has(w))
  if (kh.length && ks.length) return kh.some(w => ks.includes(w)) && ks.filter(w => !kh.includes(w)).length <= 1
  if (wh.size >= 2 && ws.size >= 2) return false
  const ch = new Set([...norm(headline).replace(/\s/g, '')]), cs = new Set([...norm(subtitle).replace(/\s/g, '')])
  return share(ch, cs) >= 0.6 && cs.size <= ch.size * 1.5
}
