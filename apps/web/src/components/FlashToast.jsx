import { useEffect, useState, useSyncExternalStore } from 'react'

/**
 * A short confirmation over any screen ("Profile saved", 2026-12-19; the app's ui/FlashToast): flash(text) from
 * anywhere, shown for 2.2 s, read by screen readers (polite). Mounted once in App.
 */
let message = null
let seq = 0
const listeners = new Set()
const subscribe = (l) => { listeners.add(l); return () => listeners.delete(l) }

export function flash(text) {
  message = { text, id: ++seq }
  listeners.forEach(l => l())
}

export default function FlashToast() {
  const m = useSyncExternalStore(subscribe, () => message)
  const [shown, setShown] = useState(null)
  useEffect(() => {
    if (!m) return undefined
    setShown(m) // eslint-disable-line react-hooks/set-state-in-effect
    const id = setTimeout(() => setShown(s => (s?.id === m.id ? null : s)), 2200)
    return () => clearTimeout(id)
  }, [m])
  return <div className="flash-toast-region" role="status" aria-live="polite">{shown && <p key={shown.id} className="set-toast flash-toast">{shown.text}</p>}</div>
}
