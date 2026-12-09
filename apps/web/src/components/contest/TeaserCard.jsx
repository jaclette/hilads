import { useLayoutEffect, useRef, useState } from 'react'
import { stampDate } from '../../../api/_stamp-date.mjs'
import Icon from '../Icon'

/**
 * The guessing teaser's card (2026-12-10, owner: direction A, the app's TeaserCard): ONE design in two sizes, on Today
 * and on the Trip page, in the app's postcard language. Large: three tilted postcards (the three options, a "?" sticker
 * on each, flipping to the option's flag on tap) on a peach paper card, a dotted plane path to the start stamp, the
 * headline with its key word under a yellow marker ("*word*" in Admin's texts), the countdown in a chip, a raised
 * action. Small: three tiny postcards, the line, the chip, the action. Fixed colors, the same in light and dark. The
 * cards wobble in (CSS), nothing moves with reduce motion. Photos: public/teaser/{vn,jp,mx}.jpg (CREDITS.txt).
 */
export const TEASER_PHOTOS = ['/teaser/vn.jpg', '/teaser/jp.jpg', '/teaser/mx.jpg']

/** The headline without its "*word*" marks (labels, plain text). */
export const plainText = (s) => String(s ?? '').replace(/\*/g, '')

/** The three postcards, a b c; flags given: a "?" flips to its flag on tap. */
export function TeaserPostcards({ flags = null, mini = false }) {
  const [open, setOpen] = useState([false, false, false])
  const flip = (i) => (e) => { e.stopPropagation(); setOpen(o => o.map((v, j) => (j === i ? !v : v))) }
  return (
    <span className={`tzpc${mini ? ' tzpc--mini' : ''}`} aria-hidden={mini || !flags ? 'true' : undefined}>
      {[0, 2, 1].map(i => (
        <span key={i} className={`tzpc-card c${i}`}>
          <img src={TEASER_PHOTOS[i]} alt="" decoding="async" />
          {!mini && (flags
            ? <button type="button" className={`tzpc-q${open[i] ? ' is-open' : ''}`} onClick={flip(i)} onKeyDown={e => e.stopPropagation()}
                      aria-label={open[i] ? flags[i] : '?'}><span>?</span><b>{flags[i]}</b></button>
            : <i className="tzpc-q"><span>?</span></i>)}
        </span>
      ))}
    </span>
  )
}

/** The headline, its "*word*" under the yellow marker. */
export function Marked({ text }) {
  return String(text ?? '').split('*').map((p, i) => (i % 2 === 1 ? <mark key={i} className="tz-mark">{p}</mark> : p))
}

/**
 * The contest's start as a round postmark (2026-12-10, owner): "STARTS / FEB 1 / 2027" in the reader's language (the
 * standard short month, _stamp-date.mjs). Each line shrinks until it fits its width inside the inner ring, in every
 * language. lg: the Trip header; sm: Today.
 */
export function StartStamp({ date, size = 'lg', t, locale }) {
  const { day, year } = stampDate(date, locale)
  const word = t('trip.teaser.stampStarts').toUpperCase()
  const ref = useRef(null)
  useLayoutEffect(() => { fitStamp(ref.current) }, [day, word, size])
  return (
    <span ref={ref} className={`tz-stamp-pm is-${size}`} role="img" aria-label={`${word} ${day} ${year}`}>
      <span><i>{word}</i><i className="d">{day}</i><i>{year}</i></span>
    </span>
  )
}

/** Shrinks each line of a stamp until it fits its box (the inner ring's chord). */
export function fitStamp(el) {
  if (!el) return
  el.querySelectorAll('i').forEach(line => {
    line.style.fontSize = ''
    const base = parseFloat(getComputedStyle(line).fontSize)
    let size = base
    for (let n = 0; n < 12 && line.scrollWidth > line.clientWidth + 0.5 && size > base * 0.4; n++) {
      size *= 0.92
      line.style.fontSize = `${size.toFixed(2)}px`
    }
  })
}

export default function TeaserCard({ size, tall = false, tag, test, title, marked, sub, chip, flags, action, progress, stamp, ...rest }) {
  const bar = progress != null
    ? <span className="tzc-bar" aria-hidden="true"><i style={{ width: `${Math.round(Math.max(0, Math.min(1, progress)) * 100)}%` }} /></span>
    : null
  const chipEl = chip ? <span className="tzc-chip"><Icon name="time-outline" size={13} />{chip}</span> : null
  if (size === 'small') {
    return (
      <div className="tzc tzc--sm" {...rest}>
        <span className="tzc-mini"><TeaserPostcards mini /></span>
        <span className="tzc-sm-texts"><b>{plainText(title)}</b>{chipEl}</span>
        {test && <span className="ls-test">{test}</span>}
        {action}
        {bar}
      </div>
    )
  }
  return (
    <div className={`tzc tzc--lg${tall ? ' is-tall' : ''}${tag || test ? ' has-tag' : ''}`} {...rest}>
      <span className="tzc-stage">
        {stamp && (
          <svg className="tzc-path" viewBox="0 0 100 40" preserveAspectRatio="none" aria-hidden="true">
            <path d="M 4 26 C 30 2, 60 40, 96 14" fill="none" stroke="#C2410C" strokeWidth="2" strokeDasharray="1 6" strokeLinecap="round" vectorEffect="non-scaling-stroke" />
          </svg>
        )}
        {stamp && <Icon name="airplane-outline" size={14} className="tzc-plane" />}
        <TeaserPostcards flags={flags} />
        {stamp && <span className="tzc-stamp">{stamp}</span>}
        {(tag || test) && <span className="tzc-tags">{tag && <span className="tzc-tag">{tag.toUpperCase()}</span>}{test && <span className="ls-test">{test}</span>}</span>}
      </span>
      <span className="tzc-text">
        <b className="tzc-title"><Marked text={marked || title} /></b>
        {sub && <small className="tzc-sub">{sub}</small>}
        {(chipEl || action) && <span className="tzc-foot">{chipEl ?? <span />}{action}</span>}
      </span>
      {bar}
    </div>
  )
}
