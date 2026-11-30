import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { setChatMute } from '../../api'
import { track } from '../../lib/analytics'
import { refreshHi, useHiCounts } from '../../lib/hiCounts'
import Icon from '../Icon'

const kindOf = (t) => (t === 'world' ? 'world' : t.startsWith('event:') ? 'plan' : t.startsWith('dm:') ? 'dm' : 'city')

/** Mute one chat (the app's useChatMute): it never lights the Hi icon and sends no push. */
export function useChatMute(target, guestId) {
  const counts = useHiCounts()
  const [local, setLocal] = useState(null)
  const muted = local && local.target === target ? local.muted : !!target && (counts.muted ?? []).includes(target)
  const toggle = () => {
    if (!target) return
    const next = !muted
    setLocal({ target, muted: next })
    track('chat_muted', { kind: kindOf(target), muted: next, platform: 'web' })
    setChatMute(target, next, guestId).then(() => refreshHi()).catch(() => setLocal({ target, muted: !next }))
  }
  return { muted, toggle }
}

/** The chat header's mute switch (a bell, crossed out while muted). */
export default function MuteButton({ target, guestId, variant = 'round' }) {
  const { t } = useTranslation('common')
  const { muted, toggle } = useChatMute(target, guestId)
  if (!target) return null
  const label = muted ? t('hiHub.unmute') : t('hiHub.mute')
  return (
    <button type="button" className={variant === 'desktop' ? 'header-icon-btn' : 'v3-round'} onClick={toggle} aria-label={label} title={label} aria-pressed={muted}>
      <Icon name={muted ? 'notifications-off-outline' : 'notifications-outline'} size={variant === 'desktop' ? 22 : 20} />
    </button>
  )
}
