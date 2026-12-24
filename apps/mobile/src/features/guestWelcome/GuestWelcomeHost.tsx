import { useEffect, useRef } from 'react';
import { Linking } from 'react-native';
import * as Notifications from 'expo-notifications';
import { useRouter, useSegments } from 'expo-router';
import { useApp } from '@/context/AppContext';
import { fetchGuestWelcome } from '@/api/guestWelcome';
import { isNewInstall } from '@/features/contest/firstRun';
import { contestOverviewNow } from '@/features/contest/useContestTab';
import { accountCreated, countLaunch, mayShow, setOpen } from './guestWelcome';

/** The app was opened by a link or a notification tap (this cold start): the screen stays away. */
async function openedFromOutside(): Promise<boolean> {
  try {
    const url = await Linking.getInitialURL();
    if (url) {
      // A bare open of the scheme (dev builds pass one) is not a deep link; any path or query is.
      const rest = url.replace(/^[a-z][a-z0-9+.-]*:\/\/[^/?#]*/i, '').replace(/^\/+/, '');
      if (rest !== '' && !/^\?*$/.test(rest) && !rest.startsWith('expo-development-client')) return true;
    }
  } catch {}
  try {
    const r = await Notifications.getLastNotificationResponseAsync();
    const at = r?.notification?.date ?? 0;
    if (r && Date.now() - at < 10 * 60 * 1000) return true;
  } catch {}
  return false;
}

const wait = (ms: number) => new Promise(r => setTimeout(r, ms));

/**
 * Decides once per cold start whether the guest welcome opens (features/guestWelcome). ready = boot over, the Stack
 * mounted, the first run decided and not leading, no boot redirect pending. Counts the launch for every phone.
 * Also counts an account made after "I'm in" (whatever sheet made it).
 */
export function GuestWelcomeHost({ ready }: { ready: boolean }) {
  const { account } = useApp();
  const segments = useSegments();
  const router = useRouter();
  const decided = useRef(false);
  const accountRef = useRef(account);
  accountRef.current = account;
  const segRef = useRef(segments);
  segRef.current = segments;

  useEffect(() => {
    if (!ready || decided.current) return;
    decided.current = true;
    void (async () => {
      const launch = await countLaunch(isNewInstall());
      if (accountRef.current || launch < 2) return;
      if (await openedFromOutside()) return;
      if (!(await mayShow())) return;
      const [data, overview] = await Promise.all([fetchGuestWelcome().catch(() => null), contestOverviewNow(4000)]);
      if (!data?.enabled) return;
      await wait(1200);
      // Still a guest, still on a tab (not the camera, a deep-linked screen, /contest-join, a sheet route).
      if (accountRef.current || segRef.current[0] !== '(tabs)') return;
      setOpen(data, launch, !!overview?.teaser?.myGuess);
      router.push('/guest-welcome' as never);
    })();
  }, [ready]); // eslint-disable-line react-hooks/exhaustive-deps

  const prev = useRef(account);
  useEffect(() => {
    if (!prev.current && account) accountCreated();
    prev.current = account;
  }, [account]);

  return null;
}
