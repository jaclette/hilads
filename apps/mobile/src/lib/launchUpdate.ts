import { useEffect, useState } from 'react';
import * as Updates from 'expo-updates';
import { track } from '@/services/analytics';
import { isCritical } from '@/lib/launchMetrics';

/**
 * The update at launch, for builds from 2.3.1 on (owner, 2026-12-25): the native side no longer waits on the splash
 * (fallbackToCacheTimeout 0, checkAutomatically ON_ERROR_RECOVERY: it only checks after a crash, to recover). Our code
 * checks at every launch:
 * - the first launch of an install, or an update marked critical (publish-update.sh --critical): the "Getting the
 *   latest version" screen with the download's real progress, 10 s at most, then the player goes on with the code
 *   they have (the download carries on and the update applies at the next launch);
 * - every other launch: nothing to wait for; the update downloads in the background and applies at the next launch.
 * Older builds (checkAutomatically ON_LOAD) never run this: their native side already checked.
 */

export const GATE_MAX_MS = 10_000;

/** This build checks from our code (2.3.1 and later). */
export function checksFromJs(): boolean {
  if (__DEV__ || !Updates.isEnabled) return false;
  const v = String(Updates.checkAutomatically ?? '');
  return v === 'ON_ERROR_RECOVERY' || v === 'ERROR_RECOVERY_ONLY' || v === 'NEVER';
}

export type GateState =
  | { phase: 'idle' }                                   // no wait: open the app
  | { phase: 'checking' }
  | { phase: 'downloading'; progress: number | null };  // the screen shows

type Listener = (s: GateState) => void;
let state: GateState = { phase: 'idle' };
const listeners = new Set<Listener>();
const set = (s: GateState) => { state = s; listeners.forEach(l => l(s)); };

let started = false;

/**
 * Called once at the start of our code. $firstLaunch: no identity stored yet (a new install). Resolves when the app
 * may open: at once on an ordinary launch; on a gated one, after the restart into the update (which never resolves)
 * or after GATE_MAX_MS.
 */
export function startLaunchUpdate(firstLaunch: boolean): void {
  if (started || !checksFromJs()) return;
  started = true;
  void run(firstLaunch).catch(() => set({ phase: 'idle' }));
}

async function run(firstLaunch: boolean): Promise<void> {
  const t0 = Date.now();
  // A first launch shows the screen while it checks, so a slow check is visible too.
  if (firstLaunch) set({ phase: 'checking' });
  let check: Awaited<ReturnType<typeof Updates.checkForUpdateAsync>>;
  try {
    check = await withTimeout(Updates.checkForUpdateAsync(), firstLaunch ? GATE_MAX_MS : 30_000);
  } catch {
    track('update_check_started', { source: 'launch_js', result: 'error', check_ms: Date.now() - t0, first_launch: firstLaunch });
    set({ phase: 'idle' });
    return;
  }
  const critical = check.isAvailable ? isCritical(check.manifest) === true : false;
  track('update_check_started', { source: 'launch_js', result: check.isAvailable ? 'available' : 'none', check_ms: Date.now() - t0,
    first_launch: firstLaunch, critical });
  if (!check.isAvailable) { set({ phase: 'idle' }); return; }

  const gated = firstLaunch || critical;
  const left = GATE_MAX_MS - (Date.now() - t0);
  if (gated && left > 500) set({ phase: 'downloading', progress: null });
  else set({ phase: 'idle' });

  const t1 = Date.now();
  const download = Updates.fetchUpdateAsync()
    .then(r => {
      track('update_downloaded', { source: 'launch_js', result: r.isNew ? 'downloaded' : 'nothing', ms: Date.now() - t1, gated });
      return r;
    })
    .catch(e => {
      track('update_downloaded', { source: 'launch_js', result: 'error', ms: Date.now() - t1, gated });
      throw e;
    });
  if (!gated || left <= 500) { download.catch(() => {}); return; }   // applies at the next launch

  // The progress, from the native state (0..1) while the gate is up.
  const sub = safeListen(p => { if (state.phase === 'downloading') set({ phase: 'downloading', progress: p }); });
  try {
    const r = await withTimeout(download, left);
    if (r.isNew) {
      track('update_gate_restart', { first_launch: firstLaunch, critical, ms: Date.now() - t0 });
      await Updates.reloadAsync();
      return;
    }
  } catch {
    // Too slow or failed: go on with the code we have; a running download still finishes and applies next launch.
    track('update_gate_gave_up', { first_launch: firstLaunch, critical, ms: Date.now() - t0 });
    download.catch(() => {});
  } finally {
    sub?.remove();
  }
  set({ phase: 'idle' });
}

function withTimeout<T>(p: Promise<T>, ms: number): Promise<T> {
  return new Promise<T>((resolve, reject) => {
    const t = setTimeout(() => reject(new Error('timeout')), Math.max(0, ms));
    p.then(v => { clearTimeout(t); resolve(v); }, e => { clearTimeout(t); reject(e); });
  });
}

function safeListen(onProgress: (p: number | null) => void): { remove(): void } | null {
  try {
    const mod = Updates as unknown as { addUpdatesStateChangeListener?: (l: (e: { context?: { downloadProgress?: number } }) => void) => { remove(): void } };
    if (!mod.addUpdatesStateChangeListener) return null;
    return mod.addUpdatesStateChangeListener(e => {
      const p = e?.context?.downloadProgress;
      onProgress(typeof p === 'number' && Number.isFinite(p) ? Math.max(0, Math.min(1, p)) : null);
    });
  } catch { return null; }
}

export function useLaunchUpdate(): GateState {
  const [s, setS] = useState<GateState>(state);
  useEffect(() => { listeners.add(setS); setS(state); return () => { listeners.delete(setS); }; }, []);
  return s;
}
