/**
 * hilads.live/join (and /{locale}/join): the Launch Season ad landing (2026-12-03, docs/mockups/hilads_join_mockup.html).
 *
 * Server-rendered, no framework, one small inline script. A vertical "stories" page: six sections that snap to a
 * screen each, story bars at the top that follow the real scroll, a scroll cue on the hero.
 *
 * One source with the app: the campaign content (hero photos, prize, the players' goal, the head start, the dates,
 * the 7-day itinerary with photos and credits, the founder) comes from GET /api/v1/contest/landing, i.e. the season
 * ticked "Show on /join" in Admin › Launch Season (the same fields the app's Trip tab reads). That answer never
 * carries the season's name or its test flag: a visitor never sees "test". The app's Trip strings are reused
 * (_join-i18n.mjs). The real-challenge example is the one pinned in Admin (the season's showcase date), else the most
 * recent closed challenge with real published photos from 3 different cities; none → the section is left out.
 *
 * The CTA is a smart link: iOS → App Store, Android → Google Play (UTM kept, src/lib/storeLinks.mjs), desktop → the
 * last section's official badges and a QR code (hilads.live/get). Meta Pixel: only when META_PIXEL_ID is set (Vercel
 * env); EU / EEA / UK / CH visitors get a consent banner first. PostHog as on the other public pages.
 */

import { JOIN_STRINGS } from './_join-i18n.mjs'
import { stampDate, longDateYear } from './_stamp-date.mjs'
import { API_BASE, sizedPhoto } from './_daily.mjs'
import { storeLink, getLink, storeClickScript } from '../src/lib/storeLinks.mjs'

const LOCALES = Object.keys(JOIN_STRINGS)
// The founder's face on /join (2026-12-15, owner): a square crop of his own photo (face and helmet only: nothing that
// says where it was taken), 2x for the 72 px card and the 24 px signature. Never the season's founder field.
const founderFace = (px) => `<picture><source type="image/webp" srcset="/founder/jacques-${px * 2}.webp" /><img src="/founder/jacques-${px * 2}.jpg" alt="" width="${px}" height="${px}" decoding="async"${px > 30 ? ' loading="lazy"' : ''} /></picture>`
const SITE = 'https://hilads.live'
/* How a store tap opens the store (2026-12-16, owner). TikTok's Android in-app browser loads the https Google Play link as
   the Play WEBSITE inside the webview, where nobody can install (15 Dec: 26 store taps, 0 installs). Android, any browser:
   'intent_market' (intent:// scheme=market, package=com.android.vending, the https link as browser_fallback_url),
   'intent_https' (the same with scheme=https), 'market' (market://), 'blank' (https in a new window) or 'https' (as before).
   iPhone, in-app browsers only: 'itms' (itms-apps://), 'blank' or 'https' (as before). The referrer (guess, season,
   utm_content) rides in every variant. Per in-app browser on Android ('sheet' = no navigation, the guided sheet at once).
   Set 2026-12-17 (owner): the direct https Play link everywhere (Instagram opens the Play app with it: 16 Dec, 13 store
   taps, 3 installs), except TikTok on Android, where every link loads the Play website inside the webview: the sheet. */
const STORE_OPEN = { android: 'https', androidIab: { tiktok: 'sheet' }, ios: 'https' }
const APPLE_BADGES = ['en', 'fr', 'de', 'es', 'it', 'pt-br', 'pt-pt', 'nl', 'id', 'ja', 'ko', 'ru', 'th', 'vi', 'zh-hans', 'zh-hant']
// Consent before the Meta Pixel (ePrivacy / UK PECR).
const CONSENT_COUNTRIES = new Set(['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT',
  'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO', 'GB', 'CH'])

const esc = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;')
const fill = (s, v = {}) => String(s ?? '').replace(/\{\{\s*(\w+)(?:,[^}]*)?\}\}/g, (_, k) => (v[k] ?? ''))

// ── Data (module cache: a warm function answers in milliseconds) ─────────────
const cache = new Map()
async function getJson(url, ttl = 120, ms = 2500) {
  const hit = cache.get(url)
  if (hit && hit.until > Date.now()) return hit.data
  const ctrl = new AbortController()
  const t = setTimeout(() => ctrl.abort(), ms)
  try {
    const r = await fetch(url, { signal: ctrl.signal, headers: { Accept: 'application/json', 'X-Hilads-SSR': '1' } })
    const data = r.ok ? await r.json() : null
    if (data) cache.set(url, { data, until: Date.now() + ttl * 1000 })
    return data
  } catch {
    return hit ? hit.data : null
  } finally {
    clearTimeout(t)
  }
}

/**
 * The real example: the challenge pinned in Admin (the season's join_showcase_date) when it has real published photos
 * from 3 different cities, else the most recent closed challenge that has them (one each), else null.
 */
export async function showcase(locale, pinned) {
  const list = await getJson(`${API_BASE}/api/v1/daily/web/challenges?locale=${locale}&themes=2&themesRev=4`, 600)
  const items = (list?.items ?? []).filter(i => (i.countries ?? 0) >= 3)
  const first = pinned ? items.filter(i => i.date === pinned) : []
  for (const c of [...first, ...items.filter(i => i.date !== pinned).slice(0, 8)]) {
    const d = await getJson(`${API_BASE}/api/v1/daily/web/challenges/${c.date}?locale=${locale}&themes=2&themesRev=4`, 600)
    const seen = new Set()
    const rows = []
    for (const r of d?.countries ?? []) {
      const city = r?.photo?.city
      if (!r?.photo?.url || !city || seen.has(city)) continue
      seen.add(city)
      rows.push(r)
      if (rows.length === 3) break
    }
    if (rows.length === 3) return { challenge: d.challenge, rows, date: c.date, path: `/challenge/${c.date}-${c.slug}` }
  }
  return null
}

function pickLocale(req) {
  const q = String(req.query?.locale || '')
  if (LOCALES.includes(q)) return q
  for (const part of String(req.headers?.['accept-language'] || '').split(',')) {
    const tag = part.split(';')[0].trim().toLowerCase()
    if (!tag) continue
    if (tag.startsWith('zh')) return /tw|hk|mo|hant/.test(tag) ? 'zh-hant' : 'zh-hans'
    if (tag.startsWith('pt')) return tag.includes('br') ? 'pt-br' : 'pt-pt'
    if (tag === 'tl' || tag.startsWith('fil')) return 'fil'
    const base = tag.split('-')[0]
    if (LOCALES.includes(base)) return base
  }
  return 'en'
}

// The real challenge's day on its card: "Tue, Dec 1, 2026" in the visitor's language (2026-12-04: it's a real one).
const dayLabel = (d, locale) => {
  try { return new Date(`${d}T12:00:00Z`).toLocaleDateString(locale, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }) } catch { return d }
}
const dateLabel = (d, locale) => {
  // The first of the month as an ordinal where the language writes it so (2026-12-10): "1er février", "1º febbraio".
  try {
    const s = new Date(`${d}T12:00:00Z`).toLocaleDateString(locale, { day: 'numeric', month: 'long', timeZone: 'UTC' })
    if (!/-01$/.test(d)) return s
    if (locale.startsWith('fr')) return s.replace(/^1(?=\s)/, '1er')
    if (locale.startsWith('it') || locale === 'pt-br') return s.replace(/^1(?=\s)/, '1º')
    return s
  } catch { return d }
}
// Vercel's image optimizer (vercel.json "images"): WebP at the width shown, q 70. If it can't serve a photo, the
// image falls back to the original (onerror). Widths must be listed in vercel.json images.sizes.
// The /join cards' photos (2026-12-13): the card is the page's width less 40 px of margins and 12 px of padding.
const CARD_SIZES = '(min-width: 480px) 428px, calc(100vw - 52px)'
const opt = (url, w) => `/_vercel/image?url=${encodeURIComponent(url)}&w=${w}&q=70`
const pic = (url, w, attrs) => `<img src="${esc(opt(url, w))}" data-orig="${esc(url)}" onerror="this.onerror=null;this.src=this.dataset.orig" ${attrs} />`
const flag = (cc) => cc && /^[A-Za-z]{2}$/.test(cc) ? `<img class="flag" src="/flags/${cc.toLowerCase()}.svg" alt="" width="18" height="13" />` : ''

// ── Icons (Ionicons outline paths, as the app) ───────────────────────────────
const ICON = {
  download: '<path d="M336 176h40a40 40 0 0140 40v208a40 40 0 01-40 40H136a40 40 0 01-40-40V216a40 40 0 0140-40h40" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32"/><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32" d="M176 272l80 80 80-80M256 48v288"/>',
  trophy: '<path d="M176 464h160M256 464V336M384 224c0-50.64-.08-134.63-.12-160a16 16 0 00-16-16l-223.79.26a16 16 0 00-16 15.95c0 30.58-.13 129.17-.13 159.79 0 64.28 83 112 128 112S384 288.28 384 224z" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32"/><path d="M128 96H48v16c0 55.22 33.55 112 80 112M384 96h80v16c0 55.22-33.55 112-80 112" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32"/>',
  plane: '<path d="M407.72 224c-3.4 0-14.79.1-18 .3l-64.9 1.7a1.83 1.83 0 01-1.69-.9L193.55 67.56a9 9 0 00-6.66-3.56H160l73 161a2.35 2.35 0 01-2.26 3.35l-121.69 1.8a8.06 8.06 0 01-6.6-3.1l-37-45c-3-3.9-8.62-6-14.17-6H33.07c-1.81 0-3 1.69-2.5 3.38l19.4 65.92a8.1 8.1 0 010 5.2l-19.4 65.92c-.56 1.69.69 3.39 2.5 3.39H51c5.5 0 11.2-2.1 14.17-6l37-45a8.06 8.06 0 016.6-3.1l121.69 1.8a2.35 2.35 0 012.26 3.35L160 448h26.89a9 9 0 006.66-3.56l129.58-157.5a1.83 1.83 0 011.69-.9l64.9 1.7c3.21.2 14.6.3 18 .3C452 288 480 270.4 480 256s-28-32-72.28-32z" fill="none" stroke="currentColor" stroke-linejoin="round" stroke-width="32"/>',
  chevron: '<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="48" d="M112 184l144 144 144-144"/>',
  arrow: '<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="48" d="M268 112l144 144-144 144M392 256H100"/>',
  info: '<path d="M248 64C146.39 64 64 146.39 64 248s82.39 184 184 184 184-82.39 184-184S349.61 64 248 64z" fill="none" stroke="currentColor" stroke-miterlimit="10" stroke-width="32"/><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32" d="M220 220h32v116"/><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-miterlimit="10" stroke-width="32" d="M208 340h88"/><path d="M248 130a26 26 0 1026 26 26 26 0 00-26-26z" fill="currentColor"/>',
  camera: '<path d="M350.54 148.68l-26.62-42.06C318.31 100.08 310.62 96 302 96h-92c-8.62 0-16.31 4.08-21.92 10.62l-26.62 42.06C155.85 155.23 148.62 160 140 160H80a32 32 0 00-32 32v192a32 32 0 0032 32h352a32 32 0 0032-32V192a32 32 0 00-32-32h-59c-8.65 0-16.85-4.77-22.46-11.32z" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32"/><circle cx="256" cy="272" r="80" fill="none" stroke="currentColor" stroke-miterlimit="10" stroke-width="32"/>',
  gift: '<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-miterlimit="10" stroke-width="32" d="M256 104v56h56a56 56 0 10-56-56zM256 104c0-30.93-21.6-56-48-56a48 48 0 000 96h48M256 160v320"/><rect x="64" y="160" width="384" height="112" rx="32" ry="32" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32"/><path d="M416 272v144a48 48 0 01-48 48H144a48 48 0 01-48-48V272" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32"/>',
}
ICON.lock = '<path d="M336 208v-95a80 80 0 00-160 0v95" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32"/><rect x="96" y="208" width="320" height="272" rx="48" ry="48" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32"/>'
ICON.personAdd = '<path d="M376 144c-3.92 52.87-44 96-88 96s-84.15-43.12-88-96c-4-55 35-96 88-96s92 42 88 96z" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32"/><path d="M288 304c-87 0-175.3 48-191.64 138.6-2 10.92 4.21 21.4 15.65 21.4H464c11.44 0 17.62-10.48 15.65-21.4C463.3 352 375 304 288 304z" fill="none" stroke="currentColor" stroke-miterlimit="10" stroke-width="32"/><path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="32" d="M88 176v112M144 232H32"/>'
ICON.globe = '<circle cx="256" cy="256" r="192" fill="none" stroke="currentColor" stroke-width="32"/><path d="M64 256h384M256 64c-56 56-80 120-80 192s24 136 80 192c56-56 80-120 80-192s-24-136-80-192z" fill="none" stroke="currentColor" stroke-linejoin="round" stroke-width="32"/>'
ICON.arrowDown = '<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="48" d="M112 268l144 144 144-144M256 392V100"/>'
ICON.check = '<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="56" d="M416 128L192 384l-96-96"/>'
const icon = (name, size = 20) => `<svg class="ico" width="${size}" height="${size}" viewBox="0 0 512 512" aria-hidden="true">${ICON[name]}</svg>`

