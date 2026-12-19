import { useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import HiIcon from './HiIcon'
import { hasNewPeople, newPeopleIn, useHiCounts } from '../../lib/hiCounts'
import { track } from '../../lib/analytics'

/**
 * The header's Hi button, on every tab, for members and guests (same as the app's): a number =
 * conversations waiting for me; a dot = new messages in the city or World chat; nothing when all is
 * read. A tiny wiggle when something new arrives (none with reduced motion, index.css).
 */
export default function HiButton({ onClick, variant = 'round' }) {
  const { t } = useTranslation('common')
  const counts = useHiCounts()
  const { count } = counts
  // New people (2026-12-20): newcomers I haven't seen light the same dot, orange (the number wins).
  const people = hasNewPeople(counts)
  const dot = counts.dot || people
  const prev = useRef({ count, dot })
  const [wiggle, setWiggle] = useState(0)
  useEffect(() => {
    const was = prev.current
    prev.current = { count, dot }
    if (count > was.count || (dot && !was.dot && count === 0)) setWiggle(w => w + 1)
  }, [count, dot])
  const label = count > 0 ? t('hi.a11yCount', { count })
    : counts.dot && people ? `${t('hi.a11yNew')}, ${t('hi.a11yNewPeople')}`
    : people ? `${t('hi.title')}, ${t('hi.a11yNewPeople')}` : dot ? t('hi.a11yNew') : t('hi.title')
  // Only new people (nothing unread): Hi opens on People, my city's scope when it has some.
  const press = () => {
    if (!people) { onClick(); return }
    const onlyPeople = count === 0 && !counts.dot
    const scope = newPeopleIn(counts, 'city') > 0 ? 'city' : 'world'
    track('hi_new_people_opened', { view: onlyPeople ? 'people' : 'chats', scope, city: newPeopleIn(counts, 'city'), world: newPeopleIn(counts, 'world'), unread: count, platform_surface: 'web' })
    onClick(onlyPeople ? { view: 'people', scope } : {})
  }
  return (
    <button type="button" onClick={press} aria-label={label} title={label}
            className={`${variant === 'desktop' ? 'header-icon-btn' : 'v3-round'} hi-btn`} data-testid="header-hi">
      <span key={wiggle} className={`hi-btn-icon${wiggle ? ' hi-btn-icon--wiggle' : ''}`}><HiIcon size={variant === 'desktop' ? 26 : 24} /></span>
      {count > 0 ? <span className="n6-bell-badge">{count > 9 ? '9+' : count}</span> : dot ? <span className={`hi-btn-dot${counts.dot ? '' : ' hi-btn-dot--people'}`} /> : null}
    </button>
  )
}
