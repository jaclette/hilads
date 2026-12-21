import { useEffect, useState } from 'react';
import { fetchHiHub, type HiHub } from '@/api/hi';
import { readOffline, writeOffline } from '@/lib/offlineCache';

/**
 * The Hi hub, kept (owner, 2026-12-21: Hi was slow to open: GET /hi takes 0.3 to 1.5 s and the screen showed grey
 * blocks on every open). The last loaded hub shows at once (in memory, and on the phone for a cold start) and is
 * refreshed in the background; Today starts loading it as soon as it opens (prefetchHub), so Hi is usually ready.
 * One hub per account / guest and city; another key never shows someone else's.
 */
type Who = { owner: string; guestId: string | null; cityId: string | number | null };
type Entry = { hub: HiHub | null; at: number; inflight: Promise<HiHub> | null };

const FRESH_MS = 20_000;   // a prefetch within this window is skipped
const entries = new Map<string, Entry>();
const listeners = new Set<() => void>();
const keyOf = (w: Who) => `${w.owner}|${w.cityId ?? ''}`;
const offlineKey = (w: Who) => `hiHub:${keyOf(w)}`;
const entry = (k: string): Entry => {
  let e = entries.get(k);
  if (!e) { e = { hub: null, at: 0, inflight: null }; entries.set(k, e); }
  return e;
};

/** Load (one request at a time per key); the screen and the prefetch share it. */
export function loadHub(w: Who): Promise<HiHub> {
  const e = entry(keyOf(w));
  if (e.inflight) return e.inflight;
  e.inflight = fetchHiHub(w.guestId, w.cityId)
    .then(h => {
      e.hub = h; e.at = Date.now();
      writeOffline(offlineKey(w), h);
      listeners.forEach(l => l());
      return h;
    })
    .finally(() => { e.inflight = null; });
  return e.inflight;
}

/** Start loading unless it's fresh (Today opening). Never throws. */
export function prefetchHub(w: Who): void {
  const e = entry(keyOf(w));
  if (e.inflight || Date.now() - e.at < FRESH_MS) return;
  loadHub(w).catch(() => {});
}

/** The kept hub for this key: memory, else the phone's copy (read once). */
export function useKeptHub(w: Who): HiHub | null {
  const k = keyOf(w);
  const [, bump] = useState(0);
  useEffect(() => {
    const l = () => bump(n => n + 1);
    listeners.add(l);
    const e = entry(k);
    if (!e.hub) {
      readOffline<HiHub>(offlineKey(w)).then(h => {
        if (h && !entry(k).hub) { entry(k).hub = h; l(); }
      });
    }
    return () => { listeners.delete(l); };
  }, [k]); // eslint-disable-line react-hooks/exhaustive-deps
  return entry(k).hub;
}
