import { withPosthog } from './posthogQueue'

const PLATFORM = 'web'
let _ctx = {}

export function setAnalyticsContext(ctx) {
  _ctx = { ..._ctx, ...ctx }
}

// Immediate capture - use only for interaction events (button taps, sends, etc.)
// where the timing precision matters.
export function track(event, props = {}) {
  const payload = { platform: PLATFORM, ..._ctx, ...props }
  withPosthog(ph => ph.capture(event, payload))
}

// Deferred capture - fires on the next idle callback (requestIdleCallback with
// 2 s timeout fallback, or setTimeout(0) on Safari). Use for non-critical events
// that happen during screen transitions so they don't compete with API calls.
const _ric = typeof window !== 'undefined' && typeof window.requestIdleCallback === 'function'
  ? (fn) => window.requestIdleCallback(fn, { timeout: 2000 })
  : (fn) => setTimeout(fn, 0)

export function trackDeferred(event, props = {}) {
  const snapshot = { ..._ctx }   // capture context at call-time, not callback-time
  _ric(() => withPosthog(ph => ph.capture(event, { platform: PLATFORM, ...snapshot, ...props })))
}

/** A capture sent by beacon, for the moment the page goes away (leave events). */
export function trackBeacon(event, props = {}) {
  const payload = { platform: PLATFORM, ..._ctx, ...props }
  withPosthog(ph => ph.capture(event, payload, { transport: 'sendBeacon' }))
}

/** setOnce: person properties set only if absent (the first campaign stays the person's). */
export function identifyUser(id, props = {}, setOnce = undefined) {
  withPosthog(ph => ph.identify(id, props, setOnce))
}

export function resetAnalytics() {
  _ctx = {}
  withPosthog(ph => ph.reset())
}
