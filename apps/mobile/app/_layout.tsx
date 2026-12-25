import '@/polyfills'; // must be first - polyfills WeakRef for Hermes + old arch
import { WelcomeAfterSignup } from '@/features/onboarding/WelcomeAfterSignup';
import { useUpdateOnResume } from '@/lib/updateOnResume';
import { launchFacts, startLaunchMetrics } from '@/lib/launchMetrics';
import { checksFromJs, startLaunchUpdate, useLaunchUpdate } from '@/lib/launchUpdate';
import { LatestVersionScreen, SplashLoader } from '@/components/SplashLoader';
import '@/i18n';       // init i18next (sync, device-locale default) before any render
import { useFriendsSync } from '@/features/friends/store';
import { JustFriendsBanner } from '@/features/friends/FriendsUI';
import { useNotifCountsSync } from '@/features/notifications/counts';
import { useHiCountsSync } from '@/features/hi/counts';
import * as Sentry from '@sentry/react-native';
import { useEffect, useRef, useState } from 'react';
import { Linking, LogBox } from 'react-native';
import { acceptEula, updateProfile } from '@/api/auth';
import { EulaPromptModal } from '@/features/auth/EulaPromptModal';
import { captureInstallReferrer } from '@/features/invites/invite';
import { startFirstRun, useFirstRunActive } from '@/features/contest/firstRun';
import { ScoreCelebrationLaunchGate } from '@/features/challenge/ScoreCelebrationLaunchGate';
import { ChallengeResultLaunchGate } from '@/features/challenge/ChallengeResultLaunchGate';
import { SeasonResultGate } from '@/features/scoring/SeasonResultGate';
import { Stack, router, useRootNavigationState } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import * as SplashScreen from 'expo-splash-screen';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { GestureHandlerRootView } from 'react-native-gesture-handler';
import { KeyboardProvider } from 'react-native-keyboard-controller';
import { AppProvider, useApp } from '@/context/AppContext';
import { ThemeProvider, useTheme } from '@/context/ThemeContext';
import { socket } from '@/lib/socket';
import { useAppBoot } from '@/hooks/useAppBoot';
import { useAppLifecycle } from '@/hooks/useAppLifecycle';
import { usePresenceHeartbeat } from '@/hooks/usePresenceHeartbeat';
import { usePresence } from '@/hooks/usePresence';
import { useGlobalNotifications } from '@/hooks/useGlobalNotifications';
import { useEventChatNotifications } from '@/hooks/useEventChatNotifications';
import { useGlobalDmNotifications } from '@/hooks/useGlobalDmNotifications';
import { usePushRegistration } from '@/hooks/usePushRegistration';
import { useDeviceTimezone } from '@/hooks/useDeviceTimezone';
import { useScreenTracking } from '@/hooks/useScreenTracking';
import { useGpsCityCorrection } from '@/hooks/useGpsCityCorrection';
import { BootScreen } from '@/components/BootScreen';
import { CitySwitchSheet } from '@/components/CitySwitchSheet';
import { PromoAskSheet } from '@/features/promo/PromoAskSheet';
import { PlacedCityBanner } from '@/components/PlacedCityBanner';
import { UpdateGate } from '@/features/shell/UpdateGate';
import { ScopeProvider } from '@/context/ScopeContext';
import { NotificationHandler } from '@/features/notifications/NotificationHandler';
import { PhotoCommentsHost } from '@/features/daily/PhotoCommentsSheet';
import { LikesHost } from '@/features/daily/DailyVotersSheet';
import { PushAskHost } from '@/features/pushAsk/PushAskHost';
import { NextStepWatcher } from '@/features/nextStep/NextStepCard';
import { GuestWelcomeHost } from '@/features/guestWelcome/GuestWelcomeHost';
import { ReactionsHost } from '@/features/chat/ReactionsSheet';
import { FlashToast } from '@/ui/FlashToast';
import { track } from '@/services/analytics';

// Development builds on a simulator have no keychain entitlement (unsigned): expo-notifications logs that
// error at launch and LogBox would cover the app with it. Store builds are signed and never hit it.
if (__DEV__) LogBox.ignoreLogs(['[expo-notifications] Error reading persisted server registration info']);

