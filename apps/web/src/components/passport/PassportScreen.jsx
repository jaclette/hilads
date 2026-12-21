import { useEffect, useState } from 'react'
import { breakableHandle } from '../../lib/handleBreak'
import { useTranslation } from 'react-i18next'
import i18n from '../../i18n'
import { LogoHat, setSeasonalEvent } from '../event/seasonal'
import { fetchCrew, fetchDailyToday, fetchLeaderboard, fetchMyProposals, fetchMySpots, fetchUserDaily, fetchUserFriends } from '../../api'
import { CrewCard, InvitedBy, SeasonMedals, WeekCard, useScoringPoints } from './ScoringCards'
import { shortCityName } from '../../i18n/cityName'
import { CityFlag } from '../CityName'
import { thumbUrl } from '../../lib/imageThumb'
import { THEME_KEYS, themeName } from '../map/spotsShared'
import { themeIcon } from '../../lib/icons'
import { shareLink } from '../../lib/shareLink'
import Icon from '../Icon'
import { InkStamp } from '../TitleShapes'
import { themeColor } from '../joy/Joy'
import { RankMedal } from '../daily/dailyShared'
import { useBackLayer } from '../../lib/backLayers'
import { useProfileCompletion } from '../../lib/profileCompletion'

// Each stamp sits at its own slight angle, like a real passport (passport.html).
const ROTATION = [-6, 5, -3, 7, -5, 4, -7]


const ROW = { display: 'inline-flex', alignItems: 'center', gap: 'var(--sp-8)' }

const usePp = () => useTranslation('profile', { keyPrefix: 'pp' })

/**
 * PASSPORT (2026-12-01 redesign, web parity of the app's app/(tabs)/passport.tsx): one identity card
 * (dark by design: photo, @username, "Local of <city>", "Since <month year>", photos / likes / cities,
 * Share, a decorative passport line hidden from screen readers), then three tabs whose bar sticks to the
 * top once the card scrolls away:
 * - Stamps: one page per city (current city first, then by stamps), special stamps and Pioneer, "Your next page";
 * - Progress: the streak with the Perfect week, this season's rank with the all-time row and the medals,
 *   Bring your crew and "Invited by", How points work;
 * - Mine: My photos, My spots, Friends, My proposals; Propose a challenge; View as others see me.
 * The tab opened last is remembered in this browser (Stamps the first time). Data: the card and Stamps need
 * GET /users/{id}/daily only; Progress adds the two ranks and the crew, Mine the three counts, each loaded
 * the first time its tab opens and kept while the screen lives. Guests keep the sign-up card, no tabs.
 */
const TAB_KEY = 'hilads_passport_tab'
const readTab = () => { try { const v = localStorage.getItem(TAB_KEY); return v === 'progress' || v === 'mine' ? v : 'stamps' } catch { return 'stamps' } }

