import { Linking } from 'react-native';

/**
 * Opens a link outside the app (2026-12-14, Sentry "Unable to open URL: https://hilads.live/terms"): iOS refuses an
 * open while the app isn't fully active (a sheet or the keyboard closing, a second tap while the first opens) and
 * Linking.openURL then rejects. One retry a moment later; never thrown, so a refusal is never an unhandled error.
 */
export function openUrl(url: string): void {
  if (!url) return;
  Linking.openURL(url).catch(() => {
    setTimeout(() => { Linking.openURL(url).catch(() => {}); }, 400);
  });
}
