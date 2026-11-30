import { useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import HiIcon from './HiIcon'
import { useHiCounts } from '../../lib/hiCounts'

/**
 * The header's Hi button, on every tab, for members and guests (same as the app's): a number =
 * conversations waiting for me; a dot = new messages in the city or World chat; nothing when all is
 * read. A tiny wiggle when something new arrives (none with reduced motion, index.css).
 */
export default function HiButton({ onClick, variant = 'round' }) {
  const { t } = useTranslation('common')
  const { count, dot } = useHiCounts()
  const prev = useRef({ count, dot })
  const [wiggle, setWiggle] = useState(0)
  useEffect(() => {
    const was = prev.current
    prev.current = { count, dot }
    if (count > was.count || (dot && !was.dot && count === 0)) setWiggle(w => w + 1)
  }, [count, dot])
  const label = count > 0 ? t('hi.a11yCount', { count }) : dot ? t('hi.a11yNew') : t('hi.title')
  return (
    <button type="button" onClick={() => onClick()} aria-label={label} title={label}
            className={`${variant === 'desktop' ? 'header-icon-btn' : 'v3-round'} hi-btn`} data-testid="header-hi">
      <span key={wiggle} className={`hi-btn-icon${wiggle ? ' hi-btn-icon--wiggle' : ''}`}><HiIcon size={variant === 'desktop' ? 26 : 24} /></span>
      {count > 0 ? <span className="n6-bell-badge">{count > 9 ? '9+' : count}</span> : dot ? <span className="hi-btn-dot" /> : null}
    </button>
  )
}
