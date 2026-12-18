import { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { useTranslation } from 'react-i18next'
import Icon from './Icon'
import { thumbUrl } from '../lib/imageThumb'
import { useBackLayer } from '../lib/backLayers'

/**
 * A person's profile photo, full screen (as the app's app/avatar.tsx): the uploaded original on the
 * dark photo backdrop, nothing to save or share. Opened only from the main profile photo (the player
 * profile's head, my Passport card) and only when there is an uploaded photo: the profile already
 * came from GET /users/{id}, which hides a blocked user and returns null for a photo removed in Admin.
 *
 * Closes with the X, a click on the backdrop, Escape, browser back, and a swipe down on a phone.
 * Pinch-to-zoom is the browser's own. Focus goes to the X on open and back to the avatar on close.
 */
export default function AvatarLightbox({ url, name, onClose }) {
  const { t } = useTranslation('common')
  useBackLayer(!!url, onClose)
  const closeBtn = useRef(null)
  const opener = useRef(null)
  const start = useRef(null)
  const [drag, setDrag] = useState(0)

  useEffect(() => {
    if (!url) return
    opener.current = document.activeElement
    closeBtn.current?.focus()
    const onKey = (e) => { if (e.key === 'Escape') onClose?.() }
    window.addEventListener('keydown', onKey)
    return () => {
      window.removeEventListener('keydown', onKey)
      setDrag(0)
      const back = opener.current
      if (back && typeof back.focus === 'function') setTimeout(() => back.focus(), 0)
    }
  }, [url, onClose])

  if (!url) return null

  // Swipe down with one finger: the photo follows and fades; far enough closes. Two fingers are the browser's pinch.
  const onTouchStart = (e) => { start.current = e.touches.length === 1 ? e.touches[0].clientY : null }
  const onTouchMove = (e) => {
    if (start.current === null || e.touches.length !== 1) { start.current = null; setDrag(0); return }
    setDrag(Math.max(0, e.touches[0].clientY - start.current))
  }
  const onTouchEnd = () => {
    if (start.current !== null && drag > 110) onClose?.()
    else setDrag(0)
    start.current = null
  }

  // On document.body: a transformed ancestor (a card) would trap a fixed overlay.
  return createPortal(
    <div className="avatar-lightbox" role="dialog" aria-modal="true" aria-label={t('photoViewer.label', { name })}
         onClick={onClose} onTouchStart={onTouchStart} onTouchMove={onTouchMove} onTouchEnd={onTouchEnd}>
      <button ref={closeBtn} type="button" className="avatar-lightbox-close" onClick={onClose} aria-label={t('a11y.close')}>
        <Icon name="close" size={22} />
      </button>
      <img className="avatar-lightbox-img" src={url} alt={t('photoViewer.label', { name })}
           style={{ backgroundImage: `url("${thumbUrl(url)}")`, transform: drag ? `translateY(${drag}px)` : undefined, opacity: drag ? Math.max(0.15, 1 - drag / 320) : undefined }}
           onClick={(e) => e.stopPropagation()} />
    </div>,
    document.body,
  )
}
