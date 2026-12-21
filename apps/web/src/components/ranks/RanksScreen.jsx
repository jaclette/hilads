import { useEffect, useRef, useState } from 'react'
import { fetchRanks } from '../../api'
import { shortCityName } from '../../i18n/cityName'
import { track } from '../../lib/analytics'
import { thumbUrl } from '../../lib/imageThumb'
import { thumbFallback } from '../../lib/thumbFallback'
import AvatarWithFlag from '../AvatarWithFlag'
import { FlagSticker, themeColor } from '../joy/Joy'
import { getLastToday, useDaily, useDc } from '../daily/dailyShared'
import { shareLink } from '../../lib/shareLink'
import i18n from '../../i18n'
import { ordinal } from '../../lib/ordinal'
import Icon from '../Icon'
import { themeIcon } from '../../lib/icons'
import { Confetti, FitText, MEDAL, Movement, Podium, RaceBar, RankRow, YouBar } from './parts'
import { IndexCarousel } from '../daily/Comparisons'
import RivalsBlock from './RivalsBlock'
import PhotoTime from '../daily/PhotoTime'
import { LikeCount } from '../daily/LikesSheet'

// Scoring v2: players are ranked for this season (the default, it starts over every month) and all time.
const PERIODS = { photos: ['today', 'yesterday', 'week', 'alltime'], players: ['season', 'alltime'], cities: ['today', 'week', 'alltime'] }

/** When the season ends, in the visitor's own time. */
const seasonEnd = (s) => { try { return new Date(s.endsAt).toLocaleString(i18n.language, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) } catch { return s.endsAt } }
const seasonStart = (s) => { try { return new Date(s.endsAt).toLocaleDateString(i18n.language, { day: 'numeric', month: 'short' }) } catch { return s.endsAt } }

/**
 * RANKS (V6, as in the app), the game hub: 📸 Photos, 🙋 Players, 🌍 Cities,
 * for today, this week or all time (photos: also yesterday's results), in my
 * city or the World. A podium for the top 3, a list with movement since
 * yesterday, a sticky "You" bar. `initial`: {tab, period, scope, cityId} from
 * a deep link, a notification or Passport.
 * Filters (V6.4): the periods as equal chips (no scrolling), then the info line
 * with the scope toggle on its right ("🇻🇳 Saigon | 🌍 World", the header's city;
 * none on Cities); a podium short of 3 shows dashed ghost places leading to Today.
 */
const SEG_ICON = { photos: 'camera-outline', players: 'person-outline', cities: 'flag-outline' }
// The ranking's scope for this page load (World at launch).
let sessionScope = 'world'

