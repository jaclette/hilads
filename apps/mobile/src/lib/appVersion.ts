import * as Application from 'expo-application';
import Constants from 'expo-constants';
import { Platform } from 'react-native';
import * as Updates from 'expo-updates';

/** The installed app's version ("1.8.0"): the store build's own, else app.json's (OTA updates never change it). */
export const APP_BUILD_VERSION: string =
  Application.nativeApplicationVersion ?? Constants.expoConfig?.version ?? '0.0.0';

/**
 * Who is calling, on every request to the API (the client and the few raw
 * fetches): the platform and this version. The server answers GET /app/config
 * for this platform, and only blocks apps that send no version (up to 1.7.1).
 */
export function appHeaders(): Record<string, string> {
  return { 'X-Platform': Platform.OS, 'X-App-Version': APP_BUILD_VERSION };
}

/**
 * What this phone runs, for every analytics event (2026-12-14: iPhones sat on runtime 2.2.0 for a week, unseen):
 * the store build number, the update runtime, the update it launched ('embedded' = the store build's own code)
 * and when that update was published.
 */
export function runtimeInfo(): Record<string, string | number | null> {
  const embedded = Updates.isEmbeddedLaunch || !Updates.updateId;
  // How long this launch took, the wait for an update included (2026-12-17, owner: Admin › Teaser funnel's first
  // launches). The native value exists in every SDK 58 build; read defensively all the same.
  let launchMs: number | null = null;
  try { const d = (Updates as { launchDuration?: number | null }).launchDuration; launchMs = typeof d === 'number' && Number.isFinite(d) ? Math.round(d) : null; } catch { launchMs = null; }
  return {
    app_launch_ms: launchMs,
    app_build_number: Application.nativeBuildVersion ?? null,
    app_runtime: Updates.runtimeVersion ?? null,
    app_update_id: embedded ? 'embedded' : Updates.updateId,
    app_update_created: embedded ? null : (Updates.createdAt ? Updates.createdAt.toISOString() : null),
  };
}

/** "1.8" / "1.8.0" → [1, 8, 0]; null when not a version. */
function parts(v: string | null | undefined): number[] | null {
  const m = /^(\d+)\.(\d+)(?:\.(\d+))?$/.exec((v ?? '').trim());
  return m ? [Number(m[1]), Number(m[2]), Number(m[3] ?? 0)] : null;
}

/** Is `version` older than `than`? False when either is not a version. Numeric: 1.10.0 > 1.9.2. */
export function isOlderVersion(version: string | null | undefined, than: string | null | undefined): boolean {
  const a = parts(version);
  const b = parts(than);
  if (!a || !b) return false;
  for (let i = 0; i < 3; i++) {
    if (a[i] !== b[i]) return a[i] < b[i];
  }
  return false;
}

/**
 * What this phone really runs, for Settings and the debug screen: the store version and
 * build, then the update it launched ("built-in" = the store bundle, no update applied).
 * Ex. "v2.2.1 (305) · update 01a1f851 · Nov 20". Not translated: it is read back to support.
 */
export function appVersionLabel(): string {
  const build = Application.nativeBuildVersion;
  let update = 'built-in';
  if (!Updates.isEmbeddedLaunch && Updates.updateId) {
    const at = Updates.createdAt;
    update = `update ${Updates.updateId.slice(0, 8)}`
      + (at ? ` · ${at.toLocaleDateString('en', { month: 'short', day: 'numeric' })}` : '');
  }
  return `v${APP_BUILD_VERSION}${build ? ` (${build})` : ''} · ${update}`;
}