// ── Page ─────────────────────────────────────────────────────────────────────
export function renderJoin({ locale, s, ex, utm, country, pixelId, qrSvg, teaser = null, preview = false }) {
  const T = JOIN_STRINGS[locale] || JOIN_STRINGS.en
  const t = (k, v) => fill(T[k] ?? JOIN_STRINGS.en[k], v)
  const prize = s?.prize || {}
  const hero = s?.photos?.[0] || null
  const goal = s?.goalPlayers || null
  // The plural of a counted string ("{{count}} days"): the language's plural category (Intl), else "other".
  const P = (key, n) => {
    let cat = 'other'
    try { cat = new Intl.PluralRules(locale).select(n) } catch { /* other */ }
    return t(T[`${key}_${cat}`] != null || JOIN_STRINGS.en[`${key}_${cat}`] != null ? `${key}_${cat}` : `${key}_other`, { count: n })
  }
  // The prize's length in days: the season's itinerary (one entry a day), else none (2026-12-07: never a made-up 7).
  const days = s?.itinerary?.length >= 2 ? s.itinerary.length : null
  // Excluded countries (2026-12-09): the visitor's IP country (Vercel) is in the season's list: "not available in your
  // country" instead of the app buttons, with "I live elsewhere" (the declaration at join, in the app, decides).
  const gated = !!(s && country && Array.isArray(s.excludedCountries) && s.excludedCountries.includes(country))
  let gateCountry = country
  try { gateCountry = new Intl.DisplayNames([locale], { type: 'region' }).of(country) || country } catch { /* the code */ }
  const gate = gated ? `<div class="gate" id="gate" role="status"><b>${esc(t('gateTitle'))}</b><p>${esc(t('gateText', { country: gateCountry }))}</p>
        <button type="button" id="gate-elsewhere">${esc(t('gateElsewhere'))}</button></div>` : ''
  // The live count (2026-12-07, the owner's states; the same in the app's Trip tab). Before the start, the "I'm in" count:
  // "Be one of the first to sign up", from countFrom (Admin, default 10) "Already 24 signed up for the start. Join them."
  // During the season, the players counter (players with the required approved photos, never "signed up"): "Be one of the
  // first players", from countFrom "Already 24 players in the race", from showFrom (default 50) the bar and "314 to go to
  // unlock the trip", and "500 players: trip unlocked!" once reached.
  const cnt = s?.counter || {}
  const upcoming = s?.phase === 'upcoming'
  const countFrom = cnt.countFrom ?? 10
  const barFrom = cnt.showFrom ?? 50
  const players = cnt.players ?? 0
  const reached = goal ? (!upcoming && (!!cnt.reached || players >= goal)) : false
  const remaining = goal ? Math.max(0, goal - players) : 0
  const showBar = !upcoming && !!goal && !reached && players >= countFrom && players >= barFrom
  const live = upcoming
    ? ((cnt.signedUp ?? 0) >= countFrom ? P('liveSignedUp', cnt.signedUp) : t('liveFirstSignup'))
    : reached ? P('liveReached', goal)
    : players >= countFrom ? P('liveInRace', players) : t('playersFirst')
  const toGo = showBar ? P('liveToGo', remaining) : null
  const condition = goal || upcoming ? [live, toGo].filter(Boolean).join('. ').replace(/\.\./g, '.') : null
  // The players' slide title states the goal; its card carries the live count.
  const unlockLine = !goal ? null : reached ? P('liveReached', goal) : t('unlockAt', { goal })
  // A guessing teaser running (2026-12-10): one line, the headline's promise with its condition and the start; no
  // destination (the API sends none).
  const stop = /^(ja|zh)/.test(locale) ? '。' : '.'
  const teaserLine = !s && teaser?.headline
    ? `${teaser.headline}${/[.!?。！？]$/.test(teaser.headline) ? '' : stop} ${teaser.goalPlayers
        ? t('teaserLine2', { count: teaser.goalPlayers, date: dateLabel(teaser.startDate, locale).replace(/ /g, '\u00a0') })
        : t('teaserLine2NoGoal', { date: dateLabel(teaser.startDate, locale).replace(/ /g, '\u00a0') })}`
    : null
  // No season (none, or a guessing teaser running: 2026-12-10): the neutral tagline, never a destination.
  const heroTitle = days && s?.destination ? t('heroTitle', { days: P('daysN', days), destination: s.destination }) : (prize.title || t('tagline'))
  const ios = storeLink('ios', { action: 'join', surface: 'join', medium: utm.medium || 'landing', source: utm.source || 'hilads_web', campaign: utm.campaign || 'launch_season' })
  const android = storeLink('android', { action: 'join', surface: 'join', medium: utm.medium || 'landing', source: utm.source || 'hilads_web', campaign: utm.campaign || 'launch_season' })
  const appleBadge = `/badges/app-store/${APPLE_BADGES.includes(locale) ? locale : 'en'}.svg`
  const playBadge = `/badges/google-play/${locale}.png`
  const badges = `<div class="badges">
        <a class="badge" data-cta="appstore" href="${esc(ios)}" rel="noopener"><img src="${appleBadge}" alt="Download on the App Store" height="48" width="144" loading="lazy" /></a>
        <a class="badge" data-cta="playstore" href="${esc(android)}" rel="noopener"><img src="${playBadge}" alt="Get it on Google Play" height="48" loading="lazy" /></a>
      </div>`
  const cta = (where, label = null) => `<a class="cta" data-cta="get_app" data-where="${where}" href="#get" data-ios="${esc(ios)}" data-android="${esc(android)}">${icon('download', 20)}<span>${esc(label || t('cta'))}</span></a>`
  // The early guess bonus (2026-12-14, owner): only when the server says it is on and open (teaser.guessBonus, null else);
  // after the guess only (the pitch and the pinned bar), nothing changes before it.
  // /join?preview=bonus (2026-12-14, owner): the bonus-on page from the bonus as configured (bonusConfig), whatever the
  // switch says; the page stays hidden until the API says this visitor is internal or holds Admin's signed link
  // (JoinPreview), tracks nothing and grants nothing.
  const pv = !!preview && !s && teaser?.options?.length === 3 && !!teaser?.bonusConfig
  const gbOf = (b) => (b && Number(b.points) > 0 ? b : null)
  const gb = !s ? (gbOf(teaser?.guessBonus) || (pv ? gbOf(teaser.bonusConfig) : null)) : null
  const gbDate = gb ? dateLabel(String(gb.deadline).slice(0, 10), locale) : ''
  // Days left to the bonus deadline (the server's), counted at request time; "Last day" on its last day.
  const gbDays = gb ? Math.ceil((Date.parse(gb.deadline) - Date.now()) / 86400000) : 0
  const gbLeft = gb ? (gbDays <= 1 ? t('tzBonusLastDay') : P('tzBonusLeft', gbDays)) : ''

  // The short sections' photo backgrounds (2026-12-03, docs/mockups/hilads_join_photo_mockup.html): the season's other
  // campaign photos, then the itinerary's; each with its credit. Lazy, behind a night-colour placeholder (no white flash).
  const pool = [...(s?.photos ?? []).slice(1), ...(s?.itinerary ?? []).map(d => d.photo).filter(Boolean)]
  const bg = (i) => {
    const p = pool.length ? pool[i % pool.length] : hero
    if (!p) return ''
    return `<div class="bg">${pic(p.url, 828, 'alt="" loading="lazy" decoding="async" width="828" height="552"')}<div class="bg-shade"></div></div>
    ${p.credit ? `<small class="credit top">${esc([p.caption, p.credit].filter(Boolean).join(' · '))}</small>` : ''}`
  }
  const sections = []
  // 1. Hero. While a guessing teaser runs (2026-12-10): the guess itself: the triptych, the headline, the condition and the
  // start, "Where to?" and the three options. A tap opens the web guess (/trip?guess=a: placed there, then the results and
  // "I'm in" by email), no app needed; "Get the free app" under it; the clues out so far. Never the answer.
  const tz = !s && teaser?.options?.length === 3 ? teaser : null
  // The headline's key word ("*word*" in Admin's texts) under the yellow marker.
  const markedHtml = (v) => esc(String(v ?? '')).split('*').map((p, i) => (i % 2 === 1 ? `<mark class="tz-mark">${p}</mark>` : p)).join('')
  if (tz) {
    const prefix = locale === 'en' ? '' : `/${locale}`
    // src=join: the web visit this opens counts its guess and "I'm in" for /join (Admin's teaser stats, 2026-12-09).
    // The visitor's own campaign goes on as it came (2026-12-10, the owner): the ad's utm_* and click ids, never a made-up
    // source; "join" is the page (src=join), not the source. referrer: the site that sent the visitor to /join (its host).
    const q = (key) => `${prefix}/trip?` + new URLSearchParams([['guess', key], ['src', 'join'],
      ...['source', 'medium', 'campaign', 'content', 'term'].filter(k => utm[k]).map(k => [`utm_${k}`, String(utm[k]).slice(0, 100)]),
      ...['fbclid', 'gclid', 'ttclid'].filter(k => utm[k]).map(k => [k, String(utm[k]).slice(0, 200)]),
      ...(utm.referrer ? [['referrer', utm.referrer]] : [])]).toString()
    // Photo cards since the same day (owner, layout photo_cards_v2): the cards share all the screen's height (the airmail
    // stripe on top removed 2026-12-15, owner: it read as ad decoration; the boarding pass keeps its border).
    // One screen before the guess (2026-12-13, owner, layout one_screen_v1: 657 of 1,065 visitors scrolled to "Get the
    // app", 47 guessed): the wordmark and "Get the app", the pill, the headline, "Tap the country you think it is", three
    // raised keys and when the answer comes; nothing below until a guess. The guess is placed here (the same API as the
    // web Trip page); then the result, how everyone guessed, the boarding pass, the app and the email open under the keys.
    // The option's picture is its own country's (/teaser/<cc>.jpg from its flag), never one country's for all.
    const ccOf = (emoji) => [...String(emoji || '')].map(c => c.codePointAt(0) - 0x1F1E6).filter(n => n >= 0 && n < 26).map(n => String.fromCharCode(97 + n)).join('')
    const PICS = ['vn', 'jp', 'mx']
    // Focus per photo and per card layout (2026-12-13): stacked (wide, short photo, down to 3.8:1) and side by side
    // (photo on the left, about 1:1 to 1.8:1). Fuji's summit and the pagoda's roofs, the pyramid's top and most of its steps.
    const FOCUS = { vn: ['50% 50%', '50% 50%'], jp: ['62% 62%', '64% 50%'], mx: ['50% 55%', '50% 50%'] }
    const pillDate = (() => {
      // pt-PT's short date is numeric (1/02/2027): the stamp's month word there; the Gregorian year everywhere (th).
      if (locale === 'pt-pt') { const { day, year } = stampDate(tz.startDate, locale); return `${day} ${year}` }
      try { return new Intl.DateTimeFormat(locale, { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC', calendar: 'gregory' }).format(new Date(`${tz.startDate}T12:00:00Z`)) } catch { return tz.startDate }
    })()
    const pill = [t('tzTag'), tz.startDate ? `${t('tzStamp')} ${pillDate}` : ''].filter(Boolean).join(' · ').toLocaleUpperCase(locale)
    const answerYear = tz.revealAt ? longDateYear(tz.revealAt.slice(0, 10), locale).replace(/ /g, ' ') : null
    sections.push(`<section class="slide hero tzh tz1" data-tone="dark" id="s-hero">
    <header class="tz-top">
      <span class="tz-word" data-dead="brand"><img src="/logo/icon.svg" alt="" width="26" height="26" /><b>hilads</b></span>
      <a class="tz-getapp" data-cta="get_app" data-where="header" href="#get" data-ios="${esc(ios)}" data-android="${esc(android)}">${icon('download', 16)}<span>${esc(t('tzGetApp'))}</span></a>
    </header>
    <span class="tz-pill" data-dead="pill">${esc(pill)}</span>
    <h1 class="tz-h" data-dead="headline">${markedHtml(tz.headlineMarked || tz.headline)}</h1>
    <p class="tz-tap" data-dead="instruction">${icon('arrowDown', 18)}<span>${esc(t('tzTapCountry'))}</span>${gb ? `<span class="tz-chip">${esc(t('tzBonusChip', { n: gb.points }))}</span>` : ''}</p>
    <div class="tz-keys" role="group" aria-label="${esc(tz.question)}">${tz.options.map(o => {
      const cc = ccOf(o.emoji)
      // The cards' photos (2026-12-13, owner): one postcard per country (/teaser/join/, credits in /teaser/CREDITS.txt),
      // WebP 600 and 1200 by srcset, a JPEG for a browser without WebP; each with its own focus so the subject stays in
      // frame from the 2.2:1 card of a tall phone to the 3.5:1 card of a small one.
      const photo = PICS.includes(cc) ? `<picture><source type="image/webp" srcset="/teaser/join/${cc}-600.webp 600w, /teaser/join/${cc}-1200.webp 1200w" sizes="${CARD_SIZES}" /><img src="/teaser/join/${cc}-1200.jpg" alt="" width="1200" height="545" style="--ps:${FOCUS[cc][0]};--pr:${FOCUS[cc][1]}" decoding="async" fetchpriority="high" /></picture>` : `<i>${esc(o.emoji)}</i>`
      // Photo cards (2026-12-13, owner, photo_cards_v2): the country's own photo over a row with its name as a question.
      return `<button type="button" class="tz-key" data-cta="guess" data-option="${esc(o.key)}" data-href="${esc(q(o.key))}" aria-pressed="false" aria-label="${esc(o.label)}">
        <span class="tz-photo" aria-hidden="true">${photo}</span>
        <span class="tz-krow"><b>${esc(t('tzAsk', { country: o.label }))}</b><span class="tz-ring" aria-hidden="true">${icon('check', 15)}</span></span></button>`
    }).join('')}</div>
    ${gb
      // The early guess bonus before the guess (2026-12-14, owner): the bottom line says how the points are earned (a
      // guess, then the app); the short form when the long one would take three lines (fit(), data-short).
      ? `<small class="tz-note" data-dead="note" data-short="${esc(t('tzBonusNoteShort', { date: gbDate, n: gb.points }))}">${esc(t('tzBonusNote', { date: gbDate, n: gb.points }))}</small>`
      : `<small class="tz-note" data-dead="note">${esc(answerYear ? t('tzRevealed', { date: answerYear }) : t('teaserNoteSoon'))}</small>`}
    <small class="tz-sig" data-dead="sig"><span class="tz-face" aria-hidden="true">${founderFace(24)}</span><span>${esc(t('founderSig'))}</span></small>
  </section>
  <section class="tz-after" id="tz-after" aria-live="polite">
    <h2 class="tz-ghead" id="tz-ghead" tabindex="-1"></h2>
    <div class="tz-res">
      <span class="tz-kick">${esc(t('trResults'))}</span>
      <div id="tz-rows"></div>
      <small class="tz-unlock" id="tz-unlock"></small>
      <button type="button" class="tz-gerr" id="tz-gerr" hidden></button>
    </div>${gb ? `
    <div class="tz-bonus" id="tz-bonus" data-dead="bonus">
      <b class="tz-bonus-h" data-dead="bonus_title">${esc(t('tzBonusBlockH', { n: gb.points }))}</b>
      <ol class="tz-steps" role="list">
        <li class="tz-st tz-st1 done" data-nodead><span class="tz-si" aria-hidden="true">${icon('check', 15)}</span><span class="tz-sl">1. ${esc(t('tzBonusStep1'))}</span><span class="tz-done">${esc(t('tzBonusDone'))}</span></li>
        <li class="tz-st2"><a class="cta tz-scta" data-cta="get_app" data-where="in_block" href="#get" data-ios="${esc(ios)}" data-android="${esc(android)}"><span class="tz-sn" aria-hidden="true">2</span><span class="tz-sl">${esc(t('tzBonusApp'))}</span>${icon('arrow', 20)}</a></li>
        <li class="tz-st tz-st3" data-nodead><span class="tz-sn" aria-hidden="true">3</span><span class="tz-sl">${esc(t('tzBonusStep3'))}</span><span class="tz-pts">${esc(t('tzBonusChip', { n: gb.points }))}</span></li>
      </ol>
      <small class="tz-bonus-s" data-dead="bonus_until">${esc(t('tzBonusUntil', { date: gbDate, left: gbLeft }))}</small>
    </div>` : ''}
  </section>`)
  } else sections.push(`<section class="slide hero" data-tone="dark" id="s-hero">
    ${hero ? pic(hero.url, 828, 'class="hero-bg" alt="" fetchpriority="high" decoding="async" width="1280" height="960"') : ''}
    <div class="hero-shade"></div>
    <div class="brand"><img src="/logo/icon.svg" alt="" width="34" height="34" /><b>hilads</b></div>
    <div class="hero-in">
      <div class="kicker">${icon('plane', 15)} LAUNCH SEASON</div>
      <h1>${esc(heroTitle)}</h1>
      ${days ? `<div class="vii"><b>${days}</b><span>${esc(P('daysWord', days))}<small>${esc(t('flights'))}</small></span></div>` : ''}
      <p class="lead">${icon('trophy', 18)}<span>${esc(t('forFirst'))}</span></p>
      ${condition ? `<p class="cond">${esc(condition)}</p>` : teaserLine ? `<p class="cond">${esc(teaserLine)}</p>` : ''}
      ${gate}
      ${cta('hero')}
      <div class="cue" aria-hidden="true"><span>${esc(t('scroll'))}</span>${icon('chevron', 22)}</div>
    </div>
    ${hero?.credit ? `<small class="credit">${esc([hero.caption, hero.credit].filter(Boolean).join(' · '))}</small>` : ''}
  </section>`)

  // 2. A real challenge (light), only when one qualifies
  if (ex && !tz) {
    const q = ex.challenge.question || ex.challenge.text
    sections.push(`<section class="slide photo" data-tone="dark" id="s-example">
    ${bg(0)}
    <h2>${esc(t('tagline'))}</h2>
    <p class="sub">${esc(t('showcaseSub'))}</p>
    <div class="card ex">
      <div class="ex-top"><span class="chip">${esc(t('realChallenge'))}</span>${ex.date ? `<time class="ex-date" datetime="${esc(ex.date)}">${esc(dayLabel(ex.date, locale))}</time>` : ''}</div>
      <h3>${esc(q)}</h3>
      <div class="ex-grid">
        ${ex.rows.map(r => `<figure><img src="${esc(sizedPhoto(r.photo.url))}" alt="${esc(`${r.photo.city}${r.answer ? ` · ${r.answer}` : ''}`)}" loading="lazy" decoding="async" width="200" height="200" /><figcaption>${flag(r.country)}<span>${esc(r.photo.city)}</span>${r.answer ? `<em>${esc(r.answer)}</em>` : ''}</figcaption></figure>`).join('')}
      </div>
      <a class="more" href="${esc(locale === 'en' ? ex.path : `/${locale}${ex.path}`)}">${esc(t('seeAll'))} ${icon('arrow', 16)}</a>
    </div>
  </section>`)
  }

  // 3. The players' goal as a shared goal (2026-12-07, the owner's content): "{{goal}} players and the trip is on", every player
  // who posts a photo counts; the bar and "N players to go" only from the season's "show the count from" (and never at 0),
  // else "Be one of the first players"; "Unlocked!" once reached; what the winner still gets below the goal, at the same size.
  // Then the app (primary) and "Invite your friends" (secondary): a signed-in player shares their invite link (friend points),
  // a visitor this page's link (utm share/join). The texts are built here from the season (goal, trip length, destination).
  let share = null
  if (goal) {
    const destination = s.destination || ''
    const below = !reached && s.fallbackSet && s.fallbackPrize ? t('playersBelow', { prize: s.fallbackPrize }) : null
    // The card: the live count, then the bar and "N to go" from the bar threshold (full bar once reached: the title says it).
    const status = reached ? `<div class="meter"><i style="width:100%"></i></div>`
      : `<p class="meter-line">${esc(live)}</p>${showBar ? `<div class="meter" role="img" aria-label="${esc(toGo)}"><i style="width:${Math.min(100, Math.round((players / goal) * 100))}%"></i></div>
      <p class="meter-sub">${esc(toGo)}</p>` : ''}`
    // The trip's length only from the season's itinerary (one entry a day), else no length at all.
    const tripDays = s.itinerary?.length >= 2 ? s.itinerary.length : null
    const trip = destination ? (tripDays ? t('tripDays', { days: tripDays, destination }) : t('tripNoDays', { destination })) : null
    const friendPts = s.points?.friend ?? null
    share = trip ? {
      member: t(reached ? 'shareMemberOn' : 'shareMember', { trip, goal }),
      visitor: t(reached ? 'shareVisitorOn' : 'shareVisitor', { trip, goal }),
      url: `https://hilads.live${locale === 'en' ? '' : `/${locale}`}/join?utm_source=share&utm_medium=join`,
      api: API_BASE,
      copied: t('copied'),
    } : null
    sections.push(`<section class="slide photo" data-tone="dark" id="s-seats">
    ${bg(1)}
    <h2>${esc(unlockLine)}</h2>
    <p class="sub">${esc(t('playersLine', { destination: destination || '' }))}</p>
    <div class="card seats">
      ${status}
      ${below ? `<p class="meter-below">${esc(below)}</p>` : ''}
      ${share ? `<button type="button" class="cta2" id="share-btn" data-where="seats">${icon('personAdd', 20)}<span>${esc(t('invite'))}</span></button>
      ${friendPts ? `<p class="share-note" id="share-note" hidden>${esc(t('inviteNote', { points: friendPts }))}</p>` : ''}
      <p class="share-done" id="share-done" role="status" aria-live="polite"></p>` : ''}
    </div>
  </section>`)
  }

  // 4. How to win (2026-12-07, the owner's three steps): play every day; qualify for the final week (only when the season has a
  // final-week photo requirement, with the language's plural); finish first, with what the prize includes (the season's prize
  // subtitle, never more). Then two boxes of the same size: the players' goal with what the winner gets below it, and, while
  // it's still possible, "Join by {{date}} to be able to win."
  if (s) {
    const min = s.finalWeekMinPhotos || 0
    // The points, from the season (the regular Hilads points: config/scoring.php via GET /contest/landing).
    const pt = s.points || {}
    const pod = pt.podium || [30, 20, 10]
    // The final week's head start (2026-12-09): the top N, the points per rank (absent = 1).
    const hsN = Number(s.headstartTopN) || 0
    const hsPer = Math.max(1, Number(s.headstartPerRank) || 1)
    const photosN = (n) => {
      let cat = 'other'
      try { cat = new Intl.PluralRules(locale).select(n) } catch { /* other */ }
      return t(T['howPhotos_' + cat] != null ? 'howPhotos_' + cat : 'howPhotos_other', { count: n })
    }
    const dest = s.destination || ''
    let summary = String(prize.subtitle || '').trim()
    if (summary && !/[.!?。！？]$/.test(summary)) summary += '.'
    const steps = [
      [t('howPlayTitle'), t('howPlayText', { play: pt.play ?? 10, top1: pod[0], top2: pod[1], top3: pod[2] }), false],
      min > 0 && s.finalWeekStart ? [t('howQualifyTitle'), t('howQualifyText', { photos: photosN(min), date: dateLabel(s.finalWeekStart, locale) }), false] : null,
      [t('howWinTitle'), dest ? (summary ? t('howWinText', { destination: dest, summary }) : t('howWinTextShort', { destination: dest })) : '', true],
    ].filter(Boolean)
    const unlock = !goal ? null : reached ? t('unlockDone')
      : s.fallbackSet && s.fallbackPrize ? t('howUnlockBox', { goal, prize: s.fallbackPrize }) : t('howUnlockBoxShort', { goal })
    const joinBy = min > 0 && s.lastJoinDate && (!s.today || s.today <= s.lastJoinDate) ? t('joinBy', { date: dateLabel(s.lastJoinDate, locale) }) : null
    sections.push(`<section class="slide photo" data-tone="dark" id="s-how">
    ${bg(2)}
    <span class="prize-badge">${icon('trophy', 15)} ${esc(t('firstWins'))}</span>
    <h2>${esc(t('howTitle'))}</h2>
    <ol class="steps">
      ${steps.map(([title, text, win], i) => `<li><i${win ? ' class="gold"' : ''}>${i + 1}</i><div><b>${esc(title)}</b>${text ? `<p>${esc(text)}</p>` : ''}</div></li>`).join('\n      ')}
    </ol>
    ${unlock ? `<p class="join-by">${icon('lock', 16)}<span>${esc(unlock)}</span></p>` : ''}
    ${joinBy ? `<p class="join-by">${icon('info', 16)}<span>${esc(joinBy)}</span></p>` : ''}
    <details class="pts">
      <summary>${esc(t('pointsLink'))}</summary>
      <table>
        <tr><td>${esc(t('ptsPhoto'))}</td><td>+${esc(pt.play ?? 10)}</td></tr>
        <tr><td>${esc(t('ptsTop'))}</td><td>+${esc(pod[0])} / +${esc(pod[1])} / +${esc(pod[2])}</td></tr>
        ${pt.top10 ? `<tr><td colspan="2">${esc(t('ptsTop10', { points: pt.top10.points, photos: pt.top10.minPhotos }))}</td></tr>` : ''}
        <tr><td>${esc(t('ptsFriend', { count: pt.friendsPerMonth ?? 5 }))}</td><td>+${esc(pt.friend ?? 10)}</td></tr>
        <tr><td>${esc(t('ptsCrew', { count: pt.crewSize ?? 5 }))}</td><td>+${esc(pt.crew ?? 50)}</td></tr>
      </table>
      <p>${esc(t('ptsVotes'))}</p>
      <p>${esc(t('ptsTies'))}</p>
      ${hsN > 0 ? `<p>${esc(t('ptsHead', { count: hsN, max: hsN * hsPer, min: hsPer }))}</p>` : ''}
      ${s.finalVotesStrict ? `<p>${esc(t('ptsFinalVotes'))}</p>` : ''}
      ${s.resultsAt ? `<p>${esc(t('ptsProvisional'))}</p>` : ''}
      <p>${esc(t('ptsFairPlay'))}</p>
      <p>${esc(t('ptsStaff'))}</p>
      <p>${esc(t('ptsFriendsSeason'))}</p>
      <p>${esc(t('ptsNot'))}</p>
    </details>
  </section>`)
  }

  // 5. Your week (light): the itinerary from the season
  if (s?.itinerary?.length) {
    sections.push(`<section class="slide light long" data-tone="light" id="s-week">
    <h2>${esc(t('weekTitle', { count: s.itinerary.length }))}</h2>
    <p class="note">${icon('info', 16)}<span>${esc(t('sample'))}</span></p>
    <ol class="days">
      ${s.itinerary.map(d => `<li>${d.photo ? `<figure>${pic(d.photo.url, 828, 'alt="" loading="lazy" decoding="async" width="640" height="360"')}${d.photo.credit ? `<small>${esc(d.photo.credit)}</small>` : ''}</figure>` : ''}
        <span class="dayn">${esc(t('day', { n: d.day }))}</span><h3>${esc(d.title)}</h3><p>${esc(d.text)}</p></li>`).join('\n      ')}
    </ol>
  </section>`)
  }

  // 6. The founder (light) + stores, then the footer (dark)
  const f = s?.founder
  // The last page while a teaser runs (2026-12-10): the start stamp, "I'm in for February 1" with an email (the same
  // pre-registration as the app and the web), the store badges, one download button, privacy. Nothing about the old prize.
  // "Get the app" (2026-12-12, owner: /join is two beats, guess then get the app): the boarding pass, the prize, three
  // lines, the store button (this phone's store, the visit's attribution), this phone's badge (both and a QR code on a
  // computer), Free · 18+ · the goal, the clue line, privacy. No email on /join.
  if (tz) {
    const up = (k) => t(k).toLocaleUpperCase(locale)
    const boardDay = tz.startDate ? longDateYear(tz.startDate, locale) : ''
    const out = tz.clues?.length ?? 0
    const clue = tz.nextClue ? t(out ? 'tzClueNext' : 'tzClueFirst', { date: dateLabel(tz.nextClue, locale) }) : out ? t('tzClueAll') : ''
    // With the early guess bonus (2026-12-14, owner): the three benefits, then the boarding pass (tall screens), then the
    // stores; the block above (#tz-bonus) replaces the pitch's headline.
    const bpHtml = `<div class="bp"><div class="bp-in">
      <div class="bp-top">
        <small class="bp-label">${icon('plane', 14)} ${esc(up('bpLabel'))}</small>
        <div class="bp-route">
          <div class="bp-end"><small>${esc(up('bpFrom'))}</small><b>${esc(t('bpYourCity'))}</b></div>
          <div class="bp-line" aria-hidden="true"><i></i>${icon('plane', 20)}<i></i></div>
          <div class="bp-end bp-to"><small>${esc(up('bpTo'))}</small><span class="bp-q" role="img" aria-label="?"><i>?</i><i>?</i><i>?</i></span></div>
        </div>
      </div>
      <div class="bp-tear" aria-hidden="true"></div>
      <div class="bp-bot">
        <div><small>${esc(up('bpBoarding'))}</small><b>${esc(boardDay)}</b></div>
        <div class="r"><small>${esc(up('bpPassenger'))}</small><b>${esc(t('bpYou'))}</b></div>
      </div>
    </div></div>`
    const pitchHtml = `<h2 class="get-h">${esc(t('getH'))}</h2>
    <p class="get-sub">${esc(t('getSub'))}</p>`
    const listHtml = `<ul class="get-l">
      <li>${icon('camera', 20)}<span>${esc(t('getL1'))}</span></li>
      <li>${icon('globe', 20)}<span>${esc(t('getL2'))}</span></li>
      <li>${icon('trophy', 20)}<span>${esc(t('getL3'))}</span></li>
    </ul>`
    // "A word from the founder" (2026-12-15, owner): under the three benefits, above the boarding pass; a cream card like
    // the option cards. Never where he lives, nor any country but the three options.
    const founderHtml = `<div class="tz-founder">
      <div class="tz-fhead"><span class="tz-face tz-face-l" aria-hidden="true">${founderFace(72)}</span><h2>${esc(t('founderH'))}</h2></div>
      ${String(t('founderNote')).split(/\n\n+/).map(p => `<p>${esc(p)}</p>`).join('')}
      <p class="tz-fsign">${esc(t('founderSignSolo'))}</p>
    </div>`
    sections.push(`<section class="slide tzget" data-tone="dark" id="get">
    ${(gb ? [listHtml, founderHtml, bpHtml] : [bpHtml, pitchHtml, listHtml, founderHtml]).join('\n    ')}
    <div class="badges get-badges">
      <a class="badge" data-cta="appstore" data-where="second" href="${esc(ios)}" rel="noopener"><img src="${appleBadge}" alt="Download on the App Store" height="44" width="132" loading="lazy" /></a>
      <a class="badge" data-cta="playstore" data-where="second" href="${esc(android)}" rel="noopener"><img src="${playBadge}" alt="Get it on Google Play" height="44" loading="lazy" /></a>
    </div>
    ${qrSvg ? `<div class="desk"><p>${esc(t('desktopScan'))}</p><div class="qr">${qrSvg}</div></div>` : ''}
    <div class="tz-mail" id="tz-mail">
      <button type="button" class="tz-mail-link" id="tz-mail-link">${esc(t('trEmailLink'))}</button>
      <form class="tz-mail-form" id="tz-mail-form" novalidate hidden>
        <label for="tz-mail-in">${esc(tz.revealAt ? t('trEmailOr', { date: dateLabel(tz.revealAt.slice(0, 10), locale) }) : t('trEmailLink'))}</label>
        <div class="tz-mail-row"><input id="tz-mail-in" type="email" inputmode="email" autocomplete="email" enterkeyhint="send" placeholder="${esc(t('trEmailPh'))}" /><button type="submit">${esc(t('trEmailSend'))}</button></div>
        <small id="tz-mail-note">${esc(t('trEmailOrNote'))}</small>
      </form>
      <p class="tz-mail-done" id="tz-mail-done" role="status" hidden>${icon('check', 18)}<span>${esc(t('trInFor', { date: tz.startDate ? dateLabel(tz.startDate, locale) : '' }))}</span></p>
    </div>
    <small class="get-small">${esc(tz.goalPlayers ? t('getSmall', { goal: tz.goalPlayers }) : t('getSmallNoGoal'))}</small>
    ${clue ? `<p class="get-clue">${icon('info', 16)}<span>${esc(clue)}</span></p>` : ''}
    <nav class="get-foot"><a href="/privacy">${esc(t('privacy'))}</a></nav>
  </section>`)
  }
  else sections.push(`<section class="slide light last" data-tone="light" id="get">
    ${f ? `<h2>${esc(t('founderTitle'))}</h2>
    ${f.photo ? `<div class="polaroid">${pic(f.photo.url, 640, `alt="${esc(f.name)}" loading="lazy" decoding="async" width="300" height="360"`)}</div>` : ''}
    <p class="quote">${esc(f.message)}</p>
    <p class="sign">${esc([f.name, f.role].filter(Boolean).join(', '))}</p>` : ''}
    <p class="gift">${icon('gift', 20)}<span>${esc(t('launchGift'))}</span></p>
    <div class="desk">
      <h3>${esc(t('desktopTitle'))}</h3>
      <p>${esc(t('desktopScan'))}</p>
      ${qrSvg ? `<div class="qr">${qrSvg}</div>` : ''}
    </div>
    ${badges}
    <footer class="foot">
      ${cta('footer')}
      <nav>${tz ? '' : `<a href="${esc(s?.rulesUrl || '/launch-season/rules')}">${esc(t('rules'))}</a> · <a href="${esc(s?.rulesUrl || '/launch-season/rules')}">${esc(t('eligibility'))}</a> · `}<a href="/privacy">${esc(t('privacy'))}</a> · <a data-cta="web" href="/?utm_source=${esc(encodeURIComponent(utm.source || 'join'))}">${esc(t('openWeb'))} ›</a></nav>
    </footer>
  </section>`)

  // The guess on /join (2026-12-13): what the page's script needs to place it and show the results (never the answer).
  const tzBoot = tz ? {
    seasonId: tz.seasonId, api: API_BASE, layout: 'photo_cards_v2', options: tz.options.map(o => ({ key: o.key, emoji: o.emoji, label: o.label })),
    s: { guessed: T.trGuessed ?? JOIN_STRINGS.en.trGuessed, yourGuess: t('trYourGuess'), unlockAt: T.trUnlockAt ?? JOIN_STRINGS.en.trUnlockAt,
         total: T.trTotal ?? JOIN_STRINGS.en.trTotal, invalid: t('trEmailInvalid'), failed: t('trEmailFailed'), note: t('trEmailOrNote') },
  } : null
  // The first card's photo is preloaded (2026-12-13).
  const firstCard = tz ? (() => { const cc = [...String(tz.options[0]?.emoji || '')].map(c => c.codePointAt(0) - 0x1F1E6).filter(n => n >= 0 && n < 26).map(n => String.fromCharCode(97 + n)).join(''); return ['vn', 'jp', 'mx'].includes(cc) ? cc : null })() : null
  const boot = { pixel: pv ? null : (pixelId || null), consent: !!(pixelId && CONSENT_COUNTRIES.has(country)), locale, sections: sections.length, share, tz: tzBoot, bonus: !!gb, preview: pv, store: STORE_OPEN }
  return `<!doctype html>
<html lang="${esc(locale)}"${locale === 'ar' ? ' dir="rtl"' : ''}>
<head>
<meta charset="utf-8" />
<script>${JOIN_ERROR_SCRIPT}</script>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
<meta name="robots" content="noindex" />
<meta name="theme-color" content="#0E2F33" />
<title>${esc(prize.title || 'Hilads')} · Hilads</title>
<meta name="description" content="${esc(condition || t('tagline'))}" />
<meta property="og:type" content="website" />
<meta property="og:title" content="${esc(prize.title || 'Hilads')}" />
<meta property="og:description" content="${esc(condition || t('tagline'))}" />
<meta property="og:image" content="${esc(hero?.url || `${SITE}/og/og-default.png`)}" />
<meta property="og:url" content="${SITE}/join" />
<meta name="twitter:card" content="summary_large_image" />
<link rel="icon" href="/logo/icon.svg" />
${hero ? `<link rel="preload" as="image" href="${esc(opt(hero.url, 828))}" fetchpriority="high" />` : ''}
${firstCard ? `<link rel="preload" as="image" type="image/webp" imagesrcset="/teaser/join/${firstCard}-600.webp 600w, /teaser/join/${firstCard}-1200.webp 1200w" imagesizes="${CARD_SIZES}" fetchpriority="high" />` : ''}
${tz ? `<link rel="preconnect" href="${API_BASE}" crossorigin /><link rel="dns-prefetch" href="${API_BASE}" />` : ''}<link rel="preconnect" href="https://fonts.googleapis.com" /><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@500;600;700;800&display=swap" media="print" onload="this.media='all'" />
<style>
:root{--ground:#FBF5EE;--card:#fff;--ink:#2A1C13;--muted:#6F5B4D;--line:#EADCCD;--terra:#C24A38;--peach:#FFE6D8;--peach-ink:#8A3A12;--cta:#E86520;--gold:#D9AE52;--night:#0E2F33}
*{box-sizing:border-box}html,body{margin:0;height:100%}
body{font-family:'Be Vietnam Pro',system-ui,-apple-system,sans-serif;color:var(--ink);background:#E9DFD4;-webkit-font-smoothing:antialiased}
.ico{display:inline-block;vertical-align:-3px;flex:none}
.page{position:relative;max-width:480px;height:100svh;margin:0 auto;overflow-y:auto;scroll-snap-type:y proximity;background:var(--ground);overscroll-behavior:contain}
.bars{position:fixed;top:0;left:50%;transform:translateX(-50%);width:min(480px,100%);display:flex;gap:4px;padding:10px 14px 16px;z-index:20;pointer-events:none;
  background:linear-gradient(180deg,var(--night) 0,var(--night) 17px,rgba(14,47,51,0) 100%)}
.bars.light{background:linear-gradient(180deg,var(--ground) 0,var(--ground) 17px,rgba(251,245,238,0) 100%)}
.bars i{flex:1;height:3px;border-radius:2px;background:rgba(255,255,255,.35);overflow:hidden;transition:background .2s}
.bars i b{display:block;height:100%;width:0;background:#fff}
.bars.light i{background:rgba(194,74,56,.18)}.bars.light i b{background:var(--terra)}
.slide{position:relative;min-height:100svh;scroll-snap-align:start;padding:56px 20px 28px;display:flex;flex-direction:column;justify-content:center;gap:14px}
.slide.long,.slide.last{justify-content:flex-start}
h1,h2,h3{margin:0;letter-spacing:-.01em}h2{font-size:26px;line-height:1.15;font-weight:800}h3{font-size:19px;line-height:1.25;font-weight:800}
p{margin:0;line-height:1.5}.center{text-align:center}.sub{color:var(--muted);font-size:15px}
.hero{color:#fff;justify-content:flex-end;padding-bottom:22px;background:var(--night)}
.hero-bg{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
.hero-shade{position:absolute;inset:0;background:linear-gradient(180deg,rgba(8,30,33,.55) 0%,rgba(8,30,33,.05) 30%,rgba(8,30,33,.55) 55%,rgba(6,24,27,.94) 100%)}
.hero-in{position:relative;display:flex;flex-direction:column;gap:12px}
.brand{position:absolute;top:28px;left:20px;display:flex;align-items:center;gap:8px;font-size:20px}
.kicker{display:inline-flex;align-items:center;gap:6px;color:#FFD36B;font-weight:800;font-size:13px;letter-spacing:.12em}
.hero h1{font-size:44px;line-height:1.02;font-weight:800;text-shadow:0 2px 12px rgba(0,0,0,.35)}
.lead{display:flex;gap:8px;align-items:flex-start;font-weight:800;font-size:17px}.lead .ico{color:#FFD36B;margin-top:2px}
.cond{font-size:15px;color:rgba(255,255,255,.92)}
.tzh{justify-content:flex-start;padding-top:28px;min-height:0;padding-bottom:16px}
.doc{background:var(--night)}.doc .page{height:auto;min-height:100svh;overflow:visible;scroll-snap-type:none;overscroll-behavior:auto;background:var(--night)}.doc .slide{scroll-snap-align:none}
/* The teaser's first page (2026-12-10, owner: direction A): three tilted postcards with "?" stickers, a dotted plane
   path to the start stamp (inside the stage, never cut by an edge), the headline's key word under a yellow marker. */
.tz-strip{position:relative;flex:0 0 auto;height:clamp(88px,15svh,128px);margin-right:58px}
.tz-strip .tz-pm{position:absolute;right:-64px;top:50%;margin-top:-38px;z-index:3}
.tz-pm.is-md{width:76px;height:76px}.tz-pm.is-md>span{width:68px;height:68px}.tz-pm.is-md i{font-size:9px}.tz-pm.is-md i.d{font-size:15px}
.tz-below{display:flex;flex-direction:column;gap:10px;margin-top:14px;padding-top:16px;border-top:1px solid rgba(255,255,255,.14)}
.tz-brand{display:flex;align-items:center;gap:8px;font-size:17px}.tz-brand .kicker{margin-left:auto;font-size:11.5px}
.tz-cards{position:absolute;inset:0;display:grid;grid-template-columns:repeat(3,1fr);gap:6px}
.tz-cards>span{position:relative;padding:4px;background:#fff;border-radius:6px;box-shadow:0 4px 12px rgba(0,0,0,.35);animation:tzw .6s cubic-bezier(.3,1.4,.5,1) both}
.tz-cards img{display:block;width:100%;height:100%;object-fit:cover;border-radius:2px;background:#E9DDD0}
.tz-cards>span:nth-child(2){animation-delay:.08s}.tz-cards>span:nth-child(3){animation-delay:.16s}
.tz-cards i{position:absolute;right:-5px;bottom:-5px;width:24px;height:28px;border-radius:7px;background:#FFD84A;color:#2B1A12;display:grid;place-items:center;font-style:normal;font-weight:900;font-size:17px;box-shadow:0 1px 3px rgba(0,0,0,.3);transform:rotate(-5deg)}
@keyframes tzw{0%{opacity:0;transform:translateY(10px) scale(.94)}100%{opacity:1;transform:none}}
@media (prefers-reduced-motion:reduce){.tz-cards>span{animation:none}}
.tz-pm{display:grid;place-items:center;border-radius:50%;border:2.5px solid #C2410C;background:rgba(255,255,255,.96);color:#C2410C;transform:rotate(-12deg);box-shadow:0 2px 8px rgba(0,0,0,.25)}
.tz-pm>span{display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;border-radius:50%;border:1.2px dashed #C2410C;overflow:hidden}
.tz-pm i{display:block;font-style:normal;white-space:nowrap;overflow:hidden;line-height:1.22;font-weight:800;letter-spacing:.03em;width:68%;font-size:10px}
.tz-pm i.d{width:86%;font-size:17px;font-weight:900}
.tz-pm.is-lg{width:86px;height:86px}.tz-pm.is-lg>span{width:77px;height:77px}
.tz-pm.is-xl{width:132px;height:132px;margin:0 auto 6px}.tz-pm.is-xl>span{width:120px;height:120px}.tz-pm.is-xl i{font-size:15px}.tz-pm.is-xl i.d{font-size:27px}
.tz-mark{background:linear-gradient(100deg,transparent 1%,#FFD84A 3%,#FFD84A 97%,transparent 99%) 0 60%/100% 82% no-repeat;color:#0E2F33;padding:0 4px;margin:0 -2px;-webkit-box-decoration-break:clone;box-decoration-break:clone}
.tzget{background:var(--night);color:#fff;justify-content:flex-start;gap:14px;padding-top:8px;min-height:0;padding-bottom:calc(28px + env(safe-area-inset-bottom))}
.bp{position:relative;padding:6px;border-radius:24px;box-shadow:0 12px 28px rgba(0,0,0,.4),0 2px 6px rgba(0,0,0,.25);
  background:repeating-linear-gradient(135deg,#C2410C 0 12px,#FFF8F1 12px 24px,#1F4E79 24px 36px,#FFF8F1 36px 48px)}
.bp-in{position:relative;background:#FFF8F1;color:#2B1A12;border-radius:20px}
.bp-top{padding:14px 16px 14px;display:flex;flex-direction:column;gap:12px}
.bp-label{display:flex;align-items:center;gap:6px;font-size:11px;font-weight:800;letter-spacing:.12em;color:#1F4E79}
.bp-route{display:flex;align-items:flex-end;gap:10px}
.bp-end{display:flex;flex-direction:column;gap:2px;min-width:0}.bp-end small,.bp-bot small{font-size:10.5px;font-weight:800;letter-spacing:.1em;color:#1F4E79}
.bp-end b{font-size:19px;font-weight:800;line-height:1.15}
.bp-to{align-items:flex-end;text-align:right}
.bp-line{flex:1;display:flex;align-items:center;gap:6px;padding-bottom:8px;min-width:40px;color:#1F4E79}.bp-line i{flex:1;border-top:2px dashed #C9B8A8}
.bp-q{display:flex;gap:4px}.bp-q i{width:26px;height:30px;border-radius:6px;background:#C2410C;color:#fff;display:grid;place-items:center;font-style:normal;font-weight:900;font-size:17px}
.bp-tear{position:relative;height:0;border-top:2px dashed #C9B8A8;margin:0 16px}
.bp-tear::before,.bp-tear::after{content:'';position:absolute;top:-12px;width:22px;height:22px;border-radius:50%;background:var(--night)}
.bp-tear::before{left:-33px}.bp-tear::after{right:-33px}
.bp-bot{display:flex;justify-content:space-between;gap:12px;padding:12px 16px 14px}.bp-bot div{display:flex;flex-direction:column;gap:2px}.bp-bot .r{text-align:right}
.bp-bot b{font-size:16px;font-weight:800}
.get-h{font-size:27px;line-height:1.12;margin-top:6px}
.get-sub{color:rgba(255,255,255,.85);font-size:16px;font-weight:600}
.get-l{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:8px}
.get-l li{display:flex;align-items:center;gap:10px;font-size:16px;font-weight:700}.get-l .ico{color:#FFD84A}
.tzget .cta{margin-top:4px}
.get-badges{padding:0}.get-badges .badge img{height:44px}
.is-ios .get-badges [data-cta=playstore],.is-android .get-badges [data-cta=appstore]{display:none}
.tzget .desk p{color:rgba(255,255,255,.8)}
.get-small{color:rgba(255,255,255,.7);font-size:13px;text-align:center}
.get-clue{display:flex;gap:8px;align-items:center;justify-content:center;font-size:14px;color:rgba(255,255,255,.85)}
.get-foot{text-align:center;font-size:13px}.get-foot a{color:rgba(255,255,255,.7);text-decoration:underline}
.tz-foot{font-size:14px}.tz-foot a{color:#6E5D4E;text-decoration:underline}
.tzh h1.tz-h{font-size:34px;line-height:1.08;margin-top:6px}
.tz-q{font-size:26px;font-weight:800;margin-top:4px}
.tz-tap{margin:-6px 0 0;font-size:16px;font-weight:700;color:#FFD84A}
.tz-opts{display:grid;gap:10px}
/* The options read as buttons (2026-12-12, owner): a soft shadow and a darker bottom edge, an orange arrow in a circle,
   a lift one after the other on load, pressed in and orange on tap, a spinner after half a second. */
.tz-opt{display:flex;align-items:center;gap:12px;min-height:56px;padding:0 10px 0 16px;border-radius:16px;background:#fff;color:#241A12;font-weight:800;font-size:18px;text-decoration:none;
  box-shadow:0 3px 0 #CDBBA9,0 6px 14px rgba(0,0,0,.28);transition:transform .1s ease,box-shadow .1s ease,background-color .1s ease,color .1s ease;-webkit-tap-highlight-color:transparent;animation:tzlift .3s ease-out both}
.tz-opt:nth-child(1){animation-delay:.45s}.tz-opt:nth-child(2){animation-delay:.6s}.tz-opt:nth-child(3){animation-delay:.75s}
@keyframes tzlift{0%,100%{transform:translateY(0)}50%{transform:translateY(-5px)}}
.tz-opt .e{font-size:26px}.tz-opt .l{flex:1;min-width:0}
.tz-opt .go{position:relative;flex:none;width:32px;height:32px;border-radius:50%;background:#FFE6D8;color:#E86520;display:grid;place-items:center}
.tz-opt .spin{display:none;position:absolute;inset:7px;border-radius:50%;border:2.5px solid rgba(255,255,255,.4);border-top-color:#fff;animation:tzspin .7s linear infinite}
@keyframes tzspin{to{transform:rotate(360deg)}}
.tz-opt:active,.tz-opt.is-on{transform:translateY(3px);box-shadow:0 0 0 #CDBBA9,0 2px 6px rgba(0,0,0,.25);background:#E86520;color:#fff;animation:none}
.tz-opt:active .go,.tz-opt.is-on .go{background:rgba(255,255,255,.22);color:#fff}
.tz-opt.is-wait .go .ico{visibility:hidden}.tz-opt.is-wait .spin{display:block}
.tz-opt:focus-visible{outline:3px solid #FFD36B;outline-offset:2px}
@media (prefers-reduced-motion:reduce){.tz-opt{animation:none;transition:none}.tz-opt .spin{animation-duration:1.6s}}
.tz-note{color:rgba(255,255,255,.78);font-size:13px}
.tz-clues{border-top:1px solid rgba(255,255,255,.15);padding-top:10px;font-size:14px;color:rgba(255,255,255,.9)}.tz-clues b{display:block;color:#fff;margin-bottom:4px}.tz-clues ol{margin:0;padding-left:20px}
.gated .cta,.gated .cta2,.gated #sticky{display:none!important}
.gate{margin-top:10px;padding:14px 16px;border-radius:16px;background:rgba(15,8,4,.55);color:#fff;text-align:center}.gate p{margin:6px 0 0;font-size:15px;opacity:.9}
.gate button{margin-top:8px;min-height:44px;padding:0 16px;border:0;border-radius:999px;background:#fff;color:#241A12;font-weight:800;font-size:15px;cursor:pointer}
.cta{display:flex;align-items:center;justify-content:center;gap:10px;min-height:56px;padding:0 24px;border-radius:999px;background:var(--cta);color:#fff;font-weight:800;font-size:19px;text-decoration:none;box-shadow:0 6px 16px rgba(226,99,28,.32);margin-top:6px}
.cta:active{filter:brightness(.94);transform:scale(.98)}
.cue{display:flex;flex-direction:column;align-items:center;gap:2px;margin-top:10px;font-size:12px;font-weight:800;letter-spacing:.2em;text-transform:uppercase;opacity:.9;transition:opacity .3s}
.cue .ico{animation:bob 1.6s ease-in-out infinite}.cue.gone{opacity:0}
@keyframes bob{0%,100%{transform:translateY(0)}50%{transform:translateY(6px)}}
@media (prefers-reduced-motion:reduce){.cue .ico{animation:none}.cta{transition:none}}
.credit{position:absolute;right:10px;bottom:6px;font-size:11px;color:rgba(255,255,255,.75)}
.card{background:var(--card);border:1px solid var(--line);border-radius:20px;padding:16px;box-shadow:0 3px 10px rgba(90,52,24,.07)}
.ex-top{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}.ex-date{font-size:13px;font-weight:700;color:var(--muted)}
/* The prize's length, one big gold digit beside its words (2026-12-04, mockup hilads_join_vii B). */
.vii{display:flex;align-items:center;gap:14px;margin:4px 0 2px}
.vii b{font-size:84px;line-height:.78;font-weight:800;color:#FFC93C;text-shadow:0 3px 14px rgba(0,0,0,.4);font-variant-numeric:lining-nums}
.vii span{font-size:19px;font-weight:800;line-height:1.2;text-shadow:0 2px 10px rgba(0,0,0,.4)}.vii small{display:block;font-size:15px;font-weight:600;opacity:.92;margin-top:2px}
.chip{align-self:flex-start;display:inline-block;background:var(--peach);color:var(--peach-ink);border-radius:999px;padding:4px 12px;font-size:13px;font-weight:800}
.ex{display:flex;flex-direction:column;gap:12px}
.ex-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}
.ex-grid figure{margin:0;border-radius:14px;overflow:hidden;background:var(--card);border:1px solid var(--line)}
.ex-grid figure>img{display:block;width:100%;aspect-ratio:1;object-fit:cover;background:#F3EAE0}
.ex-grid figcaption{display:flex;flex-wrap:wrap;align-items:center;gap:4px;padding:6px 8px;font-size:13px;font-weight:800}
.ex-grid figcaption em{flex-basis:100%;font-style:normal;font-weight:600;color:var(--muted)}
.flag{border-radius:2px;box-shadow:0 0 0 1px rgba(0,0,0,.08)}
.more{align-self:center;display:inline-flex;align-items:center;gap:6px;min-height:44px;color:var(--terra);font-weight:800;text-decoration:none}
.seat-badge{flex:none;width:64px;height:64px;border-radius:16px;background:var(--peach);color:var(--terra);display:flex;flex-direction:column;align-items:center;justify-content:center}
.seat-badge b{font-size:24px;line-height:1}.seat-badge span{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.06em}
.cond-light{color:var(--ink)!important;font-weight:700}
.steps{list-style:none;margin:6px 0 0;padding:0;display:flex;flex-direction:column;gap:16px}
.steps li{display:flex;gap:12px}.steps i{flex:none;width:32px;height:32px;border-radius:16px;background:var(--peach);color:var(--terra);font-style:normal;font-weight:800;display:grid;place-items:center}
.steps i.gold{background:var(--gold);color:#2A1C13}.steps b{font-size:17px}.steps p{color:var(--muted);font-size:15px;margin-top:2px}
.note{display:flex;gap:6px;align-items:flex-start;color:var(--muted);font-size:14px;font-weight:600}
.days{list-style:none;margin:4px 0 0;padding:0 0 0 18px;border-left:2px solid var(--line);display:flex;flex-direction:column;gap:22px}
.days li{position:relative}.days li::before{content:'';position:absolute;left:-25px;top:8px;width:10px;height:10px;border-radius:5px;background:var(--cta)}
.days figure{margin:0 0 10px;position:relative;border-radius:16px;overflow:hidden;background:#F3EAE0}
.days figure img{display:block;width:100%;aspect-ratio:16/9;object-fit:cover}
.days figure small{position:absolute;right:8px;bottom:6px;font-size:11px;color:#fff;text-shadow:0 1px 3px rgba(0,0,0,.6)}
.dayn{display:block;color:var(--terra);font-weight:800;font-size:13px;text-transform:uppercase;letter-spacing:.06em}.days p{color:var(--muted);font-size:15px;margin-top:2px}
.polaroid{align-self:center;background:#fff;padding:10px 10px 28px;border-radius:6px;transform:rotate(-3deg);box-shadow:0 10px 24px rgba(90,52,24,.2)}
.polaroid img{display:block;width:200px;height:240px;object-fit:cover;border-radius:3px}
.quote{font-size:16px;line-height:1.55}.sign{color:var(--terra);font-weight:800;font-style:italic}
.gift{display:flex;gap:10px;align-items:flex-start;background:var(--peach);color:var(--peach-ink);border-radius:16px;padding:12px 14px;font-weight:800;font-size:15px}
.badges{display:flex;flex-wrap:wrap;justify-content:center;gap:10px 14px;padding:4px 0}.badge{display:block;padding:6px;line-height:0}.badge img{height:48px;width:auto}
.desk{display:none;text-align:center;gap:8px;flex-direction:column;align-items:center}.desk p{color:var(--muted);font-size:15px}
.qr{width:168px;height:168px;background:#fff;border-radius:16px;padding:10px;border:1px solid var(--line)}.qr svg{width:100%;height:100%;display:block}
.is-desktop .desk{display:flex}
.foot{margin:10px -20px -28px;padding:18px 20px calc(18px + env(safe-area-inset-bottom));background:var(--night);display:flex;flex-direction:column;gap:12px}
.foot nav{text-align:center;font-size:13px;color:#FFD36B;line-height:2}.foot nav a{color:#FFD36B;font-weight:700;text-decoration:none;padding:6px 2px}
/* Photo sections (the short ones): the photo full bleed, a dark shade under the text, titles and short lines in
   white; numbers, stats and photos on a white card. Bottom room for the sticky CTA. */
.slide,.slide.hero{padding-bottom:calc(var(--st-h,96px) + 16px)}.slide.last{padding-bottom:28px}
.doc .slide.hero.tzh{padding-bottom:16px}.doc .slide.tzget{padding-bottom:calc(28px + env(safe-area-inset-bottom))}
.photo{color:#fff;justify-content:flex-end;background:var(--night)}
.photo .bg{position:absolute;inset:0;overflow:hidden;background:var(--night)}
.photo .bg img{width:100%;height:100%;object-fit:cover;display:block}
.bg-shade{position:absolute;inset:0;background:linear-gradient(180deg,rgba(8,30,33,.45) 0%,rgba(8,30,33,.4) 14%,rgba(8,30,33,.8) 34%,rgba(6,24,27,.93) 60%,rgba(6,24,27,.97) 100%)}
.photo>*:not(.bg){position:relative}
/* Short screens: the text climbs over the top of the photo, so the shade covers it all. */
@media (max-height:740px){.bg-shade{background:linear-gradient(180deg,rgba(8,30,33,.72) 0%,rgba(8,30,33,.78) 40%,rgba(6,24,27,.93) 75%,rgba(6,24,27,.97) 100%)}}
.photo h2{color:#fff;text-shadow:0 2px 10px rgba(0,0,0,.35)}.photo .sub{color:rgba(255,255,255,.92)}
.photo .card{color:var(--ink)}
.credit.top{position:absolute!important;top:22px;right:12px;bottom:auto;font-size:11px;color:rgba(255,255,255,.8);text-shadow:0 1px 3px rgba(0,0,0,.6)}
.prize-badge{align-self:flex-start;display:inline-flex;align-items:center;gap:6px;background:var(--gold);color:#2A1C13;border-radius:999px;padding:5px 12px;font-weight:800;font-size:13px}
.photo .steps b{color:#fff}.photo .steps p{color:rgba(255,255,255,.9)}
.photo .steps i{background:rgba(255,255,255,.18);color:#fff;border:1.5px solid rgba(255,255,255,.5)}
.photo .steps i.gold{background:var(--gold);color:#2A1C13;border-color:var(--gold)}
.seats{display:flex;flex-direction:column;gap:12px}.seats-row{display:flex;gap:12px;align-items:flex-start}
.meter-below{font-size:15px;line-height:1.4;color:var(--ink);font-weight:600}
.pts{background:rgba(255,255,255,.96);color:var(--ink);border-radius:16px;padding:0 14px}
.pts summary{cursor:pointer;font-weight:800;font-size:15px;padding:12px 0;list-style:none;display:flex;justify-content:space-between;align-items:center}
.pts summary::-webkit-details-marker{display:none}.pts summary::after{content:'+';font-size:20px;font-weight:700}.pts[open] summary::after{content:'–'}
.pts table{width:100%;border-collapse:collapse;font-size:14px}.pts td{padding:8px 0;border-top:1px solid rgba(0,0,0,.08);vertical-align:top}
.pts td:last-child{text-align:right;font-weight:800;white-space:nowrap;padding-left:10px}
.pts p{font-size:13px;line-height:1.4;margin:8px 0;color:var(--muted)}.pts p:last-child{margin-bottom:12px}
.join-by{display:flex;gap:8px;align-items:flex-start;font-size:15px;font-weight:700;color:#fff;background:rgba(0,0,0,.35);border-radius:14px;padding:10px 12px}
.seats-row h3{font-size:17px}.seats-row p{color:var(--muted);font-size:14px;margin-top:2px}
.seat-badge{width:64px;height:64px;gap:2px}
.meter{height:10px;border-radius:5px;background:#F3EAE0;overflow:hidden}.meter i{display:block;height:100%;background:var(--cta);border-radius:5px}
.meter-line{font-weight:800;font-size:15px}
.meter-sub{font-size:14px;font-weight:700;color:var(--muted)}
.cta2{display:flex;align-items:center;justify-content:center;gap:10px;min-height:52px;padding:0 20px;border-radius:999px;border:2px solid var(--cta);background:#fff;color:var(--terra);font:inherit;font-weight:800;font-size:17px;cursor:pointer}
.cta2:active{transform:scale(.98)}
.share-note{color:var(--muted);font-size:13px;text-align:center;line-height:1.4}
.share-done{color:var(--terra);font-size:14px;font-weight:800;text-align:center;min-height:0}.share-done:empty{display:none}
.sticky{position:fixed;left:50%;bottom:0;transform:translate(-50%,120%);width:min(480px,100%);padding:10px 16px calc(12px + env(safe-area-inset-bottom));z-index:15;
  transition:transform .25s ease;pointer-events:none}
.sticky.on{transform:translate(-50%,0);pointer-events:auto}.sticky .cta{margin:0}
.sticky{padding-top:22px;background:linear-gradient(180deg,rgba(14,47,51,0) 0,var(--night) 20px)}
.sticky.light{background:linear-gradient(180deg,rgba(251,245,238,0) 0,var(--ground) 20px)}
@media (prefers-reduced-motion:reduce){.sticky{transition:none}}
.consent{position:fixed;left:50%;top:22px;transform:translateX(-50%);width:min(456px,calc(100% - 24px));background:#fff;color:var(--ink);border-radius:16px;padding:12px 14px;box-shadow:0 10px 22px rgba(90,52,24,.25);z-index:30;display:flex;align-items:center;gap:10px;font-size:13px;line-height:1.35}
.consent[hidden]{display:none}.consent p{flex:1}.consent div{display:flex;gap:6px;flex:none}
.consent button{min-height:44px;padding:0 12px;border-radius:999px;border:1.5px solid var(--peach);background:#fff;color:var(--terra);font:inherit;font-weight:800}
.consent button.ok{background:var(--cta);border-color:var(--cta);color:#fff}
@media (min-width:700px){body{display:block}}
/* /join's first screen while a teaser runs (2026-12-13, owner, layout one_screen_v1): one screen, the only action a
   destination. Raised keys (cream, a hard dark edge), pressed down on touch, the ring filled once chosen; the ghost tap
   1.5 s after load until the first touch (never under reduced motion). Nothing below before a guess. */
.doc .slide.hero.tz1{min-height:100vh;min-height:100svh;justify-content:flex-start;gap:0;padding:0 20px calc(14px + env(safe-area-inset-bottom))}
/* Photo cards (2026-12-13, owner, photo_cards_v2): before a guess the first screen is exactly one screen high and the
   three cards share all the height between the instruction and the last line (a third each, 14 px apart, 96 px at least). */
.doc.tz-pre .slide.hero.tz1{height:100vh;height:100dvh;min-height:0;overflow:hidden}
.tz-top{flex:none;margin-top:6px;display:flex;align-items:center;justify-content:space-between;min-height:44px}
.tz-word{display:flex;align-items:center;gap:8px;font-size:19px}
.tz-getapp{display:inline-flex;align-items:center;gap:6px;min-height:44px;padding:0 14px;border:1.5px solid #FFD84A;border-radius:999px;color:#FFD84A;font-weight:800;font-size:14px;text-decoration:none;white-space:nowrap}
.tz-getapp:active{background:rgba(255,216,74,.15)}
.tz-pill{flex:none;align-self:flex-start;margin-top:10px;background:#FFD84A;color:#2B1A12;border-radius:999px;padding:5px 12px;font-size:11.5px;font-weight:800;letter-spacing:.08em;line-height:1.3}
.tz1 h1.tz-h{flex:none;font-size:28px;line-height:1.14;margin-top:12px;font-weight:800}
.tz1 .tz-tap{flex:none;display:flex;align-items:center;gap:8px;margin:12px 0 0;font-size:16px;font-weight:800;color:#FFD84A}
.tz-keys{flex:1 1 auto;min-height:0;display:grid;grid-template-rows:repeat(3,minmax(84px,1fr));gap:14px;margin-top:14px;padding-bottom:5px}
.tz-key{appearance:none;-webkit-appearance:none;border:0;margin:0;font:inherit;width:100%;min-height:0;display:flex;flex-direction:column;padding:6px;border-radius:20px;background:#FFF8F1;color:#2B1A12;text-align:start;cursor:pointer;
  box-shadow:0 5px 0 #0A1F1E;transition:transform .08s ease,box-shadow .08s ease;-webkit-tap-highlight-color:transparent;touch-action:manipulation}
.tz-photo{position:relative;flex:1 1 auto;min-height:0;border-radius:15px;overflow:hidden;background:#E9DDD0;display:grid;place-items:center}
/* The photo fills its box in both layouts (2026-12-15): absolutely placed, so the side-by-side box (height from the row)
   never shows its beige above an image sized by its own ratio. */
.tz-photo picture{display:contents}.tz-photo img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:var(--ps,50% 50%);display:block}.tz-photo i{font-style:normal;font-size:34px}
.tz-krow{flex:none;height:48px;display:flex;align-items:center;justify-content:space-between;gap:10px;padding:0 6px 0 8px}
.tz-krow b{font-size:22px;font-weight:800;line-height:1.1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.tz-ring{flex:none;width:28px;height:28px;border-radius:50%;border:2.5px solid #C2410C;display:grid;place-items:center;color:transparent}
.tz-key:active,.tz-key.is-down{transform:translateY(4px);box-shadow:0 1px 0 #0A1F1E}
.tz-key.is-chosen .tz-ring{background:#C2410C;color:#fff}
.tz-key:focus-visible{outline:3px solid #FFD84A;outline-offset:3px}
/* Ghost tap (2026-12-15, owner, anim ghost_tap_v1): the keys press down one after the other as if tapped, the ring
   tinted (never the solid fill and check of a real choice). Transform and box-shadow only (the ring's tint aside). */
.tz-ring{transition:background-color .12s ease}
.tz-key.ghost{transform:translateY(4px);box-shadow:0 1px 0 #0A1F1E;transition-duration:.12s}
.tz-key.ghost .tz-ring{background:#F6C9B4}
.tz1 .tz-note{flex:none;margin-top:auto;padding-top:12px;text-align:center;font-size:13px;color:rgba(255,255,255,.78)}
@media (prefers-reduced-motion:reduce){.tz-key,.tz-ring{transition:none}}
/* A short screen: the headline shrinks first (24, then 21 px with tighter spacing), then the gaps; never the cards. */
.fit1 .tz1 h1.tz-h{font-size:24px}.fit2 .tz1 h1.tz-h{font-size:21px;margin-top:8px}.fit2 .tz-pill{margin-top:6px}.fit2 .tz1 .tz-tap{margin-top:8px}
.fit3 .tz-keys{gap:10px;margin-top:10px}.fit3 .tz1 .tz-note{padding-top:8px}
/* Under 620 px high (2026-12-13): a 24 px headline and tighter gaps from the start; the pill goes (fitp) only when the
   cards would fall under 84 px. */
@media (max-height:619px){.tz1 h1.tz-h{font-size:24px;margin-top:8px}.tz-pill{margin-top:6px}.tz1 .tz-tap{margin-top:8px}.tz-keys{gap:10px;margin-top:10px}.tz1 .tz-note{padding-top:8px}.tz-top{margin-top:2px}}
.fitp .tz-pill{display:none}
/* Cards under 170 px high (measured, tzrow): side by side, the photo on the left (45%, full inner height, radius 12),
   the name and the ring on the right. 170 px and more: stacked, photo on top. */
.tzrow .tz-key{flex-direction:row;align-items:stretch;gap:10px}
.tzrow .tz-photo{flex:none;width:45%;height:auto;border-radius:12px}
.tzrow .tz-photo img{object-position:var(--pr,50% 50%)}
.tzrow .tz-krow{flex:1 1 auto;height:auto;min-width:0;padding:0 6px 0 2px}
.tzrow .tz-krow b{font-size:20px}
/* After the guess the cards collapse to compact rows (about 64 px: a small photo, the name, the ring). */
.doc.tz-post .slide.hero.tz1{min-height:0}
.tz-post .tz-keys{display:flex;flex-direction:column;gap:10px;padding-bottom:0}
.tz-post .tz-key{flex-direction:row;align-items:center;gap:12px;height:64px;padding:6px 8px 6px 6px;border-radius:16px}
.tz-post .tz-photo{flex:none;width:72px;height:52px;border-radius:11px}
.tz-post .tz-krow{flex:1;height:auto;min-width:0;padding:0}
.tz-post .tz-krow b{font-size:19px}
/* Before a guess nothing is below the first screen. */
.tz-pre .tz-after,.tz-pre #get{display:none}.tz-pre.tz-desk-get #get{display:flex}
.tz-after{background:var(--night);color:#fff;padding:22px 20px 6px;display:flex;flex-direction:column;gap:14px}
.tz-ghead{font-size:24px;line-height:1.2;font-weight:800;scroll-margin-top:16px;outline:none}
.tz-res{display:flex;flex-direction:column;gap:8px}
.tz-kick{font-size:12px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:#FFD84A}
#tz-rows{display:flex;flex-direction:column;gap:8px}
.tz-row{position:relative;display:flex;align-items:center;justify-content:space-between;gap:10px;min-height:44px;padding:0 14px;border-radius:12px;background:rgba(255,255,255,.1);overflow:hidden;font-weight:700}
.tz-row i{position:absolute;left:0;top:0;bottom:0;width:0;background:rgba(255,216,74,.28);transition:width .7s cubic-bezier(.2,.8,.2,1)}
/* Instant after-guess state (2026-12-15, owner): the bars wait with a soft shimmer, then grow to the real percentages. */
.tz-row.is-wait::before{content:'';position:absolute;inset:0;background:linear-gradient(90deg,rgba(255,255,255,0),rgba(255,255,255,.13),rgba(255,255,255,0));transform:translateX(-100%);animation:tzsh 1.3s ease-in-out infinite}
@keyframes tzsh{to{transform:translateX(100%)}}
.tz-gerr{display:block;width:100%;margin-top:4px;padding:10px 12px;border:0;border-radius:12px;background:rgba(255,120,90,.18);color:#FFD9CF;font:inherit;font-size:14px;font-weight:700;text-align:start;cursor:pointer}
.tz-gerr[hidden]{display:none}
@media (prefers-reduced-motion:reduce){.tz-row i{transition:none}.tz-row.is-wait::before{animation:none}}
.tz-row.is-mine{box-shadow:inset 0 0 0 2px #FFD84A}
.tz-row span,.tz-row b{position:relative}
.tz-unlock{color:rgba(255,255,255,.75);font-size:13px}.tz-unlock:empty{display:none}
.tz-mail{display:flex;flex-direction:column;gap:8px;align-items:center}
.tz-mail-link{appearance:none;border:0;background:none;color:rgba(255,255,255,.85);font:inherit;font-size:14px;font-weight:700;text-decoration:underline;min-height:44px;cursor:pointer}.tz-mail-link[hidden]{display:none}
.tz-mail-form{width:100%;display:flex;flex-direction:column;gap:6px}.tz-mail-form[hidden]{display:none}
.tz-mail-form label{font-weight:800;font-size:15px}
.tz-mail-row{display:flex;gap:8px}.tz-mail-row input{flex:1;min-width:0;min-height:48px;border-radius:12px;border:0;padding:0 12px;font:inherit;font-size:16px}
.tz-mail-row button{min-height:48px;padding:0 16px;border-radius:12px;border:2px solid #fff;background:none;color:#fff;font:inherit;font-weight:800;cursor:pointer}
.tz-mail-form small{font-size:13px;color:rgba(255,255,255,.75)}.tz-mail-form small.err{color:#FFB4A0}
.tz-mail-done{display:flex;gap:8px;align-items:center;font-weight:800}.tz-mail-done[hidden]{display:none}
/* After the guess (2026-12-13, owner): the store button pinned at the bottom, on a bar in the page's colour, hidden while
   the page's own button is on screen; the page keeps room for it. */
.tz-pin{display:none;position:fixed;left:50%;bottom:0;transform:translateX(-50%);width:min(480px,100%);padding:10px 16px calc(10px + env(safe-area-inset-bottom));background:var(--night);box-shadow:0 -6px 18px rgba(0,0,0,.3);z-index:15}
.tz-pin .cta{margin:0}.tz-post .tz-pin{display:block}.gated .tz-pin{display:none}
.st-wrap{position:fixed;inset:0;z-index:40;display:flex;align-items:flex-end;justify-content:center}.st-wrap[hidden]{display:none}
.st-back{position:absolute;inset:0;background:rgba(0,0,0,.5)}
.st-card{position:relative;width:min(480px,100%);box-sizing:border-box;background:#FFF8F1;color:#2B1A12;border-radius:20px 20px 0 0;padding:22px 20px calc(14px + env(safe-area-inset-bottom));display:flex;flex-direction:column;gap:12px}
.st-h{font-size:20px;line-height:1.3;font-weight:800}
.st-copy{width:100%;border:0;font-family:inherit;cursor:pointer;margin:4px 0 0}
.st-or{margin:6px 0 0;font-size:15px;line-height:1.35;color:#6E5D4E}
.st-step{margin:0;font-size:16px;line-height:1.4;font-weight:600}
.st-close{min-height:48px;border:0;background:none;color:#6E5D4E;font-family:inherit;font-size:16px;font-weight:700;cursor:pointer}
body.doc.tz-post{padding-bottom:calc(var(--pin-h,86px) + 12px)}
/* The early guess bonus (2026-12-14, owner): a yellow chip at the end of the instruction line before the guess; after
   it, a block in a yellow outline under the result: the title, the two steps (one done) and the deadline. */
.tz1 .tz-tap .tz-chip{margin-inline-start:auto;flex:none;background:#FFD84A;color:#2B1A12;border-radius:999px;padding:2px 8px;font-size:12px;font-weight:800;line-height:1.3;white-space:nowrap}
.tz1 .tz-tap span:not(.tz-chip){min-width:0}
.tz-bonus{border:2px solid #FFD84A;border-radius:16px;padding:14px 14px 12px;display:flex;flex-direction:column;gap:10px}
.tz-bonus-h{font-size:18px;line-height:1.25;font-weight:800;color:#FFD84A}
.tz-bonus-s{font-size:13px;line-height:1.35;color:rgba(255,255,255,.78)}
/* Step 2 as the store button itself (2026-12-19, owner): the pinned button's label and behaviour, full width in the
   block under step 1, then one line on the account. The pinned bar waits until this button is off screen. */
/* The block as a three-step checklist (2026-12-19, owner, docs/mockups/join-bonus-steps.html): 1 done, 2 = the store
   button itself, 3 still to do (dashed, not a button) carrying the points, so the points visibly go with the account. */
.tz-steps{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:8px}
.tz-st{display:flex;align-items:center;gap:10px;font-size:15px;font-weight:700;line-height:1.3;cursor:default}
.tz-sl{flex:1;min-width:0}
.tz-st1{min-height:40px;padding:0 6px}.tz-st1 .tz-sl{color:rgba(255,255,255,.78)}
.tz-si,.tz-sn{flex:none;width:26px;height:26px;box-sizing:border-box;border-radius:50%;display:grid;place-items:center;font-size:15px;font-weight:800;line-height:1}
.tz-si{background:#FFD84A;color:#2B1A12}
.tz-done{flex:none;background:rgba(255,255,255,.12);color:#FFD84A;border-radius:999px;padding:2px 9px;font-size:11px;font-weight:800;letter-spacing:.04em;text-transform:uppercase}
.tz-bonus .tz-scta{margin:0;width:100%;box-sizing:border-box;min-height:58px;border-radius:16px;justify-content:flex-start;gap:10px;padding:0 16px 0 12px;font-size:18px}
.tz-scta .tz-sn{background:#fff;color:#9A3A0C}.tz-scta .tz-sl{text-align:start}.tz-scta .ico{flex:none}
[dir=rtl] .tz-scta .ico{transform:scaleX(-1)}
.tz-st3{min-height:44px;box-sizing:border-box;border:1.5px dashed rgba(255,255,255,.6);border-radius:16px;padding:0 12px 0 10px;background:none;box-shadow:none}
.tz-st3 .tz-sn{border:2px solid rgba(255,255,255,.6);color:rgba(255,255,255,.78)}
.tz-pts{flex:none;background:#FFD84A;color:#2B1A12;border-radius:999px;padding:3px 10px;font-size:12.5px;font-weight:800;white-space:nowrap}
@media (max-width:380px){.tz-bonus{padding:14px 10px 12px}.tz-st,.tz-bonus .tz-scta{gap:8px}.tz-st1{padding:0 4px}.tz-st3{padding:0 6px 0 8px;gap:6px}.tz-bonus .tz-scta{padding:0 12px 0 10px}.tz-pts,.tz-done{padding-left:8px;padding-right:8px}}
.tz-pin{transition:transform .2s ease}.tz-post .tz-pin.off{transform:translate(-50%,120%);visibility:hidden;transition:transform .2s ease,visibility 0s .2s}
@media (prefers-reduced-motion:reduce){.tz-pin,.tz-post .tz-pin.off{transition:none}}
.pv-wait{visibility:hidden}
/* Under the pitch only the badge, the email fallback, the small print and the privacy link (2026-12-13). */
.tz-post .tzget .get-clue{display:none}
/* Each benefit on one line: 15 px on narrow screens. */
.get-l li span{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0}
@media (max-width:400px){.get-l li{font-size:15px}}
/* Short screens after the guess: a smaller result, thinner bars, and the pitch before the boarding pass. */
@media (max-height:739px){.tz-ghead{font-size:22px}.tz-row{min-height:34px}#tz-rows{gap:8px}
  .tzget .get-h,.tzget .get-sub,.tzget .get-l,.tzget .tz-founder{order:-1}.tzget .get-h{margin-top:0}.tz-post .tzget .bp{display:none}}
/* The founder (2026-12-15, owner): a round photo. After the guess a cream card like the option cards, under the three
   benefits; before it a small signature under the bottom line, only where the three cards still fit without a scroll. */
.tz-face{position:relative;flex:none;display:inline-block;width:24px;height:24px;border-radius:50%;overflow:hidden;background:#E9DDD0}
.tz-face img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;display:block}
.tz-face-l{width:72px;height:72px}
.tz-founder{background:#FFF8F1;color:#2B1A12;border-radius:20px;box-shadow:0 5px 0 #0A1F1E;padding:16px 16px 14px;text-align:start;display:flex;flex-direction:column;gap:10px;margin-bottom:5px}
.tz-fhead{display:flex;align-items:center;gap:14px}
.tz-founder h2{margin:0;font-size:18px;line-height:1.25;font-weight:800;color:#2B1A12}
.tz-founder p{margin:0;font-size:15px;line-height:1.55}
.tz-founder .tz-fsign{font-weight:800}
.tz1 .tz-sig{flex:none;display:flex;align-items:center;justify-content:center;gap:8px;padding-top:6px;font-size:12.5px;line-height:1.2;color:rgba(255,255,255,.78)}
.tz-post .tz-sig,.nosig .tz1 .tz-sig{display:none}
</style>
</head>
<body${gated || tz ? ` class="${[gated ? 'gated' : '', tz ? 'doc tz-pre' : '', pv ? 'pv-wait' : ''].filter(Boolean).join(' ')}"` : ''}>
${tz ? '' : `<div class="bars" id="bars" aria-hidden="true">${sections.map(() => '<i><b></b></i>').join('')}</div>`}
<main class="page" id="page">
${sections.join('\n')}
</main>
${tz ? `<div class="tz-pin" id="tz-pin" aria-hidden="true">${cta('sticky', gb ? t('tzBonusApp') : null)}</div>` : `<div class="sticky" id="sticky" aria-hidden="true">${cta('sticky')}</div>`}
<div class="st-wrap" id="st-sheet" hidden>
  <div class="st-back" data-st-close></div>
  <div class="st-card" role="dialog" aria-modal="true" aria-labelledby="st-h">
    <b class="st-h" id="st-h" data-android="${esc(t('stHAndroid'))}" data-ios="${esc(t('stHIos'))}">${esc(t('stHAndroid'))}</b>
    <button type="button" class="cta st-copy" id="st-copy" data-done="${esc(t('stCopied'))}">${esc(t('stCopy'))}</button>
    <p class="st-or">${esc(t('stOr'))}</p>
    <p class="st-step" id="st-step" data-tiktok="${esc(t('stTikTok'))}" data-instagram="${esc(t('stInsta'))}" data-other="${esc(t('stOther'))}"></p>
    <button type="button" class="st-close" data-st-close>${esc(t('stClose'))}</button>
  </div>
</div>
<div class="consent" id="consent" role="dialog" aria-live="polite" hidden><p>${esc(t('consentText'))} <a href="/privacy">${esc(t('privacy'))}</a></p><div><button type="button" id="c-no">${esc(t('consentDecline'))}</button><button type="button" class="ok" id="c-ok">${esc(t('consentAccept'))}</button></div></div>
<script>window.__JOIN=${JSON.stringify(boot).replace(/</g, '\\u003c')};</script>
<script>
(function(){
  (function(){var st=document.getElementById('sticky'),pg=document.getElementById('page');if(!st||!pg)return;
    var set=function(){pg.style.setProperty('--st-h',st.offsetHeight+'px')};set();
    if(window.ResizeObserver)new ResizeObserver(set).observe(st);else window.addEventListener('resize',set)})();
  // While a teaser runs (2026-12-12, owner) /join is one page that scrolls with the document (no inner scroller: the
  // suspect for the Reddit app's browser), no story bars, no pinned bar.
  var B=window.__JOIN||{},page=document.getElementById('page'),doc=document.body.classList.contains('doc'),sc=doc?(document.scrollingElement||document.documentElement):page,scEv=doc?window:page,bars=[].slice.call(document.querySelectorAll('#bars i b')),barBox=document.getElementById('bars');
  var secs=[].slice.call(document.querySelectorAll('.slide')),cue=document.querySelector('.cue');
  var ua=navigator.userAgent||'',isIOS=/iphone|ipad|ipod/i.test(ua)||(/Macintosh/.test(ua)&&'ontouchend' in document),isAndroid=/android/i.test(ua);
  document.documentElement.classList.add(isIOS?'is-ios':isAndroid?'is-android':'is-desktop');
  // Excluded countries: "I live elsewhere" brings the app buttons back.
  var ge=document.getElementById('gate-elsewhere');
  if(ge)ge.addEventListener('click',function(){document.body.classList.remove('gated');var g=document.getElementById('gate');if(g)g.hidden=true;});
  // The smart link: the store of this phone, else the last section (badges + QR).
  [].forEach.call(document.querySelectorAll('a.cta, a.tz-getapp'),function(a){ if(isIOS)a.href=a.dataset.ios; else if(isAndroid)a.href=a.dataset.android; });
  // PostHog, as on the other public pages.
  !function(t,e){var o,n,p,r;e.__SV||(window.posthog=e,e._i=[],e.init=function(i,s,a){function g(t,e){var o=e.split(".");2==o.length&&(t=t[o[0]],e=o[1]),t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}}(p=t.createElement("script")).type="text/javascript",p.async=!0,p.src=s.api_host.replace(".i.posthog.com","-assets.i.posthog.com")+"/static/array.js",(r=t.getElementsByTagName("script")[0]).parentNode.insertBefore(p,r);var u=e;for(void 0!==a?u=e[a]=[]:a="posthog",u.people=u.people||[],u.toString=function(t){var e="posthog";return"posthog"!==a&&(e+="."+a),t||(e+=" (stub)"),e},u.people.toString=function(){return u.toString(1)+".people (stub)"},o="init capture register register_once unregister getFeatureFlag isFeatureEnabled reloadFeatureFlags identify setPersonProperties reset get_distinct_id opt_in_capturing opt_out_capturing set_config".split(" "),n=0;n<o.length;n++)g(u,o[n]);e._i.push([i,s,a])},e.__SV=1)}(document,window.posthog||[]);
  posthog.init('phc_zz4Q6VJETesgBUkeKe8a9asUwbra9qGXgw4ff6zPTxLM',{api_host:'https://hi.hilads.live',ui_host:'https://eu.posthog.com',autocapture:false,capture_pageleave:false,disable_session_recording:true,disable_toolbar:true,opt_out_capturing_by_default:!!B.preview||/^(localhost|127\.)/.test(location.hostname)});
  var sp=new URLSearchParams(location.search),sup={};['utm_source','utm_medium','utm_campaign','utm_content','utm_term','fbclid','gclid','ttclid'].forEach(function(k){var v=sp.get(k);if(v)sup[k]=v;});
  // Every event carries the campaign, the in-app browser and the page (2026-12-12, the funnel table in Admin).
  sup.iab=window.__iab||'none';sup.surface='join';
  // The one-screen first page (2026-12-13): every event says so, to compare with before.
  if(B.tz)sup.layout=B.tz.layout;
  // The first screen's animation (2026-12-15, owner): guess rate before and after the ghost tap.
  if(B.tz)sup.anim='ghost_tap_v1';
  // The early guess bonus shown or not (2026-12-14, owner): guess and store-tap rates with and without it.
  if(B.tz)sup.bonus_shown=!!B.bonus;
  try{posthog.register(sup);}catch(e){}
  // Preview (?preview=bonus): nothing is captured (PostHog is also opted out, the Meta Pixel never loads).
  function cap(ev,p,o){if(B.preview)return;try{posthog.capture(ev,p,o);}catch(e){}}
  cap('join_page_view',{locale:B.locale,platform:isIOS?'ios':isAndroid?'android':'desktop',bonus_shown:B.tz?!!B.bonus:undefined,anim:B.tz?'ghost_tap_v1':undefined});
  // Meta Pixel: only with an ID; consent first where the law asks for it.
  var fbOn=false;
  function loadPixel(){ if(fbOn||!B.pixel)return; fbOn=true;
    !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');
    fbq('init',B.pixel);fbq('track','PageView'); }
  function fb(ev,p){ if(fbOn&&window.fbq)try{fbq('trackCustom',ev,p);}catch(e){} }
  var KEY='hilads_join_consent',c=null; try{c=localStorage.getItem(KEY);}catch(e){}
  if(B.pixel){ if(!B.consent||c==='yes')loadPixel(); else if(c!=='no'){ var box=document.getElementById('consent'); box.hidden=false;
    document.getElementById('c-ok').onclick=function(){try{localStorage.setItem(KEY,'yes');}catch(e){} box.hidden=true; loadPixel();};
    document.getElementById('c-no').onclick=function(){try{localStorage.setItem(KEY,'no');}catch(e){} box.hidden=true;}; } }
  // Story bars: the real scroll position; white over the dark hero, terracotta over the cream sections.
  var seen={};
  function onScroll(){ var y=sc.scrollTop,h=doc?window.innerHeight:page.clientHeight,cur=0;
    for(var i=0;i<secs.length;i++){ var top=secs[i].offsetTop,len=Math.max(1,secs[i].offsetHeight-(i===secs.length-1?h:0));
      var f=Math.max(0,Math.min(1,(y-top+ (i===secs.length-1?0:h*0.5))/len)); if(y+h*0.5>=top)cur=i;
      if(bars[i])bars[i].style.width=(y>=top+len-1||i<cur?100:i===cur?Math.max(6,f*100):0)+'%'; }
    if(barBox)barBox.className='bars'+(secs[cur]&&secs[cur].dataset.tone==='light'?' light':'');
    if(cue&&y>20)cue.classList.add('gone');
    var st=document.getElementById('sticky'),ft=document.querySelector('.foot, .tzget');
    if(st)st.classList.toggle('light',!!(secs[cur]&&secs[cur].dataset.tone==='light'));
    if(st){ var ftTop=ft?ft.getBoundingClientRect().top:1e9, on=y>40&&ftTop>window.innerHeight-20; st.classList.toggle('on',on); st.setAttribute('aria-hidden',on?'false':'true'); }
    if(!seen[cur]){seen[cur]=1;cap('join_section',{n:cur+1,id:secs[cur].id});fb('ScrollDepth',{section:cur+1});} }
  // The pinned store button after the guess (2026-12-13): always on once the result shows; the page keeps room for it.
  (function(){var pin=document.getElementById('tz-pin');if(!pin)return;
    var set=function(){document.body.style.setProperty('--pin-h',(pin.offsetHeight||86)+'px')};
    if(window.ResizeObserver)new ResizeObserver(set).observe(pin);else addEventListener('resize',set);
    // Step 2's own button in the bonus block (2026-12-19, owner): the pinned bar only while that button is off screen.
    var own=document.querySelector('.tz-bonus .cta');
    var ownIn=function(){if(!own)return false;var r=own.getBoundingClientRect();return r.height>0&&r.bottom>0&&r.top<window.innerHeight;};
    var vis=function(){var on=document.body.classList.contains('tz-post')&&!ownIn();pin.classList.toggle('off',!on);pin.setAttribute('aria-hidden',on?'false':'true');set();};
    if(own&&window.IntersectionObserver)new IntersectionObserver(vis,{threshold:0}).observe(own);else if(own)addEventListener('scroll',vis,{passive:true,capture:true});
    if(window.MutationObserver)new MutationObserver(vis).observe(document.body,{attributes:true,attributeFilter:['class']});vis();})();
  // "Get the app" seen (2026-12-12): once, when half of its card is on screen.
  (function(){var g=document.getElementById('get'),bp=g&&g.querySelector('.bp');if(!bp||!window.IntersectionObserver)return;
    var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){io.disconnect();cap('getapp_seen',{place:'join',platform:isIOS?'ios':isAndroid?'android':'desktop'});}});},{threshold:.5});io.observe(bp);var gl=g.querySelector('.get-l');if(gl&&document.getElementById('tz-pin'))io.observe(gl);})();
  var raf=0; scEv.addEventListener('scroll',function(){ if(!raf)raf=requestAnimationFrame(function(){raf=0;onScroll();}); },{passive:true}); onScroll();
  // Leaving the page (2026-12-12): time on it, how deep it went, touches (touches with no scroll = a scroll that doesn't
  // work in this browser), whether an option was tapped. Once, by beacon, as the tab hides or the page goes.
  var t0=Date.now(),maxPct=0,touches=0,tapped=false,left=false;
  scEv.addEventListener('scroll',function(){var h=sc.scrollHeight-(doc?window.innerHeight:page.clientHeight);if(h>0)maxPct=Math.max(maxPct,Math.round(100*sc.scrollTop/h));},{passive:true});
  page.addEventListener('touchstart',function(){touches++;},{passive:true});
  document.addEventListener('click',function(e){if(e.target.closest&&e.target.closest('[data-cta=guess]'))tapped=true;});
  function leave(){ if(left)return; left=true; var deep=0; for(var k in seen)deep=Math.max(deep,+k+1);
    cap('join_leave',{seconds:Math.round((Date.now()-t0)/1000),max_section:deep,max_scroll_pct:maxPct,touches:touches,guessed:tapped},{transport:'sendBeacon'}); }
  document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden')leave();});
  window.addEventListener('pagehide',leave);
  // A first screen that didn't draw (2026-12-12): the options missing, flat or unstyled, or a page that can't scroll.
  // One screen before the guess (2026-12-13): a page that can't scroll is expected there; a key below the screen isn't.
  /* The render check (2026-12-17, owner): 13 of 16 'below_fold' reports came from Facebook's browser while it was still
     opening (a window 0-167 px high); the page re-fits on every resize. Checked once the window is a screen high (300 px
     or more) and the fonts are in, at most 10 s after load. */
  var rcAt=Date.now(),rcWait=function(fn){ var go=function(){ if(innerHeight>=300&&(!document.fonts||document.fonts.status!=='loading'))return setTimeout(fn,400); if(Date.now()-rcAt<10000)setTimeout(go,500); }; go(); };
  setTimeout(function(){ rcWait(function(){ try{ var pre=document.body.classList.contains('tz-pre'),o=document.querySelectorAll('.tz-key'),last=o[o.length-1],r=last&&last.getBoundingClientRect(),bg=last&&getComputedStyle(last).backgroundColor;
    var why=!document.getElementById('s-hero')?null:!o.length?'no_options':r.height<30?'flat_options':bg!=='rgb(255, 248, 241)'?'unstyled':pre&&r.bottom>window.innerHeight+2&&!sc.scrollTop?'below_fold':null;
    if(why&&window.__joinErr)window.__joinErr('render',why,{options:o.length,opt_h:r?Math.round(r.height):null,opt_bottom:r?Math.round(r.bottom):null,bg:bg||null,fonts:document.fonts?document.fonts.status:null,waited_ms:Date.now()-rcAt});
  }catch(e){} }); },2500);
  /* Opening the store (2026-12-16, owner): the method from STORE_OPEN, then a 2 s watch. The page going to the background
     (another app took the screen) = the store app opened ('left'); the page unloading = the webview loaded the store's
     website itself ('navigated', a failure); still visible after 2 s = nothing opened ('stayed'). store_open_result per
     tap, by in-app browser; on 'stayed', or back from the store's website, the sheet: search Hilads in the store app, copy
     the link, or open this page in the browser (TikTok's or Instagram's menu). */
  var stTap=null,stLink='',iabName=window.__iab||'none';
  function playVia(u,m){ try{ var x=new URL(u),id=x.searchParams.get('id')||'com.hilads.app',r=encodeURIComponent(x.searchParams.get('referrer')||''),q='details?id='+encodeURIComponent(id)+(r?'&referrer='+r:''),fb=';S.browser_fallback_url='+encodeURIComponent(u)+';end';
    return m==='market'?'market://'+q:m==='intent_market'?'intent://'+q+'#Intent;scheme=market;package=com.android.vending'+fb:m==='intent_https'?'intent://play.google.com/store/apps/'+q+'#Intent;scheme=https;package=com.android.vending'+fb:u; }catch(e){ return u; } }
  function stSend(res){ var t=stTap; if(!t)return; cap('store_open_result',{result:res,ms:Date.now()-t.at,method:t.m,iab:iabName,platform:t.platform,where:t.where,tap:t.id},{transport:'sendBeacon'}); }
  function storeGo(u,c){ var m='https',to=u,S=B.store||{};
    if(isAndroid&&/play[.]google[.]com/.test(u)){ m=(S.androidIab||{})[iabName]||S.android||'https'; to=playVia(u,m); }
    else if(isIOS&&/apps[.]apple[.]com/.test(u)&&iabName!=='none'){ m=S.ios||'https'; if(m==='itms')to=u.replace(/^https:/,'itms-apps:'); }
    stLink=u; if(stTap&&!stTap.done)clearTimeout(stTap.t);
    if(m==='sheet'){ stTap={id:Date.now().toString(36),at:Date.now(),m:m,where:c.where,platform:c.platform,done:true}; stSend('sheet'); stSheet('direct'); return; }
    var t=stTap={id:Date.now().toString(36)+Math.random().toString(36).slice(2,6),at:Date.now(),m:m,where:c.where,platform:c.platform,done:false,left:false};
    t.t=setTimeout(function(){ if(t.done||document.hidden)return; t.done=true; stSend('stayed'); stSheet('stayed'); },2000);
    if(m==='blank'){ var w=null; try{ w=window.open(to,'_blank'); }catch(e){} if(!w)location.href=to; } else location.href=to; }
  document.addEventListener('visibilitychange',function(){ var t=stTap; if(document.hidden&&t&&!t.done){ t.done=true; t.left=true; clearTimeout(t.t); stSend('left'); } });
  // Unloading after a store tap: the store's website loaded in this webview (no app). It overrides a 'left' sent a moment ago.
  window.addEventListener('pagehide',function(){ var t=stTap; if(!t||Date.now()-t.at>4000||t.nav||(t.done&&!t.left))return; t.nav=true; t.done=true; clearTimeout(t.t); stSend('navigated');
    try{ sessionStorage.setItem('hilads_store_nav',JSON.stringify({at:Date.now(),link:stLink})); }catch(e){} });
  function stBack(){ try{ var v=JSON.parse(sessionStorage.getItem('hilads_store_nav')||'null'); sessionStorage.removeItem('hilads_store_nav'); if(v&&Date.now()-v.at<15*60000){ stLink=v.link||stLink; stTap=null; stSheet('back'); } }catch(e){} }
  window.addEventListener('pageshow',function(e){ if(e.persisted)stBack(); });
  function stSheet(why){ var sh=document.getElementById('st-sheet'); if(!sh||!sh.hidden)return;
    var h=document.getElementById('st-h'),st=document.getElementById('st-step'),cp=document.getElementById('st-copy');
    if(h)h.textContent=isIOS?h.dataset.ios:h.dataset.android;
    if(st)st.textContent=iabName==='tiktok'?st.dataset.tiktok:iabName==='instagram'||iabName==='facebook'?st.dataset.instagram:st.dataset.other;
    if(cp&&!cp.dataset.label)cp.dataset.label=cp.textContent; if(cp)cp.textContent=cp.dataset.label;
    sh.hidden=false; cap('store_sheet_shown',{reason:why,iab:iabName,platform:isIOS?'ios':isAndroid?'android':'desktop'}); }
  (function(){ var sh=document.getElementById('st-sheet'); if(!sh)return;
    sh.addEventListener('click',function(e){ if(e.target.closest('[data-st-close]')){ sh.hidden=true; cap('store_sheet_closed',{iab:iabName}); } });
    var cp=document.getElementById('st-copy'); if(cp)cp.addEventListener('click',function(){ var v=stLink||location.href,done=function(ok){ if(ok)cp.textContent=cp.dataset.done; cap('store_sheet_copy',{ok:!!ok,iab:iabName}); };
      var old=function(){ try{ var ta=document.createElement('textarea'); ta.value=v; ta.setAttribute('readonly',''); ta.style.position='fixed'; ta.style.opacity='0'; document.body.appendChild(ta); ta.select(); ta.setSelectionRange(0,v.length); var ok=document.execCommand('copy'); document.body.removeChild(ta); done(ok); }catch(e){ done(false); } };
      try{ if(navigator.clipboard&&navigator.clipboard.writeText)navigator.clipboard.writeText(v).then(function(){done(true)},old); else old(); }catch(e){ old(); } }); })();
  stBack();
  document.addEventListener('click',function(e){ var a=e.target.closest&&e.target.closest('[data-cta]'); if(!a)return;
    var what=a.dataset.cta,plat=isIOS?'ios':isAndroid?'android':'desktop'; cap('join_cta',{target:what,where:a.dataset.where||null,platform:plat,option:a.dataset.option||undefined});
    // The store tap per place (2026-12-12, Admin's funnel): the first page (the bar pinned while it scrolls) or the "Get
    // the app" page, by button or badge. A computer's button only scrolls to the QR code: not a store tap.
    if((what==='get_app'&&(isIOS||isAndroid))||what==='appstore'||what==='playstore')cap('getapp_store',{place:a.dataset.where==='second'?'join_second':'join_first',position:a.dataset.where==='header'?'header':a.dataset.where==='in_block'?'in_block':a.dataset.where==='sticky'&&document.getElementById('tz-pin')?'sticky':undefined,via:what==='get_app'?(a.dataset.where==='header'?'link':'button'):'badge',platform:plat,store:what==='appstore'?'ios':what==='playstore'?'android':plat});
    if(what!=='web')fb('GetApp',{target:what,platform:plat});
    if(what==='get_app'&&!isIOS&&!isAndroid){ e.preventDefault(); document.body.classList.add('tz-desk-get'); (document.querySelector('.desk')||document.getElementById('get')).scrollIntoView({block:'center',behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth'}); }
    else if(what!=='web'&&a.href&&a.href.indexOf('#')<0){ e.preventDefault(); var u=a.href;
      // A tapped option stays pressed and orange until the next page; a spinner in its arrow after half a second.
      if(what==='guess'){ a.classList.add('is-on'); setTimeout(function(){a.classList.add('is-wait');},500); }
      var isStore=what==='get_app'||what==='appstore'||what==='playstore';
      setTimeout(function(){ if(isStore)storeGo(u,{where:a.dataset.where||(what==='get_app'?null:'badge'),platform:plat}); else location.href=u; },160); } });
  // Back to this page from the browser's history: the options are tappable again.
  window.addEventListener('pageshow',function(){[].forEach.call(document.querySelectorAll('.tz-opt'),function(o){o.classList.remove('is-on','is-wait');});});
  // "Invite your friends": a signed-in player (the site's session, same site) shares their invite link (friend points),
  // a visitor this page's link. The phone's share sheet, else the link copied ("Link copied").
  var S=B.share,sb=document.getElementById('share-btn');
  if(S&&sb){ var me=null;
    try{ fetch(S.api+'/api/v1/me/invite',{credentials:'include'}).then(function(r){return r.ok?r.json():null;}).then(function(j){ if(j&&j.link){ me=j.link; var n=document.getElementById('share-note'); if(n)n.hidden=false; } }).catch(function(){}); }catch(e){}
    sb.addEventListener('click',function(){
      var link=me||S.url,text=me?S.member:S.visitor,plat=isIOS?'ios':isAndroid?'android':'desktop',canShare=(isIOS||isAndroid)&&navigator.share;
      var props={signed_in:!!me,platform:plat,method:canShare?'share':'copy'}; for(var k in sup)props[k]=sup[k];
      cap('join_share_clicked',props);
      if(canShare){ navigator.share({text:text,url:link}).then(function(){cap('join_share_completed',props);}).catch(function(){}); return; }
      var done=function(){ var d=document.getElementById('share-done'); d.textContent=S.copied; setTimeout(function(){d.textContent='';},2500); cap('join_share_completed',props); };
      var all=text+' '+link;
      var old=function(){ var ta=document.createElement('textarea'); ta.value=all; ta.setAttribute('readonly',''); ta.style.position='fixed'; ta.style.opacity='0'; document.body.appendChild(ta); ta.select(); try{ if(document.execCommand('copy'))done(); }catch(e){} ta.remove(); };
      if(navigator.clipboard&&navigator.clipboard.writeText)navigator.clipboard.writeText(all).then(done).catch(old); else old();
    }); }
})();
</script>
<script>${storeClickScript(process.env.APPSTORE_PT)}</script>
${tz ? `<script>(function(){
/* The headline in two lines at most (2026-12-12): its size shrinks until it does, every language, every width. */
function fitH(){document.querySelectorAll('.tz-h').forEach(function(h){h.style.fontSize='';var z=parseFloat(getComputedStyle(h).fontSize),lh=parseFloat(getComputedStyle(h).lineHeight)/z;for(var k=0;k<18&&h.getBoundingClientRect().height>2*lh*z+2&&z>20;k++){z-=1;h.style.fontSize=z+'px'}})}
/* One screen before the guess (2026-12-13, owner): when the cards would go under 96 px, the headline shrinks, then the
   spacing tightens; the cards never shrink below 96 px. */
var root=document.documentElement,body=document.body,hero=document.getElementById('s-hero');
/* Lines a text takes, counted from its line boxes (any script, any line height). */
function lines(el){var r=document.createRange(),ys=[];r.selectNodeContents(el);[].forEach.call(r.getClientRects(),function(c){if(c.width<1)return;var y=Math.round(c.top);if(ys.every(function(v){return Math.abs(v-y)>3}))ys.push(y)});return ys.length}
function note(){var n=document.querySelector('.tz1 .tz-note[data-short]');if(!n)return;if(!n.dataset.long)n.dataset.long=n.textContent;n.textContent=n.dataset.long;
  if(lines(n)>2)n.textContent=n.dataset.short}
/* The bonus chip at the end of the instruction (2026-12-14): the instruction stays on one line, its text 1 px smaller at a
   time down to 13 px; a language whose instruction wraps without the chip keeps its two lines. */
function tap(){var p=document.querySelector('.tz1 .tz-tap'),c=p&&p.querySelector('.tz-chip'),t=p&&p.querySelector('span:not(.tz-chip)');if(!c||!t)return;t.style.fontSize='';
  var z=parseFloat(getComputedStyle(t).fontSize),one=function(){return lines(t)<=1};
  if(one())return;var z0=z;while(!one()&&z>13){z-=1;t.style.fontSize=z+'px'}if(!one())t.style.fontSize=z0+'px'}
/* The founder's signature under the bottom line (2026-12-15, owner): only on a screen where the first screen needs no
   tightening, with it or without it (no scroll, no smaller headline or gaps); else the first screen stays as it was. */
/* The pinned button on one line (2026-12-15, owner): at 360 px its label goes 1 px smaller at a time, down to 15 px,
   then the button's side padding narrows (the longest, Russian without the bonus). */
function pinFit(){if(!body.classList.contains('tz-post'))return;[].forEach.call(document.querySelectorAll('.tz-pin .cta span'),function(t){var c=t.parentNode;t.style.fontSize='';c.style.paddingLeft=c.style.paddingRight='';
  var z=parseFloat(getComputedStyle(t).fontSize);while(lines(t)>1&&z>15){z-=1;t.style.fontSize=z+'px'}
  if(lines(t)>1){c.style.paddingLeft=c.style.paddingRight='12px'}})}
function fit(){ pinFit(); if(!hero)return; root.classList.remove('fit1','fit2','fit3','fitp','tzrow','nosig'); fitH(); note(); tap(); if(!body.classList.contains('tz-pre'))return;
  var ks=document.querySelector('.tz-keys'),k0=document.querySelector('.tz-key'),over=function(){return hero.scrollHeight>hero.clientHeight+1||(ks&&ks.scrollHeight>ks.clientHeight+1)||(k0&&k0.getBoundingClientRect().height<86)};
  var C=['fit1','fit2','fit3','fitp'],run=function(){var n=0;root.classList.remove.apply(root.classList,C);fitH();C.forEach(function(c){ if(over()){ root.classList.add(c); fitH(); n++; } });return n};
  root.classList.add('nosig');var n0=run();
  if(document.querySelector('.tz-sig')&&n0===0){root.classList.remove('nosig');if(run()>0||over()){root.classList.add('nosig');run()}}
  var k=document.querySelector('.tz-key');if(k)root.classList.toggle('tzrow',k.getBoundingClientRect().height<170); }
fit();if(document.fonts&&document.fonts.ready)document.fonts.ready.then(fit);addEventListener('resize',fit);
/* The guess on /join (2026-12-13, owner): placed here with the web Trip page's API (the guest made first if this browser
   has none, kept like the web app keeps it), then the result, how everyone guessed, the boarding pass, the app and the
   email fallback open under the keys and the page scrolls to the result. A guess that can't be placed here opens the
   web Trip page, which places it (as before). A visitor who has guessed already lands in that state. Never the answer. */
var B=window.__JOIN||{},Z=B.tz;if(!Z)return;
function cap(ev,p,o){if(B.preview)return;try{posthog.capture(ev,p,o);}catch(e){}}
/* /join?preview=bonus (2026-12-14): shown only once the API says this visitor may preview (an internal account, guest
   or install, or Admin's signed link); anyone else goes to the plain page. */
if(B.preview){ var pq=new URLSearchParams(location.search),pk=pq.get('k')||'',plain=function(){pq.delete('preview');pq.delete('k');location.replace(location.pathname+(pq.toString()?'?'+pq:''))};
  var ph={},pg=null;try{pg=localStorage.getItem('hilads_guest_key')}catch(e){}if(pg&&/^gk1_[a-f0-9]{64}$/.test(pg))ph['X-Guest-Key']=pg;
  var pto=setTimeout(plain,6000);
  fetch(Z.api+'/api/v1/contest/bonus-preview?k='+encodeURIComponent(pk.slice(0,80)),{credentials:'include',headers:ph}).then(function(r){return r.ok?r.json():null})
    .then(function(d){clearTimeout(pto);if(d&&d.ok)body.classList.remove('pv-wait');else plain()}).catch(function(){clearTimeout(pto);plain()}); }
var keys=[].slice.call(document.querySelectorAll('.tz-key')),box=document.querySelector('.tz-keys'),busy=false,mine=null,touched=false,dead=0;
var KRE=/^gk1_[a-f0-9]{64}$/;
/* The guest key also lives in memory (2026-12-17, owner: 6 'no_identity' guesses, all in Instagram's iPhone browser,
   2 fixed by a reload). That browser preloads an ad's page before the tap; the storage the preload wrote can be gone
   when the page is shown, while the page still holds its 'guest made' promise, so every try left without a key.
   The key made by this page is kept here, and a promise whose key is gone makes a new guest. */
var memKey=null,identInfo={};
function gk(){try{var k=localStorage.getItem('hilads_guest_key');if(k&&KRE.test(k))return k}catch(e){identInfo.ls='read_fail'}return memKey}
function fillS(str,v){return String(str||'').replace(/[{][{] *([a-zA-Z_]+)[^}]*[}][}]/g,function(_,k){return v[k]!=null?v[k]:''})}
var sp=new URLSearchParams(location.search),utm={};['utm_source','utm_medium','utm_campaign','utm_content','utm_term'].forEach(function(k){var v=sp.get(k);if(v)utm[k]=v.slice(0,100)});
var ref='';try{var rh=document.referrer?new URL(document.referrer).host.replace(/^www[.]/,''):'';if(rh&&!/(^|[.])hilads[.]live$/.test(rh))ref=rh}catch(e){}
function api(path,data){var h={'Content-Type':'application/json','X-Platform':'web'},k=gk();if(k)h['X-Guest-Key']=k;
  return fetch(Z.api+'/api/v1'+path,{method:data?'POST':'GET',credentials:'include',headers:h,body:data?JSON.stringify(data):undefined})
    .then(function(r){return r.json().catch(function(){return{}}).then(function(j){if(!r.ok)throw new Error(j.code||('http_'+r.status));return j})})}
/* The guest is made as the page loads (2026-12-15, owner), not on the tap: the tap sends only the guess, and the API
   connection is already open. One request at a time; a failed one is tried again by the guess. */
var identP=null;
function ident(){ if(gk())return Promise.resolve(); if(identP)return identP.then(function(){ if(!gk()){identP=null;return ident()} });
  identInfo.tries=(identInfo.tries||0)+1;
  return identP=fetch(Z.api+'/api/v1/guest/session',{method:'POST',credentials:'include',headers:{'Content-Type':'application/json'},body:JSON.stringify({nickname:'',source:Object.keys(utm).length?{utm:utm}:{}})})
    .then(function(r){identInfo.st=r.status;return r.ok?r.json():null}).then(function(g){if(g&&g.guestKey&&KRE.test(g.guestKey))memKey=g.guestKey;else identInfo.nokey=1;
      try{if(g&&g.guestKey)localStorage.setItem('hilads_guest_key',g.guestKey);if(g&&g.guestId)localStorage.setItem('hilads_guest_id',g.guestId)}catch(e){identInfo.ls='write_fail'}if(!gk())identP=null}).catch(function(){identInfo.st='net';identP=null}) }
function opt(k){for(var i=0;i<Z.options.length;i++)if(Z.options[i].key===k)return Z.options[i];return null}
function escH(v){var d=document.createElement('div');d.textContent=v;return d.innerHTML}
var reduce=matchMedia('(prefers-reduced-motion: reduce)').matches;
var viewed=false;
function show(tz,how,wait){ mine=tz.myGuess||mine;
  keys.forEach(function(b){var on=b.dataset.option===mine;b.classList.toggle('is-chosen',on);b.setAttribute('aria-pressed',on?'true':'false')});
  var o=opt(mine),h=document.getElementById('tz-ghead');h.textContent=fillS(Z.s.guessed,{option:o?o.emoji+' '+o.label:''});
  var res=tz.results||null,pct=res&&res.pct,rows='';
  Z.options.forEach(function(x){var p=pct&&pct[x.key]!=null?pct[x.key]:null,m=x.key===mine;
    rows+='<div class="tz-row'+(m?' is-mine':'')+(wait?' is-wait':'')+'">'+(p!=null?'<i data-w="'+Number(p)+'"></i>':'')+'<span>'+escH(x.emoji+' '+x.label+(m?' · '+Z.s.yourGuess:''))+'</span><b>'+(wait?'':p!=null?Number(p)+'%':'–')+'</b></div>'});
  var rw=document.getElementById('tz-rows');rw.innerHTML=rows;
  // The bars grow from 0 to their share (a frame later, so the width transition runs).
  var bars=rw.querySelectorAll('i[data-w]');if(bars.length){rw.offsetWidth;requestAnimationFrame(function(){[].forEach.call(bars,function(i){i.style.width=i.dataset.w+'%'})})}
  document.getElementById('tz-unlock').textContent=wait||!res?'':!pct?fillS(Z.s.unlockAt,{n:res.unlockAt||20,left:res.left!=null?res.left:Math.max(0,(res.unlockAt||20)-(res.total||0))}):res.many?fillS(Z.s.total,{count:res.total}):'';
  var first=body.classList.contains('tz-pre');body.classList.remove('tz-pre');body.classList.add('tz-post');root.classList.remove('fit1','fit2','fit3','fitp','tzrow');fitH();pinFit();
  if(how==='tap')requestAnimationFrame(function(){h.scrollIntoView({block:'start',behavior:reduce?'auto':'smooth'});try{h.focus({preventScroll:true})}catch(e){}});
  // Back after guessing, with the bonus (2026-12-14): straight to the result and the bonus block.
  else if(B.bonus&&first)requestAnimationFrame(function(){h.scrollIntoView({block:'start',behavior:'auto'})});
  if(!wait&&!viewed){viewed=true;cap('teaser_results_viewed',{option:mine,unlocked:!!pct,platform_surface:'join'})}carry(); }
/* The guess rides on every Google Play link once made (2026-12-14, owner): hilads_action=teaser, hilads_guess, hilads_season
   and the visit's utm_content in Play's referrer, so the app places it after the install (carriedGuess.ts). */
function carry(){ if(!mine)return;
  var fix=function(h){try{var u=new URL(h,location.href);if(u.hostname!=='play.google.com')return h;var r=new URLSearchParams(u.searchParams.get('referrer')||'');
    r.set('hilads_action','teaser');r.set('hilads_guess',mine);r.set('hilads_season',String(Z.seasonId));if(utm.utm_content)r.set('utm_content',utm.utm_content);
    u.searchParams.set('referrer',r.toString());return u.toString()}catch(e){return h}};
  [].forEach.call(document.querySelectorAll('a'),function(a){if(a.dataset.android)a.dataset.android=fix(a.dataset.android);
    var h=a.getAttribute('href');if(h&&h.indexOf('play.google.com')>=0)a.setAttribute('href',fix(h))}); }
/* The tap shows the after-guess state at once (2026-12-15, owner): the chosen card's check, the result title, the bonus
   block and the pinned button straight away, the bars waiting until the API answers. The guess is tried 3 times
   (0.4 s, then 1.2 s apart) and kept in this browser until placed, so a tap is never lost; only when all 3 fail does the
   error line show (a tap on it tries again). tap_to_results_ms (tap to the real bars) rides on teaser_guess. */
var PK='hilads_join_pending';
function pending(k){try{if(k)localStorage.setItem(PK,JSON.stringify({s:Z.seasonId,o:k}));else localStorage.removeItem(PK)}catch(e){}}
var gerr=document.getElementById('tz-gerr');
function guess(b,how){ var k=b.dataset.option;
  // Preview (2026-12-14): the after-guess state without placing a guess (nothing recorded, nothing granted).
  if(B.preview){mine=k;show({myGuess:k,results:null},'tap');return}
  if(busy)return; busy=true; var t0=performance.now(),tries=0;
  b.setAttribute('aria-busy','true');if(gerr)gerr.hidden=true;
  mine=k;show({myGuess:k},how||'tap',true);var shown=Math.round(performance.now()-t0);pending(k);
  var once=function(){tries++;return ident().then(function(){return api('/contest/guess?locale='+encodeURIComponent(B.locale||'en'),{seasonId:Z.seasonId,option:k,surface:'join',utm:utm,referrer:ref||undefined})})
    .then(function(d){if(!d||!d.teaser)throw new Error('no_teaser');return d})};
  var go=function(n){return once().catch(function(e){if(n>=2)throw e;return new Promise(function(r){setTimeout(r,n?1200:400)}).then(function(){return go(n+1)})})};
  go(0).then(function(d){busy=false;b.removeAttribute('aria-busy');pending(null);show(d.teaser,'result');
      cap('teaser_guess',{option:k,changed:d.result==='changed',source:'join',platform_surface:'join',bonus_shown:!!B.bonus,anim:'ghost_tap_v1',
        tap_to_results_ms:Math.round(performance.now()-t0),tap_to_display_ms:shown,attempts:tries,resent:how==='load'})})
    .catch(function(err){busy=false;b.removeAttribute('aria-busy');cap('join_guess_error',{reason:String(err&&err.message||err).slice(0,60),option:k,attempts:tries,ident_status:identInfo.st,ident_tries:identInfo.tries,ident_nokey:identInfo.nokey,storage:identInfo.ls,key:memKey?'mem':'none',vis:document.visibilityState});
      if(gerr){gerr.textContent=Z.s.failed;gerr.hidden=false;gerr.onclick=function(){guess(b)}}
      [].forEach.call(document.querySelectorAll('#tz-rows .is-wait'),function(r){r.classList.remove('is-wait')}); }); }
/* Ghost tap (2026-12-15, owner, anim ghost_tap_v1), replacing the one lift hint: 1.5 s after the page is ready the keys
   press down one after the other (1.4 s apart, 0.3 s each, a 4.2 s cycle), 3 cycles, then one more every 8 s of
   nothing. Stops for good on the first touch, scroll or key; paused while the tab is hidden; never under reduced
   motion; only before a guess. */
var GT={n:0,t:[],off:reduce||!keys.length};
function gtClear(){GT.t.forEach(clearTimeout);GT.t=[];keys.forEach(function(k){k.classList.remove('ghost')})}
function gtLater(fn,ms){GT.t.push(setTimeout(fn,ms))}
function gtCycle(){ if(GT.off||document.hidden||!body.classList.contains('tz-pre'))return;
  keys.forEach(function(k,i){gtLater(function(){k.classList.add('ghost');gtLater(function(){k.classList.remove('ghost')},300)},i*1400)});
  GT.n++;gtLater(gtCycle,GT.n<3?4200:4200+8000); }
if(!GT.off)gtLater(gtCycle,1500);
document.addEventListener('visibilitychange',function(){if(GT.off)return;gtClear();if(!document.hidden)gtLater(gtCycle,1500)});
function stop(){touched=true;GT.off=true;gtClear()}
['touchstart','pointerdown','keydown','wheel'].forEach(function(ev){addEventListener(ev,stop,{passive:true,once:true})});
addEventListener('scroll',stop,{passive:true,capture:true,once:true});
keys.forEach(function(b){b.addEventListener('click',function(){stop();guess(b)})});
/* Dead taps (2026-12-13): before a guess, a tap on no button or link, with what was touched; 3 a visit at most. */
// After the guess too (2026-12-19, owner: was step 2 tapped?): taps in the result and the bonus block, phase 'after'.
document.addEventListener('click',function(e){ var pre=body.classList.contains('tz-pre'),t=e.target; if(dead>=3||!t||!t.closest)return;
  if(!pre&&!t.closest('#tz-after'))return;
  if(t.closest('a,button,input,label,select,textarea,summary,#consent,[data-nodead]'))return;
  var el=t.closest('[data-dead]'),near=null;dead++;
  // Where it landed (2026-12-17, owner: 19 people with dead taps, all in Facebook's browser): height on screen in %, and
  // the distance to the nearest card; then the cards press down once, quickly, to show what to tap.
  try{keys.forEach(function(k){var r=k.getBoundingClientRect(),d=e.clientY<r.top?r.top-e.clientY:e.clientY>r.bottom?e.clientY-r.bottom:0;if(near===null||d<near)near=Math.round(d)})}catch(x){}
  cap('join_dead_tap',{phase:pre?'before':'after',element:el?el.dataset.dead:'background',y_pct:innerHeight?Math.round(e.clientY/innerHeight*100):null,card_px:near,vh:innerHeight});
  if(pre&&!reduce)keys.forEach(function(k,i){setTimeout(function(){k.classList.add('ghost');setTimeout(function(){k.classList.remove('ghost')},220)},120+i*260)}); },true);
/* A tap that never reached the API (closed tab, lost connection): sent again on the next visit. */
var pend=null;try{pend=JSON.parse(localStorage.getItem(PK)||'null')}catch(e){}
var pendKey=!B.preview&&pend&&Number(pend.s)===Number(Z.seasonId)?keys.filter(function(x){return x.dataset.option===pend.o})[0]:null;
if(pendKey)guess(pendKey,'load');
/* Warm (2026-12-15): the guest made now, so the tap only sends the guess over an open connection. */
else if(!B.preview&&!gk())ident();
/* Guessed already (this browser's guest or account): straight to the results. */
if(!pendKey&&gk())api('/contest?locale='+encodeURIComponent(B.locale||'en')).then(function(d){
  if(!busy&&d&&d.teaser&&d.teaser.myGuess&&d.season&&Number(d.season.id)===Number(Z.seasonId))show(d.teaser,'load')}).catch(function(){});
/* The answer by email, a quiet fallback under the app (the web Trip page's): a link opens the field. */
var ml=document.getElementById('tz-mail-link'),mf=document.getElementById('tz-mail-form'),mi=document.getElementById('tz-mail-in'),mn=document.getElementById('tz-mail-note'),md=document.getElementById('tz-mail-done'),mfoc=false,msend=false;
if(ml&&mf&&mi&&mn&&md){
  try{if(localStorage.getItem('hilads_trip_notify')===String(Z.seasonId)){ml.hidden=true;md.hidden=false}}catch(e){}
  ml.addEventListener('click',function(){ml.hidden=true;mf.hidden=false;mi.focus();cap('teaser_email_open',{guest:true,platform_surface:'join'})});
  mi.addEventListener('focus',function(){if(!mfoc){mfoc=true;cap('teaser_email_focus',{guest:true,platform_surface:'join'})}});
  mi.addEventListener('input',function(){mn.className='';mn.textContent=Z.s.note});
  mf.addEventListener('submit',function(e){ e.preventDefault(); if(msend)return; var v=mi.value.trim();
    if(!/^[^ @]+@[^ @]+[.][^ @]+$/.test(v)){mn.className='err';mn.textContent=Z.s.invalid;return}
    if(B.preview){mf.hidden=true;md.hidden=false;return}
    msend=true;
    api('/contest/notify?locale='+encodeURIComponent(B.locale||'en'),{seasonId:Z.seasonId,email:v,utm:utm,surface:'join',referrer:ref||undefined}).then(function(d){
      try{localStorage.setItem('hilads_trip_notify',String(Z.seasonId))}catch(e){}
      if(d&&d.preregistered)cap('contest_preregistered',{season_id:Z.seasonId,guest:true});
      cap('teaser_in',{guest:true,confirmed:true,after_guess:true,platform_surface:'join'});mf.hidden=true;md.hidden=false;
    }).catch(function(err){var bad=err&&err.message==='invalid_email';cap('teaser_email_error',{reason:bad?'invalid':'network_or_server',guest:true,platform_surface:'join'});mn.className='err';mn.textContent=bad?Z.s.invalid:Z.s.failed})
      .then(function(){msend=false}); }); }
})()</script>` : ''}
</body>
</html>`
}

/**
 * /join's error report (2026-12-12, owner: a rendering failure in an in-app browser must be logged): first thing in
 * <head>, before any other script, so it runs even when the page's own scripts fail. Script errors, failed own files
 * (pictures, fonts), unhandled promise errors and the page's render check (window.__joinErr) go straight to PostHog's
 * capture endpoint by beacon as join_error, no SDK needed; at most 5 a page; never on localhost. Also sets window.__iab,
 * the in-app browser (instagram | facebook | tiktok | reddit | snapchat | line | none) every /join event carries.
 * Not reported (2026-12-13, owner): Meta's in-app browser noise on Android: errors from its injected iabjs:// scripts,
 * "Java object is gone" (its bridge closing as the visitor leaves) and "Script error." with no file and no line.
 */
const JOIN_ERROR_SCRIPT = `(function(){var ua=navigator.userAgent||'';
window.__iab=/Instagram/i.test(ua)?'instagram':/FBAN|FBAV|FB_IAB|FBIOS/.test(ua)?'facebook':/musical_ly|Bytedance|trill|TikTok/i.test(ua)?'tiktok':/Reddit/i.test(ua)?'reddit':/Snapchat/i.test(ua)?'snapchat':/ Line\\//.test(ua)?'line':'none';
if(/^(localhost|127\\.)/.test(location.hostname)||/[?&]preview=/.test(location.search))return;var n=0,id='join_err_'+Math.random().toString(36).slice(2);
function rep(kind,msg,extra){if(n++>4)return;try{var p={kind:kind,message:String(msg||'').slice(0,300),path:location.pathname,iab:window.__iab,$raw_user_agent:ua,vw:innerWidth,vh:innerHeight,$current_url:location.origin+location.pathname,surface:'join'};
var sp=new URLSearchParams(location.search);['utm_source','utm_medium','utm_campaign','utm_content'].forEach(function(k){var v=sp.get(k);if(v)p[k]=v.slice(0,100)});for(var k in extra)p[k]=extra[k];
var d=(window.posthog&&posthog.get_distinct_id&&posthog.get_distinct_id())||id,b=JSON.stringify({api_key:'phc_zz4Q6VJETesgBUkeKe8a9asUwbra9qGXgw4ff6zPTxLM',event:'join_error',distinct_id:d,properties:p});
if(navigator.sendBeacon)navigator.sendBeacon('https://hi.hilads.live/i/v0/e/',new Blob([b],{type:'text/plain'}));else fetch('https://hi.hilads.live/i/v0/e/',{method:'POST',body:b,keepalive:true});}catch(e){}}
window.__joinErr=rep;
function noise(msg,file,line){msg=String(msg||'');return /^iabjs:/.test(file||'')||/Java object is gone/.test(msg)||(/^Script error\\.?$/.test(msg)&&!file&&!line)}
addEventListener('error',function(e){var t=e.target;if(t&&t!==window){var u=t.src||t.href||'';if(u.indexOf(location.origin)===0)rep('resource',u.replace(location.origin,''),{tag:t.tagName});return}if(noise(e.message,e.filename,e.lineno))return;rep('script',e.message,{line:e.lineno,col:e.colno,file:(e.filename||'').replace(location.origin,'')})},true);
addEventListener('unhandledrejection',function(e){var r=e.reason,m=r&&(r.message||r);if(noise(m,'',1))return;rep('promise',m)});})()`

/** The site that sent the visitor (the Referer's host, e.g. reddit.com); null for none or hilads itself. */
export function referrerHost(v) {
  try {
    const h = new URL(String(v || '')).host.toLowerCase().replace(/^www\./, '')
    return /^[a-z0-9-]+(\.[a-z0-9-]+)+$/.test(h) && !/(^|\.)hilads\.live$/.test(h) ? h : null
  } catch { return null }
}

export default async function handler(req, res) {
  const locale = pickLocale(req)
  const land = await getJson(`${API_BASE}/api/v1/contest/landing?locale=${locale}`)
  const ex = await showcase(locale, land?.season?.showcaseDate || null).catch(() => null)
  const q = req.query || {}
  const one = (v) => (typeof v === 'string' && v.trim() !== '' ? v.trim() : null)
  const utm = { source: one(q.utm_source), medium: one(q.utm_medium), campaign: one(q.utm_campaign), content: one(q.utm_content), term: one(q.utm_term),
                fbclid: one(q.fbclid), gclid: one(q.gclid), ttclid: one(q.ttclid), referrer: referrerHost(req.headers?.referer) }
  let qrSvg = ''
  try {
    const { default: qrcode } = await import('qrcode-generator')
    const qr = qrcode(0, 'M')
    qr.addData(getLink({ action: 'join', surface: 'join' }) + `&utm_source=${encodeURIComponent(utm.source || 'hilads_web')}&utm_medium=qr&utm_campaign=${encodeURIComponent(utm.campaign || 'launch_season')}`)
    qr.make()
    qrSvg = qr.createSvgTag({ cellSize: 4, margin: 0, scalable: true })
  } catch { qrSvg = '' }
  const html = renderJoin({
    locale, s: land?.season || null, teaser: land?.teaser || null, ex, utm,
    country: String(req.headers?.['x-vercel-ip-country'] || '').toUpperCase(),
    pixelId: process.env.META_PIXEL_ID || null, qrSvg, preview: q.preview === 'bonus',
  })
  res.statusCode = 200
  res.setHeader('Content-Type', 'text/html; charset=utf-8')
  // Per visitor (language, country for the consent): not shared at the CDN; the API data is cached in the function.
  res.setHeader('Cache-Control', 'private, max-age=0, must-revalidate')
  res.end(html)
}
