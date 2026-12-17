import { useState, useEffect } from 'react';
import { router } from 'expo-router';
import { useApp } from '@/context/AppContext';
import { loadOrCreateIdentity, generateSessionId, saveIdentity, loadDetectedCity } from '@/lib/identity';
import { socket } from '@/lib/socket';
import { bootstrapChannel, fetchChannels, fetchCityById } from '@/api/channels';
import { fetchIpCity, GEO_BOOT_WAIT_MS, type IpDetectResult } from '@/api/geo';
import { markNewInstall } from '@/features/contest/firstRun';
import { cityForTimezone } from '@/lib/timezoneCity';
import { authMe } from '@/api/auth';
import { fetchMyBlocks } from '@/api/blocks';
import { blockedSetFromApiRows } from '@/lib/blockFilter';
import { clearToken, loadSavedToken } from '@/services/session';
import { clearOffline, readOffline, writeOffline, SAVED_CITY_KEY } from '@/lib/offlineCache';
import i18n, { applyStoredLocale } from '@/i18n';
import { getColdStartNotificationRoute } from '@/features/notifications/NotificationHandler';
import { track, identifyUser } from '@/services/analytics';
import AsyncStorage from '@react-native-async-storage/async-storage';
import type { City, GuestIdentity, User } from '@/types';

const FIRST_LAUNCH_TRACKED = 'hilads_first_launch_tracked';
type FirstTrack = typeof track;

// Boot: max time to wait for fetchChannels() before giving up. If the API is
// unreachable, fetch() has no built-in timeout and the OS TCP timeout is ~75s.
const BOOT_FETCH_TIMEOUT_MS = 8_000;

interface Result {
  retry: () => void;
  /** Where to land once booted (the city picker), or null. Navigated by the root layout. */
  redirect: string | null;
  clearRedirect: () => void;
}

// ── useAppBoot ────────────────────────────────────────────────────────────────
//
// City selection no longer uses GPS. First launch resolves the city server-side
// from the device IP (fetchIpCity → hilads.live/api/geo, no permission prompt);
// on a confident match the guest is silently auto-joined, otherwise routed to the
// first-time city picker. Precise GPS is requested later, per-feature (see
// src/lib/geoFeature.ts). There is NO boot-time or foreground location prompt.