export default function RanksScreen({ header, initial }) {
  const { t } = useDc()
  const { cityId: browsedCity, openToday, cityName, cityCountry } = useDaily()
  const [tab, setTab] = useState(initial?.tab ?? 'photos')
  const [period, setPeriod] = useState(initial?.period ?? 'today')
  // The ranking's own scope (World / my city), on this screen: World at every page load, the last choice kept for the
  // session; the header's city only names the toggle's second option. A deep link's scope sets it.
  const [scope, setScopeState] = useState(initial?.scope ?? sessionScope)
  const setScope = v => { sessionScope = v; setScopeState(v) }
  const [resp, setResp] = useState(null)
  const [failed, setFailed] = useState(false)
  const cityId = Number(initial?.cityId) || Number(browsedCity) || null
  // Cities rank the cities of the world: no city scope there.
  const scopeNow = cityId && tab !== 'cities' ? scope : 'world'
  const key = `${tab}|${period}|${scopeNow}|${cityId}`
  // Each answer is kept with what it was asked for: a view only gets its own shape.
  const data = resp?.key === key ? resp.data : null

  useEffect(() => {
    if (!initial) return
    if (initial.tab) setTab(initial.tab)
    if (initial.period) setPeriod(initial.period)
    if (initial.scope) setScope(initial.scope)
  }, [initial?.at]) // eslint-disable-line react-hooks/exhaustive-deps
  // A period the segment doesn't have (Players: today / week from an old link) → the segment's first.
  useEffect(() => { if (!PERIODS[tab].includes(period)) setPeriod(PERIODS[tab][0]) }, [tab, period])

  useEffect(() => {
    let alive = true
    setFailed(false)
    fetchRanks(tab, { period, scope: scopeNow, cityId })
      .then(d => { if (alive) setResp({ key, data: d }) })
      .catch(() => { if (alive) setFailed(true) })
    track('ranks_viewed', { tab, period, scope: scopeNow, platform_surface: 'web' })
    return () => { alive = false }
  }, [key]) // eslint-disable-line react-hooks/exhaustive-deps

  // Back on the page after 10 s or more (2026-12-21, as the app): the latest, uncached (a new photo shows at once).
  useEffect(() => {
    let hiddenAt = null
    const onVis = () => {
      if (document.visibilityState === 'hidden') { hiddenAt = Date.now(); return }
      if (hiddenAt === null || Date.now() - hiddenAt < 10_000) return
      hiddenAt = null
      fetchRanks(tab, { period, scope: scopeNow, cityId, fresh: true }).then(d => setResp({ key, data: d })).catch(() => {})
    }
    document.addEventListener('visibilitychange', onVis)
    return () => document.removeEventListener('visibilitychange', onVis)
  }, [key]) // eslint-disable-line react-hooks/exhaustive-deps

  // The info line (today's photos: the time left to vote).
  const endsAt = tab === 'photos' && period === 'today' ? data?.endsAt ?? null : null
  const hours = endsAt ? Math.max(0, Math.floor((endsAt * 1000 - Date.now()) / 3600000)) : null
  const season = tab === 'players' && period === 'season' ? data?.season ?? null : null
  const info = season
    ? season.pre ? t('ranks.preSeason', { date: seasonStart(season) })
      : season.daysLeft > 1 ? t('ranks.seasonEnds', { count: season.daysLeft }) : t('ranks.seasonEndsAt', { date: seasonEnd(season) })
    : hours === null ? '' : hours > 0 ? t('ranks.timeLeft', { count: hours }) : t('ranks.timeLeftMin')
  // An empty podium place (as the app): a past period has nobody to call ("Nobody took this spot");
  // today, before I've played: play (Today: the web has no camera); once I've played: invite a
  // friend (my photo's link, else today's challenge).
  const played = !!data?.played
  const tap = (action, go) => () => { track('ranks_ghost_tapped', { tab, period, action, platform_surface: 'web' }); go() }
  const invite = () => {
    const today = getLastToday()
    if (today?.myProof?.id) shareLink({ type: 'proof', path: `/p/${today.myProof.id}`, text: t('worlds.tagline'), source: 'ranks_ghost' })
    else shareLink({ type: 'today', path: '/today', text: i18n.t('shareLink.textToday', { ns: 'common', challenge: today?.challenge?.text ?? '' }), source: 'ranks_ghost' })
  }
  const ghost = (rank) => {
    if (period !== 'today' && !(tab === 'players' && period === 'season')) return { label: t('ranks.ghost.empty'), icon: 'close' }
    if (tab === 'cities') return { label: t('ranks.ghost.city'), icon: 'flag-outline', onClick: tap('today', openToday) }
    if (played) return { label: t('ranks.ghost.invite', { rank }), icon: 'person-add-outline', onClick: tap('invite', invite) }
    return { label: t(tab === 'photos' ? 'ranks.ghost.photo' : 'ranks.ghost.player'), icon: 'camera-outline', onClick: tap('play', openToday) }
  }

  return (
    <div className="full-page full-page--tab r6-page">
      {header && <div className="tab-app-header">{header}</div>}
      <div className="page-body r6-body">
        <div className="r6-controls">
          <div className="leaderboard-seg r6-seg" role="tablist">
            {['photos', 'players', 'cities'].map(k => (
              <button key={k} type="button" role="tab" aria-selected={tab === k} className={`leaderboard-seg-item${tab === k ? ' is-active' : ''}`} onClick={() => setTab(k)}>
                {/* Icons, not emoji in the labels (one icon system: UX audit visual review). */}
                <Icon name={SEG_ICON[k]} size={16} /><FitText>{t(`ranks.seg.${k}`)}</FitText>
              </button>
            ))}
          </div>
          {/* The periods: equal chips across the width, no scrolling (nothing hidden off screen). */}
          <div className="r6-chips" role="tablist">
            {PERIODS[tab].map(p => <Chip key={p} on={period === p} onClick={() => setPeriod(p)}><FitText>{t(`ranks.period.${p}`)}</FitText></Chip>)}
          </div>
          {/* One row (critique 2026-11-29): the scope toggle (World | my city, World by default) and the info line. */}
          <div className="r6-bar">
          {tab !== 'cities' && cityId && cityName && (
            <div className="r6-scope" role="tablist" data-on={scope}>
              <span className="r6-scope-thumb" aria-hidden="true" />
              <button type="button" role="tab" aria-selected={scope === 'world'} onClick={() => { if (scope !== 'world') { setScope('world'); navigator.vibrate?.(8); track('ranks_scope', { scope: 'world', tab, platform_surface: 'web' }) } }}>
                <Icon name="globe-outline" size={16} />{t('ranks.scope.world')}</button>
              <button type="button" role="tab" aria-selected={scope === 'city'} onClick={() => { if (scope !== 'city') { setScope('city'); navigator.vibrate?.(8); track('ranks_scope', { scope: 'city', tab, platform_surface: 'web' }) } }}>
                {cityCountry && <FlagSticker country={cityCountry} size={16} />}{shortCityName(cityName)}</button>
            </div>
          )}
          {info && (
            <div className="r6-info-row">
              <Icon name="hourglass-outline" size={16} className="r6-info-icon" />
              <span className="r6-info">{info}</span>
            </div>
          )}
          </div>
          {/* First-timers (no points yet) on Players: what "pts" and "Pre-season" mean (critique 2026-11-29). */}
          {tab === 'players' && data && !data.me && (
            <p className="r6-hint"><Icon name="help-circle-outline" size={16} />{season?.pre ? t('ranks.hintPreSeason') : t('ranks.hintPoints')}</p>
          )}
        </div>
        {tab === 'photos' && <Photos data={data} failed={failed} period={period} ghost={ghost}
                                     loadMore={(offset) => fetchRanks('photos', { period, scope: scopeNow, cityId, offset })}
                                     focusAt={initial?.focus === 'me' ? initial.at : null} />}
        {tab === 'players' && <Players data={data} failed={failed} period={period} ghost={ghost} />}
        {tab === 'cities' && <Cities data={data} failed={failed} period={period} myCityId={Number(browsedCity) || null} ghost={ghost} />}
      </div>
    </div>
  )
}

