import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { WaveButton, setWaveStates } from './MembersScreen'
import { fetchWaveStates } from '../api'
import { useTranslation } from 'react-i18next'
import i18n from '../i18n'
import {
  deleteNotifications, fetchInbox, markNotificationCategoriesRead, markNotificationsRead, markNotificationsSeen, markNotificationsUnread,
} from '../api'
import { registerPush } from '../push'
import BackButton from './BackButton'
import Icon from './Icon'
import AvatarWithFlag from './AvatarWithFlag'
import { thumbUrl } from '../lib/imageThumb'
import { CATEGORIES, patchNotifCounts, refreshNotifCounts, useNotifCounts } from '../lib/notifCounts'
import { calendarDaysAgo, parseTime, rowText, sectionOf } from './notifications/inboxText'
import { CATEGORY_ICON, categoryColor } from './notifications/categories'

/**
 * "now", "5m", "3h" today; from yesterday on, by calendar day in the reader's time zone, so
 * "1d" is always yesterday, as the sections are (never 24 h blocks).
 */
function timeAgo(raw) {
  const ms = parseTime(raw)
  if (isNaN(ms)) return ''
  const days = calendarDaysAgo(ms)
  if (days >= 1) return i18n.t('time.dAgo', { ns: 'common', count: days })
  const diff = Math.max(0, Math.floor((Date.now() - ms) / 1000))
  if (diff < 60)  return i18n.t('time.justNow', { ns: 'common' })
  if (diff < 3600) return i18n.t('time.mAgo', { ns: 'common', count: Math.floor(diff / 60) })
  return i18n.t('time.hAgo', { ns: 'common', count: Math.floor(diff / 3600) })
}

const SECTIONS = ['new', 'today', 'yesterday', 'week', 'earlier']
const EMPTY_ICON = { all: 'notifications-outline', ...CATEGORY_ICON }
// Game rows: a drawn icon instead of an avatar (icons, not emoji; the same set as the app's InboxRow).
const GAME_ICON = { daily_result: 'trophy-outline', daily_local_pass: 'ticket-outline', daily_rank: 'podium-outline', daily_twist_completed: 'repeat-outline',
  daily_twist_picked: 'repeat-outline', daily_season_result: 'flag-outline', daily_season_ending: 'hourglass-outline', daily_perfect_week: 'flame-outline',
  daily_friend_joined: 'people-outline', daily_friend_signed_up: 'person-add-outline', daily_crew_bonus: 'gift-outline' }
const PUSH_DISMISSED = 'hilads_push_off_banner_dismissed'
const tint = (hex, a) => { const n = parseInt(hex.slice(1), 16); return `rgba(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255}, ${a})` }

/**
 * Notifications (V6, as in the app): filter chips per category with unread
 * counts, sections (New, Today, Yesterday, This week, Earlier), grouped rows
 * ("Lan and 3 others liked your photo") that open their target, read / unread
 * and delete (buttons on the row, or a swipe on touch screens), endless scroll,
 * a skeleton, a playful empty state per filter, "Mark all read" with a sweep,
 * ⚙️ to the preferences (their own page) and a banner when push is off.
 * `onNavigate(item)` opens an item's target; the list refreshes when new ones arrive.
 */
