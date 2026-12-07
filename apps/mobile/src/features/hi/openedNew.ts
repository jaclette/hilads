import { useEffect, useState } from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';

/**
 * The new players I opened from the Hi bubbles row (2026-12-07, the owner's choice: on this phone only). An opened new player
 * loses the NEW badge and moves after the unseen ones; the ones I welcomed come from the server (a 'welcome' wave).
 * Kept 30 days, 200 at most.
 */
const KEY = 'hi_new_opened_v1';
const KEEP_MS = 30 * 86_400_000;
let opened: Record<string, number> = {};
const subs = new Set<() => void>();
AsyncStorage.getItem(KEY).then(v => {
  try { opened = v ? JSON.parse(v) : {}; } catch { opened = {}; }
  subs.forEach(f => f());
}).catch(() => {});

export function markNewOpened(id: string): void {
  const now = Date.now();
  const kept = Object.entries({ ...opened, [id]: now }).filter(([, at]) => now - at < KEEP_MS).sort((a, b) => b[1] - a[1]).slice(0, 200);
  opened = Object.fromEntries(kept);
  AsyncStorage.setItem(KEY, JSON.stringify(opened)).catch(() => {});
  subs.forEach(f => f());
}

export function useOpenedNew(): Record<string, number> {
  const [, tick] = useState(0);
  useEffect(() => { const f = () => tick(n => n + 1); subs.add(f); return () => { subs.delete(f); }; }, []);
  return opened;
}
