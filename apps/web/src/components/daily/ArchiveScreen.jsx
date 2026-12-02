import { useCallback, useEffect, useMemo, useState } from 'react'
import BackButton from '../BackButton'
import Icon from '../Icon'
import { fetchDailyArchive, fetchDailyCalendar, fetchDailyToday, fetchDailyTodayProofs } from '../../api'
import { themeIcon } from '../../lib/icons'
import { THEME_KEYS, themeName } from '../map/spotsShared'
import { themeColor } from '../joy/Joy'
import { shortCityName } from '../../i18n/cityName'
import { useDaily, useDc } from './dailyShared'
import { thumbUrl } from '../../lib/imageThumb'

/**
 * All challenges (2026-12-01, was "Past challenges"; web parity of the app's app/daily/archive.tsx): one screen, two
 * views, the choice remembered in this browser. Cards: the intro, my collection, theme chips in their colours, today's
 * challenge large, then the past ones by week, two per row, paged as I scroll. Month: my stamps (one /daily/calendar
 * request per month), a tapped day's card, tomorrow's theme. Theme colours = the pairs of joy/Joy.jsx (tint + tone),
 * always beside the theme's icon or name. Past challenges stay closed: a card opens the comparison.
 */
const VIEW_KEY = 'hilads_all_challenges_view'
const pad = (n) => String(n).padStart(2, '0')
const addDays = (date, n) => { const d = new Date(`${date}T12:00:00Z`); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10) }
const mondayOf = (date) => addDays(date, -((new Date(`${date}T12:00:00Z`).getUTCDay() + 6) % 7))
const lastDay = (y, m) => new Date(Date.UTC(y, m + 1, 0)).getUTCDate()
const themeVars = (key) => { const c = themeColor(key); return { '--tint': c.tint, '--tone': c.tone, '--night': c.dark } }

export default function ArchiveScreen({ onBack }) {
  const { t, i18n } = useDc()
  const { scope, cityId, here, openDaily, account } = useDaily()
  const [view, setView] = useState(() => { try { return localStorage.getItem(VIEW_KEY) === 'month' ? 'month' : 'cards' } catch { return 'cards' } })
  const [today, setToday] = useState(null)
  const want = scope === 'city' && cityId ? 'city' : 'world'

  useEffect(() => {
    let alive = true
    fetchDailyToday(cityId, i18n.language, here).then(d => { if (alive) setToday(d) }).catch(() => {})
    return () => { alive = false }
  }, [cityId, i18n.language]) // eslint-disable-line react-hooks/exhaustive-deps

  const choose = (v) => { setView(v); try { localStorage.setItem(VIEW_KEY, v) } catch { /* private mode */ } }

  return (
    <div className="full-page dc-page">
      <div className="page-header">
        <BackButton onClick={onBack} />
        <span className="page-title">{t('today.archiveTitle')}</span>
      </div>
      <div className="page-body dc-body ac-body">
        <div className="chat-scope ac-switch" role="tablist">
          {['cards', 'month'].map(k => (
            <button key={k} type="button" role="tab" aria-selected={view === k} className={`chat-scope-btn${view === k ? ' chat-scope-btn--on' : ''}`} onClick={() => choose(k)}>
              <span className="chat-scope-label">{t(`all.${k}`)}</span>
            </button>
          ))}
        </div>
        {view === 'cards'
          ? <Cards t={t} i18n={i18n} want={want} cityId={cityId} today={today} account={account} openDaily={openDaily} />
          : <Month t={t} i18n={i18n} want={want} cityId={cityId} today={today} account={account} openDaily={openDaily} />}
      </div>
    </div>
  )
}

function ThemeTag({ theme, special, small }) {
  return (
    <span className={`ac-tag${small ? ' ac-tag--small' : ''}`} style={themeVars(special ? 'special' : theme)}>
      <Icon name={themeIcon(theme, special)} size={small ? 13 : 15} />{themeName(theme, { special })}
    </span>
  )
}

