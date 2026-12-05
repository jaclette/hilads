// Web play (2026-12-05): the photo picker has to open INSIDE the tap on "Play" (a browser, iOS above all,
// opens a file picker only from a user's tap). The play flow (WebPlayFlow, mounted at the app's root so it
// survives the landing → app switch of the guest join) registers its file input here; a Play button calls
// openPhotoPicker() synchronously in its click handler, then starts whatever else it needs.

let input = null
let listener = null

export function registerPhotoInput(el) { input = el }

/**
 * Open the device's picker (camera or gallery) now, in the caller's tap. False when no input is mounted.
 * Some in-app browsers never open it (2026-12-05: the Reddit app on Android: an Android WebView shows a
 * file picker only if its app supports one). When the page neither loses focus nor gets a file within
 * 1.5 s, the play flow is told (onPickerBlocked) and offers to open the page in the phone's browser.
 */
export function openPhotoPicker() {
  if (!input) return false
  try { input.value = '' } catch { /* some browsers refuse */ }
  let opened = false
  const mark = () => { opened = true }
  const events = ['blur', 'pagehide']
  events.forEach((e) => window.addEventListener(e, mark, { once: true }))
  document.addEventListener('visibilitychange', mark, { once: true })
  input.addEventListener('change', mark, { once: true })
  input.click()
  setTimeout(() => {
    events.forEach((e) => window.removeEventListener(e, mark))
    document.removeEventListener('visibilitychange', mark)
    if (!opened && !input?.files?.length) blockedListener?.()
  }, 1500)
  return true
}

let blockedListener = null
export function onPickerBlocked(fn) { blockedListener = fn; return () => { if (blockedListener === fn) blockedListener = null } }

/** This page in the phone's own browser (same path, the visit's utm tags kept): an Android intent to Chrome, else the URL. */
export function browserLink(tags = {}) {
  const q = new URLSearchParams({ ...tags, from_app_browser: '1' }).toString()
  const url = `${window.location.origin}/?${q}`
  const ua = navigator.userAgent || ''
  if (!/android/i.test(ua)) return { url, intent: null }
  const host = window.location.host
  return { url, intent: `intent://${host}/?${q}#Intent;scheme=https;package=com.android.chrome;S.browser_fallback_url=${encodeURIComponent(url)};end` }
}

/** The app hosting this page, when it's an in-app browser we know (for the hint and analytics). */
export function inAppBrowser() {
  const ua = typeof navigator !== 'undefined' ? navigator.userAgent || '' : ''
  if (/Reddit\//i.test(ua)) return 'reddit'
  if (/FBAN|FBAV|FB_IAB/i.test(ua)) return 'facebook'
  if (/Instagram/i.test(ua)) return 'instagram'
  if (/musical_ly|TikTok|BytedanceWebview/i.test(ua)) return 'tiktok'
  if (/; wv\)/.test(ua)) return 'android_webview'
  return null
}

/** The play flow listens: open(source) shows it (with what's kept of this session's photo). */
export function onPlayRequest(fn) { listener = fn; return () => { if (listener === fn) listener = null } }
export function requestPlay(source) { listener?.(source) }

// This session's photo (uploaded as the guest, not published yet): kept if they leave at the account step.
const KEPT = 'hilads_web_play'
export function keptPhoto() {
  try { return JSON.parse(sessionStorage.getItem(KEPT) || 'null') } catch { return null }
}
export function keepPhoto(v) {
  try { if (v) sessionStorage.setItem(KEPT, JSON.stringify(v)); else sessionStorage.removeItem(KEPT) } catch { /* private mode */ }
}

// What the play flow needs from the app (account, city, guest, callbacks), published by App on each change:
// the flow is mounted beside App (main.jsx), so it lives through every App state (landing, joining, ready).
let ctx = {}
const subs = new Set()
export function setPlayContext(next) { ctx = next; subs.forEach((f) => f()) }
export function subscribePlayContext(fn) { subs.add(fn); return () => subs.delete(fn) }
export function getPlayContext() { return ctx }