function Chip({ on, onClick, children }) {
  return <button type="button" role="tab" aria-selected={on} className={`r6-chip${on ? ' r6-chip--on' : ''}`} onClick={onClick}>{children}</button>
}

function Empty({ text, failed, loading }) {
  const { t } = useDc()
  if (loading) return <div className="r6-empty"><span className="r6-spinner" /></div>
  return <div className="r6-empty"><span className={`r6-empty-disc${failed ? ' r6-empty-disc--off' : ''}`}><Icon name={failed ? 'cloud-offline-outline' : 'trophy-outline'} size={34} /></span><p>{failed ? t('loadFailed') : text}</p></div>
}

const handle = (u) => (u?.username ? `@${u.username}` : u?.displayName ?? '')

function Photos({ data, failed, period, ghost, loadMore, focusAt = null }) {
  const { t } = useDc()
  const { openDaily, account } = useDaily()
  const rows = useRef({})
  const end = useRef(null)
  // Later pages, appended at the end of the list (each photo keeps the rank the server gave it).
  const [more, setMore] = useState(null)
  const [loading, setLoading] = useState(false)
  const extra = more?.base === data ? more : null
  const items = data ? [...(data.items ?? []), ...(extra?.items ?? [])] : []
  const next = extra ? extra.next : data?.nextOffset ?? null
  const proofs = items.map(i => i.proof)
  // `comments`: open on the photo's comments (its comment count was clicked).
  const open = (list, p, comments = false) => openDaily('photos', { list, proofId: p.id, source: 'ranks', comments })
  useEffect(() => {
    const el = end.current
    if (!el || next === null || next === undefined || !data || typeof IntersectionObserver === 'undefined') return undefined
    const io = new IntersectionObserver(([e]) => {
      if (!e.isIntersecting || loading) return
      setLoading(true)
      loadMore(next)
        .then(p => setMore(m => ({ base: data, items: [...(m?.base === data ? m.items : []), ...p.items], next: p.nextOffset ?? null })))
        .catch(() => {})
        .finally(() => setLoading(false))
    }, { rootMargin: '400px' })
    io.observe(el)
    return () => io.disconnect()
  }, [next, data, loading]) // eslint-disable-line react-hooks/exhaustive-deps
  // The results card's click (focusAt): my photo's row in view and a burst of confetti, once.
  const [burst, setBurst] = useState(false)
  const handled = useRef(null)
  useEffect(() => {
    if (!focusAt || !data || handled.current === focusAt) return undefined
    handled.current = focusAt
    const mine = data.me
    if (!mine) return undefined
    setBurst(true)
    navigator.vibrate?.([10, 40, 10])
    const id = setTimeout(() => rows.current[mine.proofId]?.scrollIntoView({ block: 'center', behavior: 'smooth' }), 350)
    const end = setTimeout(() => setBurst(false), 2200)
    return () => { clearTimeout(id); clearTimeout(end) }
  }, [focusAt, data])
  if (!data) return <Empty loading={!failed} failed={failed} />

  const top = items.filter(i => i.rank <= 3)
  const rest = items.filter(i => i.rank > 3)
  const podium = top.map(i => ({
    key: i.proof.id, rank: i.rank, label: handle(i.proof.user), value: i.proof.voteCount, format: n => String(n), heart: true, likesOf: { proofId: i.proof.id, own: !!i.proof.isMine }, onClick: () => open(proofs, i.proof),
    comments: i.proof.commentCount ?? 0, onComments: () => open(proofs, i.proof, true), commentsLabel: t('comments.count', { count: i.proof.commentCount ?? 0 }),
    // Flag and city under the name, on its own line (the name is never cut for it); a long city name ends in "…".
    sub: i.proof.city ? <><FlagSticker country={i.proof.city.country} size={14} /><span className="r6-podium-city">{shortCityName(i.proof.city.name ?? '')}</span></> : null,
    lead: <RankImg proof={i.proof} className="r6-podium-photo" flag={28} style={{ borderColor: MEDAL[i.rank - 1] }} />,
  }))
  // The "You" bar: my best photo of the period and the likes it needs to pass the one above.
  const me = data.me ?? null
  // Without a rank: "Play today to get on the board" while I haven't played today; otherwise no bar until I have a rank.
  const you = me
    ? me.rank === 1 ? t('ranks.you.photoTop') : t('ranks.you.photo', { rank: me.rank, count: me.gap ?? 1, next: me.rank - 1 })
    : period === 'today' && !data.played ? t('ranks.you.none') : null
  const onYou = () => {
    if (!me) return
    const el = rows.current[me.proofId]
    if (el) el.scrollIntoView({ block: 'center', behavior: 'smooth' })
    else { const p = items.find(x => x.proof.id === me.proofId); if (p) open(proofs, p.proof) }
  }
  return (
    <>
      {!items.length && (period === 'today' ? <TodayEmpty data={data} open={open} account={account} /> : <Empty text={t('ranks.empty.photos')} />)}
      {items.length > 0 && <Podium items={podium} ghost={ghost} />}
      {period === 'yesterday' && data.cityBest?.length > 0 && (
        <div className="r6-best">
          <h3>{t('ranks.bestPerCity')}</h3>
          <div className="r6-best-row">
            {data.cityBest.map(({ proof }) => (
              <button key={proof.id} type="button" className="r6-best-card" onClick={() => open(data.cityBest.map(x => x.proof), proof)}>
                <RankImg proof={proof} className="r6-best-photo" flag={36} />
                <span><FlagSticker country={proof.city?.country} size={18} />{shortCityName(proof.city?.name ?? '')}</span>
              </button>
            ))}
          </div>
        </div>
      )}
      <div className="r6-list r6-list--you">
        {rest.map(i => <PhotoRow key={i.proof.id} item={i} week={period === 'week'} single={period === 'today' || period === 'yesterday'} mine={me?.proofId === i.proof.id} rowRef={el => { rows.current[i.proof.id] = el }} onClick={() => open(proofs, i.proof)} onComments={() => open(proofs, i.proof, true)} />)}
        <div ref={end} className="r6-more">{loading && <span className="r6-spinner" />}</div>
      </div>
      {you && <YouBar text={you} onClick={onYou} />}
      {burst && <div className="r6-burst"><Confetti run /></div>}
    </>
  )
}