function Cards({ t, i18n, want, cityId, today, account, openDaily }) {
  const [theme, setTheme] = useState(null)
  const [data, setData] = useState(null)     // { scope, items, hasMore, collection }
  const [collection, setCollection] = useState(null)
  const [more, setMore] = useState(false)
  const [best, setBest] = useState(null)
  const params = { scope: want, cityId: want === 'city' ? cityId : null, theme, limit: 14, locale: i18n.language }

  useEffect(() => {
    let alive = true
    setData(null)
    fetchDailyArchive(params).then(d => { if (!alive) return; setData(d); if (d.collection) setCollection(d.collection.played) })
      .catch(() => { if (alive) setData({ items: [], hasMore: false }) })
    return () => { alive = false }
  }, [theme, want, cityId, i18n.language]) // eslint-disable-line react-hooks/exhaustive-deps

  const todayDate = today?.challenge?.date ?? null
  useEffect(() => {
    if (!todayDate) return undefined
    let alive = true
    fetchDailyTodayProofs({ scope: 'world', limit: 1, locale: i18n.language }).then(r => { if (alive) setBest(r.proofs?.[0] ?? null) }).catch(() => {})
    return () => { alive = false }
  }, [todayDate, i18n.language])

  const loadMore = useCallback(() => {
    const last = data?.items[data.items.length - 1]
    if (!last || !data.hasMore || more) return
    setMore(true)
    fetchDailyArchive({ ...params, before: last.challenge.date })
      .then(d => setData(prev => ({ ...d, items: [...prev.items, ...d.items.filter(i => !prev.items.some(p => p.challenge.id === i.challenge.id))] })))
      .catch(() => {})
      .finally(() => setMore(false))
  }, [data, more]) // eslint-disable-line react-hooks/exhaustive-deps

  // Paged as I scroll: the next page when the end comes into view.
  const [sentinel, setSentinel] = useState(null)
  useEffect(() => {
    if (!sentinel) return undefined
    const io = new IntersectionObserver(es => { if (es.some(e => e.isIntersecting)) loadMore() }, { rootMargin: '600px' })
    io.observe(sentinel)
    return () => io.disconnect()
  }, [sentinel, loadMore])

  const weeks = useMemo(() => {
    const thisMonday = mondayOf(todayDate ?? new Date().toISOString().slice(0, 10))
    const out = []
    for (const item of data?.items ?? []) {
      const m = mondayOf(item.challenge.date)
      if (!out.length || out[out.length - 1].monday !== m) {
        const label = m === thisMonday ? t('all.thisWeek') : m === addDays(thisMonday, -7) ? t('all.lastWeek')
          : t('all.weekOf', { date: new Date(`${m}T12:00:00Z`).toLocaleDateString(i18n.language, { month: 'short', day: 'numeric', timeZone: 'UTC' }) })
        out.push({ monday: m, label, items: [] })
      }
      out[out.length - 1].items.push(item)
    }
    return out
  }, [data, todayDate, t, i18n.language])

  const played = !!today?.myProof
  const c = today?.challenge
  const showToday = !!c?.isActive && (theme === null || theme === c?.theme?.key)
  const city = best?.city?.name ? shortCityName(best.city.name) : null
  const caption = best?.caption?.trim() || null

  return (
    <>
      {/* No eyebrow or intro (2026-12-02 critique): the live card leads, with my collection inside it; without a live
          card (a theme filter, no challenge today) the collection stays on its own. */}
      {account && collection !== null && !showToday && (
        <button type="button" className="ac-collection" onClick={() => openDaily('challenge', { date: 'today', source: 'archive_collection' })}>
          <span className="ac-collection-num">{collection}</span>
          <span className="ac-collection-body"><b>{t('all.collection', { count: collection })}</b>{!played && <small>{t('all.collectionMore')}</small>}</span>
          <Icon name="arrow-forward" size={20} />
        </button>
      )}
      <div className="ac-chips" role="toolbar">
        <button type="button" className={`ac-chip ac-chip--all${theme === null ? ' is-on' : ''}`} aria-pressed={theme === null} onClick={() => setTheme(null)}>{t('today.archiveAll')}</button>
        {THEME_KEYS.map(k => (
          <button key={k} type="button" className={`ac-chip${theme === k ? ' is-on' : ''}`} aria-pressed={theme === k} style={themeVars(k)} onClick={() => setTheme(k)}>
            <Icon name={themeIcon(k)} size={15} />{themeName(k)}
          </button>
        ))}
      </div>

      {showToday && (
        <div className="ac-today" style={themeVars(c.special ? 'special' : c.theme?.key)}>
          <div className="ac-band">
            <Icon name={themeIcon(c.theme?.key, c.special)} size={16} /><b>{themeName(c.theme?.key, { special: c.special })}</b>
            <span className="ac-live">{t('all.liveToday')}</span>
          </div>
          <div className="ac-today-body">
            <p className="ac-today-text">{c.text}</p>
            {(best?.thumbUrl || best?.photoUrl) && <img className="ac-today-photo" src={thumbUrl(best.thumbUrl ?? best.photoUrl)} alt="" />}
            {city && <p className="dc-muted">{caption ? t('all.answered', { city, caption }) : t('all.answeredPhoto', { city })}</p>}
            {account && collection !== null && (
              <p className="ac-in-collection"><span>{collection}</span>{t('all.collection', { count: collection })}</p>
            )}
            <button type="button" className={played ? 'btn-secondary ac-cta' : 'btn-primary ac-cta'}
                    onClick={() => openDaily('challenge', { date: 'today', source: played ? 'archive_world' : 'archive_snap' })}>
              <Icon name={played ? 'earth-outline' : 'camera-outline'} size={18} />{played ? t('all.seeWorld') : t('all.snap')}
            </button>
          </div>
        </div>
      )}

      {data === null ? (
        <div className="archive-loading"><span className="wm-spinner" aria-hidden="true" /></div>
      ) : data.items.length === 0 ? (
        <p className="dc-muted archive-empty">{t('today.archiveEmpty')}</p>
      ) : weeks.map((w, i) => (
        <section key={w.monday} className="ac-week">
          <div className="ac-week-head"><h3>{w.label}</h3>{i === 0 && <small>{t('all.tapCompare')}</small>}</div>
          <div className="ac-grid">
            {w.items.map(item => <ArchiveCard key={item.challenge.id} item={item} t={t} i18n={i18n} want={want} signedIn={!!account}
                                              onOpen={() => openDaily('challenge', { date: item.challenge.date, source: 'archive' })} />)}
          </div>
        </section>
      ))}
      {data?.hasMore && <div ref={setSentinel} className="archive-loading">{more && <span className="wm-spinner" aria-hidden="true" />}</div>}
    </>
  )
}