export default function PassportScreen({ inbox = null, account, guestName, guestMode, cityId, cityName, cityCountry, onSettings, onEditProfile, onSignUp, onSignIn, onOpen }) {
  const { t, i18n } = usePp()
  const [stats, setStats] = useState(null)
  const [today, setToday] = useState(null)
  const [prog, setProg] = useState(null)   // { season, alltime, crew }
  const [mine, setMine] = useState(null)   // { spots, proposals, inReview, friends }
  const [tab, setTab] = useState(readTab)
  const [help, setHelp] = useState(false)
  const [copied, setCopied] = useState(false)
  const completion = useProfileCompletion(account)
  useBackLayer(help, () => setHelp(false))
  const cityKey = cityId ? (String(cityId).startsWith('city_') ? String(cityId) : `city_${cityId}`) : null
  const cityNum = cityKey ? Number(cityKey.slice(5)) : null
  const city = cityName ? shortCityName(cityName) : null
  const choose = (k) => { setTab(k); try { localStorage.setItem(TAB_KEY, k) } catch { /* private mode */ } }

  // The card and Stamps: my stats and today's challenge (the next stamp's ring).
  useEffect(() => {
    if (!account) return
    let alive = true
    fetchUserDaily(account.id, i18n.language).then(s => { if (alive) setStats(s) }).catch(() => {})
    fetchDailyToday(cityKey, i18n.language).then(d => { setSeasonalEvent(d?.event); if (alive) setToday(d) }).catch(() => {})
    return () => { alive = false }
  }, [account, cityKey, i18n.language])
  // Progress and Mine: loaded the first time their tab opens, kept while the screen lives.
  useEffect(() => {
    if (!account || tab !== 'progress' || prog) return
    let alive = true
    const val = (r) => (r.status === 'fulfilled' ? r.value : null)
    Promise.allSettled([
      // Scoring v2: this season's rank (the leaderboard's "month" is the season, by challenge date).
      fetchLeaderboard({ scope: cityKey ? 'city' : 'world', period: 'month', limit: 1, cityId: cityKey ?? undefined }),
      fetchLeaderboard({ scope: cityKey ? 'city' : 'world', period: 'alltime', limit: 1, cityId: cityKey ?? undefined }),
      fetchCrew(),
    ]).then(([wk, at, cr]) => { if (alive) setProg({ season: val(wk)?.me?.rank ?? null, alltime: val(at)?.me?.rank ?? null, crew: val(cr) }) })
    return () => { alive = false }
  }, [account, tab, prog, cityKey])
  useEffect(() => {
    if (!account || tab !== 'mine' || mine) return
    let alive = true
    const val = (r) => (r.status === 'fulfilled' ? r.value : null)
    Promise.allSettled([fetchMySpots(), fetchMyProposals(i18n.language), fetchUserFriends(account.id, { page: 1, limit: 1 })]).then(([sp, pr, fr]) => {
      if (!alive) return
      const items = val(pr)?.items ?? null
      setMine({ spots: val(sp)?.length ?? null, proposals: items ? items.length : null, inReview: items ? items.filter(x => x.status === 'pending').length : 0, friends: val(fr)?.total ?? null })
    })
    return () => { alive = false }
  }, [account, tab, mine, i18n.language])
  // The city changed: the ranks are per city.
  useEffect(() => { setProg(null) }, [cityKey]) // eslint-disable-line react-hooks/set-state-in-effect

  // The stamp's city: the home city, else the one I'm in.
  const stampCity = stats?.homeCity?.name ? shortCityName(stats.homeCity.name) : city
  const header = (
    <div className="pp-header">
      {/* The title is an ink stamp (owner, 2026-12-21, as the app): PASSPORT, then HILADS · the home city · the year. */}
      <InkStamp label={t('passport.title')} title={t('passport.title').toLocaleUpperCase(i18n.language)}
                line={['HILADS', stampCity, String(new Date().getFullYear())].filter(Boolean).join(' · ').toLocaleUpperCase(i18n.language)} />
      <span className="hi-grow" />
      {inbox}
      <button type="button" className="v3-round" onClick={onSettings} aria-label={t('settings')}>
        <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
          <circle cx="12" cy="12" r="3" />
          <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33h0a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51h0a1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82v0a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
        </svg>
      </button>
    </div>
  )

  if (!account) {
    return (
      <div className="full-page full-page--tab pp-page">
        {header}
        <div className="page-body pp-body">
          <Identity name={guestName || '-'} photo={null} mode={guestMode} city={city} country={cityCountry} />
          <div className="pp-guest">
            <p className="pp-guest-title">{t('passport.guestTitle')}</p>
            <p className="dc-muted">{t('passport.guestBody')}</p>
            <button type="button" className="today-cta dc-full btn-primary" onClick={onSignUp}>{t('passport.signUp')}</button>
            <button type="button" className="dc-link pp-center" onClick={onSignIn}>{t('passport.signIn')}</button>
          </div>
        </div>
      </div>
    )
  }

  // City pages: every city with stamps, the current city first (even with none), then by stamps.
  const progress = [...(stats?.localPassProgress ?? [])]
  if (cityNum !== null && !progress.some(p => p.city.id === cityNum)) {
    progress.unshift({ city: { id: cityNum, name: cityName ?? null, country: cityCountry ?? null }, done: 0, total: 7, themes: [], earned: false })
  }
  progress.sort((a, b) => (a.city.id === cityNum ? -1 : b.city.id === cityNum ? 1 : b.done - a.done))
  // A special day earns its own stamp, not one of the 7.
  const todayKey = today?.challenge?.theme?.key ?? null
  const todayTheme = todayKey === 'special' ? null : todayKey
  const tomorrow = today?.tomorrow?.theme ?? null
  const streak = stats?.currentStreak ?? today?.streak ?? 0
  const canPlay = !!today?.challenge?.isActive && !today?.myProof
  const home = stats?.homeCity ?? null
  const cardCity = home?.name ? shortCityName(home.name) : city
  const since = stats?.memberSince ? new Date(stats.memberSince * 1000).toLocaleDateString(i18n.language, { month: 'long', year: 'numeric' }) : null
  const openStamp = (s) => onOpen('challenge', { date: s.date, proofId: s.proofId })
  const play = () => onOpen('challenge', { date: 'today', source: 'passport' })
  // Share my passport (SPEC 9.14): the link to Hilads, with the passport line (no card image on the web).
  const share = async () => {
    const name = progress[0]?.city.name ?? cityName
    const text = name ? i18n.t('shareLink.textPassport', { ns: 'common', city: shortCityName(name) }) : i18n.t('shareLink.textPassportNoCity', { ns: 'common' })
    const res = await shareLink({ type: 'passport', path: '/', text, source: 'passport' })
    if (res === 'copied') { setCopied(true); setTimeout(() => setCopied(false), 1800) }
  }

  return (
    <div className="full-page full-page--tab pp-page">
      {header}
      <div className="page-body pp-body pp-body--tabs">
        {/* Profile completion (2026-12-19): above the passport while the photo or the bio is missing. */}
        {completion.show && (
          <CompletionCard hasUsername={completion.hasUsername} hasPhoto={completion.hasPhoto} hasBio={completion.hasBio} onClose={completion.dismiss}
                          onUsername={() => onEditProfile('completion_card', 'username')}
                          onPhoto={() => onEditProfile('completion_card', completion.hasPhoto ? null : 'photo')}
                          onBio={() => onEditProfile('completion_card', 'about')} />
        )}
        <IdCard name={account.username ? `@${account.username}` : account.display_name}
                photo={account.thumbAvatarUrl ?? account.profile_photo_url ?? null} fullPhoto={account.profile_photo_url ?? null} local={account.mode === 'local'}
                city={cardCity} country={home ? home.country : cityCountry} since={since} early={stats?.earlyPlayer?.season ?? null} guessedIt={stats?.guessedIt?.season ?? null} copied={copied} onShare={share}
                stats={stats ? { photos: stats.photos ?? stats.completed ?? null, likes: stats.likesReceived ?? null, cities: stats.citiesPlayed ?? null } : null}
                line={mrzLine(account.username, cardCity)} compact={tab === 'progress' || tab === 'mine'}
                onEdit={(from) => onEditProfile(from === 'avatar' ? 'passport_avatar' : 'passport_edit_button', null)}
                completeMark={completion.celebrate} onCompleteShown={completion.celebrated} />
        {/* Profile visitors this week (2026-12-20, as the app): hidden at 0. */}
        {(stats?.profileVisitorsWeek ?? 0) > 0 && (
          <button type="button" className="pp-visitors" onClick={() => onOpen('visitors')}>
            <Icon name="eye-outline" size={18} />
            <span>{i18n.t('visitors.row', { ns: 'members', count: stats.profileVisitorsWeek })}</span>
            <Icon name="chevron-forward" size={16} />
          </button>
        )}
        {/* Sticks to the top once the card scrolls away. */}
        <div className="pp-tabs">
          <div className="chat-scope" role="tablist">
            {['stamps', 'progress', 'mine'].map(k => (
              <button key={k} type="button" role="tab" aria-selected={tab === k} className={`chat-scope-btn${tab === k ? ' chat-scope-btn--on' : ''}`} onClick={() => choose(k)}>
                <span className="chat-scope-label">{t(`passport.tab${k[0].toUpperCase()}${k.slice(1)}`)}</span>
              </button>
            ))}
          </div>
        </div>
        <div role="tabpanel" className="pp-panel">
          {!stats ? <div className="archive-loading"><span className="wm-spinner" aria-hidden="true" /></div>
            : tab === 'stamps' ? <StampsTab t={t} i18n={i18n} progress={progress} specials={stats.specialStamps ?? []} pioneers={stats.pioneerOf ?? []}
                                            todayTheme={todayTheme} tomorrow={tomorrow} cityNum={cityNum} canPlay={canPlay} onStamp={openStamp} onPlay={play} />
            : tab === 'progress' ? <ProgressTab t={t} i18n={i18n} stats={stats} streak={streak} prog={prog} city={city} canPlay={canPlay} onPlay={play} onOpen={onOpen} onHelp={() => setHelp(true)} />
            : <MineTab t={t} onOpen={onOpen} counts={{ photos: stats.photos ?? stats.completed ?? 0, spots: mine?.spots ?? null, friends: mine?.friends ?? null, proposals: mine?.proposals ?? null, inReview: mine?.inReview ?? 0 }} />}
        </div>
      </div>
      {help && <PointsSheet onClose={() => setHelp(false)} onGo={(to) => {
        setHelp(false)
        // Perfect week → the Progress tab's week card; the others leave the Passport.
        if (to === 'week-card') { choose('progress'); setTimeout(() => document.getElementById('pp-week')?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' }), 80) }
        else onOpen(to)
      }} />}
    </div>
  )
}

/**
 * "HILADS<<JACLETTE<<SAIGON<<<<…": the username and the city in Latin capitals, accents dropped, anything
 * else as "<". Null when either has a non-Latin letter (Cyrillic, Thai, CJK…) or is missing: no line then.
 */
export function mrzLine(username, city) {
  const latin = (s) => {
    if (!s) return null
    const a = s.normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[đĐ]/g, 'D').replace(/[øØ]/g, 'O').replace(/[ßẞ]/g, 'SS')
      .replace(/[łŁ]/g, 'L').replace(/[æÆ]/g, 'AE').toUpperCase()
    if (/[^A-Z0-9 ._\-'’]/.test(a)) return null
    return a.replace(/[^A-Z0-9]+/g, '<').replace(/^<+|<+$/g, '') || null
  }
  const u = latin(username)
  const c = latin(city)
  return u && c ? `HILADS<<${u}<<${c}`.padEnd(88, '<') : null
}

/** The identity card: dark by design (the ink ground by day; the raised surface with a gold hairline at night). */
function IdCard({ name, photo, local, city, country, since, early = null, guessedIt = null, stats, line, copied, onShare, onEdit, completeMark = false, onCompleteShown, compact = false }) {
  const { t } = usePp()
  // "Passport complete": shown for a moment, then remembered as shown.
  useEffect(() => {
    if (!completeMark) return undefined
    const id = setTimeout(() => onCompleteShown?.(), 4000)
    return () => clearTimeout(id)
  }, [completeMark]) // eslint-disable-line react-hooks/exhaustive-deps
  // No photo: the camera badge says the photo is the thing to add (as on Profile edit).
  const cam = !photo && <span className="pp-avatar-cam" aria-hidden="true"><Icon name="camera" size={compact ? 11 : 14} /></span>
  // Progress and Mine (2026-12-02 critique): a slim strip so the tab starts in view; Stamps keeps the full card.
  if (compact) {
    return (
      <div className="pp-id pp-id--strip">
        <button type="button" className="pp-avatar-wrap pp-avatar-wrap--sm avatar-open" onClick={() => onEdit('avatar')} aria-label={t('passport.editA11y')}>
          {photo ? <img className="pp-avatar" src={thumbUrl(photo)} alt="" />
            : <span className="pp-avatar pp-avatar--empty">{(name.replace('@', '') || '?')[0].toUpperCase()}</span>}
          {cam}
        </button>
        <span className="pp-id-body">
          <span className="pp-id-name pp-id-name--strip" title={name}>{name}</span>
          {city && <span className="pp-id-city">{country ? <CityFlag country={country} size={14} /> : <Icon name="location-outline" size={14} />}{t(local ? 'passport.localOf' : 'passport.exploring', { city })}</span>}
        </span>
        <button type="button" className="pp-id-share pp-id-share--icon" onClick={onShare} aria-label={t('passport.share')}><Icon name="share-social-outline" size={18} /></button>
      </div>
    )
  }
  return (
    <div className="pp-id">
      <div className="pp-id-top">
        <span className="pp-id-kicker">{t('passport.cardTitle')}</span>
        <button type="button" className="pp-id-edit" onClick={() => onEdit('button')} aria-label={t('passport.editA11y')}>
          <Icon name="create-outline" size={15} />{t('passport.edit')}
        </button>
        <button type="button" className="pp-id-share" onClick={onShare} aria-label={t('passport.share')}>
          <Icon name="share-social-outline" size={16} />{copied ? i18n.t('shareLink.copied', { ns: 'common' }) : t('passport.shareShort')}
        </button>
      </div>
      <div className="pp-id-who">
        {/* The photo opens Profile edit (2026-12-19; it used to open the photo full screen). */}
        <button type="button" className="pp-avatar-wrap avatar-open" onClick={() => onEdit('avatar')} aria-label={t('passport.editA11y')}>
          {photo
            ? <img className="pp-avatar" src={thumbUrl(photo)} alt="" />
            : <span className="pp-avatar pp-avatar--empty">{(name.replace('@', '') || '?')[0].toUpperCase()}</span>}
          <LogoHat size={40} className="seasonal-hat seasonal-hat--avatar" />
          {cam}
        </button>
        <span className="pp-id-body">
          <span className="pp-id-name" title={name}>{breakableHandle(name)}</span>
          {city && <span className="pp-id-city">{country ? <CityFlag country={country} size={14} /> : <Icon name="location-outline" size={14} />}{t(local ? 'passport.localOf' : 'passport.exploring', { city })}</span>}
          {since && <span className="pp-id-since">{t('passport.sinceDate', { date: since })}</span>}
        </span>
      </div>
      {/* "Early player · joined before {season}" (a photo before the first real season; a mark, no points). */}
      {early && <span className="pp-id-early"><Icon name="sparkles" size={14} />{t('passport.earlyPlayer', { season: early })}</span>}
      {/* "Guessed it · {season}" (2026-12-10): my teaser guess was the answer. */}
      {guessedIt && <span className="pp-id-early"><Icon name="checkmark-circle" size={14} />{t('passport.guessedIt', { season: guessedIt })}</span>}
      {stats && (
        <div className="pp-id-stats">
          {[['photos', stats.photos], ['likes', stats.likes], ['cities', stats.cities]].filter(([k, n]) => k !== 'likes' || (n ?? 0) > 0).map(([k, n]) => (
            <span key={k} className="pp-id-stat"><strong>{n ?? '–'}</strong><span>{t(`passportStats.${k}`, { count: n ?? 0 })}</span></span>
          ))}
        </div>
      )}
      {completeMark && <span className="pp-complete" role="status"><Icon name="checkmark-circle" size={16} />{t('completion.done')}</span>}
      {/* Decoration only: one line, never wrapping, cut at the card's edge; hidden from screen readers. */}
      {line && <div className="pp-id-mrz" aria-hidden="true">{line}</div>}
    </div>
  )
}

function StampsTab({ t, i18n, progress, specials, pioneers, todayTheme, tomorrow, cityNum, canPlay, onStamp, onPlay }) {
  const stamped = progress.some(p => p.themes.length > 0)
  if (progress.length === 0) {
    return (
      <div className="pp-empty-card">
        <span className="pp-empty-disc"><Icon name="book-outline" size={26} /></span>
        <p className="pp-empty-title">{t('passport.firstPage')}</p>
        <p className="dc-muted">{t('passport.firstPageSub')}</p>
        {canPlay && <button type="button" className="today-cta dc-full btn-primary" onClick={onPlay}><Icon name="camera-outline" size={18} />{t('passport.playToday')}</button>}
      </div>
    )
  }
  return (
    <div className="pp-tab">
      {progress.map(p => (
        <CityPage key={p.city.id} cityName={shortCityName(p.city.name ?? '')} country={p.city.country} themes={p.themes}
                  stamps={p.stamps} total={p.total} earned={p.earned} onStamp={onStamp}
                  todayTheme={p.city.id === cityNum ? todayTheme : null} tomorrowTheme={p.city.id === cityNum ? tomorrow : null} levels={p.levels ?? null} />
      ))}
      {!stamped && canPlay && <button type="button" className="today-cta dc-full btn-primary" onClick={onPlay}><Icon name="camera-outline" size={18} />{t('passport.playToday')}</button>}
      {(specials.length > 0 || pioneers.length > 0) && (
        <div className="pp-tiles">
          {specials.map(s => {
            const date = new Date(`${s.date}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
            return (
              <div key={s.id} className="pp-tile" aria-label={`${s.name}, ${date}`}>
                <span className="pp-tile-disc"><Icon name={themeIcon('special', s)} size={20} /></span>
                <span className="pp-tile-body"><b>{s.name}</b><small>{date}</small></span>
              </div>
            )
          })}
          {pioneers.map(p => {
            const c = shortCityName(p.city.name ?? '')
            return (
              <div key={`pioneer-${p.city.id}`} className="pp-tile" aria-label={`${t('passport.pioneer')}, ${t('passport.pioneerSub', { city: c })}`}>
                <span className="pp-tile-disc"><Icon name="flag-outline" size={20} /></span>
                <span className="pp-tile-body"><b>{t('passport.pioneer')} <CityFlag country={p.city.country} size={14} /></b><small>{t('passport.pioneerSub', { city: c })}</small></span>
              </div>
            )
          })}
        </div>
      )}
      {stamped && (
        <div className="pp-next">
          <span className="pp-next-disc" aria-hidden="true"><Icon name="add" size={22} /></span>
          <span className="pp-tile-body"><b>{t('passport.nextPage')}</b><small>{t('passport.nextPageSub')}</small></span>
        </div>
      )}
    </div>
  )
}

function ProgressTab({ t, i18n, stats, streak, prog, city, canPlay, onPlay, onOpen, onHelp }) {
  const best = stats?.bestStreak ?? 0
  const title = streak > 0 ? i18n.t('dc.streak', { ns: 'challenge', count: streak }) : best > 0 ? t('passport.streakRestart') : t('passport.streakNone')
  const alltime = prog?.alltime ?? null
  return (
    <div className="pp-tab">
      <div className="pp-pcard">
        <div className="pp-prow">
          <span className="pp-card-disc pp-card-disc--streak"><Icon name={streak ? 'flame' : 'flame-outline'} size={20} /></span>
          <span className="pp-pbody"><b>{title}</b><small>{best > 0 ? t('passport.best', { count: best }) : t('passport.streakStart')}</small></span>
        </div>
        {streak === 0 && canPlay && <button type="button" className="today-cta dc-full btn-primary" onClick={onPlay}><Icon name="camera-outline" size={18} />{t('passport.playToday')}</button>}
        {stats?.week && <div id="pp-week"><WeekCard week={stats.week} inset /></div>}
      </div>
      <div className="pp-pcard pp-pcard--rank">
        <button type="button" className="pp-prow pp-prow--tap" onClick={() => onOpen('week')}>
          <span className="pp-card-disc pp-card-disc--rankon"><Icon name="trophy" size={20} /></span>
          <span className="pp-pbody"><b>{prog?.season ? t('passport.seasonRank', { rank: prog.season }) : t('passport.seasonNone')}</b>
            <small>{city ? t('passport.mostLocalIn', { city }) : t('passport.mostLocalWorld')}</small></span>
          <Icon name="chevron-forward" size={18} style={{ color: 'var(--muted2)' }} />
        </button>
        {!!alltime && (
          <button type="button" className="pp-alltime" onClick={() => onOpen('alltime')}>
            {alltime <= 3 && <RankMedal rank={alltime} size={28} />}
            <span>{t('passport.allTimeLabel')}: {city ? t('passport.allTimeRank', { rank: alltime, city }) : String(alltime)}</span>
            <Icon name="chevron-forward" size={18} style={{ color: 'var(--muted2)' }} />
          </button>
        )}
      </div>
      {(stats?.seasonMedals?.length ?? 0) > 0 && <SeasonMedals medals={stats.seasonMedals} />}
      <CrewCard crew={prog?.crew ?? null} onOpen={onOpen} secondary={streak === 0 && canPlay} />
      {stats?.invitedBy && <InvitedBy by={stats.invitedBy} />}
      <button type="button" className="dc-link pp-help" style={ROW} onClick={onHelp}><Icon name="information-circle-outline" size={16} />{t('passport.howPoints')}</button>
    </div>
  )
}

function MineTab({ t, counts, onOpen }) {
  const tiles = [
    ['photos', 'camera-outline', 'taste', t('passport.myPhotos'), counts.photos],
    ['spots', 'location-outline', 'sip', t('passport.mySpots'), counts.spots],
    ['friends', 'people-outline', 'night_out', t('passport.friends'), counts.friends],
    ['proposals', 'bulb-outline', 'local_find', t('passport.myProposals'), counts.proposals],
  ]
  return (
    <div className="pp-tab">
      <div className="pp-mine">
        {tiles.map(([k, icon, theme, title, n]) => {
          const c = themeColor(theme)
          const sub = k === 'proposals' && counts.inReview > 0 ? t('passport.inReview', { count: counts.inReview }) : n === 0 ? t('passport.noneYet') : null
          return (
            <button key={k} type="button" className="pp-mine-tile" onClick={() => onOpen(k)}>
              <span className="pp-mine-disc" style={{ background: c.tint, color: c.tone }}><Icon name={icon} size={20} /></span>
              <span className="pp-pbody"><strong>{n ?? '–'}</strong><b>{title}</b>{sub && <small>{sub}</small>}</span>
            </button>
          )
        })}
      </div>
      <button type="button" className="btn-secondary pp-propose" onClick={() => onOpen('propose', { source: 'passport' })}>
        <Icon name="add-circle-outline" size={18} />{i18n.t('dc.propose.cta', { ns: 'challenge' })}
      </button>
      <button type="button" className="dc-link pp-help" style={ROW} onClick={() => onOpen('viewAsOthers')}><Icon name="eye-outline" size={16} />{t('passport.viewAsOthers')}</button>
    </div>
  )
}

function Identity({ name, photo, mode, city, country, since = null, stats = null }) {
  const { t } = usePp()
  const local = mode === 'local'
  return (
    <>
    <div className="pp-identity">
      {/* A seasonal event's live day: the passport photo wears the hat. */}
      <span className="pp-avatar-wrap">
        {photo
          ? <img className="pp-avatar" src={thumbUrl(photo)} alt="" />
          : <span className="pp-avatar pp-avatar--empty">{(name.replace('@', '') || '?')[0].toUpperCase()}</span>}
        <LogoHat size={40} className="seasonal-hat seasonal-hat--avatar" />
      </span>
      <div className="pp-identity-body">
        <span className="pp-name">{name}</span>
        {since && <span className="pp-since">{since}</span>}
        <div className="pp-chips">
          {mode && <span className={`pp-chip ${local ? 'pp-chip--local' : 'pp-chip--traveler'}`}>{t(`mode.${local ? 'local' : 'exploring'}.label`)}</span>}
          {city && <span className="pp-chip pp-chip--city" style={{ ...ROW, gap: 'var(--sp-4)' }}>{country ? <CityFlag country={country} size={14} /> : <Icon name="location-outline" size={13} />}{city}</span>}
        </div>
      </div>
    </div>
    {/* Cities, photos, likes: the passport's numbers, large (design pass), under the identity. */}
    {stats && (
      <div className="pp-stats">
        {[['cities', stats.cities], ['photos', stats.photos], ['likes', stats.likes]].map(([k, n]) => (
          <span key={k} className="pp-stat"><strong>{n ?? '–'}</strong><span>{t(`passportStats.${k}`, { count: n ?? 0 })}</span></span>
        ))}
      </div>
    )}
    </>
  )
}

/**
 * One city page (SPEC 9.7, V3 polish 6): the 7 theme stamps, each in its
 * theme's color like real ink (a dashed inner ring, its own angle, the date it
 * was earned in tiny type; a click opens the photo that earned it), the
 * missing ones dashed grey with their icon, then the Local Pass apart: a gold
 * row, the reward of the 7. "N of 7" counts the 7 themes only.
 */
export function CityPage({ cityName, country, themes, stamps, total = 7, earned, todayTheme, tomorrowTheme, onStamp, levels = null, nearHint = true }) {
  const { t, i18n } = usePp()
  const have = new Set(themes)
  const todayMissing = todayTheme !== null && !have.has(todayTheme)
  const hint = earned || have.size >= total ? t('passport.hintPass')
    : todayMissing ? t('passport.hintToday', { theme: themeName(todayTheme, { city: cityName }) })
    : tomorrowTheme && tomorrowTheme.key !== 'special' ? t('passport.hintTomorrow', { theme: themeName(tomorrowTheme.key, { city: cityName }) })
    : null
  // Levelling stamps (2026-12-03, as the app): the near goal = the earned stamp closest to its next level.
  const lvOf = (k) => levels?.stamps?.[k] ?? null
  const near = levels && nearHint ? THEME_KEYS.filter(k => (lvOf(k)?.level ?? 0) > 0 && lvOf(k).level < 5)
    .sort((a, b) => (lvOf(a).toNext - lvOf(b).toNext) || (lvOf(a).level - lvOf(b).level))[0] ?? null : null
  const tierWord = (key) => t(`passport.levels.tier.${key}`)
  const day = (date) => new Date(`${date}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'short', timeZone: 'UTC' })
  return (
    <div className="pp-cpage" aria-label={t('passport.pageA11y', { city: cityName, count: have.size })}>
      <div className="pp-cpage-head">
        <span className="pp-cpage-city"><CityFlag country={country} />{cityName}</span>
        <span className="dc-muted">{t('passport.stampsOf', { count: have.size, total })}</span>
      </div>
      {hint && <p className="dc-line pp-hint">{hint}</p>}
      <div className="pp-grid">
        {THEME_KEYS.map((k, i) => {
          const stamped = have.has(k)
          const next = !stamped && k === todayTheme
          const c = themeColor(k)
          const ink = { '--c': c.fill, '--cl': c.line ?? c.fill, '--ct': c.light, '--ctd': c.dark }
          const earnedBy = stamps?.[k] ?? null
          const lv = lvOf(k)
          const body = stamped ? (
            <span className={`pp-stamp${lv ? ` pp-lv${lv.level}` : ''}`} style={{ ...ink, transform: `rotate(${ROTATION[i]}deg)` }}><span className="pp-stamp-inner"><Icon name={themeIcon(k)} size={22} /></span>
              {lv && lv.level >= 4 && <span className="pp-lv-star"><Icon name="star" size={10} /></span>}</span>
          ) : (
            <span className={`pp-empty${next ? ' pp-empty--next' : ''}`} style={next ? ink : undefined}><Icon name={themeIcon(k)} size={22} /></span>
          )
          return (
            <div key={k} className="pp-cell">
              {earnedBy && onStamp ? (
                <button type="button" className="pp-stamp-btn" onClick={() => onStamp(earnedBy)}
                        aria-label={`${themeName(k, { city: cityName })}, ${day(earnedBy.date)}`}>{body}</button>
              ) : body}
              <span className={`pp-label${!stamped && !next ? ' pp-label--off' : ''}`}>{themeName(k, { city: cityName })}</span>
              {lv && lv.level > 0 ? (<>
                <span className="pp-pips" style={ink} aria-hidden="true">{[1, 2, 3, 4, 5].map(n => <i key={n} className={n <= lv.level ? 'on' : ''} />)}</span>
                <span className={`pp-date pp-date--stamp${k === near ? ' pp-near' : ''}`}>{k === near ? t('passport.levels.more', { count: lv.toNext }) : t('passport.levels.times', { count: lv.plays })}</span>
              </>) : earnedBy && <span className="pp-date pp-date--stamp">{day(earnedBy.date)}</span>}
            </div>
          )
        })}
      </div>
      {/* The Local Pass: the reward of the 7 stamps, never an 8th one. */}
      <div className={`pp-pass${earned ? ' pp-pass--on' : ''}`}>
        <span className={`pp-seal${earned ? ' pp-seal--on' : ''}`}><Icon name={earned ? 'ribbon' : 'ribbon-outline'} size={26} /></span>
        <span className="pp-pass-body">
          <span className="pp-pass-title">{t('passport.localPass')}</span>
          {levels && levels.tier > 0 ? <span className="pp-tier-name">{tierWord(levels.tierKey)}</span>
            : <span className="pp-pass-sub">{earned ? t('passport.passEarned', { city: cityName }) : t('passport.passToGo', { count: Math.max(0, total - have.size) })}</span>}
        </span>
      </div>
      {levels && levels.tier > 0 && (
        <div className="pp-tier-next">
          {levels.nextTier ? (<>
            <span className="pp-tier-bar"><i style={{ width: `${Math.round((levels.nextTier.at / 7) * 100)}%` }} /></span>
            <span>{t('passport.levels.atLevel', { at: levels.nextTier.at, level: levels.nextTier.tier })}{levels.nextTier.missing[0] ? `. ${t('passport.levels.toTier', {
              count: levels.nextTier.missing[0].more, theme: themeName(levels.nextTier.missing[0].theme, { city: cityName }), tier: tierWord(levels.nextTier.key) })}` : ''}</span>
          </>) : <span>{t('passport.levels.topTier')}</span>}
        </div>
      )}
    </div>
  )
}

/**
 * "Special stamps" (SPEC 9.15): one limited-edition stamp per special day with
 * an approved proof, apart from the city pages and never counted for the Local Pass.
 */
export function SpecialStamps({ stamps }) {
  const { t, i18n } = usePp()
  return (
    <div className="pp-cpage">
      <div className="pp-cpage-head"><span className="pp-cpage-city">{t('passport.specialTitle')}</span></div>
      <p className="dc-line pp-hint">{t('passport.specialSub')}</p>
      <div className="pp-grid">
        {stamps.map((s, i) => {
          const date = new Date(`${s.date}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
          return (
            <div key={s.id} className="pp-cell" aria-label={`${s.name}, ${date}`}>
              <span className="pp-stamp pp-stamp--special" style={{ transform: `rotate(${ROTATION[(i + 3) % ROTATION.length]}deg)` }}>
                <span className="pp-stamp-inner" style={{ color: 'var(--gold)' }}><Icon name={themeIcon('special', s)} size={22} /></span>
              </span>
              <span className="pp-label">{s.name}</span>
              <span className="dc-muted pp-date">{date}</span>
            </div>
          )
        })}
      </div>
    </div>
  )
}

/** Pioneer badges (SPEC 9.16): "Pioneer of Saigon" for each city whose first approved proof ever is mine. */
export function PioneerBadges({ pioneers }) {
  const { t } = useTranslation('common')
  return (
    <div className="pp-cpage">
      <div className="pp-cpage-head"><span className="pp-cpage-city">{t('represent.pioneerTitle')}</span></div>
      <p className="dc-line pp-hint">{t('represent.pioneerSub')}</p>
      <div className="pp-pioneers">
        {pioneers.map(p => (
          <span key={p.city.id} className="pp-pioneer" style={ROW}>
            <Icon name="flag-outline" size={15} style={{ color: 'var(--gold)' }} /><CityFlag country={p.city.country} />
            {t('represent.pioneer', { city: shortCityName(p.city.name ?? '') })}
          </span>
        ))}
      </div>
    </div>
  )
}

/** "How to earn points" (scoring v2): the server's values, as in the app's sheet. */
function PointsSheet({ onClose, onGo }) {
  const { t } = usePp()
  const p = useScoringPoints()
  // A row with a destination is tappable (chevron): Play → Today, Win → this season's players,
  // Perfect week → the week card, Invite → "Bring your crew".
  // The day's places 4 to 10 only once the server pays them (the day's top 10).
  const POINTS = [['proof', `+${p.proof}`, 'today'], ['top', p.top.map(n => `+${n}`).join(' / '), 'week'],
                  ...(p.top10 ? [['top10', `+${p.top10.points}`, 'week']] : []), ['week', `+${p.perfectWeek ?? 30}`, 'week-card'],
                  ['friend', `+${p.friendJoined ?? 10}`, 'invite'], ['crew', `+${p.crewBonus ?? 50}`, 'invite']]
  return (
    <div className="v3-sheet-wrap" role="dialog" aria-modal="true" aria-label={t('points.title')}>
      <button type="button" className="v3-sheet-scrim" onClick={onClose} aria-label={t('passport.close')} />
      <div className="v3-sheet pp-points">
        <span className="v3-sheet-grabber" aria-hidden="true" />
        <p className="v3-sheet-title">{t('points.title')}</p>
        <p className="dc-muted">{t('points.intro')}</p>
        <div className="pp-points-list">
          {POINTS.map(([key, pts, to]) => (
            <button key={key} type="button" className="pp-points-row pp-points-row--tap" onClick={() => onGo(to)}>
              <span>{t(`points.${key}`, { count: p.crewSize ?? 5, photos: p.top10?.minPhotos ?? 50 })}</span><strong>{pts}</strong>
              <Icon name="chevron-forward" size={16} style={{ color: 'var(--muted2)' }} />
            </button>
          ))}
        </div>
        <p className="dc-muted">{t('points.season')}</p>
        <button type="button" className="today-cta dc-full btn-primary" onClick={onClose}>{t('passport.gotIt')}</button>
      </div>
    </div>
  )
}

/**
 * "Your passport is missing a photo" (2026-12-19, docs/mockups/passport-incomplete.html; the app's CompletionCard):
 * Add your photo (Profile edit, the file picker at once), Write a few words (About me focused), each checked when done.
 */
function CompletionCard({ hasUsername = true, hasPhoto, hasBio, onUsername, onPhoto, onBio, onClose }) {
  const { t } = usePp()
  const row = (done, label, onClick) => (
    <button type="button" className={`pp-done-row${done ? ' is-done' : ''}`} onClick={onClick} aria-pressed={done}>
      <span className="pp-done-check" aria-hidden="true">{done && <Icon name="checkmark" size={15} />}</span>
      <span className="pp-done-label">{label}</span>
      {!done && <Icon name="chevron-forward" size={18} />}
    </button>
  )
  return (
    <section className="pp-done">
      <button type="button" className="pp-done-close" onClick={onClose} aria-label={i18n.t('a11y.close', { ns: 'common' })}><Icon name="close" size={16} /></button>
      <h2 className="pp-done-title">{t(!hasPhoto ? 'completion.titlePhoto' : !hasBio ? 'completion.titleBio' : 'completion.pickUsername')}</h2>
      <p className="pp-done-why">{t('completion.why')}</p>
      {/* Pick your username (2026-12-21): only while it's still the generated one, above photo and bio. */}
      {!hasUsername && onUsername && row(false, t('completion.pickUsername'), onUsername)}
      {row(hasPhoto, t('completion.addPhoto'), onPhoto)}
      {row(hasBio, t('completion.writeWords'), onBio)}
    </section>
  )
}
