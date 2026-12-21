import { useCallback, useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { useTranslation } from 'react-i18next'
import Icon from './Icon'
import { openTranslate } from '../lib/translate'
import { track } from '../lib/analytics'

const HOLD_MS = 450

/**
 * Long-press (or right-click) on a photo's text, its answer pill or its caption (2026-12-21, as the app's
 * features/chat/TextMenu.tsx): a sheet with Translate and Copy, Translate offered whatever language the text
 * looks like. The press is kept from the viewer underneath (no pause, next photo or close). onOpenChange lets a
 * viewer wait while the sheet is open.
 */
export function useTextMenu(place, onOpenChange) {
  const [text, setText] = useState(null)
  const was = useRef(false)
  useEffect(() => {
    const open = text !== null
    if (open !== was.current) { was.current = open; onOpenChange?.(open) }
  }, [text]) // eslint-disable-line react-hooks/exhaustive-deps

  const open = useCallback((value, what = 'caption') => {
    const v = value?.trim()
    if (!v) return
    navigator.vibrate?.(10)
    track('text_menu_opened', { place, what, platform_surface: 'web' })
    setText(v)
  }, [place])

  // The press handlers for one piece of text: a hold of HOLD_MS, or the context menu (right-click; Android's
  // long-press). Every pointer event stops here so the viewer's own tap / hold never sees it.
  const timer = useRef(null)
  const start = useRef(null)
  // tile: a card that opens on a tap: the tap still opens it; only a hold that opened the menu eats the click.
  const fired = useRef(false)
  const holdProps = (value, what, { tile = false } = {}) => {
    const cancel = () => { clearTimeout(timer.current); timer.current = null }
    if (tile) {
      return {
        onPointerDown: (e) => { fired.current = false; start.current = { x: e.clientX, y: e.clientY }; cancel(); timer.current = setTimeout(() => { timer.current = null; fired.current = true; open(value, what) }, HOLD_MS) },
        onPointerMove: (e) => { if (start.current && Math.hypot(e.clientX - start.current.x, e.clientY - start.current.y) > 10) cancel() },
        onPointerUp: cancel, onPointerLeave: cancel, onPointerCancel: cancel,
        onClickCapture: (e) => { if (fired.current) { fired.current = false; e.preventDefault(); e.stopPropagation() } },
        onContextMenu: (e) => { e.preventDefault(); cancel(); fired.current = false; open(value, what) },
        style: { WebkitTouchCallout: 'none' },
      }
    }
    const stop = (e) => e.stopPropagation()
    return {
      onPointerDown: (e) => { stop(e); start.current = { x: e.clientX, y: e.clientY }; cancel(); timer.current = setTimeout(() => { timer.current = null; open(value, what) }, HOLD_MS) },
      onPointerMove: (e) => { if (start.current && Math.hypot(e.clientX - start.current.x, e.clientY - start.current.y) > 10) cancel() },
      onPointerUp: (e) => { stop(e); cancel() },
      onPointerLeave: cancel,
      onPointerCancel: cancel,
      onClick: stop,
      onDoubleClick: stop,
      onContextMenu: (e) => { e.preventDefault(); stop(e); cancel(); open(value, what) },
      'data-hold-text': '',
    }
  }

  const sheet = text === null ? null : <Sheet text={text} onClose={() => setText(null)} />
  return { open, holdProps, sheet }
}

function Sheet({ text, onClose }) {
  const { t } = useTranslation('chat')
  useEffect(() => {
    // Keys stay with the sheet (the viewer behind it never moves): Esc closes it.
    const onKey = (e) => { e.stopImmediatePropagation(); if (e.key === 'Escape') onClose() }
    window.addEventListener('keydown', onKey, true)
    return () => window.removeEventListener('keydown', onKey, true)
  }, [onClose])
  const run = (fn) => (e) => { e.stopPropagation(); fn(); onClose() }
  return createPortal(
    <div className="v3-sheet-wrap text-menu" role="dialog" aria-modal="true" onPointerDown={e => e.stopPropagation()} onClick={e => e.stopPropagation()}>
      <button type="button" className="v3-sheet-scrim" onClick={run(() => {})} aria-label={t('close', { ns: 'common' })} />
      <div className="v3-sheet">
        <span className="v3-sheet-grabber" aria-hidden="true" />
        <p className="text-menu-quote">{text}</p>
        <button type="button" className="set-option" onClick={run(() => openTranslate(text))}>
          <Icon name="language-outline" size={20} /><span>{t('actionTranslate')}</span>
        </button>
        <button type="button" className="set-option" onClick={run(() => { navigator.clipboard?.writeText(text).catch(() => {}) })}>
          <Icon name="copy-outline" size={20} /><span>{t('actionCopy')}</span>
        </button>
      </div>
    </div>,
    document.body,
  )
}