function ArchiveCard({ item, t, i18n, want, signedIn, onOpen }) {
  const c = item.challenge
  const played = item.myStatus === 'approved'
  const missed = signedIn && !played
  const photo = item.bestProof?.thumbUrl ?? item.bestProof?.photoUrl ?? item.photos?.[0]?.thumbUrl ?? null
  const count = want === 'city' ? item.counts.city ?? item.counts.world : item.counts.world
  const date = new Date(`${c.date}T12:00:00Z`).toLocaleDateString(i18n.language, { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' })
  return (
    <button type="button" className={`ac-card${missed ? ' ac-card--missed' : ''}`} onClick={onOpen} style={themeVars(c.special ? 'special' : c.theme?.key)}>
      <span className="ac-card-media">
        {photo ? <img src={thumbUrl(photo)} alt="" loading="lazy" /> : <span className="ac-card-nophoto"><Icon name={themeIcon(c.theme?.key, c.special)} size={40} /></span>}
        <span className="ac-card-tag"><ThemeTag theme={c.theme?.key} special={c.special} small /></span>
      </span>
      <span className="ac-card-body">
        <small className="dc-muted">{date}</small>
        <b className="ac-card-text">{c.text}</b>
        <span className="ac-card-foot">
          {/* What's there, never what I missed (2026-12-02 critique); the dashed border says it isn't mine. */}
          <small className="dc-muted">{count > 0 ? [t('today.proofs', { count }), want === 'world' && (item.counts.countries ?? 0) > 1 ? t('today.countries', { count: item.counts.countries }) : null].filter(Boolean).join(' · ') : t('all.noPhotos')}</small>
          {played && <span className="ac-played"><Icon name="checkmark" size={13} />{t('all.played')}</span>}
        </span>
      </span>
    </button>
  )
}

function Month({ t, i18n, want, cityId, today, account, openDaily }) {
  const todayDate = today?.challenge?.date ?? new Date().toISOString().slice(0, 10)
  const [ym, setYm] = useState(() => ({ y: Number(todayDate.slice(0, 4)), m: Number(todayDate.slice(5, 7)) - 1 }))
  const [cal, setCal] = useState(null)
  const [selected, setSelected] = useState(null)
  const [item, setItem] = useState(null)
  const first = `${ym.y}-${pad(ym.m + 1)}-01`
  const last = `${ym.y}-${pad(ym.m + 1)}-${pad(lastDay(ym.y, ym.m))}`
  const isCurrent = todayDate.slice(0, 7) === first.slice(0, 7)

  useEffect(() => {
    let alive = true
    setCal(null)
    fetchDailyCalendar(first, last).then(c => { if (alive) setCal(c) }).catch(() => {})
    return () => { alive = false }
  }, [first, last])
  useEffect(() => {
    if (!selected) { setItem(null); return undefined }
    let alive = true
    fetchDailyArchive({ scope: want, cityId: want === 'city' ? cityId : null, before: addDays(selected, 1), limit: 1, locale: i18n.language })
      .then(a => { if (alive) setItem(a.items?.[0]?.challenge.date === selected ? a.items[0] : null) }).catch(() => {})
    return () => { alive = false }
  }, [selected, want, cityId, i18n.language])

  const byDate = new Map((cal?.days ?? []).map(d => [d.date, d]))
  const lead = (new Date(`${first}T12:00:00Z`).getUTCDay() + 6) % 7
  const cells = [...Array(lead).fill(null), ...Array.from({ length: lastDay(ym.y, ym.m) }, (_, i) => `${first.slice(0, 8)}${pad(i + 1)}`)]
  while (cells.length % 7) cells.push(null)
  const past = (d, date) => !!d?.published && date <= todayDate
  const days = cells.filter(date => date && past(byDate.get(date), date)).length
  const stamps = cells.filter(date => date && byDate.get(date)?.myStatus === 'approved').length
  const monthName = new Date(Date.UTC(ym.y, ym.m, 15)).toLocaleDateString(i18n.language, { month: 'long', year: 'numeric', timeZone: 'UTC' })
  const tomorrow = byDate.get(addDays(todayDate, 1))?.theme ?? today?.tomorrow?.theme ?? null
  const go = (delta) => { const m = ym.m + delta; setYm({ y: ym.y + Math.floor(m / 12), m: ((m % 12) + 12) % 12 }); setSelected(null) }

  return (
    <>
      <div className="ac-month-head">
        <div><h3 className="ac-month">{monthName}</h3>{account && cal && <small className="dc-muted">{t('all.stamps', { n: stamps, days })}</small>}</div>
        <button type="button" className="v3-round" aria-label={t('all.prevMonth')} onClick={() => go(-1)}><Icon name="chevron-back" size={20} /></button>
        <button type="button" className="v3-round" aria-label={t('all.nextMonth')} onClick={() => go(1)} disabled={isCurrent}><Icon name="chevron-forward" size={20} /></button>
      </div>
      <div className="ac-cal">
        <div className="ac-cal-row">
          {/* The weekdays, Monday first (2026-12-02 critique): each day's short name over its theme's icon. 2026-01-05 is a Monday. */}
          {THEME_KEYS.map((k, i) => {
            const day = new Date(2026, 0, 5 + i, 12)
            return (
              <span key={k} className="ac-cal-cell ac-cal-cell--head" aria-label={`${day.toLocaleDateString(i18n.language, { weekday: 'long' })}, ${themeName(k)}`}>
                <span className="ac-day-name" aria-hidden="true">{day.toLocaleDateString(i18n.language, { weekday: 'short' }).replace('.', '')}</span>
                <span className="ac-theme-head" style={themeVars(k)} aria-hidden="true"><Icon name={themeIcon(k)} size={15} /></span>
              </span>
            )
          })}
        </div>
        {!cal ? <div className="archive-loading"><span className="wm-spinner" aria-hidden="true" /></div> : Array.from({ length: cells.length / 7 }, (_, w) => (
          <div key={w} className="ac-cal-row">
            {cells.slice(w * 7, w * 7 + 7).map((date, i) => {
              const d = date ? byDate.get(date) : null
              if (!date || !past(d, date)) return <span key={i} className="ac-cal-cell" />
              const playedDay = d?.myStatus === 'approved'
              const isToday = date === todayDate
              const label = t(isToday ? 'all.dayToday' : playedDay ? 'all.dayPlayed' : 'all.dayNot', { date, theme: themeName(d?.theme?.key, { special: d?.special }) })
              return (
                <span key={i} className="ac-cal-cell">
                  <button type="button" aria-label={label} aria-pressed={selected === date} style={themeVars(d?.special ? 'special' : d?.theme?.key)}
                          className={`ac-stamp${playedDay ? ' is-played' : account ? ' is-missed' : ' is-guest'}${isToday ? ' is-today' : ''}${selected === date ? ' is-on' : ''}`}
                          onClick={() => (isToday ? openDaily('challenge', { date: 'today', source: 'archive_month' }) : setSelected(s => (s === date ? null : date)))}>
                    {Number(date.slice(8))}
                  </button>
                </span>
              )
            })}
          </div>
        ))}
        {account && (
          <div className="ac-legend">
            <span><i className="ac-legend-dot" />{t('all.legendPlayed')}</span>
            <span><i className="ac-legend-dot ac-legend-dot--dashed" />{t('all.legendNot')}</span>
            <span className="ac-legend-right">{t('all.legendTheme')}</span>
          </div>
        )}
      </div>
      {selected && item && (
        <div className="ac-daycard" style={themeVars(item.challenge.special ? 'special' : item.challenge.theme?.key)}>
          <div className="ac-band"><ThemeTag theme={item.challenge.theme?.key} special={item.challenge.special} small />
            <span className="ac-band-date">{new Date(`${item.challenge.date}T12:00:00Z`).toLocaleDateString(i18n.language, { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' })}</span></div>
          <div className="ac-today-body">
            <p className="ac-today-text">{item.challenge.text}</p>
            {item.photos?.length > 0 && <div className="ac-daycard-photos">{item.photos.slice(0, 2).map(p => <img key={p.proofId} src={thumbUrl(p.thumbUrl)} alt="" loading="lazy" />)}</div>}
            <div className="ac-card-foot">
              {item.myStatus === 'approved' && <span className="ac-played"><Icon name="checkmark" size={13} />{t('all.played')}</span>}
              <small className="dc-muted">{t('today.proofs', { count: item.counts.world })}</small>
              <button type="button" className="dc-link ac-compare" onClick={() => openDaily('challenge', { date: item.challenge.date, source: 'archive_month' })}>
                {t('all.compare')} <Icon name="arrow-forward" size={16} />
              </button>
            </div>
          </div>
        </div>
      )}
      {isCurrent && tomorrow && (
        <div className="ac-tomorrow" style={themeVars(tomorrow.key)}>
          <span className="ac-tomorrow-icon"><Icon name={themeIcon(tomorrow.key)} size={18} /></span>
          <span><b>{t('today.tomorrow', { theme: themeName(tomorrow.key) })}</b><small>{t('all.tomorrowSub')}</small></span>
        </div>
      )}
    </>
  )
}
