/**
 * Store links that carry what the visitor was doing on the web (the action,
 * the city, where the tap came from), so the app can later open the same
 * screen once installed. Shared by the web app's "Download the app" modal and
 * /get (api/get.mjs, the QR code's target, imports this file). Plain JS, no imports.
 *
 * - Google Play: everything rides in `referrer` (UTM + hilads_action /
 *   hilads_city), readable by the app through the Play Install Referrer.
 * - App Store: Apple keeps only `ct` (campaign, 40 characters) for App
 *   Analytics; the UTM and deep-link parameters are added too, for our own
 *   logs, and dropped by the store.
 */
export const APP_STORE_URL  = 'https://apps.apple.com/app/id6768905591'
export const PLAY_STORE_URL = 'https://play.google.com/store/apps/details?id=com.hilads.app'

/** The store for a user agent: 'ios', 'android', or null (desktop). */
export function storeForAgent(ua = '') {
  if (/iphone|ipad|ipod/i.test(ua)) return 'ios'
  if (/android/i.test(ua)) return 'android'
  return null
}

const clean = (v) => (v == null ? '' : String(v).toLowerCase().replace(/[^a-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60))

/**
 * { action, city, cityId, surface, medium, source, campaign } → the store URL for `store`.
 * `source` and `campaign` come from an outside link's UTM (a story's link
 * sticker: /get?utm_source=instagram&utm_medium=story&utm_campaign=halloween).
 */
export function storeLink(store, { action = 'play', city = null, cityId = null, surface = null, medium = 'app_modal', source = 'hilads_web', campaign = null, ref = null, guess = null, season = null } = {}) {
  const params = {
    utm_source: clean(source),
    utm_medium: clean(medium),
    utm_campaign: clean(campaign || action),
    ...(surface ? { utm_content: clean(surface) } : {}),
    ...(city ? { utm_term: clean(city) } : {}),
    hilads_action: clean(action),
    ...(cityId ? { hilads_city: clean(cityId) } : {}),
    // An invite code: the app reads ref= from Play's Install Referrer (captureInstallReferrer).
    ...(ref && /^[A-Za-z0-9]{5,12}$/.test(ref) ? { ref: String(ref).toUpperCase() } : {}),
    // The teaser guess made on the web (2026-12-12): Android places it in the app after the install (carriedGuess.ts).
    ...(guess && /^[a-z]$/.test(guess) ? { hilads_guess: guess } : {}),
    ...(season && /^\d{1,6}$/.test(String(season)) ? { hilads_season: String(season) } : {}),
  }
  const query = new URLSearchParams(params).toString()
  if (store === 'android') return `${PLAY_STORE_URL}&referrer=${encodeURIComponent(query)}`
  const ct = (campaign ? [clean(source), clean(medium), clean(campaign)] : [clean(action), clean(surface), clean(city)]).filter(Boolean).join('_').slice(0, 40)
  return `${APP_STORE_URL}?mt=8&ct=${encodeURIComponent(ct)}&${query}`
}

/** hilads.live/get with the same context (the desktop QR code). */
export function getLink({ action = 'play', city = null, cityId = null, surface = null } = {}) {
  const q = new URLSearchParams({ action: clean(action), ...(city ? { city: clean(city) } : {}), ...(cityId ? { cityId: clean(cityId) } : {}), ...(surface ? { surface: clean(surface) } : {}) })
  return `https://hilads.live/get?${q.toString()}`
}

/**
 * A store link + the visitor's own attribution (the ad or bio link that brought them: utm_*, click
 * ids, an invite ref), so the install can be credited to it (owner, 2026-12-04, tracking item 4).
 * - Google Play: merged into `referrer`, which the app reads at first launch (Play Install
 *   Referrer → PostHog install_attributed). An outside campaign's utm_* win over our own
 *   (utm_source=hilads_web…); hilads_action / hilads_city / ref are kept.
 * - App Store: `ct` (campaign, 40 characters) from the outside campaign, and `pt` (the App Store
 *   Connect provider token, without which Apple ignores ct) when one is configured.
 * Anything else is returned unchanged. Self-contained (no outside names): the landing pages
 * inline it with Function.prototype.toString.
 */
export function withAttribution(href, attr, pt) {
  try {
    if (!href) return href
    const a = attr || {}
    const u = new URL(href)
    const keys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid', 'ttclid', 'ref']
    const outside = !!a.utm_source || !!a.fbclid || !!a.ttclid || !!a.gclid
    const cut = (v, n) => String(v).slice(0, n)
    if (u.hostname === 'play.google.com') {
      const r = new URLSearchParams(u.searchParams.get('referrer') || '')
      if (outside) {
        for (const k of ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term']) r.delete(k)
        if (!a.utm_source) r.set('utm_source', a.ttclid ? 'tiktok' : a.fbclid ? 'meta' : 'google')
      }
      for (const k of keys) {
        if (a[k] && (outside || k === 'ref') && !(k === 'ref' && r.get('ref'))) r.set(k, cut(a[k], k.endsWith('clid') ? 120 : 80))
      }
      if ([...r.keys()].length) u.searchParams.set('referrer', r.toString())
      return u.toString()
    }
    if (u.hostname === 'apps.apple.com') {
      if (outside) {
        const src = a.utm_source || (a.ttclid ? 'tiktok' : a.fbclid ? 'meta' : 'google')
        const ct = [src, a.utm_medium, a.utm_campaign].filter(Boolean).map(v => String(v).toLowerCase().replace(/[^a-z0-9_-]+/g, '-')).join('_').slice(0, 40)
        u.searchParams.set('ct', ct)
      }
      if (pt && u.searchParams.get('ct')) u.searchParams.set('pt', String(pt))
      if (!u.searchParams.get('mt')) u.searchParams.set('mt', '8')
      return u.toString()
    }
    return href
  } catch {
    return href
  }
}

/**
 * Inline <script> body for the server-rendered landing pages (/join, /today, share pages, /app):
 * on a tap on a store link, add the visitor's attribution (this URL's tags, else the first ones
 * this browser kept: localStorage hilads_utm_first, written by the web app's lib/utm.js).
 */
export function storeClickScript(pt) {
  return `(function(){var WA=${withAttribution.toString()};var PT=${JSON.stringify(pt || '')};
function attr(){var o={},K=['utm_source','utm_medium','utm_campaign','utm_content','utm_term','gclid','fbclid','ttclid','ref'];
try{var p=new URLSearchParams(location.search);K.forEach(function(k){var v=p.get(k);if(v)o[k]=v;});}catch(e){}
if(Object.keys(o).length)return o;try{var s=JSON.parse(sessionStorage.getItem('hilads_utm')||localStorage.getItem('hilads_utm_first')||'null');if(s)return s;}catch(e){}return o;}
document.addEventListener('click',function(e){var a=e.target&&e.target.closest?e.target.closest('a[href]'):null;if(!a||!/(play\\.google\\.com|apps\\.apple\\.com)/.test(a.href))return;a.href=WA(a.href,attr(),PT);},true);})();`
}
