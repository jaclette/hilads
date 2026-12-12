import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Application from 'expo-application';
import { Platform } from 'react-native';
import { installReferrer } from '@/features/invites/invite';

/**
 * The teaser guess made on the web before the install (2026-12-12, owner: the guess carries into the app). Android
 * only: the web Trip page's Play link carries hilads_guess (a|b|c) and hilads_season in Play's `referrer`, read here
 * through the Play Install Referrer. iOS has no such channel: the guest re-picks in one tap on Trip.
 * Used once per install: the root layout opens Trip, TeaserScreen places the guess and opens the sign-up sheet.
 */
const DONE = 'hilads_carried_guess_done';

export type Carried = { guess: string; season: number | null };

/** The guess in a Play install referrer, else null. Pure. */
export function parseCarried(referrer: string | null | undefined): Carried | null {
  let r = referrer ?? '';
  try { r = decodeURIComponent(r); } catch { /* as it is */ }
  const q = new URLSearchParams(r.replace(/^\?/, ''));
  const guess = q.get('hilads_guess');
  if (q.get('hilads_action') !== 'teaser' || !guess || !/^[a-z]$/.test(guess)) return null;
  const season = Number(q.get('hilads_season'));
  return { guess, season: Number.isInteger(season) && season > 0 ? season : null };
}

async function read(): Promise<Carried | null> {
  if (Platform.OS !== 'android') return null;
  try {
    if (await AsyncStorage.getItem(DONE)) return null;
    // Kept at first launch by captureInstallReferrer; Play keeps it too, so it is read again if missing.
    let raw = await installReferrer();
    if (!raw) {
      raw = await Promise.race([
        Application.getInstallReferrerAsync(),
        new Promise<string>(resolve => setTimeout(() => resolve(''), 4000)),
      ]);
    }
    return parseCarried(raw);
  } catch {
    return null;
  }
}

const OPENED = 'hilads_carried_trip_opened';

/** True once per install when a carried guess waits: the root layout then opens Trip. */
export async function openTripForCarried(): Promise<boolean> {
  try {
    if (await AsyncStorage.getItem(OPENED)) return false;
    if ((await read()) === null) return false;
    await AsyncStorage.setItem(OPENED, '1');
    return true;
  } catch {
    return false;
  }
}

/** The carried guess for this season and these options, used up; null when none, another season or an unknown option. */
export async function takeCarriedGuess(seasonId: number, keys: string[]): Promise<string | null> {
  const c = await read();
  if (!c) return null;
  if (c.season !== null && c.season !== seasonId) return null;
  await AsyncStorage.setItem(DONE, '1').catch(() => {});
  return keys.includes(c.guess) ? c.guess : null;
}
