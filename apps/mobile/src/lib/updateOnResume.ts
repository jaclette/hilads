import { useEffect } from 'react';
import { AppState } from 'react-native';
import * as Updates from 'expo-updates';
import { track } from '@/services/analytics';
import { isCritical, markApplyViaResume } from '@/lib/launchMetrics';

/**
 * Updates on resume (2026-12-25): an update is only applied at a full start, and Android keeps the app alive in the
 * background for days, so a phone that was only ever brought back kept running the old code (the owner's Android ran
 * the 2.3.0 built-in bundle a whole day after the fixes went out). Back after BACKGROUND_MS or more in the
 * background: check, download, and restart into the update; nothing happens when there is none. A photo in progress
 * is kept on the phone (the draft), so a restart loses nothing.
 */
const BACKGROUND_MS = 15 * 60 * 1000;

export function useUpdateOnResume(): void {
  useEffect(() => {
    if (__DEV__ || !Updates.isEnabled) return;
    let leftAt: number | null = null;
    let busy = false;
    const sub = AppState.addEventListener('change', state => {
      if (state === 'background') { leftAt = Date.now(); return; }
      if (state !== 'active' || leftAt === null || busy) return;
      const away = Date.now() - leftAt;
      leftAt = null;
      if (away < BACKGROUND_MS) return;
      busy = true;
      (async () => {
        try {
          const t0 = Date.now();
          let check: Awaited<ReturnType<typeof Updates.checkForUpdateAsync>>;
          try { check = await Updates.checkForUpdateAsync(); } catch (e) {
            track('update_check_started', { source: 'resume', result: 'error', check_ms: Date.now() - t0 });
            throw e;
          }
          track('update_check_started', { source: 'resume', result: check.isAvailable ? 'available' : 'none', check_ms: Date.now() - t0,
            critical: check.isAvailable ? isCritical(check.manifest) : null });
          if (!check.isAvailable) return;
          const t1 = Date.now();
          let got: Awaited<ReturnType<typeof Updates.fetchUpdateAsync>>;
          try { got = await Updates.fetchUpdateAsync(); } catch (e) {
            track('update_downloaded', { source: 'resume', result: 'error', ms: Date.now() - t1 });
            throw e;
          }
          track('update_downloaded', { source: 'resume', result: got.isNew ? 'downloaded' : 'nothing', ms: Date.now() - t1 });
          if (!got.isNew) return;
          track('app_update_on_resume', { away_min: Math.round(away / 60000) });
          await markApplyViaResume();
          await Updates.reloadAsync();
        } catch { /* offline: the next start applies it */ } finally { busy = false; }
      })();
    });
    return () => sub.remove();
  }, []);
}
