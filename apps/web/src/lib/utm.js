import { withPosthog } from './posthogQueue'

// Ad-attribution params we care about from the entry URL (Instagram/TikTok/Google).
const UTM_KEYS = [
  'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term',
  'gclid', 'fbclid', 'ttclid', 'ref',
]

/**
 * Capture ad attribution from the ENTRY URL and register it as PostHog super
 * properties, so every subsequent event (through anonymous_join_completed)
 * carries the utm_* - letting us attribute the whole funnel to a creative.
 * Best-effort; returns the captured params (also handy for landing_view).
 */
const FIRST_KEY = 'hilads_utm_first'
const FIRST_TTL_MS = 90 * 24 * 3600 * 1000

/** The first campaign that brought this browser (90 days), kept across visits: a visitor who
 *  came from an ad and signs up days later is still credited to it (owner, 2026-12-04). */
export function firstTouch() {
  try {
    const f = JSON.parse(localStorage.getItem(FIRST_KEY) || 'null')
    if (!f || !f.at || Date.now() - f.at > FIRST_TTL_MS) return null
    const { at, ...utm } = f
    return utm
  } catch { return null }
}

/** This visit's campaign, else the first one kept: for store links and the sign-up. */
export function visitorAttribution() {
  try {
    return JSON.parse(sessionStorage.getItem('hilads_utm') || 'null') || firstTouch() || {}
  } catch { return firstTouch() || {} }
}

/** The entry's UTM params and share link, for the sign-up's `source`. */
export function signupSource() {
  try {
    const utm = JSON.parse(sessionStorage.getItem('hilads_utm') || 'null') || firstTouch()
    const share = sessionStorage.getItem('hilads_share')
    return { ...(utm ? { utm } : {}), ...(share ? { share } : {}) }
  } catch { return {} }
}

/** utm_source / medium / campaign / content of this visit (else the first kept): for events and the person. */
export function campaignTags() {
  const a = visitorAttribution()
  const out = {}
  for (const k of ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term']) if (a[k]) out[k] = a[k]
  return out
}

/** The site that sent this visitor (its host only, e.g. reddit.com), this browser session; '' when none (2026-12-10). */
export function visitReferrer() {
  try { return sessionStorage.getItem('hilads_referrer') || '' } catch { return '' }
}

/** A referrer's host, or '' for none or hilads itself (and local development). */
function externalHost(v) {
  try {
    const h = (v.includes('://') ? new URL(v).host : v).toLowerCase().replace(/^www\./, '')
    return /^[a-z0-9-]+(\.[a-z0-9-]+)+$/.test(h) && !/(^|\.)hilads\.live$/.test(h) ? h : ''
  } catch { return '' }
}

/** Where this web visit acts, for the teaser's stats (2026-12-09): 'join' when a /join button opened it (src=join), else 'web'. */
/** The in-app browser this page runs in (2026-12-12): instagram | facebook | tiktok | reddit | snapchat | line | none. */
export function inAppBrowser(ua = (typeof navigator !== 'undefined' ? navigator.userAgent || '' : '')) {
  return /Instagram/i.test(ua) ? 'instagram' : /FBAN|FBAV|FB_IAB|FBIOS/.test(ua) ? 'facebook' : /musical_ly|BytedanceWebview|TikTok/i.test(ua) ? 'tiktok'
    : /Reddit/i.test(ua) ? 'reddit' : /Snapchat/i.test(ua) ? 'snapchat' : / Line\//.test(ua) ? 'line' : 'none'
}

/** What every teaser funnel event carries (2026-12-12, Admin's daily funnel): the campaign, the in-app browser, the page. */
export function funnelTags() {
  return { ...campaignTags(), iab: inAppBrowser(), surface: webSurface() }
}

export function webSurface() {
  try { return sessionStorage.getItem('hilads_surface') === 'join' ? 'join' : 'web' } catch { return 'web' }
}

export function captureUtm() {
  try {
    const p = new URLSearchParams(window.location.search)
    const out = {}
    for (const k of UTM_KEYS) {
      const v = p.get(k)
      if (v) out[k] = v
    }
    if (Object.keys(out).length) {
      withPosthog(ph => { if (typeof ph.register === 'function') ph.register(out) })
      // Kept for the sign-up's source (Back office › a user's Sign-up), this browser session.
      try { sessionStorage.setItem('hilads_utm', JSON.stringify(out)) } catch { /* private mode */ }
      try { if (!firstTouch()) localStorage.setItem(FIRST_KEY, JSON.stringify({ ...out, at: Date.now() })) } catch { /* private mode */ }
    }
    // The site that sent this visitor (2026-12-10): the first one this session; /join hands over its own referrer
    // (referrer=reddit.com on its guess links), since the browser's would say hilads.live/join.
    try {
      if (!sessionStorage.getItem('hilads_referrer')) {
        const h = externalHost(p.get('referrer') || document.referrer || '')
        if (h) sessionStorage.setItem('hilads_referrer', h)
      }
    } catch { /* private mode */ }
    // Opened by a /join button (src=join): this visit's guess and "I'm in" count for /join (Admin's teaser stats).
    try { if (p.get('src') === 'join') sessionStorage.setItem('hilads_surface', 'join') } catch { /* private mode */ }
    // A share link that brought this visitor (a photo, a challenge, a city): its path, for the sign-up.
    try {
      if (/^\/(p|s|d|challenge|c)\//.test(window.location.pathname) || p.get('from')) {
        sessionStorage.setItem('hilads_share', (window.location.pathname + (p.get('from') ? `?from=${p.get('from')}` : '')).slice(0, 200))
      }
    } catch { /* private mode */ }
    return out
  } catch {
    return {}
  }
}
