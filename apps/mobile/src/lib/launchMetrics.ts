import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Updates from 'expo-updates';
import { track } from '@/services/analytics';
import { abandoned, segments, type LogLine } from './launchLog';

/**
 * Launch measurement (owner, 2026-12-25): what happens between tapping the icon and the first screen. Measurement
 * only: nothing here waits, shows anything or changes the boot order.
 *
 * - app_launched: once per start of our code, with the native launch time (the update wait included).
 * - update_check_started: the launch's update check, sent once its result is known (result, check_ms).
 * - update_downloaded: the launch's download (result, ms); 'cut' when the app closed before it finished.
 * - update_applied: the code changed since the last launch (via launch, or resume = the restart on coming back).
 * - first_screen_shown: the first screen, with both phases (native_ms before our code, boot_ms in it).
 * - launch_abandoned: a past native start that never reached our code (the player left on the splash).
 * The check and download come from the native update log (src/lib/launchLog.ts), read at launch and again 20 s and
 * 90 s later for a download still running; each native start is reported once (keys kept in storage).
 */

const JS_START = Date.now();
const K_LAST_UPDATE = 'launch.lastUpdateId';
const K_VIA = 'launch.applyVia';
const K_JS_STARTS = 'launch.jsStarts';
const K_SINCE = 'launch.metricsSince';
const K_DONE = 'launch.reported';
const KEEP = 40;

let started = false;
let firstScreen = false;

export function nativeLaunchMs(): number | null {
  try {
    const d = (Updates as { launchDuration?: number | null }).launchDuration;
    return typeof d === 'number' && Number.isFinite(d) ? Math.round(d) : null;
  } catch { return null; }
}

function runningUpdate(): string {
  return Updates.isEmbeddedLaunch || !Updates.updateId ? 'embedded' : Updates.updateId;
}

/** The --critical flag of publish-update.sh, as a manifest carries it (null when absent or unreadable). */
export function isCritical(manifest: unknown): boolean | null {
  try {
    const m = manifest as { extra?: { expoClient?: { extra?: { updateCritical?: unknown } } } } | null | undefined;
    const v = m?.extra?.expoClient?.extra?.updateCritical;
    return typeof v === 'boolean' ? v : null;
  } catch { return null; }
}

async function readJson<T>(key: string, fallback: T): Promise<T> {
  try { const v = await AsyncStorage.getItem(key); return v ? (JSON.parse(v) as T) : fallback; } catch { return fallback; }
}

/** The first read of this start, shared (2.3.1's update check needs "first launch of this install" before it is written). */
let facts: Promise<{ prev: string | null }> | null = null;
export function launchFacts(): Promise<{ prev: string | null }> {
  facts ??= AsyncStorage.getItem(K_LAST_UPDATE).then(prev => ({ prev }), () => ({ prev: null }));
  return facts;
}

/** Called once from the root layout. Fire and forget. */
export function startLaunchMetrics(): void {
  if (started || __DEV__ || !Updates.isEnabled) return;
  started = true;
  void run().catch(() => {});
}

async function run(): Promise<void> {
  const updateId = runningUpdate();
  const [prev, via, jsStarts, since] = await Promise.all([
    launchFacts().then(f => f.prev),
    AsyncStorage.getItem(K_VIA).catch(() => null),
    readJson<number[]>(K_JS_STARTS, []),
    AsyncStorage.getItem(K_SINCE).catch(() => null),
  ]);
  const starts = [...jsStarts, JS_START].slice(-KEEP);
  await Promise.all([
    AsyncStorage.setItem(K_LAST_UPDATE, updateId),
    AsyncStorage.setItem(K_JS_STARTS, JSON.stringify(starts)),
    via ? AsyncStorage.removeItem(K_VIA) : Promise.resolve(),
    since ? Promise.resolve() : AsyncStorage.setItem(K_SINCE, String(JS_START)),
  ]).catch(() => {});

  track('app_launched', {
    native_ms: nativeLaunchMs(),
    update_id: updateId,
    embedded: updateId === 'embedded',
    emergency: Updates.isEmergencyLaunch === true,
    emergency_reason: Updates.emergencyLaunchReason ?? null,
    first_launch: prev === null,
    critical: isCritical(Updates.manifest),
    check_mode: Updates.checkAutomatically ?? null,
  });
  if (prev !== null && prev !== updateId) track('update_applied', { from: prev, to: updateId, via: via === 'resume' ? 'resume' : 'launch' });

  // Before this version measured nothing: older native starts have no JS start next to them, so they are not judged.
  const sinceTs = since ? Number(since) : JS_START;
  await readLog(starts, sinceTs);
  setTimeout(() => { void readLog(starts, sinceTs).catch(() => {}); }, 20_000);
  setTimeout(() => { void readLog(starts, sinceTs).catch(() => {}); }, 90_000);
}

async function readLog(jsStarts: number[], sinceTs: number): Promise<void> {
  let lines: LogLine[];
  try {
    const entries = await Updates.readLogEntriesAsync(24 * 3600 * 1000);
    lines = entries.map(e => ({ timestamp: Number(e.timestamp), message: String(e.message ?? '') }));
  } catch { return; }
  const segs = segments(lines);
  if (!segs.length) return;
  const done = new Set(await readJson<string[]>(K_DONE, []));
  const add: string[] = [];
  const once = (key: string, fn: () => void) => { if (done.has(key)) return; done.add(key); add.push(key); fn(); };

  segs.forEach((s, i) => {
    const next = segs[i + 1]?.start ?? null;
    const current = next === null && s.start <= JS_START;
    const past = next !== null;
    if (s.checkAt !== null && s.checkEnd !== null) {
      once(`c:${s.start}`, () => track('update_check_started', {
        source: 'launch', result: s.checkResult, check_ms: s.checkEnd! - s.checkAt!, after_start_ms: s.checkAt! - s.start,
        this_launch: current,
      }));
    }
    if (s.downloadAt !== null && s.downloadEnd !== null) {
      once(`d:${s.start}`, () => track('update_downloaded', {
        source: 'launch', result: s.downloadResult, ms: s.downloadEnd! - s.downloadAt!, this_launch: current,
      }));
    } else if (s.downloadAt !== null && past && jsStarts.some(t => t >= s.start && t < next!)) {
      // Our code ran, the download went on in the background, and the app closed before it finished.
      once(`d:${s.start}`, () => track('update_downloaded', { source: 'launch', result: 'cut', ms: s.last - s.downloadAt!, this_launch: false }));
    }
    if (past && s.start >= sinceTs) {
      const a = abandoned(s, next, jsStarts);
      if (a) once(`a:${s.start}`, () => track('launch_abandoned', { ...a, at: new Date(s.start).toISOString() }));
    }
  });
  if (add.length) {
    const keep = [...done].slice(-200);
    AsyncStorage.setItem(K_DONE, JSON.stringify(keep)).catch(() => {});
  }
}

/** From the screen tracking: the first screen of this start of our code. */
export function noteFirstScreen(screen: string): void {
  if (firstScreen || screen === 'index') return;
  firstScreen = true;
  if (__DEV__) return;
  const native = nativeLaunchMs();
  const boot = Date.now() - JS_START;
  track('first_screen_shown', { screen, native_ms: native, boot_ms: boot, total_ms: native === null ? null : native + boot });
}

/** From the update on resume: the next start is a restart into an update. */
export async function markApplyViaResume(): Promise<void> {
  await AsyncStorage.setItem(K_VIA, 'resume').catch(() => {});
}
