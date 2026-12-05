// Web play (2026-12-05): the photo picker has to open INSIDE the tap on "Play" (a browser, iOS above all,
// opens a file picker only from a user's tap). The play flow (WebPlayFlow, mounted at the app's root so it
// survives the landing → app switch of the guest join) registers its file input here; a Play button calls
// openPhotoPicker() synchronously in its click handler, then starts whatever else it needs.

let input = null
let listener = null

export function registerPhotoInput(el) { input = el }

/** Open the device's picker (camera or gallery) now, in the caller's tap. False when no input is mounted. */
export function openPhotoPicker() {
  if (!input) return false
  try { input.value = '' } catch { /* some browsers refuse */ }
  input.click()
  return true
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