/**
 * Today's photos ranking while nobody has a like yet (as the app): nobody played → "No photos yet today.
 * Be the first to play 📸", play, and yesterday's podium; photos but no likes → those photos, "Be the first to vote".
 */
function TodayEmpty({ data, open }) {
  const { t } = useDc()
  const { openToday } = useDaily()
  const unliked = data.unliked ?? []
  if (unliked.length > 0) {
    return (
      <div className="r6-firstvote">
        <h3>{t('ranks.empty.firstVote')}</h3>
        <p className="r6-muted">{t('ranks.empty.firstVoteText')}</p>
        <div className="r6-grid">
          {unliked.map(p => (
            <button key={p.id} type="button" onClick={() => open(unliked, p)} aria-label={[handle(p.user), p.city?.name ? shortCityName(p.city.name) : null].filter(Boolean).join(', ')}>
              <RankImg proof={p} className="r6-grid-photo" flag={22} />
              {p.city && <span className="r6-grid-flag"><FlagSticker country={p.city.country} size={16} /></span>}
              {/* The flag holds the bottom-left corner: the time sits bottom-right. */}
              <PhotoTime time={p.localTime} small className="photo-time--right" />
            </button>
          ))}
        </div>
      </div>
    )
  }
  const top = data.yesterdayTop ?? []
  return (
    <>
      <div className="r6-empty r6-empty-today">
        <span className="r6-empty-disc" aria-hidden="true"><Icon name="camera-outline" size={34} /></span>
        <b>{t('ranks.empty.todayNone')}</b>
        {!data.played && <button type="button" className="today-cta btn-primary r6-play" onClick={openToday}><Icon name="camera-outline" size={18} />{t('ranks.empty.play')}</button>}
      </div>
      {top.length > 0 && (
        <div className="r6-firstvote">
          <h3>{t('ranks.empty.yesterday')}</h3>
          <div className="r6-yrow">
            {top.map(({ rank, proof }) => (
              <button key={proof.id} type="button" onClick={() => open(top.map(x => x.proof), proof)} aria-label={`${rank}. ${handle(proof.user)}`}>
                <RankImg proof={proof} className="r6-y-photo" flag={28} style={{ borderColor: MEDAL[rank - 1] }} />
                <span>{handle(proof.user)}</span>
              </button>
            ))}
          </div>
        </div>
      )}
    </>
  )
}