export default function NotificationsScreen({ onBack, onNavigate, onOpenSettings, incoming, only: onlyIds = null }) {
  // only: the item ids from the "While you were away" card's "+3", until "All".
  const [only, setOnly] = useState(() => (onlyIds?.length ? new Set(onlyIds) : null))
  const { t } = useTranslation('notifications')
  const { t: tc } = useTranslation('common')
  const counts = useNotifCounts()
  const [filter, setFilter] = useState('all')
  const [items, setItems] = useState(null)
  const [cursor, setCursor] = useState(null)
  const [loadingMore, setLoadingMore] = useState(false)
  const [sweep, setSweep] = useState(0)
  // The first page failed: an error with Retry, never the "all quiet" empty state (as in the app).
  const [failed, setFailed] = useState(false)
  const current = useRef(filter)
  current.current = filter
  const fresh = useRef(new Set())
  const sentinel = useRef(null)

  const load = useCallback(async (mode) => {
    if (mode === 'more' && (!cursor || loadingMore)) return
    if (mode === 'more') setLoadingMore(true)
    const asked = filter
    try {
      const page = await fetchInbox({ categories: filter === 'all' ? [] : [filter], cursor: mode === 'more' ? cursor : null })
      if (current.current !== asked) return
      // Wave rows: the real state with each waver, so "Wave back" is right.
      const wavers = [...new Set((page.items || []).filter(i => i.type === 'wave' || i.type === 'wave_back' || i.type === 'welcome').map(i => i.actors?.[0]?.id).filter(Boolean))]
      if (wavers.length) fetchWaveStates(wavers).then(setWaveStates).catch(() => {})
      setItems(prev => {
        if (mode === 'refresh' && prev) page.items.forEach(i => { if (!prev.some(p => p.id === i.id)) fresh.current.add(i.id) })
        return mode === 'more' && prev ? [...prev, ...page.items.filter(i => !prev.some(p => p.id === i.id))] : page.items
      })
      setCursor(page.nextCursor)
      setFailed(false)
    } catch {
      if (current.current === asked) {
        setItems(prev => prev ?? [])
        if (mode === 'first') setFailed(true)
      }
    } finally {
      setLoadingMore(false)
    }
  }, [filter, cursor, loadingMore])

  // Another filter: a pending delete is committed first (its undo belongs to the list it left).
  useEffect(() => { if (pendingRef.current) commit(); setItems(null); setCursor(null); setFailed(false); load('first') }, [filter]) // eslint-disable-line react-hooks/exhaustive-deps

  // Once the first page is drawn (its "New" section), everything is seen.
  const markedSeen = useRef(false)
  useEffect(() => {
    if (items === null || markedSeen.current) return
    markedSeen.current = true
    markNotificationsSeen({ categories: CATEGORIES })
    patchNotifCounts(c => ({ ...c, unseen: { social: 0, game: 0, plans: 0, city: 0, hilads: 0 } }))
  }, [items])

  // New ones (a live notification, or the counts going up): they slide in at the top.
  const lastTotal = useRef(counts.total)
  useEffect(() => {
    if (counts.total > lastTotal.current && items) load('refresh')
    lastTotal.current = counts.total
  }, [counts.total]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (incoming?.id && items) load('refresh') }, [incoming]) // eslint-disable-line react-hooks/exhaustive-deps

  // Endless scroll.
  useEffect(() => {
    const el = sentinel.current
    if (!el || !cursor) return undefined
    const io = new IntersectionObserver(es => { if (es.some(e => e.isIntersecting)) load('more') }, { rootMargin: '300px' })
    io.observe(el)
    return () => io.disconnect()
  }, [cursor, load])

  const readLocally = (ids, read) => setItems(prev => prev?.map(i => (i.ids.some(id => ids.includes(id)) ? { ...i, read } : i)) ?? prev)
  const open = (item) => {
    if (!item.read) { readLocally(item.ids, true); markNotificationsRead(item.ids).then(refreshNotifCounts) }
    onNavigate(item)
  }
  const toggleRead = (item) => {
    readLocally(item.ids, !item.read)
    ;(item.read ? markNotificationsUnread(item.ids) : markNotificationsRead(item.ids)).then(refreshNotifCounts)
  }
  // Delete: the row leaves at once, "Notification deleted · Undo" for 5 s, then it's deleted on the server
  // (as in the app). A second delete commits the first.
  const [pending, setPending] = useState(null)
  const pendingRef = useRef(null)
  pendingRef.current = pending
  const pendingTimer = useRef(null)
  const commit = useCallback(() => {
    const p = pendingRef.current
    clearTimeout(pendingTimer.current)
    pendingTimer.current = null
    if (p) deleteNotifications(p.item.ids).then(refreshNotifCounts)
    pendingRef.current = null
    setPending(null)
  }, [])
  useEffect(() => () => { const p = pendingRef.current; if (p) deleteNotifications(p.item.ids).then(refreshNotifCounts); clearTimeout(pendingTimer.current) }, [])
  const remove = (item) => {
    if (pendingRef.current) commit()
    const index = items?.findIndex(i => i.id === item.id) ?? -1
    setItems(prev => prev?.filter(i => i.id !== item.id) ?? prev)
    setPending({ item, index })
    pendingTimer.current = setTimeout(commit, 5000)
  }
  const undo = () => {
    const p = pendingRef.current
    if (!p) return
    clearTimeout(pendingTimer.current)
    pendingTimer.current = null
    setItems(prev => {
      if (!prev) return prev
      const next = [...prev]
      next.splice(Math.max(0, Math.min(p.index, next.length)), 0, p.item)
      return next
    })
    pendingRef.current = null
    setPending(null)
  }
  const markAll = () => {
    setSweep(s => s + 1)
    setItems(prev => prev?.map(i => ({ ...i, read: true })) ?? prev)
    patchNotifCounts(c => ({ ...c, total: filter === 'all' ? 0 : Math.max(0, c.total - (c.unread[filter] ?? 0)),
      unread: filter === 'all' ? { social: 0, game: 0, plans: 0, city: 0, hilads: 0 } : { ...c.unread, [filter]: 0 } }))
    ;(filter === 'all' ? markNotificationsRead(true) : markNotificationCategoriesRead([filter])).then(refreshNotifCounts)
  }

  const sections = useMemo(() => {
    const by = new Map()
    for (const i of items ?? []) {
      if (only && !only.has(i.id)) continue
      const k = sectionOf(i); by.set(k, [...(by.get(k) ?? []), i])
    }
    return SECTIONS.filter(k => by.has(k)).map(k => ({ key: k, items: by.get(k) }))
  }, [items, only])
  // The counts come from their own call: the list itself also says whether something is unread.
  const anyUnread = (filter === 'all' ? counts.total > 0 : (counts.unread[filter] ?? 0) > 0) || !!items?.some(i => !i.read)

  return (
    <div className="full-page notif-page n6-page">
      <div className="page-header">
        <BackButton onClick={onBack} />
        <span className="page-title">{t('title')}</span>
        {anyUnread && <button type="button" className="notif-mark-all" onClick={markAll}>{t('markAllRead')}</button>}
        <button type="button" className="n6-gear" onClick={onOpenSettings} aria-label={t('inbox.settings')} title={t('inbox.settings')}>
          <Icon name="settings-outline" size={20} />
        </button>
      </div>

      <div className="n6-chips" role="tablist">
        {['all', ...CATEGORIES].map(f => {
          const on = filter === f
          const n = f === 'all' ? counts.total : counts.unread[f] ?? 0
          return (
            <button key={f} type="button" role="tab" aria-selected={on} className={`n6-chip${on ? ' n6-chip--on' : ''}`} onClick={() => { setOnly(null); setFilter(f) }}>
              {f !== 'all' && <Icon name={CATEGORY_ICON[f]} size={16} />}
              {f === 'all' ? t('inbox.all') : t(`inbox.cat.${f}`)}
              {n > 0 && <span className="n6-chip-count">{n > 99 ? '99+' : n}</span>}
            </button>
          )
        })}
      </div>

      <PushOffBanner />
      {only && (
        <div className="n6-only">
          <span>{t('away.title')}</span>
          <button type="button" onClick={() => setOnly(null)}>{t('inbox.all')}</button>
        </div>
      )}

      <div className="page-body notif-body n6-body">
        {sweep > 0 && <span key={sweep} className="n6-sweep" aria-hidden="true" />}
        {items === null ? (
          <div className="notif-loading">
            {[...Array(6)].map((_, i) => (
              <div key={i} className="notif-skeleton">
                <div className="skel skel-icon" />
                <div className="notif-skeleton-text">
                  <div className="skel skel-line" style={{ width: `${55 + (i * 13) % 35}%` }} />
                  <div className="skel skel-line skel-line--sm" style={{ width: `${40 + (i * 11) % 30}%` }} />
                </div>
              </div>
            ))}
          </div>
        ) : items.length === 0 && failed ? (
          <div className="n6-empty">
            <span className="n6-empty-bubble"><Icon name="cloud-offline-outline" size={40} /></span>
            <p className="n6-empty-text">{t('inbox.loadError')}</p>
            <button type="button" className="n6-retry" onClick={() => { setItems(null); load('first') }}>{tc('retry')}</button>
          </div>
        ) : items.length === 0 ? (
          <div className="n6-empty">
            <span className="n6-empty-bubble"><Icon name={EMPTY_ICON[filter]} size={40} /></span>
            <p className="n6-empty-text">{t(`inbox.empty.${filter}`)}</p>
          </div>
        ) : (
          sections.map(s => (
            <section key={s.key}>
              <h3 className="n6-section">{t(`inbox.sec.${s.key}`)}</h3>
              {s.items.map(item => (
                <Row key={item.id} item={item} fresh={fresh.current.has(item.id)} onOpen={open} onToggleRead={toggleRead} onDelete={remove} />
              ))}
            </section>
          ))
        )}
        {cursor && <div ref={sentinel} className="n6-sentinel">{loadingMore ? t('loading') : ''}</div>}
      </div>
      {pending && (
        <div className="n6-undo" role="status" aria-live="polite">
          <span>{t('inbox.deleted')}</span>
          <button type="button" onClick={undo}>{t('inbox.undo')}</button>
        </div>
      )}
    </div>
  )
}

