import { useEffect, useState, useSyncExternalStore } from 'react'
import { track } from './analytics'

/**
 * Profile completion (owner, 2026-12-19; web parity of the app's src/features/profile/completion.ts). Incomplete =
 * no photo or no bio. While incomplete, the Passport shows a card at the top and its tab a dot, until dismissed:
 * the first close hides them for 7 days, they come back once, the second close hides them for good. Both go once
 * the profile is complete. The first time it becomes complete, the passport card shows "Passport complete" once.
 * Kept in this browser, per account.
 */
const DISMISS_DAYS = 7
const KEY = (id) => `hilads_profile_completion_${id}`
const EMPTY = { dismissedAt: null, dismissals: 0, sawIncomplete: false, celebrated: false }
const listeners = new Set()
const cache = new Map()

function read(id) {
  if (!id) return EMPTY
  if (!cache.has(id)) {
    let v = EMPTY
    try { const raw = localStorage.getItem(KEY(id)); if (raw) v = { ...EMPTY, ...JSON.parse(raw) } } catch { /* private mode or a broken value */ }
    cache.set(id, v)
  }
  return cache.get(id)
}
function save(id, patch) {
  if (!id) return
  const v = { ...read(id), ...patch }
  cache.set(id, v)
  try { localStorage.setItem(KEY(id), JSON.stringify(v)) } catch { /* private mode: this visit only */ }
  listeners.forEach(l => l())
}
const subscribe = (l) => { listeners.add(l); return () => listeners.delete(l) }

export function useProfileCompletion(account) {
  const id = account?.id ?? null
  const s = useSyncExternalStore(subscribe, () => read(id))
  const [now] = useState(() => Date.now())
  const hasPhoto = !!account?.profile_photo_url
  const hasBio = !!account?.about_me?.trim()
  // The username still the generated one ("tinycrab63", 2026-12-21): /me sends username_generated.
  const hasUsername = !account?.username_generated
  const incomplete = !!account && (!hasPhoto || !hasBio || !hasUsername)
  useEffect(() => { if (incomplete && !s.sawIncomplete) save(id, { sawIncomplete: true }) }, [id, incomplete, s.sawIncomplete])
  const snoozed = s.dismissals >= 2 || (s.dismissals === 1 && s.dismissedAt !== null && now - s.dismissedAt < DISMISS_DAYS * 86400000)
  return {
    hasUsername, hasPhoto, hasBio, incomplete,
    show: incomplete && !snoozed,
    celebrate: !!account && !incomplete && s.sawIncomplete && !s.celebrated,
    dismiss: () => {
      track('profile_completion_dismissed', { username: hasUsername, photo: hasPhoto, bio: hasBio, times: s.dismissals + 1, platform_surface: 'web' })
      save(id, { dismissedAt: Date.now(), dismissals: s.dismissals + 1 })
    },
    celebrated: () => save(id, { celebrated: true }),
  }
}