// ── Sentry - init before any render ──────────────────────────────────────────
if (process.env.EXPO_PUBLIC_SENTRY_DSN) {
  Sentry.init({
    dsn: process.env.EXPO_PUBLIC_SENTRY_DSN,
    environment: __DEV__ ? 'development' : 'production',
    // A phone losing its connection: fetch rejects with "Network request failed" (or the API
    // client's 15 s timeout aborts it), often in a background refresh nobody awaits. That is
    // the network, not a bug, and its stack (one anonymous frame in the fetch polyfill) can't
    // name the caller - an outage shows on the server's monitoring instead.
    ignoreErrors: ['Network request failed', /^Aborted$/, 'AbortError'],
  });
}

// Keep native splash visible while booting
SplashScreen.preventAutoHideAsync();

// A deep link or a push opens its screen with Today (the tabs) under it, so
// back goes to Today instead of leaving the app (the navigation rule).
export const unstable_settings = { initialRouteName: '(tabs)' };

// ── Inner layout (has access to AppContext) ───────────────────────────────────

function RootLayoutInner() {
  const { booting, bootError, joined, account, city, sessionId, identity, setAccount } = useApp();
  const { colors, setTheme, theme } = useTheme();
  const [eulaSubmitting, setEulaSubmitting] = useState(false);
  const [eulaError, setEulaError] = useState<string | null>(null);

  // Android: an invite code carried through the Play Store (install referrer), once per install.
  useEffect(() => { void captureInstallReferrer(); }, []);
  // Launch measurement (2026-12-25): events only, nothing waits on it (src/lib/launchMetrics.ts).
  useEffect(() => { startLaunchMetrics(); }, []);
  // 2.3.1 (2026-12-25): builds that check for an update from our code (src/lib/launchUpdate.ts) hide the native splash
  // at our first frame: our copy of it, with a moving loader, takes over. Older builds keep the native splash until
  // the boot ends, as before.
  const jsCheck = checksFromJs();
  const gate = useLaunchUpdate();
  useEffect(() => {
    if (!jsCheck) return;
    SplashScreen.hideAsync();
    void launchFacts().then(f => startLaunchUpdate(f.prev === null));
  }, [jsCheck]);

  // Reconcile the account's theme when it loads. A saved theme is the
  // cross-device source of truth → apply it (setTheme refreshes the local cache).
  // If the account has none (fresh signup, or a member who never set one), push
  // the current local preference up so it starts following the account. Guests
  // never reach this — their theme lives only in device storage.
  useEffect(() => {
    if (account?.theme === 'light' || account?.theme === 'dark') {
      setTheme(account.theme);
    } else if (account?.id && (theme === 'light' || theme === 'dark')) {
      updateProfile({ theme }).catch(() => {});
    }
  }, [account?.theme, account?.id]); // eslint-disable-line react-hooks/exhaustive-deps

  // Apple G1.2 - registered users created before the moderation update have
  // a NULL eula_accepted_at on their record. Show a blocking modal until they
  // accept. New signups stamp the column at signup time (auth/signup gate),
  // so they never see this modal.
  const showEulaModal = !!account && !account.eula_accepted_at;

  async function handleAcceptEula() {
    console.log('[eula] handleAcceptEula entered');
    setEulaError(null);          // clear any prior error on retry
    setEulaSubmitting(true);
    try {
      const { user } = await acceptEula();
      console.log('[eula] api ok - user.eula_accepted_at =', user?.eula_accepted_at ?? 'null');
      // Guard: if the API somehow returns a user without the timestamp, the
      // modal would silently stay up forever. Treat that as an error too.
      if (!user?.eula_accepted_at) {
        throw new Error('Acceptance did not register. Please try again.');
      }
      setAccount(user);          // eula_accepted_at now set → showEulaModal flips false → modal hides
    } catch (err) {
      // Surface the failure instead of leaving the user staring at a dead
      // button. The most common cause is a network/timeout on the POST; the
      // user can tap "I agree" again to retry.
      const msg = err instanceof Error ? err.message : String(err);
      console.warn('[eula] api FAILED -', msg);
      setEulaError(
        msg.includes('Network') || msg.includes('timeout') || msg.includes('aborted')
          ? "Couldn't reach Hilads. Check your connection and tap I agree again."
          : "Something went wrong accepting the terms. Please tap I agree again.",
      );
    } finally {
      setEulaSubmitting(false);
    }
  }

  // ── Deep link URL logging ─────────────────────────────────────────────────
  useEffect(() => {
    // Cold-start: URL that opened the app (null if not a deep link launch)
    Linking.getInitialURL().then(url => {
      console.log('[deeplink] cold-start URL:', url ?? 'none');
    }).catch(err => {
      console.warn('[deeplink] getInitialURL error:', err);
    });

    // Foreground: URLs arriving while app is already running
    const sub = Linking.addEventListener('url', ({ url }) => {
      console.log('[deeplink] incoming URL:', url);
    });

    return () => sub.remove();
  }, []);
  const { retry, redirect, clearRedirect } = useAppBoot();
  // Back after a while in the background: restart into a waiting update (Android keeps the app alive for days).
  useUpdateOnResume();
  // The boot's landing (the city picker), once the Stack is mounted: the root
  // route has a nested state only then (see useAppBoot).
  const stackMounted = !!useRootNavigationState()?.routes?.[0]?.state;
  // The first run opens on Trip while the teaser is on (2026-12-17, owner; features/contest/firstRun): a guess carried
  // from the web (Android's install referrer) placed with the sign-up sheet on top, else the guess first, then the
  // sheet. Decided once, right after boot, without waiting for a city; the city picker waits for the sheet to close.
  const firstRunChecked = useRef(false);
  const [firstRunDecided, setFirstRunDecided] = useState(false);
  const firstRunActive = useFirstRunActive();
  useEffect(() => {
    if (booting || bootError || !stackMounted || firstRunChecked.current) return;
    firstRunChecked.current = true;
    void startFirstRun(!!account).then(m => {
      setFirstRunDecided(true);
      if (m) router.navigate('/(tabs)/trip' as never);   // navigate, never push: a push stacked a second tab bar
    });
  }, [booting, bootError, stackMounted]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (booting || !stackMounted || !redirect) return;
    // The first-time city picker never covers Trip's first run: it comes once the sheet is closed.
    if (redirect.startsWith('/switch-city?firstTime') && (!firstRunDecided || firstRunActive)) return;
    clearRedirect();
    router.replace(redirect as never);
  }, [booting, stackMounted, redirect, firstRunDecided, firstRunActive]); // eslint-disable-line react-hooks/exhaustive-deps
  useAppLifecycle();          // foreground/background WS resilience
  usePresenceHeartbeat();     // keep presence alive
  usePresence();              // sync online users list to AppContext
  useGlobalNotifications();        // always-on notification badge updates
  useNotifCountsSync(!!account && !booting);   // V6: unread counts per category (bell, cards, tab badges)
  useFriendsSync(!!account && !booting, account?.id ?? null);       // friends + requests: one store for every badge (2026-12-23)
  useHiCountsSync(account ? null : identity?.guestId ?? null, city?.channelId ?? null, !booting && (!!account || !!identity?.guestId));   // the header Hi icon (members and guests)
  useEventChatNotifications();     // always-on unread event chat badge + preview updates
  useGlobalDmNotifications();      // always-on unread DM badge + global conversation rooms
  usePushRegistration();           // register push token whenever an account is available
  useDeviceTimezone();             // device IANA timezone → backend (Daily pushes at local time)
  useScreenTracking();             // one $screen per route change (analytics)
  // fix an IP-mislocated city when precise GPS becomes available; ask before moving a kept city
  const citySwitch = useGpsCityCorrection();

  // Re-assert WS presence with the correct identity whenever it becomes known.
  // Depend on account AND the join preconditions (joined/city/sessionId), not just
  // account: on a slow cold start (esp. right after an app update) authMe can set
  // `account` BEFORE the join is possible, so an [account]-only effect bails on the
  // guard and — since account never changes again — never re-fires, leaving presence
  // stamped with the guest nickname (user shows up as a random name in Arrivals /
  // the Here list). Re-running when the preconditions settle guarantees we (re)join
  // under the registered display name.
  useEffect(() => {
    if (!joined || !city || !sessionId) return;
    const nickname = account?.display_name ?? identity?.nickname ?? '';
    socket.joinCity(city.channelId, sessionId, nickname, account?.id ?? undefined, identity?.guestId ?? undefined);
  }, [account, joined, city?.channelId, sessionId]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    if (!booting) SplashScreen.hideAsync();
  }, [booting]);

  // Logged-in users with no city skip the guest landing entirely and go
  // straight to the city picker. (The landing overlay below is gated on
  // !account so it never covers /switch-city for them.) Guests keep seeing
  // the landing. Fires once when the state settles post-boot; deps don't
  // change while sitting on /switch-city, so there's no redirect loop.
  // Never on a boot error (server unreachable): the retry screen covers it, and the picker
  // under it turned a returning player's next tap into their city (2026-12-08).
  useEffect(() => {
    if (!booting && !bootError && !joined && account && !city) {
      router.replace('/switch-city');
    }
  }, [booting, bootError, joined, account, city]);

  useEffect(() => {
    if (!booting && !bootError && joined) track('app_open');
  // eslint-disable-next-line react-hooks/exhaustive-deps -- once per boot/join transition; bootError only gates it (a retry clearing it must not re-track)
  }, [booting, joined]);

  // NotificationHandler always mounted so cold-start push taps are captured early.
  return (
    <>
      <NotificationHandler />

      {jsCheck && gate.phase !== 'idle' ? (
        <LatestVersionScreen progress={gate.phase === 'downloading' ? gate.progress : null} />
      ) : jsCheck && booting && !bootError ? (
        <SplashLoader onRetry={retry} />
      ) : booting || bootError ? (
        <BootScreen error={bootError} onRetry={bootError ? retry : undefined} />
      ) : (
        <>
          {/* Stack is always mounted so sign-in/sign-up routing works at any time */}
          {/* statusBarStyle per screen: with view-controller-based status bar appearance (Info.plist), iOS reads it from
              each native screen, and the root <StatusBar> alone left dark text on dark screens. */}
          <Stack screenOptions={{ headerShown: false, animation: 'slide_from_right', contentStyle: { backgroundColor: colors.bg },
                                  statusBarStyle: theme === 'dark' ? 'light' : 'dark' }}>
            <Stack.Screen name="(tabs)" />
            <Stack.Screen name="event/create" />
            <Stack.Screen name="event/[id]" />
            <Stack.Screen name="event/[id]/edit" />
            <Stack.Screen name="event/limit-reached" />
            <Stack.Screen name="e/[id]" options={{ headerShown: false }} />
            <Stack.Screen name="t/[id]" options={{ headerShown: false }} />
            <Stack.Screen name="p/[id]" options={{ headerShown: false }} />
            <Stack.Screen name="s/[id]" options={{ headerShown: false }} />
            <Stack.Screen name="d/[id]" options={{ headerShown: false }} />
            <Stack.Screen name="city/[slug]" options={{ headerShown: false }} />
            <Stack.Screen
              name="sign-in"
              options={{ animation: 'slide_from_bottom', presentation: 'modal' }}
            />
            <Stack.Screen
              name="sign-up"
              options={{ animation: 'slide_from_bottom', presentation: 'modal' }}
            />
            <Stack.Screen
              name="forgot-password"
              options={{ animation: 'slide_from_bottom', presentation: 'modal' }}
            />
            {/* The guest welcome (2026-12-24): full screen, closed by its X, "Maybe later" or Android back (counted as closes). */}
            <Stack.Screen name="guest-welcome" options={{ presentation: 'fullScreenModal', animation: 'fade', gestureEnabled: false }} />
            <Stack.Screen name="hi-question" options={{ presentation: 'fullScreenModal', animation: 'slide_from_bottom' }} />
            {/* The sign-up sheet (SPEC 9.9): the screen behind stays visible. */}
            <Stack.Screen
              name="auth-gate"
              options={{ presentation: 'transparentModal', animation: 'fade', contentStyle: { backgroundColor: 'transparent' } }}
            />
            {/* Yesterday around the world (SPEC 10.7): a full-screen story viewer; it handles swipe down itself. */}
            {/* The two photo viewers (stories by city, the feed) open alike: full screen, fade, closed by their own swipe down / X. */}
            <Stack.Screen name="daily/stories" options={{ presentation: 'fullScreenModal', animation: 'fade', gestureEnabled: false }} />
            <Stack.Screen name="daily/photos" options={{ presentation: 'fullScreenModal', animation: 'fade', gestureEnabled: false }} />
            {/* A profile photo, full screen: a pushed screen (fading in) so Android back and the iOS edge swipe close it too. */}
            <Stack.Screen name="avatar" options={{ animation: 'fade', gestureEnabled: true, fullScreenGestureEnabled: false, statusBarStyle: 'light',
                                                   contentStyle: { backgroundColor: colors.photoScrim } }} />
            <Stack.Screen name="dm/[id]" />
            <Stack.Screen name="messages" />
            <Stack.Screen name="notifications" />
            <Stack.Screen name="notification-settings" />
            {/* Old links redirect at once to the Ranks tab: no slide-in of the empty redirect screen. */}
            <Stack.Screen name="leaderboard" options={{ animation: 'none' }} />
            <Stack.Screen
              name="debug"
              options={{ animation: 'slide_from_bottom', presentation: 'modal' }}
            />
          </Stack>
          {/* Comments on a Daily photo, from anywhere (screens shown as native modals mount their own). */}
          <PhotoCommentsHost />
          {/* Who liked a photo, from any like count (photo viewers mount their own). */}
          <LikesHost />
          <PushAskHost />
          <NextStepWatcher />
          <GuestWelcomeHost ready={!booting && !bootError && stackMounted && firstRunDecided && !firstRunActive && !redirect} />
          {/* Who reacted to a chat message (a long press on a reaction pill, or the message menu). */}
          <ReactionsHost />
          {/* A short confirmation over any screen (flash: "Profile saved"). */}
          <FlashToast />
          {/* First-launch guests are auto-joined to their IP city or routed to
              the first-time picker in useAppBoot - no landing overlay, no
              GPS prompt. A one-shot banner confirms the auto-placement. */}
          <PlacedCityBanner />
          <CitySwitchSheet proposal={citySwitch.proposal} onSwitch={citySwitch.accept} onStay={citySwitch.stay} />
          {/* Daily promo (SPEC 10.13): once, after the EULA and any city question. */}
          <PromoAskSheet blocked={showEulaModal || !!citySwitch.proposal} />
          {/* "Update available" banner / blocking "Update required" (GET /app/config, V3-04). */}
          <UpdateGate />
        </>
      )}

      {/* EULA re-prompt - blocks the app until existing users accept (Apple G1.2). */}
      <EulaPromptModal
        visible={showEulaModal}
        loading={eulaSubmitting}
        error={eulaError}
        onAccept={handleAcceptEula}
      />

      {/* The one welcome screen right after an account is created, whatever the entry point (2026-12-25). */}
      <WelcomeAfterSignup />

      {/* GROUP challenge result reveal (winning photo / present / absent + the
          viewer's points). Above the +points gate: a group resolve shows the
          rich reveal, and the generic +points popin is suppressed for those
          score kinds server-side, so they never both fire. */}
      <ChallengeResultLaunchGate />

      {/* PR17 - "+X points!" popin once per cold start when the user has
          unacknowledged score_events. */}
      <ScoreCelebrationLaunchGate />
      {/* Scoring v2: the season's results, once a month. */}
      <SeasonResultGate />
      {/* "You're friends with @x · Say hi" after an accept, wherever it happened (2026-12-23). */}
      <JustFriendsBanner />
    </>
  );
}

// ── Root layout ───────────────────────────────────────────────────────────────

export default function RootLayout() {
  return (
    <ThemeProvider>
      <ThemedRoot />
    </ThemeProvider>
  );
}

// Inside ThemeProvider so the root safe-area bg + status-bar style follow the theme.
function ThemedRoot() {
  const { theme, colors } = useTheme();
  // Gesture handler at the root: gestures that run on the UI thread (the Today pile).
  return (
    <GestureHandlerRootView style={{ flex: 1 }}>
    <SafeAreaProvider style={{ backgroundColor: colors.bg }}>
      {/* The keyboard rule (src/ui/keyboard.tsx): one keyboard handling for every
          screen, Android edge-to-edge included (adjustResize no longer resizes it). */}
      <KeyboardProvider statusBarTranslucent navigationBarTranslucent>
      <AppProvider>
        <StatusBar style={theme === 'dark' ? 'light' : 'dark'} />
        <ScopeProvider>
          <RootLayoutInner />
        </ScopeProvider>
      </AppProvider>
      </KeyboardProvider>
    </SafeAreaProvider>
    </GestureHandlerRootView>
  );
}