/**
 * A photo from #4: the big rank, the thumbnail, the author and city, likes and comments as icons (ties: comments, then the
 * earliest posted). Week / All time add the challenge and its theme; a one-challenge board (`single`) would repeat them on
 * every row, so the player leads (design pass, as in the app).
 */
function PhotoRow({ item, mine, week, single, onClick, onComments, rowRef }) {
  const { t } = useDc()
  const p = item.proof
  const theme = p.context?.theme?.key ?? null
  const who = handle(p.user)
  return (
    <button type="button" ref={rowRef} className={`r6-prow${mine ? ' r6-row--mine' : ''}`} onClick={onClick}
            aria-label={`${ordinal(item.rank, i18n.language)}, ${who}, ${p.voteCount} ❤️, ${p.commentCount ?? 0} 💬`}>
      <span className="r6-prank-box">
        <span className="r6-prank">{item.rank}</span>
        {/* Week: since yesterday (▲2, ▼1, new), when the server sends it. */}
        {week && item.prevRank !== undefined && <Movement rank={item.rank} prevRank={item.prevRank} show />}
      </span>
      <RankImg proof={p} className="r6-pthumb" flag={22} />
      <span className="r6-pbody">
        {single ? (<>
          <span className="r6-pwho r6-pwho--lead">
            <AvatarWithFlag userId={p.user.id} displayName={p.user.displayName ?? p.user.username} photoUrl={p.user.photoUrl} size={24} />
            <span className="r6-pname">{who}</span>
          </span>
          {p.city && <span className="r6-pwho"><FlagSticker country={p.city.country} size={14} /><span className="r6-pname">{shortCityName(p.city.name ?? '')}</span></span>}
        </>) : (<>
        {p.context?.text && <span className="r6-ptitle">{p.context.text}</span>}
        {theme && (
          // The theme's text color (light / dark), not its fill: the peach ones (and the retired themes of
          // older challenges, on the special day's peach) vanished on their own tint.
          <span className="r6-pchip" style={{ '--chip-l': themeColor(theme).light, '--chip-d': themeColor(theme).dark }}>
            <Icon name={themeIcon(theme)} size={11} /><span>{p.context.theme.name}</span>
          </span>
        )}
        <span className="r6-pwho">
          <AvatarWithFlag userId={p.user.id} displayName={p.user.displayName ?? p.user.username} photoUrl={p.user.photoUrl} size={18} />
          <span className="r6-pname">{who}</span>
          <FlagSticker country={p.city?.country} size={14} />
        </span>
        </>)}
      </span>
      <span className="r6-pill"><LikeCount nested proofId={p.id} count={p.voteCount} surface="ranks_row" own={!!p.isMine} className="r6-pill-likes"><Icon name="heart" size={15} className="r6-heart" />{p.voteCount}</LikeCount>
        {(p.commentCount ?? 0) > 0 && (
          <span role="button" tabIndex={0} className="r6-pill-comments" aria-label={t('comments.count', { count: p.commentCount })}
                onClick={e => { e.stopPropagation(); onComments?.() }}
                onKeyDown={e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); onComments?.() } }}>
            <Icon name="chatbubble-outline" size={14} className="r6-pill-gap" />{p.commentCount}</span>
        )}</span>
    </button>
  )
}

