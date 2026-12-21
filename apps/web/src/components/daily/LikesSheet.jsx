import { useEffect, useState, useSyncExternalStore } from 'react'
import { createPortal } from 'react-dom'
import { fetchDailyLikers } from '../../api'
import { shortCityName } from '../../i18n/cityName'
import { track } from '../../lib/analytics'
import { useBackLayer } from '../../lib/backLayers'
import { CityFlag } from '../CityName'
import AvatarWithFlag from '../AvatarWithFlag'
import { WaveButton, setWaveStates } from '../MembersScreen'
import { SheetSkeleton, personName, useDaily, useDc } from './dailyShared'

// Who liked a photo (the app's DailyVotersSheet): one sheet for every like
// count, on my photos and on everyone else's. openLikes(proofId, surface, own)
// opens it; one host, mounted by App inside the Daily context, shows it above
// everything. The heart stays the like button; the number next to it opens this.

/** Where the list was opened from (likes_list_opened.surface). */
// 'viewer' | 'stories' | 'today' | 'hi_card' | 'tile' | 'ranks_row' | 'ranks_podium' | 'profile' | 'rivals' | 'notification'

let current = null   // { proofId, surface, own, onLeave? }
const listeners = new Set()
let version = 0
const notify = () => { version++; listeners.forEach(l => l()) }
const subscribe = (l) => { listeners.add(l); return () => listeners.delete(l) }

/** onLeave: the layer under the list (a photo viewer) closes before a profile opens. */
export function openLikes(proofId, surface, own = false, onLeave = null) { current = { proofId, surface, own, onLeave }; notify() }
export function closeLikes() { current = null; notify() }

/** True while the list is open (the stories pause). */
export function useLikesOpen() {
  useSyncExternalStore(subscribe, () => version)
  return current !== null
}

export function LikesHost() {
  useSyncExternalStore(subscribe, () => version)
  return current ? <Sheet key={`${current.proofId}:${version}`} target={current} onClose={closeLikes} /> : null
}

/**
 * The like count as its own tap target: opens who liked the photo. Nothing to
 * tap with zero likes. Put it next to the heart, never around it: a tap on the
 * number never changes my like. Its area is at least 44 px (.dc-likecount).
 */
export function LikeCount({ proofId, count, surface, own = false, onLeave = null, nested = false, className = '', children }) {
  const { t } = useDc()
  if (!(count > 0)) return <span className={className}>{children ?? count}</span>
  const open = (e) => { e.stopPropagation(); e.preventDefault(); openLikes(proofId, surface, own, onLeave) }
  const label = `${t('vote.likesTitle', { count })}, ${t('vote.likersA11y')}`
  // nested: inside a row that is itself a button (rankings), as the comment counts there.
  if (nested) {
    return (
      <span role="button" tabIndex={0} className={`dc-likecount ${className}`.trim()} aria-label={label} onClick={open}
            onPointerDown={(e) => e.stopPropagation()}
            onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') open(e) }}>
        {children ?? count}
      </span>
    )
  }
  return (
    <button type="button" className={`dc-likecount ${className}`.trim()} onClick={open} aria-label={label}>
      {children ?? count}
    </button>
  )
}

function Sheet({ target, onClose }) {
  const { t } = useDc()
  const { account, openProfile, needAccount, guestId } = useDaily()
  useBackLayer(true, onClose)   // browser back closes it
  useEffect(() => {
    const onKey = (e) => { if (e.key === 'Escape') onClose() }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [onClose])
  const [data, setData] = useState(null)   // null loading, 'error', or {total, items}

  useEffect(() => {
    let live = true
    fetchDailyLikers(target.proofId, account ? null : guestId)
      .then(d => {
        if (!live) return
        setWaveStates(Object.fromEntries(d.items.filter(v => v.wave).map(v => [v.id, v.wave])))
        setData(d)
        track('likes_list_opened', { surface: target.surface, own: !!target.own, count: d.total })
      })
      .catch(() => { if (live) setData('error') })
    return () => { live = false }
  }, [target, account, guestId])

  const go = (v) => {
    onClose(); target.onLeave?.()
    track('likes_list_profile_opened', { surface: target.surface })
    if (!account) { needAccount('view_profile'); return }
    openProfile(v.id, v.username ?? personName(v))
  }

  const title = data && data !== 'error' ? t('vote.likesTitle', { count: data.total }) : t('vote.votersTitle')
  // Above the full-screen viewers (z 1000), as the comments; at the page root, out of any stacking context.
  return createPortal(
    <div className="v3-sheet-wrap dc-likes-wrap" role="dialog" aria-modal="true" aria-label={title}>
      <button type="button" className="v3-sheet-scrim" onClick={onClose} aria-label={t('back')} />
      <div className="v3-sheet">
        <span className="v3-sheet-grabber" aria-hidden="true" />
        <p className="v3-sheet-title">{title}</p>
        {data === null ? <SheetSkeleton rows />
          : data === 'error' ? <p className="dc-muted">{t('vote.errors.generic')}</p>
          : data.items.length === 0 ? <p className="dc-muted">{t('vote.likersEmpty')}</p>
          : (
            <div className="dc-voters">
              {data.items.map(v => {
                const name = v.username || personName(v)
                const wave = account && !v.isMe && (v.wave === 'none' || v.wave === 'received')
                return (
                  <div key={v.id} className="v3-scope-row dc-liker">
                    <button type="button" className="dc-liker-main" onClick={() => go(v)}>
                      <AvatarWithFlag userId={v.id} displayName={name} photoUrl={v.photoUrl} size={40} />
                      <span className="v3-scope-row-body">
                        <span className="v3-scope-row-title">
                          {name}{v.isMe && <span className="dc-liker-you">{t('vote.likedYou')}</span>}
                        </span>
                        {v.city && <span className="v3-scope-row-sub dc-liker-city"><CityFlag country={v.country} />{shortCityName(v.city)}</span>}
                      </span>
                    </button>
                    {wave && (
                      <WaveButton user={{ id: v.id, displayName: name }} initial={v.wave} source="likes" account={account}
                                  onNeedAccount={() => { onClose(); needAccount('view_profile') }}
                                  onSent={() => track('likes_list_wave', { surface: target.surface })} />
                    )}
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
