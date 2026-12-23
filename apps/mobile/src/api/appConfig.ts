import AsyncStorage from '@react-native-async-storage/async-storage';
import { api } from './client';

/** GET /app/config (V3-04): versions and switches set by the founder on the server. */
export interface AppConfig {
  minVersion:              string | null;
  latestVersion:           string | null;
  storeUrls:               { ios: string; android: string };
  challengeCreationClosed: boolean;
  /** Dual photo (photo + selfie) capture; absent or false: the previous camera. */
  dualPhoto?:              boolean;
  /** The image CDN (e.g. https://media.hilads.live); absent or null: the resize proxy. */
  mediaUrl?:               string | null;
}

const DUAL_SWITCH_KEY = 'hilads_dual_photo_switch';
let lastDualPhoto: boolean | null = null;

export function fetchAppConfig(): Promise<AppConfig> {
  return api.get<AppConfig>('/app/config').then(c => {
    lastDualPhoto = c.dualPhoto === true;
    AsyncStorage.setItem(DUAL_SWITCH_KEY, lastDualPhoto ? '1' : '0').catch(() => {});
    return c;
  });
}

/**
 * The dual photo switch as last read (this run, else the last one kept on the phone), for the photo screen
 * when the config call is slow (2026-12-23: a slow first answer opened the single camera, no selfie, until
 * the person left and came back). null: never read.
 */
export async function lastKnownDualPhoto(): Promise<boolean | null> {
  if (lastDualPhoto !== null) return lastDualPhoto;
  const v = await AsyncStorage.getItem(DUAL_SWITCH_KEY).catch(() => null);
  return v === null ? null : v === '1';
}
