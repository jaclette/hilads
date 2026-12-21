import { useEffect } from 'react'
import { createRoot } from 'react-dom/client'
import * as Sentry from '@sentry/react'
import './index.css'
import App from './App'
import OpenInAppBanner from './components/OpenInAppBanner'
import i18n, { resolveInitialLocale, loadLocale, RTL_LOCALES } from './i18n'

import { posthogOff, posthogReady } from './lib/posthogQueue'
import { captureUtm, visitorAttribution } from './lib/utm'
import { WebPlayHost } from './components/WebPlayFlow'
import { PhotoRulesHost } from './components/PhotoRulesScreen'
import { withAttribution } from './lib/storeLinks.mjs'
import { initTheme } from './lib/theme'
import { installKeyboardViewport } from './lib/keyboardViewport'
import { captureInviteRef } from './lib/invite'
import { installGuestKeyFetch } from './lib/guestKey'

// Security audit C1: every call to the API carries this guest's key (X-Guest-Key), before anything else runs.
installGuestKeyFetch()

// Crawler / bot / link-previewer short-circuit. The prerender already shipped
// the SSR HTML (title, meta, hreflang, JSON-LD, body) that bots index - running
// the SPA on top adds nothing for SEO and only wastes backend calls (creates a
// guest record, joins the city, polls). Skip everything for them. NOT cloaking:
// humans receive the exact same HTML on first paint; we only skip *hydration*
// for known bot UAs, which is the dynamic-rendering pattern Google blesses.
// NOTE: each token here must be a crawler-only marker. "WhatsApp" was REMOVED
// because Android WhatsApp's in-app browser (pre-Custom-Tabs) appends
// "WhatsApp/<ver>" to a normal Chromium UA - matching it would break real
// human users clicking a WhatsApp link. The link previewer doesn't run JS
// anyway, so removing it costs nothing.
// The last token catches the crawlers not named here by their "<name>bot/<version>"
// (Reflectionbot/1.0 crawled the city pages and arrived in each city's chat);
// the slash and version keep a phone brand like CUBOT out.
const BOT_UA_RE = /Googlebot|bingbot|YandexBot|DuckDuckBot|Slurp|Baiduspider|Applebot|Twitterbot|facebookexternalhit|LinkedInBot|Slackbot|Discordbot|TelegramBot|AhrefsBot|SemrushBot|MJ12bot|PetalBot|GPTBot|ClaudeBot|Bytespider|[a-z](?:bot|crawler|spider)\/\d/i
const IS_BOT = typeof navigator !== 'undefined' && BOT_UA_RE.test(navigator.userAgent || '')
// A dev server or a local preview build sends nothing (347 localhost events polluted the project
// before 2026-12-04, with the production key in apps/web/.env).
const IS_LOCAL = typeof location !== 'undefined' && /^(localhost|127\.\d+\.\d+\.\d+|\[::1\]|0\.0\.0\.0|.*\.local|.*\.localhost)$/.test(location.hostname)
const NO_ANALYTICS = IS_BOT || IS_LOCAL

// Key + host come from env (VITE_POSTHOG_KEY / VITE_POSTHOG_HOST) — never hard
// coded. Set VITE_POSTHOG_KEY in .env (local) and in the Vercel dashboard (prod).
// Host defaults to the managed reverse proxy so events dodge ad/tracker blockers.
const POSTHOG_KEY  = import.meta.env.VITE_POSTHOG_KEY
const POSTHOG_HOST = import.meta.env.VITE_POSTHOG_HOST || 'https://hi.hilads.live'