function Players({ data, failed, period, ghost }) {
  const { t } = useDc()
  const { openProfile } = useDaily()
  const rows = useRef({})
  const entries = data?.entries ?? []
  const me = data?.me ?? null
  const pts = (n) => t('ranks.pts', { count: n })
  if (!data) return <Empty loading={!failed} failed={failed} />
  const podium = entries.slice(0, 3).map(e => ({
    key: e.user.id, rank: e.rank, label: handle(e.user), value: e.points, format: pts, onClick: () => openProfile(e.user.id, e.user.displayName),
    lead: <span className="r6-podium-avatar" style={{ borderColor: MEDAL[e.rank - 1] }}><AvatarWithFlag userId={e.user.id} displayName={e.user.displayName ?? e.user.username} photoUrl={e.user.photoUrl} size={56} /></span>,
  }))
  // Most players new to the ranking (a season's first days): "new" on every row says nothing, so none.
  const mostNew = entries.filter(e => e.prevRank == null).length > entries.length / 2
  // This season: "You're #2 this season, 15 pts behind @kitty_3".
  const behind = Math.max(0, (me?.gap ?? 1) - 1)
  // No rank: the nudge while I haven't played today, else no bar until I have a rank.
  const you = !me ? (data.played ? null : t(period === 'season' ? 'ranks.you.seasonNone' : 'ranks.you.none'))
    : period === 'season'
      ? me.rank === 1 ? t('ranks.you.seasonLead')
        : behind > 0 ? t('ranks.you.seasonBehind', { rank: me.rank, count: behind, name: me.next ? handle(me.next) : ordinal(me.rank - 1, i18n.language) })
        : t('ranks.you.seasonTied', { rank: me.rank, name: me.next ? handle(me.next) : ordinal(me.rank - 1, i18n.language) })
      : me.rank === 1 ? t('ranks.you.top') : t('ranks.you.player', { rank: me.rank, gap: me.gap ?? 0, count: me.gap ?? 0, name: me.next ? handle(me.next) : '' })
  return (
    <>
      {!entries.length && <Empty text={t('ranks.empty.players')} />}
      {entries.length > 0 && <Podium items={podium} ghost={ghost} />}
      <div className="r6-list r6-list--you">
        {entries.slice(3).map(e => (
          <RankRow key={e.user.id} rowRef={el => { rows.current[e.user.id] = el }} rank={e.rank} title={handle(e.user)} value={pts(e.points)} mine={me?.user.id === e.user.id}
                   onClick={() => openProfile(e.user.id, e.user.displayName)}
                   movement={<Movement rank={e.rank} prevRank={e.prevRank} show={period !== 'today'} hideNew={mostNew} />}
                   lead={<AvatarWithFlag userId={e.user.id} displayName={e.user.displayName ?? e.user.username} photoUrl={e.user.photoUrl} size={40} />}
                   sub={<>{e.city && <FlagSticker country={e.city.country} size={14} />}{e.city?.name && <span>{shortCityName(e.city.name)}</span>}{!e.user.isLocal && <span className="r6-badge">{t('traveler')}</span>}</>} />
        ))}
      </div>
      {you && <YouBar text={you} onClick={() => me && rows.current[me.user.id]?.scrollIntoView({ block: 'center', behavior: 'smooth' })} />}
    </>
  )
}

