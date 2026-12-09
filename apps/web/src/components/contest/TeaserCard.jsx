import { teaserBand, teaserThumb } from './teaserArtSvg'

/**
 * The guessing teaser's card (2026-12-10, the app's TeaserCard): ONE design in two sizes, on Today and on the Trip
 * page. Large: the triptych band (the three options, a "?" on each) over the sunset-orange band with the headline, the
 * line under it and the action in words. Small: the triptych as a thumbnail, the same orange, the same worded action.
 * The art is our own static SVG string (no user data in it).
 */
const BAND = teaserBand(390, 104)
const BAND_TALL = teaserBand(390, 132)
const THUMB = teaserThumb(48)

export default function TeaserCard({ size, tall = false, tag, test, title, sub, action, progress, ...rest }) {
  const bar = progress != null
    ? <span className="tzc-bar" aria-hidden="true"><i style={{ width: `${Math.round(Math.max(0, Math.min(1, progress)) * 100)}%` }} /></span>
    : null
  if (size === 'small') {
    return (
      <div className="tzc tzc--sm" {...rest}>
        <span className="tzc-thumb" aria-hidden="true" dangerouslySetInnerHTML={{ __html: THUMB }} />
        <span className="tzc-sm-texts"><b>{title}</b>{sub && <small>{sub}</small>}</span>
        {test && <span className="ls-test">{test}</span>}
        {action}
        {bar}
      </div>
    )
  }
  return (
    <div className={`tzc tzc--lg${tall ? ' is-tall' : ''}`} {...rest}>
      <span className="tzc-band" aria-hidden="true" dangerouslySetInnerHTML={{ __html: tall ? BAND_TALL : BAND }} />
      {(tag || test) && <span className="tzc-tags">{tag && <span className="tzc-tag">{tag.toUpperCase()}</span>}{test && <span className="ls-test">{test}</span>}</span>}
      <span className="tzc-text"><span className="tzc-words"><b>{title}</b>{sub && <small>{sub}</small>}</span>{action}</span>
      {bar}
    </div>
  )
}