if (!IS_BOT) {

// PostHog loads once the page has loaded and the browser is idle (not in the main
// bundle); track() calls made before wait in lib/posthogQueue and run then.
const loadPosthog = () => import('posthog-js').then(({ default: posthog }) => posthog.init(POSTHOG_KEY, {
    // Events route through the managed reverse proxy; ui_host keeps the toolbar
    // and PostHog UI features pointed at the real EU instance.
    api_host: POSTHOG_HOST,
    ui_host: 'https://eu.posthog.com',
    disable_toolbar: true,
    autocapture: false,        // all events tracked manually via track()
    // Not used, and ~60 KB of extra scripts on a slow network (surveys, dead clicks, web vitals).
    disable_surveys: true,
    capture_dead_clicks: false,
    capture_performance: false,
    capture_pageleave: false,  // not useful for a SPA chat context
    // Never record sessions, whatever the project setting says (owner, 2026-12-04: 74 sessions had
    // been recorded because stopSessionRecording() in `loaded` raced the remote config).
    disable_session_recording: true,
    // Session recording generates a continuous stream of `s/?ip=0` requests
    // (DOM snapshots sent throughout the session) - stop it so it doesn't
    // compete for bandwidth with critical API calls during channel load.
    loaded: (ph) => {
        if (typeof ph.stopSessionRecording === 'function') {
            ph.stopSessionRecording()
        }
        // Expose the instance globally. posthog-js does NOT reliably set
        // window.posthog with the ES-module import, so set it ourselves — this
        // enables console debugging AND the window.posthog.capture() calls used
        // elsewhere in the app (PastArchive, calendar) which otherwise no-op.
        window.posthog = ph
        posthogReady(ph)
    },
})).catch(() => posthogOff())
if (!POSTHOG_KEY || IS_LOCAL) posthogOff()
else {
    const idle = (fn) => (typeof window.requestIdleCallback === 'function' ? window.requestIdleCallback(fn, { timeout: 4000 }) : setTimeout(fn, 1500))
    if (document.readyState === 'complete') idle(loadPosthog)
    else window.addEventListener('load', () => idle(loadPosthog), { once: true })
}

// Capture ad UTM/click-ids from the entry URL as PostHog super properties so the
// whole landing→join funnel is attributable to the creative that drove the click.
captureUtm()
// Every store link tapped carries the campaign that brought this visitor (Play referrer, App Store ct/pt),
// so an install can be credited to it (tracking item 4). One listener for all the badges and buttons.
document.addEventListener('click', (e) => {
    const a = e.target?.closest?.('a[href]')
    if (a && /play\.google\.com|apps\.apple\.com/.test(a.href)) a.href = withAttribution(a.href, visitorAttribution(), import.meta.env.VITE_APPSTORE_PT)
}, true)
// Scoring v2: an invite link's ?ref=CODE, kept for the sign-up.
captureInviteRef()

if (import.meta.env.VITE_SENTRY_DSN) {
    Sentry.init({
        dsn: import.meta.env.VITE_SENTRY_DSN,
        environment: import.meta.env.MODE,
        // Drop noise injected by in-app browsers (Facebook / Instagram / etc.).
        // These errors come from scripts Meta injects into its WebViews - NOT our
        // code - and are unactionable, but would otherwise flood Sentry as
        // "unhandled / critical":
        //   - Android FB IAB: `iabjs://` scripts, "Java object is gone" on
        //     teardown, enableButtonsClickedMetaDataLogging / navigation_perf...
        //   - iOS IG IAB: setupIosCallbackHandler touches window.webkit.messageHandlers
        //     which is undefined outside a native WKWebView bridge. We never use
        //     window.webkit anywhere, so any such error is always external.
        ignoreErrors: [
            /Java object is gone/i,
            /Java bridge method/i,
            /enableButtonsClickedMetaDataLogging/i,
            /navigation_performance_logger/i,
            /Object Not Found Matching Id/i,
            /sendBeforeUnloadMessage/i,
            /window\.webkit\.messageHandlers/i,
            /webkit\.messageHandlers/i,
            /setupIosCallbackHandler/i,
        ],
        denyUrls: [
            /iabjs:\/\//i,                    // in-app browser injected scripts
            /navigation_performance_logger/i,
        ],
        beforeSend(event) {
            // Belt-and-suspenders: drop any event whose stack references an
            // in-app-browser injected script, regardless of the message text.
            const frames = event?.exception?.values?.flatMap(v => v?.stacktrace?.frames ?? []) ?? []
            if (frames.some(f => typeof f?.filename === 'string' && f.filename.includes('iabjs://'))) {
                return null
            }
            return event
        },
    })
}

// Resolve + preload the locale BEFORE first render so the UI paints in the
// right language with no flash. English is bundled (no await); fr/vi await one
// dynamic-import chunk. The global edge middleware (rollout) will additionally
// stamp <html lang> / redirect by Accept-Language - this client step keeps the
// SPA correct on every route in the meantime.
async function bootstrap() {
    // Apply the stored theme before first paint (defaults to dark today — a no-op
    // until phase 3 flips the default and ships the Me-screen toggle).
    initTheme()
    installKeyboardViewport()   // fixed bars and fields stay above the on-screen keyboard (iOS Safari)

    const locale = resolveInitialLocale()
    if (locale !== 'en') {
        try { await loadLocale(locale) } catch { /* fall back to bundled EN */ }
    }
    if (i18n.language !== locale) await i18n.changeLanguage(locale)
    document.documentElement.lang = locale
    document.documentElement.dir = RTL_LOCALES.includes(locale) ? 'rtl' : 'ltr'

    // /design: the joyful design's component gallery (DESIGN.md), outside the app.
    if (window.location.pathname === '/design') {
        const { default: DesignGallery } = await import('./components/joy/DesignGallery')
        createRoot(document.getElementById('root')).render(<><DesignGallery /><BootShellDone /></>)
        return
    }
    createRoot(document.getElementById('root')).render(
        <>
            <App />
            <WebPlayHost />
            <PhotoRulesHost />
            <OpenInAppBanner />
            <BootShellDone />
        </>,
    )
}

/** The app is on screen: the branded boot shell (index.html) fades out. */
function BootShellDone() {
    useEffect(() => {
        const el = document.getElementById('boot-shell')
        if (!el) return
        el.style.transition = 'opacity .18s ease'
        el.style.opacity = '0'
        setTimeout(() => el.remove(), 200)
    }, [])
    return null
}

bootstrap()

} // end if (!IS_BOT)
if (NO_ANALYTICS) posthogOff()