function Cities({ data, failed, period, myCityId, ghost }) {
  // The race's bars: today's theme color for today's race, a neutral one for the week or all time (many
  // themes); my city's stays tangerine (critique 2026-11-29: was always the Drinks yellow, read as gold).
  const day = getLastToday()?.challenge ?? null
  const barColor = period === 'today' && day ? themeColor(day.special ? 'special' : day.theme?.key).fill : 'var(--muted)'
  const { t } = useDc()
  const { openDaily } = useDaily()
  const rows = useRef({})
  const entries = data?.entries ?? []
  const mine = data?.mine ?? null
  if (!data) return <Empty loading={!failed} failed={failed} />
  const leader = entries[0]?.photos ?? 1
  // Most cities new to the ranking: no "new" on every row (as on Players).
  const mostNew = entries.filter(e => e.prevRank == null).length > entries.length / 2
  const name = (c) => shortCityName(c.name)
  const openCity = (c) => (period === 'today' ? openDaily('stories', { city: c.id, source: 'ranks' }) : openDaily('countries', { country: c.country, source: 'ranks' }))
  const line = mine ? (mine.rank === 1 ? t('ranks.city.lineTop', { city: name(mine.city) })
    : t('ranks.city.line', { city: name(mine.city), rank: mine.rank, count: mine.gap ?? 1, next: mine.next ? shortCityName(mine.next.name) : '' })) : null
  const podium = entries.slice(0, 3).map(e => ({
    key: String(e.city.id), rank: e.rank, label: name(e.city), value: e.photos, format: n => t('today.proofs', { count: n }),
    lead: <FlagSticker country={e.city.country} size={52} />, onClick: () => openCity(e.city),
  }))
  return (
    <>
      {line && <p className="r6-fun">{mine && <FlagSticker country={mine.city.country} size={22} />}<span>{line}</span></p>}
      {!entries.length && <Empty text={t('ranks.empty.cities')} />}
      {entries.length > 0 && <Podium items={podium} ghost={ghost} />}
      <div className="r6-list r6-list--you">
        {entries.map((e, i) => (
          <RankRow key={e.city.id} rowRef={el => { rows.current[e.city.id] = el }} rank={e.rank} title={name(e.city)} value={t('today.proofs', { count: e.photos })}
                   mine={e.city.id === myCityId} onClick={() => openCity(e.city)}
                   movement={<Movement rank={e.rank} prevRank={e.prevRank} show={period !== 'today'} hideNew={mostNew} />}
                   lead={<FlagSticker country={e.city.country} size={34} />}
                   sub={<>{t('mosaic.players', { count: e.players })} <Icon name="heart" size={13} className="r6-heart" />{e.likes}</>}
                   extra={<RaceBar ratio={e.photos / Math.max(1, leader)} color={e.city.id === myCityId ? 'var(--cta)' : barColor} delay={Math.min(i, 8) * 60} />} />
        ))}
      </div>
      {/* Under the city ranking: my rivals (moved from Passport), then how the cities answered (the Hilads Index). */}
      <div className="r6-index"><RivalsBlock /><IndexCarousel alwaysLink source="ranks" /></div>
      {/* #1: the line at the top already says so (the bar would repeat it, over the Index). */}
      {mine && mine.rank !== 1 && (
        <YouBar text={mine.rank === 1 ? t('ranks.city.lineTop', { city: name(mine.city) })
          : t('ranks.city.youBar', { city: name(mine.city), rank: mine.rank, count: mine.gap ?? 1, next: mine.next ? shortCityName(mine.next.name) : '' })}
                onClick={() => rows.current[mine.city.id]?.scrollIntoView({ block: 'center', behavior: 'smooth' })} />
      )}
    </>
  )
}

/**
 * A photo on World: its thumbnail (retried through the proxy, then the full photo) over its city's
 * flag on the surface, so a photo that never loads still says where it's from (critique 2026-11-29).
 */
function RankImg({ proof, className, style, flag }) {
  return (
    <span className={`r6-ph ${className}`} style={style}>
      {proof.city?.country && <FlagSticker country={proof.city.country} size={flag} />}
      <img src={thumbUrl(proof.thumbUrl || proof.photoUrl)} onError={thumbFallback(proof.photoUrl)} alt="" loading="lazy" />
    </span>
  )
}
