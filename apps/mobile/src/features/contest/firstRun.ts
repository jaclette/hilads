import { useEffect, useState } from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { openTripForCarried } from './carriedGuess';
import { contestOverviewNow } from './useContestTab';

/**
 * The first run opens on Trip (2026-12-17, owner, after the Instagram ads: the 3 Indonesian installs opened on Today,
 * one never saw the sign-up). A guest's first run, while the teaser is on:
 *  - a guess carried by Play's install referrer: Trip, the guess placed, the account sheet on top (TeaserScreen);
 *  - no carried guess (iPhone, or an install without a web guess): Trip, the guess first, then the same sheet.
 * Once per install. While Trip leads, the first-time city picker waits; it comes after the sheet, only if no city
 * was found by then (see useAppBoot).
 */
const DONE = 'hilads_first_run_trip';

export type FirstRunMode = 'carried' | 'guess';

let newInstall = false;               // boot: no city was ever chosen on this phone
let mode: FirstRunMode | null = null; // Trip leads the first run (null = it does not, or it ended)
const subs = new Set<() => void>();
const emit = () => subs.forEach(f => f());

/** Boot found no city on this phone: a new install (or one that never got past the city question). */
export function markNewInstall(): void { newInstall = true; }

/** This launch is a new install's (boot found no city): its first launch. */
export function isNewInstall(): boolean { return newInstall; }

export function firstRunMode(): FirstRunMode | null { return mode; }

/** The sheet was closed (account made or not): the first run is over, the city picker may come. */
export function endFirstRun(): void {
  if (mode === null) return;
  mode = null;
  emit();
}

/** A carried guess that cannot be used (another season, an unknown option): the guess first, then the sheet. */
export function firstRunToGuess(): void {
  if (mode === 'carried') mode = 'guess';
}

/** True while Trip leads the first run. */
export function useFirstRunActive(): boolean {
  const [, tick] = useState(0);
  useEffect(() => { const f = () => tick(n => n + 1); subs.add(f); return () => { subs.delete(f); }; }, []);
  return mode !== null;
}

/** Decides once, after boot, whether Trip opens first. Never throws. */
export async function startFirstRun(hasAccount: boolean): Promise<FirstRunMode | null> {
  try {
    if (hasAccount) return null;
    if (await openTripForCarried()) {
      await AsyncStorage.setItem(DONE, '1');
      mode = 'carried'; emit();
      return mode;
    }
    if (!newInstall || await AsyncStorage.getItem(DONE)) return null;
    const o = await contestOverviewNow(4000);
    if (!o?.season || o.season.phase !== 'teaser' || !o.teaser || o.teaser.myGuess) return null;
    await AsyncStorage.setItem(DONE, '1');
    mode = 'guess'; emit();
    return mode;
  } catch {
    return null;
  }
}
