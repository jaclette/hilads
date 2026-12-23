import { useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react'
import { createPortal } from 'react-dom'
import { useTranslation } from 'react-i18next'
import { fetchReactors } from '../../api'
import { shortCityName } from '../../i18n/cityName'
import { track } from '../../lib/analytics'
import { useBackLayer } from '../../lib/backLayers'
import { CityFlag } from '../CityName'
import AvatarWithFlag from '../AvatarWithFlag'
import { SheetSkeleton, useDaily } from '../daily/dailyShared'

// Who reacted to a chat message (the app's ReactionsSheet, 2026-12-23), the same sheet as who liked a photo
// (LikesSheet): "N reactions", a summary line (❤️ 4 · 😂 2: a tap filters, again shows everyone), one row per person,
// newest first, with every emoji they used at the right. A row opens the profile (guests have none).
// openReactions({ kind, messageId, place, from }); one host, mounted next to LikesHost.

let current = null
const listeners = new Set()
let version = 0
const notify = () => { version++; listeners.forEach(l => l()) }
const subscribe = (l) => { listeners.add(l); return () => listeners.delete(l) }

export function openReactions(target) { current = target; notify() }
export function closeReactions() { current = null; notify() }

export function ReactionsHost() {
  useSyncExternalStore(subscribe, () => version)
  return current ? <Sheet key={`${current.messageId}:${version}`} target={current} onClose={closeReactions} /> : null
}

/** A long press (touch) or a right click (mouse) opens the list; returns the handlers and whether the click is spent. */
export function useLongPress(onLong) {
  const timer = useRef(null)
  const fired = useRef(false)
  if (!onLong) return { handlers: {}, spent: () => false }   // after the hooks: same calls every render
  const clear = () => { if (timer.current) { clearTimeout(timer.current); timer.current = null } }
  return {
    handlers: {
      onPointerDown: () => { fired.current = false; clear(); timer.current = setTimeout(() => { fired.current = true; onLong() }, 450) },
      onPointerUp: clear, onPointerLeave: clear, onPointerCancel: clear,
      onContextMenu: (e) => { e.preventDefault(); clear(); fired.current = true; onLong() },
    },
    spent: () => { const f = fired.current; fired.current = false; return f },
  }
}

function Sheet({ target, onClose }) {
  const { t } = useTranslation('chat')
  const { account, openProfile, needAccount, guestId } = useDaily()
  useBackLayer(true, onClose)
  useEffect(() => {
    const onKey = (e) => { if (e.key === 'Escape') onClose() }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])
  const [data, setData] = useState(null)   // null loading, 'error', or {total, summary, items}
  const [filter, setFilter] = useState(null)

  useEffect(() => {
    let live = true
    fetchReactors(target.kind, target.messageId, account ? null : guestId)
      .then(d => {
        if (!live) return
        setData(d)
        track('reactions_list_opened', { place: target.place, from: target.from, message_id: target.messageId, count: d.total, platform_surface: 'web' })
      })
      .catch(() => { if (live) setData('error') })
    return () => { live = false }
  }, [target, account, guestId])

  const rows = useMemo(() => (data && data !== 'error' ? data.items : []).filter(r => !filter || r.emojis.includes(filter)), [data, filter])

  const go = (r) => {
    onClose()
    track('reactions_list_profile_opened', { place: target.place, message_id: target.messageId, platform_surface: 'web' })
    if (!account) { needAccount('view_profile'); return }
    openProfile(r.id, r.username ?? r.displayName ?? '', 'reactions')
  }

  const title = data && data !== 'error' ? t('reactions.title', { count: data.total }) : t('reactions.loading')
  return createPortal(
    <div className="v3-sheet-wrap dc-likes-wrap" role="dialog" aria-modal="true" aria-label={title}>
      <button type="button" className="v3-sheet-scrim" onClick={onClose} aria-label={t('reactions.close')} />
      <div className="v3-sheet">
        <span className="v3-sheet-grabber" aria-hidden="true" />
        <p className="v3-sheet-title">{title}</p>
        {data && data !== 'error' && data.summary.length > 0 && (
          <div className="rx-summary" role="tablist">
            {data.summary.map(s => (
              <button key={s.emoji} type="button" role="tab" aria-selected={filter === s.emoji}
                      className={`rx-chip${filter === s.emoji ? ' is-on' : ''}`} onClick={() => setFilter(f => (f === s.emoji ? null : s.emoji))}>
                <span>{s.emoji}</span><b>{s.count}</b>
              </button>
            ))}
          </div>
        )}
        {data === null ? <SheetSkeleton rows />
          : data === 'error' ? <p className="dc-muted">{t('reactions.error')}</p>
          : rows.length === 0 ? <p className="dc-muted">{t('reactions.empty')}</p>
          : (
            <div className="dc-voters">
              {rows.map((r, i) => {
                const name = r.username || r.displayName || t('reactions.guest')
                const body = (
                  <>
                    <AvatarWithFlag userId={r.id ?? `guest${i}`} displayName={name} photoUrl={r.photoUrl} size={40} />
                    <span className="v3-scope-row-body">
                      <span className="v3-scope-row-title">{name}{r.isMe && <span className="dc-liker-you">{t('reactions.you')}</span>}</span>
                      {r.city && <span className="v3-scope-row-sub dc-liker-city"><CityFlag country={r.country} />{shortCityName(r.city)}</span>}
                    </span>
                    <span className="rx-emojis" aria-label={r.emojis.join(' ')}>{r.emojis.join(' ')}</span>
                  </>
                )
                return (
                  <div key={r.id ?? `g${i}`} className="v3-scope-row dc-liker">
                    {r.id
                      ? <button type="button" className="dc-liker-main" onClick={() => go(r)}>{body}</button>
                      : <div className="dc-liker-main">{body}</div>}
                  </div>
                )
              })}
            </div>
          )}
      </div>
    </div>,
    document.getElementById('root') ?? document.body,
  )
}
