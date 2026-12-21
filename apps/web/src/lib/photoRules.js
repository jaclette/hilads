import { useSyncExternalStore } from 'react'

// The Photo rules page (2026-12-21, as the app's /photo-rules): one overlay mounted at the root (main.jsx), so the
// play flow, Settings, the notification and a /photo-rules link all open the same page. null = closed, else the source.
let source = null
const listeners = new Set()
export function openPhotoRules(from = 'link') { source = from; listeners.forEach(l => l()) }
export function closePhotoRules() { source = null; listeners.forEach(l => l()) }
export const usePhotoRulesSource = () =>
  useSyncExternalStore(l => { listeners.add(l); return () => listeners.delete(l) }, () => source)
