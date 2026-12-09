/**
 * The guessing teaser's card (2026-12-10, the app's TeaserCard): ONE design in two sizes, on Today and on the Trip
 * page. Large: the three photos (the three options, a "?" on each) over the sunset-orange band with the headline, the
 * line under it and the action in words. Small: the photos as a thumbnail, the same orange, the same worded action.
 * Photos (owner, 2026-12-10): public/teaser/{vn,jp,mx}.jpg, in the options' order, free to use (public/teaser/CREDITS.txt).
 */
export const TEASER_PHOTOS = ['/teaser/vn.jpg', '/teaser/jp.jpg', '/teaser/mx.jpg']

/** The three photos side by side, a "?" in each one's bottom-right corner (clear of the card's tag). */
export function TeaserPhotos({ className = '' }) {
  return (
    <span className={`tzp ${className}`} aria-hidden="true">
      {TEASER_PHOTOS.map((src, i) => <span key={src} className="tzp-panel"><img src={src} alt="" decoding="async" /><i className={`tzp-q r${i}`}>?</i></span>)}
    </span>
  )
}

export default function TeaserCard({ size, tall = false, tag, test, title, sub, action, progress, ...rest }) {
  const bar = progress != null
    ? <span className="tzc-bar" aria-hidden="true"><i style={{ width: `${Math.round(Math.max(0, Math.min(1, progress)) * 100)}%` }} /></span>
    : null
  if (size === 'small') {
    return (
      <div className="tzc tzc--sm" {...rest}>
        <span className="tzc-thumb" aria-hidden="true">
          <span className="tzp tzp--thumb">{TEASER_PHOTOS.map(src => <span key={src} className="tzp-panel"><img src={src} alt="" decoding="async" /></span>)}</span>
          <i className="tzp-q tzp-q--mid">?</i>
        </span>
        <span className="tzc-sm-texts"><b>{title}</b>{sub && <small>{sub}</small>}</span>
        {test && <span className="ls-test">{test}</span>}
        {action}
        {bar}
      </div>
    )
  }
  return (
    <div className={`tzc tzc--lg${tall ? ' is-tall' : ''}`} {...rest}>
      <TeaserPhotos className="tzc-band" />
      {(tag || test) && <span className="tzc-tags">{tag && <span className="tzc-tag">{tag.toUpperCase()}</span>}{test && <span className="ls-test">{test}</span>}</span>}
      <span className="tzc-text"><span className="tzc-words"><b>{title}</b>{sub && <small>{sub}</small>}</span>{action}</span>
      {bar}
    </div>
  )
}