export function useAppBoot(): Result {
  const {
    setIdentity, setSessionId, setAccount,
    setCity, setBooting, setBootError, setWsConnected,
    setUnreadNotifications,
    setDetectedCity, setJustPlacedCity, setJoined, setBootstrapData,
    setBlockedSet,
  } = useApp();

  const [retryCount, setRetryCount] = useState(0);
  // Never router.replace() from here: during boot the Stack isn't mounted yet, so
  // the replace targets the root navigator, which remounts the root layout → boot
  // runs again → replace again: an endless boot screen (offline, or an IP city we
  // can't match). The root layout navigates once the Stack is mounted.
  const [redirect, setRedirect] = useState<string | null>(null);

  function retry() {
    setBootError(null);
    setBooting(true);
    setRetryCount(c => c + 1);
  }

  useEffect(() => {
    let cancelled = false;

    // First-launch city selection WITHOUT GPS. Holds the boot screen until the
    // IP lookup settles (≤500ms), then either silently auto-joins the matched
    // city (auto guest nickname) or routes to the first-time picker.
    // The lookup itself starts at the top of boot (see Phase 1), in parallel with the auth check.
    // The lookup no longer gives up at 1.5 s (2026-12-17, owner: it timed out on all three Indonesian first launches
    // of 16 Dec, on mobile data, and the picker flashed). The boot screen waits GEO_BOOT_WAIT_MS at most; the lookup
    // goes on in the background (GEO_TIMEOUT_MS) and places the guest silently when it answers. Unknown or failed:
    // a supported city on the phone's own timezone (Asia/Jakarta → Jakarta). Only then the first-time picker.
    async function runFirstLaunchDetection(identity: GuestIdentity, sessionId: string, lookup: Promise<IpDetectResult>, trackFirst: FirstTrack) {
      const t0 = Date.now();
      let res = await Promise.race([lookup, new Promise<null>(r => setTimeout(() => r(null), GEO_BOOT_WAIT_MS))]);
      if (cancelled) return;
      const late = res === null;
      if (late) {
        setBooting(false);      // the app opens (Trip for a first run); the city follows
        res = await lookup;
        if (cancelled) return;
      }
      const { failure, match } = res!;
      let city = res!.city;
      let method = 'ip_auto';
      if (city) trackFirst('first_launch_ip_detection_resolved', { city: city.name, match, late, ms: Date.now() - t0 });
      else {
        if (failure) trackFirst('first_launch_ip_detection_failed', { reason: failure, late, ms: Date.now() - t0 });
        else trackFirst('first_launch_ip_detection_resolved', { city: 'unknown', late, ms: Date.now() - t0 });
        city = await cityForTimezone().catch(() => null);
        if (cancelled) return;
        if (city) method = 'timezone';
      }

      if (city) {
        const nickname = identity.nickname; // auto-generated at boot; editable later in ME
        setCity(city);
        const updated = { ...identity, channelId: city.channelId };
        saveIdentity(updated).catch(() => {});
        writeOffline(SAVED_CITY_KEY, city);
        setIdentity(updated);
        bootstrapChannel(city.channelId, sessionId, identity.guestId, nickname, undefined, 'ip')
          .then(boot => {
            if (cancelled) return;
            setBootstrapData({
              channelId:           city.channelId,
              messages:            boot.messages,
              hasMore:             boot.hasMore,
              hasUnreadDMs:        boot.hasUnreadDMs,
              unreadNotifications: boot.unreadNotifications,
              hi:                  boot.hi ?? null,
            });
            if (boot.unreadNotifications !== null) setUnreadNotifications(boot.unreadNotifications);
          })
          .catch(() => {});
        socket.joinCity(city.channelId, sessionId, nickname, undefined, identity.guestId);
        // The geo-detected reference: powers "Back to my location" AND lets the
        // GPS city-correction know the user is still on the auto-placed city (so
        // it can safely fix an IP mislocaction without overriding a manual switch).
        setDetectedCity(city);
        setJustPlacedCity(city); // one-shot "On t'a placé à {city}" banner
        trackFirst('first_launch_city_selected', { chosen_city: city.name, method, match: method === 'timezone' ? 'timezone' : match, late });
        setJoined(true);
        setBooting(false);
      } else {
        trackFirst('first_launch_city_picker_shown');
        setRedirect('/switch-city?firstTime=1');
        setBooting(false);
      }
    }

    async function boot() {
      try {
        // Phase 1: Identity + session (~10ms, AsyncStorage reads)
        const [identity, cachedDetectedCity] = await Promise.all([
          loadOrCreateIdentity(),
          loadDetectedCity(),
          applyStoredLocale(),
        ]);
        const sessionId = generateSessionId();
        if (cancelled) return;
        setIdentity(identity);
        setSessionId(sessionId);
        // Restore last-known geo city (from a prior session) so "Back to my
        // location" is available without a boot prompt.
        if (cachedDetectedCity) setDetectedCity(cachedDetectedCity);

        // A new user (no city yet): start the IP → city lookup now, so it runs while the
        // WebSocket connects and the auth check answers, instead of after them.
        let ipLookup: Promise<IpDetectResult> | null = null;
        // The first_launch_* events: once per install. Until a city is picked the detection runs
        // on every launch, and they used to fire every time (~19 per person, 2026-12-04).
        let trackFirst: FirstTrack = () => {};
        if (!identity.channelId) {
          markNewInstall();
          const already = await AsyncStorage.getItem(FIRST_LAUNCH_TRACKED).catch(() => null);
          if (!already) {
            AsyncStorage.setItem(FIRST_LAUNCH_TRACKED, '1').catch(() => {});
            trackFirst = track;
          }
          trackFirst('first_launch_ip_detection_started');
          ipLookup = fetchIpCity();
        }

        // Phase 2: WebSocket
        const offConnected    = socket.on('connected',    () => setWsConnected(true));
        const offDisconnected = socket.on('disconnected', () => setWsConnected(false));
        socket.connect();

        // Phase 3: Auth check - background.
        // Signed out ONLY when the server says the session is gone (401). Offline, a timeout or
        // a 5xx / 502 during a deploy: open signed in with the account kept on the phone and ask
        // again in the background until the API answers (5 s, 10 s, 20 s… up to a minute apart).
        const signIn = (user: User) => {
          // One PostHog person per human: the account id on every launch, not only at sign-in
          // (338 app-only persons were split from their web twin before 2026-12-04).
          identifyUser(user.id, { account_type: 'registered' });
          setAccount(user);
          socket.joinUser(user.id);
          fetchMyBlocks()
            .then(rows => { if (!cancelled) setBlockedSet(blockedSetFromApiRows(rows)); })
            .catch(err => console.warn('[boot] fetchMyBlocks failed (non-fatal):', String(err)));
        };
        const sessionGone = async () => {
          await clearToken();
          clearOffline('account');
          if (!cancelled) setAccount(null);
        };
        const recheck = (delay: number) => setTimeout(() => {
          if (cancelled) return;
          authMe()
            .then(user => { if (cancelled) return; if (user) signIn(user); else sessionGone(); })
            .catch(err => { console.warn('[boot] auth re-check failed, retrying:', String(err)); recheck(Math.min(delay * 2, 60_000)); });
        }, delay);
        const authPromise = loadSavedToken()
          .then(async hadToken => {
            if (!hadToken) return null;
            try {
              const user = await authMe();
              if (!user) { await sessionGone(); return null; }
              return user;
            } catch (err) {
              console.warn('[boot] auth check unreachable, keeping the session:', String(err));
              recheck(5000);
              return readOffline<User>('account');
            }
          })
          .then(user => {
            if (!cancelled && user) signIn(user);
            // A guest: the public guest id, the distinct id the server's events use too (one person
            // while a guest; merged into the account by the server at sign-up).
            else if (!cancelled) identifyUser(identity.guestId, { account_type: 'guest' });
            return user ?? null;
          })
          .catch(err => {
            console.warn('[boot] auth check failed:', String(err));
            return null;
          });

        // Phase 4: City
        if (identity.channelId) {
          // Returning user (has already chosen a city): auto-rejoin it. No GPS,
          // no re-detection - their city choice is respected as-is.
          // One lookup by id (a merged city answers with the city it lives in
          // now); an older server without it: the whole list. Only a 404 by id
          // means the city is gone: a list without it proves nothing.
          const savedCity = fetchCityById(identity.channelId)
            .catch(() => fetchChannels().then(list => {
              const found = list.find(c => c.channelId === identity.channelId);
              if (!found) throw new Error('boot: saved city not confirmed');
              return found;
            }));

          // Join the saved city and open the app. Also used with the copy kept on the phone
          // when the server is slow or unreachable.
          const enterSavedCity = async (saved: City, user: User | null) => {
            const displayName = user?.display_name ?? identity.nickname;
            if (saved.channelId !== identity.channelId) {
              const moved = { ...identity, channelId: saved.channelId };
              saveIdentity(moved).catch(() => {});
              setIdentity(moved);
            }
            setCity(saved);
            bootstrapChannel(saved.channelId, sessionId, identity.guestId, displayName, undefined, 'saved')
              .then(boot => {
                if (!cancelled) {
                  setBootstrapData({
                    channelId:           saved.channelId,
                    messages:            boot.messages,
                    hasMore:             boot.hasMore,
                    hasUnreadDMs:        boot.hasUnreadDMs,
                    unreadNotifications: boot.unreadNotifications,
                    hi:                  boot.hi ?? null,
                  });
                  if (boot.unreadNotifications !== null) setUnreadNotifications(boot.unreadNotifications);
                }
              })
              .catch(() => {});
            socket.joinCity(saved.channelId, sessionId, displayName, user?.id, identity.guestId);
            setJoined(true);
            const notifRoute = await getColdStartNotificationRoute();
            setBooting(false);
            if (notifRoute) {
              setTimeout(() => router.push(notifRoute as Parameters<typeof router.push>[0]), 300);
            }
          };

          Promise.race([
            Promise.all([authPromise, savedCity]),
            new Promise<never>((_, reject) =>
              setTimeout(() => reject(new Error('boot: channel fetch timeout')), BOOT_FETCH_TIMEOUT_MS),
            ),
          ])
            .then(async ([user, saved]) => {
              if (cancelled) return;
              if (saved) {
                writeOffline(SAVED_CITY_KEY, saved);
                await enterSavedCity(saved, user);
              } else {
                // The server says their saved city no longer exists → let them re-pick
                // (normal picker; they're an existing user, not first-launch).
                console.log('[boot] saved city not found → city picker');
                clearOffline(SAVED_CITY_KEY);
                setRedirect('/switch-city');
                setBooting(false);
              }
            })
            .catch(async err => {
              if (cancelled) return;
              // Slow or unreachable server (a deploy, a bad network): NEVER the city picker. A tap
              // there became the player's city and told their friends they had "landed" in it
              // (2026-12-08: a Berlin player put in Kolkata after an 8 s timeout). Their city is
              // the one saved on the phone: open it; without a copy, the retry screen.
              console.warn('[boot] returning-user city fetch failed, keeping the saved city:', String(err));
              const cached = await readOffline<City>(SAVED_CITY_KEY);
              if (cancelled) return;
              if (cached && String(cached.channelId) === String(identity.channelId)) {
                await enterSavedCity(cached, await readOffline<User>('account'));
              } else {
                setBootError(i18n.t('common:wakingUp.title'));
                setBooting(false);
              }
            });
        } else {
          // New user (never chose a city - including the edge case of a prior
          // install that got stuck without one): IP-detect the city, no GPS.
          // Wait for the auth check first so a logged-in user isn't misrouted.
          authPromise.then(() => {
            if (!cancelled) runFirstLaunchDetection(identity, sessionId, ipLookup ?? fetchIpCity(), trackFirst);
          });
        }

        return () => { offConnected(); offDisconnected(); };
      } catch (err) {
        if (!cancelled) {
          console.error('[boot] fatal:', err);
          setBootError(err instanceof Error ? err.message : 'Failed to start');
          setBooting(false);
        }
      }
    }

    boot();
    return () => { cancelled = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [retryCount]);

  return { retry, redirect, clearRedirect: () => setRedirect(null) };
}