function Row({ item, fresh, onOpen, onToggleRead, onDelete }) {
  const { t } = useTranslation('notifications')
  const [menu, setMenu] = useState(false)
  const menuRef = useRef(null)
  const text = rowText(item, t)
  const c = categoryColor(item.category)
  const icon = GAME_ICON[item.type]
  const thumb = item.object?.kind === 'photo' ? item.object.thumbUrl : null
  // A Hilads notification (an announcement, a reminder) or one without a person: the Hilads logo.
  const system = item.category === 'hilads' || !item.actors?.[0]?.name
  const readLabel = item.read ? t('inbox.unread') : t('inbox.read')
  useEffect(() => {
    if (!menu) return undefined
    const close = (e) => { if (!menuRef.current?.contains(e.target)) setMenu(false) }
    const esc = (e) => { if (e.key === 'Escape') setMenu(false) }
    document.addEventListener('pointerdown', close)
    document.addEventListener('keydown', esc)
    return () => { document.removeEventListener('pointerdown', close); document.removeEventListener('keydown', esc) }
  }, [menu])
  // The web has no swipe actions (the app's are native only): a plain, opaque row; ✓ and 🗑 on hover
  // (desktop), a "…" menu on touch screens.
  return (
    <div className={`n6-row-wrap${fresh ? ' n6-row-wrap--fresh' : ''}`}>
      <div className={`n6-row${item.read ? '' : ' n6-row--unread'}`}>
        <button type="button" className="n6-row-main" onClick={() => onOpen(item)}
                aria-label={[text.parts.map(p => p.text).join(''), text.quote, timeAgo(item.created_at)].filter(Boolean).join('. ')}>
          <span className="n6-lead">
            {icon ? <span className="n6-game" style={{ background: tint(c.fill, 0.22), '--g-light': c.light, '--g-dark': c.dark }}><Icon name={icon} size={24} /></span>
              : system ? <span className="n6-logo"><img src="/logo/icon.svg" alt="" /></span>
              : item.actors.length > 1 ? (
                <span className="n6-stack">
                  <span className="n6-stack-back"><AvatarWithFlag userId={item.actors[1].id} displayName={item.actors[1].name} photoUrl={item.actors[1].photoUrl} size={32} /></span>
                  <span className="n6-stack-front"><AvatarWithFlag userId={item.actors[0].id} displayName={item.actors[0].name} photoUrl={item.actors[0].photoUrl} size={32} /></span>
                </span>
              ) : <AvatarWithFlag userId={item.actors[0].id} displayName={item.actors[0].name} photoUrl={item.actors[0].photoUrl} size={46} />}
            {!icon && !system && <span className="n6-cat" style={{ background: c.fill, color: c.onFill }}><Icon name={CATEGORY_ICON[item.category]} size={12} /></span>}
          </span>
          <span className="n6-text">
            <span className="n6-sentence">{text.parts.map((p, i) => (p.bold ? <strong key={i}>{p.text}</strong> : <span key={i}>{p.text}</span>))}</span>
            {text.quote && <span className="n6-quote">“{text.quote}”</span>}
            <span className="n6-time">{timeAgo(item.created_at)}</span>
          </span>
          {thumb && <img loading="lazy" className="notif-thumb" src={thumbUrl(thumb)} alt="" />}
          {!item.read && <span className="n6-dot" />}
        </button>
        {/* Wave 👋: "Wave back" in the row; a mutual wave opens the waver's profile (Message is there). */}
        {(item.type === 'wave' || item.type === 'wave_back' || item.type === 'welcome') && item.actors?.[0]?.id && (
          <span className="n6-wave">
            <WaveButton user={{ id: item.actors[0].id, displayName: item.actors[0].name }} initial={item.type === 'wave_back' ? 'mutual' : 'received'}
                        source="notification" account onOpenChat={() => onOpen(item)} />
          </span>
        )}
        {/* Desktop: on hover. */}
        <span className="n6-actions">
          <button type="button" onClick={() => onToggleRead(item)} aria-label={readLabel} title={readLabel}>
            <Icon name={item.read ? 'ellipse' : 'checkmark'} size={16} />
          </button>
          <button type="button" onClick={() => onDelete(item)} aria-label={t('inbox.delete')} title={t('inbox.delete')}><Icon name="trash-outline" size={16} /></button>
        </span>
        {/* Touch screens: a "…" menu. */}
        <span className="n6-more" ref={menuRef}>
          <button type="button" className="n6-more-btn" onClick={() => setMenu(m => !m)} aria-haspopup="menu" aria-expanded={menu} aria-label={t('inbox.more')}>
            <Icon name="ellipsis-horizontal" size={18} />
          </button>
          {menu && (
            <span className="n6-menu" role="menu">
              <button type="button" role="menuitem" onClick={() => { setMenu(false); onToggleRead(item) }}>
                <Icon name={item.read ? 'ellipse' : 'checkmark'} size={16} />{readLabel}
              </button>
              <button type="button" role="menuitem" className="n6-menu-danger" onClick={() => { setMenu(false); onDelete(item) }}>
                <Icon name="trash-outline" size={16} />{t('inbox.delete')}
              </button>
            </span>
          )}
        </span>
      </div>
    </div>
  )
}

/** "Push is off, you might miss your results 🏆 · Turn on" (V6), until on or dismissed. */
export function PushOffBanner() {
  const { t } = useTranslation('notifications')
  const supported = typeof window !== 'undefined' && 'Notification' in window && 'serviceWorker' in navigator
  const [perm, setPerm] = useState(supported ? Notification.permission : 'unsupported')
  const [dismissed, setDismissed] = useState(() => { try { return localStorage.getItem(PUSH_DISMISSED) === '1' } catch { return false } })
  if (!supported || perm === 'granted' || dismissed) return null
  return (
    <div className="n6-push">
      <span className="n6-push-text">{t('inbox.pushOff.text')}</span>
      <span className="n6-push-actions">
        <button type="button" className="n6-push-later" onClick={() => { setDismissed(true); try { localStorage.setItem(PUSH_DISMISSED, '1') } catch { /* private mode */ } }}>
          {t('inbox.pushOff.dismiss')}
        </button>
        {perm !== 'denied' && (
          <button type="button" className="n6-push-on" onClick={() => registerPush().finally(() => setPerm(Notification.permission))}>{t('inbox.pushOff.on')}</button>
        )}
      </span>
    </div>
  )
}
