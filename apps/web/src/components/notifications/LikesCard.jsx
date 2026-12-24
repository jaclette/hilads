import { useEffect, useSyncExternalStore, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { fetchLikesCard, markLikesCardSeen } from '../../api'
import AvatarWithFlag from '../AvatarWithFlag'
import Icon from '../Icon'
import { countryToFlag } from '../../lib/countryFlag'
import { countryName } from '../contest/ContestScreen'
import { openLikes } from '../daily/LikesSheet'
import { track } from '../../lib/analytics'

/**
 * "N people loved your photo" (owner, 2026-12-24, as the app's features/review/LikesCard): at the top of Today when
 * my photo got likes since the card last showed, with the likers' countries and faces (real players only, the server
 * chooses). A tap opens the likers. Once per batch of new likes. No store review on the web.
 */
let showing = false
const listeners = new Set()
const setShowing = (v) => { if (showing !== v) { showing = v; listeners.forEach(l => l()) } }
/** While it shows, While you were away leaves its likes to it. */
export function useLikesCardShowing() {
  return useSyncExternalStore(l => { listeners.add(l); return () => listeners.delete(l) }, () => showing)
}

export default function LikesCard({ account }) {
  const { t, i18n } = useTranslation('notifications')
  const [card, setCard] = useState(null)

  useEffect(() => {
    if (!account) return
    let alive = true
    fetchLikesCard().then(c => { if (alive && c) setCard(c) }).catch(() => {})
    return () => { alive = false; setShowing(false) }
  }, [account?.id]) // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    if (!card) return
    setShowing(true)
    track('likes_card_shown', { likes: card.count, countries: card.countries.join(','), n_countries: card.countries.length })
    markLikesCardSeen(card.batch).catch(() => {})
  }, [card])

  if (!account || !card) return null
  const names = card.countries.map(c => countryName(c, i18n.language))
  const from = names.length === 0 ? null : names.length === 1 ? t('likesCard.from1', { a: names[0] })
    : names.length === 2 ? t('likesCard.from2', { a: names[0], b: names[1] }) : t('likesCard.from3', { a: names[0], b: names[1], c: names[2] })
  const title = t('likesCard.title', { count: card.count })
  const faces = card.faces.slice(0, 4)
  const open = () => { track('likes_card_tapped', { likes: card.count }); openLikes(card.proofId, 'today', true) }

  return (
    <button type="button" className="likes-card" onClick={open} aria-label={[title, from].filter(Boolean).join('. ')}>
      <span className="likes-card-faces" style={{ width: 36 + (faces.length - 1) * 24 }} aria-hidden="true">
        {faces.map((f, i) => (
          <span key={f.id} className="likes-card-face" style={{ left: i * 24, zIndex: 4 - i }}>
            <AvatarWithFlag displayName={f.name ?? '?'} photoUrl={f.photo} size={36} />
          </span>
        ))}
      </span>
      <span className="likes-card-text">
        <span className="likes-card-title">{title}</span>
        {from && <span className="likes-card-from"><span aria-hidden="true">{card.countries.map(countryToFlag).join(' ')}</span> {from}</span>}
      </span>
      <Icon name="heart" size={22} className="likes-card-heart" />
    </button>
  )
}
