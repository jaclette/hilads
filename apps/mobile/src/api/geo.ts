import { BASE_URL } from '@/constants';

// First-launch IP→city detection, with NO GPS prompt.
//
// Reuses the SAME edge function the web landing calls - https://hilads.live/api/geo
// (on BASE_URL, not the api.* backend). It reads the device's IP at Vercel's edge
// and returns the nearest supported city by proximity / country fallback. Public
// GET, no auth, no new mobile-specific endpoint.
//
// Returns a City on a confident match, or null on unknown / timeout / offline /
// error - in which case the caller routes to the first-time city picker.

// Same budget as the web (1.5 s). /api/geo itself takes ~0.25 s at the edge, plus the network:
// 0.4-0.6 s on a fast line, more for a phone's first connection on mobile data. The old 500 ms
// made 237 of ~500 new users in 90 days time out to the city picker (2026-12-04). It only gates
// the first launch, and the AbortController below still caps it.
// 2026-12-17: 1.5 s is now only how long the boot screen waits (GEO_BOOT_WAIT_MS); the request itself may take
// up to 10 s in the background (all three Indonesian first launches of 16 Dec timed out at 1.5 s on mobile data).
export const GEO_BOOT_WAIT_MS = 1500;
export const GEO_TIMEOUT_MS = 10_000;

import { parseGeo, type IpDetectFailure, type IpDetectResult } from './geoParse';

export { parseGeo };
export type { IpDetectFailure, IpDetectResult };

export async function fetchIpCity(): Promise<IpDetectResult> {
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), GEO_TIMEOUT_MS);
  try {
    const r = await fetch(`${BASE_URL}/api/geo`, {
      signal: ctrl.signal,
      headers: { Accept: 'application/json' },
    });
    if (!r.ok) return { city: null, failure: 'error' };
    return parseGeo(await r.json());
  } catch (e: any) {
    // Abort (timeout) vs network-down (offline) vs anything else.
    const failure: IpDetectFailure = e?.name === 'AbortError' ? 'timeout' : 'offline';
    return { city: null, failure };
  } finally {
    clearTimeout(timer);
  }
}

