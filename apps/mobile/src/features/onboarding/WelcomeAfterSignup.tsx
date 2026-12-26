import { photoRoute } from '@/lib/photoEntry';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { ActivityIndicator, Linking, Modal, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { router } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Image } from 'expo-image';
import { Ionicons } from '@expo/vector-icons';
import * as Notifications from 'expo-notifications';
import { Radius, Space, type ThemeColors } from '@/constants';
import { useTheme, useThemedStyles } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useDailyToday } from '@/hooks/useDaily';
import { api } from '@/api/client';
import { FlagSticker } from '@/ui/joy';
import { themeCover } from '@/features/today/covers';
import { themeName } from '@/features/daily/themes';
import { holdScreen } from '@/lib/celebrationQueue';
import { requestAndRegisterPush } from '@/services/push';
import { track } from '@/services/analytics';

/**
 * The one welcome screen after sign-up (owner, 2026-12-25, docs/mockups/welcome-after-signup.html), whatever the entry
 * point; it replaces the old "Congrats" screen (AccountWelcome) and the Trip path's celebration. "You're in, [name]",
 * "Welcome to the daily game", then three tappable lines:
 * 1. Post today's photo (START HERE): today's real cover and time left; opens the challenge screen, never the camera.
 * 2. See what the world posted: three real photos of the day with their flags and the counts (yesterday's when nobody
 *    has posted today); opens the day's photos.
 * 3. Add your face (my initial in a passport frame), or "Add a few words about you" with my photo; the profile editor.
 * Under them, the notification choice (kept from the celebration). ✕ and "Maybe later" land on Today.
 * Events: welcome_shown {entry}, welcome_line_tapped {line, entry}, welcome_closed {how, entry}, welcome_notify_tapped.
 */
export type WelcomeEntry = 'trip' | 'guest_welcome' | 'settings' | 'passport' | 'other';

let entry: WelcomeEntry | null = null;
const listeners = new Set<() => void>();
const emit = () => listeners.forEach(l => l());
/** Show the welcome screen (right after an account is created). */
export function openWelcome(from: WelcomeEntry): void { entry = from; emit(); }
function closeWelcome(): void { entry = null; emit(); }
function useWelcomeEntry(): WelcomeEntry | null {
  return useSyncExternalStore(l => { listeners.add(l); return () => { listeners.delete(l); }; }, () => entry);
}

type Showcase = { date: string; today: boolean; photos: { thumb: string | null; country: string | null }[]; photoCount: number; countryCount: number };
type Push = 'checking' | 'ask' | 'on' | 'off';

/** Mounted once, in the root layout. */
export function WelcomeAfterSignup() {
  const from = useWelcomeEntry();
  if (!from) return null;
  return <WelcomeScreen from={from} />;
}

function WelcomeScreen({ from }: { from: WelcomeEntry }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const tMe = useTranslation('me').t;
  const insets = useSafeAreaInsets();
  const { account, city } = useApp();
  const daily = useDailyToday(city?.channelId, { countdown: true });
  const [show, setShow] = useState<Showcase | null>(null);
  const [loaded, setLoaded] = useState(false);   // before the server has the route (older backend): no spinner forever
  const [push, setPush] = useState<Push>('checking');
  const done = useRef(false);

  useEffect(() => {
    track('welcome_shown', { entry: from });
    api.get<{ showcase: Showcase | null }>('/daily/welcome-showcase').then(r => setShow(r?.showcase ?? null)).catch(() => {}).finally(() => setLoaded(true));
    Notifications.getPermissionsAsync()
      .then(p => setPush(p.status === 'granted' ? 'on' : p.status === 'denied' && p.canAskAgain === false ? 'off' : 'ask'))
      .catch(() => setPush('ask'));
    const release = holdScreen('welcome-after-signup');
    return release;
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const leave = (then: () => void) => {
    if (done.current) return;
    done.current = true;
    closeWelcome();
    // Never back on Settings or Passport: Today first, then the line's own screen over it.
    router.navigate('/(tabs)/today' as never);
    setTimeout(then, 350);
  };
  const tap = (line: 'post' | 'world' | 'profile', go: () => void) => { track('welcome_line_tapped', { line, entry: from }); leave(go); };
  const close = (how: 'x' | 'later') => { track('welcome_closed', { how, entry: from }); leave(() => {}); };
  const notify = async () => {
    if (push === 'off') { track('welcome_notify_tapped', { result: 'settings' }); Linking.openSettings().catch(() => {}); return; }
    setPush('checking');
    await requestAndRegisterPush(null, { prompt: true }).catch(() => null);
    const p = await Notifications.getPermissionsAsync().catch(() => null);
    const on = p?.status === 'granted';
    setPush(on ? 'on' : p?.canAskAgain === false ? 'off' : 'ask');
    track('welcome_notify_tapped', { result: on ? 'granted' : 'denied' });
  };

  const name = account?.username || account?.display_name || '';
  const challenge = daily.data?.challenge ?? null;
  const cover = challenge?.coverUrl ?? challenge?.special?.coverUrl ?? null;
  const fallback = challenge ? themeCover(challenge.theme?.key ?? null, challenge.date, challenge.special?.id) : null;
  const left = daily.secondsLeft;
  const leftLine = left == null || !challenge?.isActive ? null
    : left >= 3600 ? t('welcomeAfter.leftH', { count: Math.floor(left / 3600) }) : t('welcomeAfter.leftM', { count: Math.max(1, Math.floor(left / 60)) });
  const theme = challenge?.theme ? themeName(challenge.theme.key, { special: challenge.special, city: null }) : null;
  const photo = account?.profile_photo_url ?? null;
  const initial = (name.trim()[0] ?? '?').toUpperCase();
  const counts = show ? t(show.today ? 'welcomeAfter.countsToday' : 'welcomeAfter.countsYesterday', {
    photos: t('welcomeAfter.photos', { count: show.photoCount }), countries: t('welcomeAfter.countries', { count: show.countryCount }) }) : null;

  return (
    <Modal visible animationType="slide" presentationStyle="fullScreen" onRequestClose={() => close('x')}>
      <View style={[styles.wrap, { paddingTop: insets.top + Space.sm }]} testID="welcome-after-signup">
        <View style={styles.glow} pointerEvents="none" />
        <Pressable onPress={() => close('x')} style={styles.close} hitSlop={8} accessibilityRole="button" accessibilityLabel={t('welcomeAfter.later')} testID="welcome-close">
          <Ionicons name="close" size={20} color={colors.text} />
        </Pressable>
        <ScrollView contentContainerStyle={[styles.body, { paddingBottom: insets.bottom + Space.xl }]} showsVerticalScrollIndicator={false}>
          <Text style={styles.kicker} numberOfLines={1}>{t('welcomeAfter.youreIn', { name }).toUpperCase()}</Text>
          <Text style={styles.title} accessibilityRole="header">{t('welcomeAfter.title')}</Text>
          <Text style={styles.sub}>{t('welcomeAfter.subtitle')}</Text>

          {/* 1. Post today's photo: the challenge screen first. */}
          <Pressable onPress={() => tap('post', () => router.push(photoRoute('welcome', true) as never))} accessibilityRole="button" testID="welcome-post"
                     style={({ pressed }) => [styles.lead, pressed && styles.pressed]}
                     accessibilityLabel={[t('welcomeAfter.startHere'), t('welcomeAfter.post'), leftLine].filter(Boolean).join('. ')}>
            <View style={styles.coverCard}>
              {cover ? <Image source={{ uri: cover }} style={StyleSheet.absoluteFill} contentFit="cover" />
                : fallback ? <Image source={fallback} style={StyleSheet.absoluteFill} contentFit="cover" /> : null}
              {!!theme && <Text style={styles.coverTag} numberOfLines={1}>{theme}</Text>}
              {!!challenge && <Text style={styles.coverText} numberOfLines={3}>{challenge.headline || challenge.text}</Text>}
              <View style={styles.coverCam}><Ionicons name="camera-outline" size={17} color={colors.primary} /></View>
            </View>
            <View style={styles.flex}>
              <Text style={styles.leadKicker}>{t('welcomeAfter.startHere').toUpperCase()}</Text>
              <Text style={styles.leadTitle}>{t('welcomeAfter.post')}</Text>
              {!!leftLine && <Text style={styles.leadSub}>{leftLine}</Text>}
            </View>
            <Ionicons name="chevron-forward" size={22} color={colors.onPrimary} />
          </Pressable>

          {/* 2. See what the world posted (yesterday's when nobody posted today). */}
          <Pressable onPress={() => tap('world', () => router.push((show && !show.today ? `/daily/${show.date}?source=welcome` : '/daily/photos?source=welcome') as never))}
                     accessibilityRole="button" testID="welcome-world" style={({ pressed }) => [styles.line, pressed && styles.pressed]}
                     accessibilityLabel={[show && !show.today ? t('welcomeAfter.worldYesterday') : t('welcomeAfter.world'), counts].filter(Boolean).join('. ')}>
            <View style={styles.fan}>
              {!show && loaded && <Ionicons name="earth-outline" size={44} color={colors.primary} style={{ marginTop: 22, marginLeft: 26 }} />}
              {(show?.photos ?? []).slice(0, 3).map((p, i) => (
                <View key={i} style={[styles.fanPhoto, { left: i * 23, top: i === 1 ? 2 : 10, transform: [{ rotate: `${[-10, 3, 12][i]}deg` }], zIndex: i + 1 }]}>
                  {p.thumb ? <Image source={{ uri: p.thumb }} style={StyleSheet.absoluteFill} contentFit="cover" /> : null}
                  {!!p.country && <View style={styles.fanFlag}><FlagSticker country={p.country} size={14} /></View>}
                </View>
              ))}
              {!show && !loaded && <ActivityIndicator color={colors.primary} style={{ marginTop: 34 }} />}
            </View>
            <View style={styles.flex}>
              <Text style={styles.lineTitle}>{show && !show.today ? t('welcomeAfter.worldYesterday') : t('welcomeAfter.world')}</Text>
              {!!counts && <Text style={styles.lineSub}>{counts}</Text>}
            </View>
            <Ionicons name="chevron-forward" size={20} color={colors.muted} />
          </Pressable>

          {/* 3. Add your face (or a few words, once there is a photo): the profile editor. */}
          <Pressable onPress={() => tap('profile', () => router.push(`/settings/profile?source=welcome&focus=${photo ? 'about' : 'photo'}` as never))}
                     accessibilityRole="button" testID="welcome-profile" style={({ pressed }) => [styles.line, pressed && styles.pressed]}
                     accessibilityLabel={photo ? t('welcomeAfter.bio') : t('welcomeAfter.face')}>
            <View style={styles.passport}>
              <View style={styles.frame}>
                {photo ? <Image source={{ uri: photo }} style={styles.framePhoto} contentFit="cover" />
                  : <View style={styles.initial}><Text style={styles.initialText}>{initial}</Text></View>}
              </View>
              <View style={styles.frameCam}><Ionicons name={photo ? 'create-outline' : 'camera-outline'} size={16} color={colors.onPrimary} /></View>
              <Text style={styles.stamp}>{t('welcomeAfter.passport').toUpperCase()}</Text>
            </View>
            <View style={styles.flex}>
              <Text style={styles.lineTitle}>{photo ? t('welcomeAfter.bio') : t('welcomeAfter.face')}</Text>
              <Text style={styles.lineSub}>{photo ? t('welcomeAfter.bioSub') : t(/^[AEFHILMNORSX]$/.test(initial) ? 'welcomeAfter.faceSubAn' : 'welcomeAfter.faceSub', { initial })}</Text>
            </View>
            <Ionicons name="chevron-forward" size={20} color={colors.muted} />
          </Pressable>

          {/* The notification choice, kept from the celebration: one small line, gone once notifications are on. */}
          {push !== 'on' && (
            <Pressable onPress={notify} disabled={push === 'checking'} accessibilityRole="button" testID="welcome-notify" style={styles.notify} hitSlop={6}>
              {push === 'checking' ? <ActivityIndicator size="small" color={colors.primary} /> : <Ionicons name="notifications-outline" size={18} color={colors.primaryText} />}
              <Text style={styles.notifyText}>{tMe(push === 'off' ? 'trip.celebrate.notifySettings' : 'trip.celebrate.notify')}</Text>
            </Pressable>
          )}

          <Pressable onPress={() => close('later')} accessibilityRole="button" testID="welcome-later" style={styles.later} hitSlop={8}>
            <Text style={styles.laterText}>{t('welcomeAfter.later')}</Text>
          </Pressable>
        </ScrollView>
      </View>
    </Modal>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:       { flex: 1, backgroundColor: c.bg },
  glow:       { position: 'absolute', left: 0, right: 0, top: 0, height: 260, backgroundColor: c.primaryTint, opacity: 0.7 },
  close:      { position: 'absolute', right: 16, top: 18, zIndex: 2, width: 40, height: 40, borderRadius: 20, backgroundColor: c.bg2,
                borderWidth: 1.5, borderColor: c.line, alignItems: 'center', justifyContent: 'center', marginTop: 24 },
  body:       { paddingHorizontal: 20, paddingTop: 64, gap: 12 },
  kicker:     { fontSize: 13, fontWeight: '800', letterSpacing: 1.3, color: c.primaryText },
  title:      { fontSize: 31, lineHeight: 34, fontWeight: '800', color: c.text },
  sub:        { fontSize: 14.5, lineHeight: 20, color: c.muted, marginBottom: 4 },
  flex:       { flex: 1 },
  pressed:    { opacity: 0.85, transform: [{ scale: 0.99 }] },
  lead:       { borderRadius: 26, backgroundColor: c.primary, padding: 16, paddingLeft: 18, flexDirection: 'row', alignItems: 'center', gap: 16 },
  coverCard:  { width: 92, height: 112, borderRadius: 16, overflow: 'hidden', backgroundColor: c.primaryTint, borderWidth: 3, borderColor: c.white,
                transform: [{ rotate: '-4deg' }] },
  coverTag:   { position: 'absolute', left: 6, top: 6, maxWidth: 78, overflow: 'hidden', borderRadius: 999, backgroundColor: 'rgba(255,255,255,0.92)',
                color: '#8A2E0A', fontSize: 9.5, fontWeight: '800', paddingHorizontal: 7, paddingVertical: 3 },
  coverText:  { position: 'absolute', left: 8, right: 8, bottom: 8, color: c.white, fontSize: 10.5, lineHeight: 13, fontWeight: '800',
                textShadowColor: 'rgba(0,0,0,0.6)', textShadowRadius: 4 },
  coverCam:   { position: 'absolute', right: 4, bottom: 4, width: 28, height: 28, borderRadius: 14, backgroundColor: c.white, alignItems: 'center', justifyContent: 'center' },
  leadKicker: { fontSize: 11, fontWeight: '800', letterSpacing: 1.2, color: c.onPrimary, opacity: 0.9 },
  leadTitle:  { fontSize: 20, lineHeight: 23, fontWeight: '800', color: c.onPrimary, marginTop: 2 },
  leadSub:    { fontSize: 13, lineHeight: 17, color: c.onPrimary, opacity: 0.92, marginTop: 4 },
  line:       { borderWidth: 1.5, borderColor: c.line, borderRadius: 24, backgroundColor: c.bg2, padding: 12, paddingLeft: 16, flexDirection: 'row', alignItems: 'center', gap: 14, minHeight: 92 },
  lineTitle:  { fontSize: 17, lineHeight: 21, fontWeight: '800', color: c.text },
  lineSub:    { fontSize: 12.5, lineHeight: 17, color: c.muted, marginTop: 3 },
  fan:        { width: 104, height: 92 },
  fanPhoto:   { position: 'absolute', width: 58, height: 74, borderRadius: 12, overflow: 'hidden', backgroundColor: c.primaryTint, borderWidth: 3, borderColor: c.white },
  fanFlag:    { position: 'absolute', left: 4, top: 4 },
  passport:   { width: 92, height: 92 },
  frame:      { position: 'absolute', left: 6, top: 4, width: 72, height: 84, borderRadius: 12, borderWidth: 2, borderStyle: 'dashed', borderColor: c.primary,
                backgroundColor: c.bg2, alignItems: 'center', justifyContent: 'center', transform: [{ rotate: '-5deg' }], overflow: 'hidden' },
  framePhoto: { width: 60, height: 72, borderRadius: 8 },
  initial:    { width: 50, height: 50, borderRadius: 25, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  initialText:{ fontSize: 22, fontWeight: '800', color: c.primaryOnTint },
  frameCam:   { position: 'absolute', right: 0, bottom: 0, width: 34, height: 34, borderRadius: 17, backgroundColor: c.primary, borderWidth: 3, borderColor: c.bg2,
                alignItems: 'center', justifyContent: 'center' },
  stamp:      { position: 'absolute', right: -2, top: -2, borderWidth: 2.5, borderColor: c.primaryText, color: c.primaryText, borderRadius: 8, fontSize: 8.5,
                fontWeight: '800', letterSpacing: 0.8, paddingHorizontal: 5, paddingVertical: 2, transform: [{ rotate: '12deg' }], backgroundColor: c.bg, overflow: 'hidden' },
  notify:     { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.xs, minHeight: 44, marginTop: 4,
                borderRadius: Radius.card, backgroundColor: c.primaryTint },
  notifyText: { fontSize: 14, fontWeight: '700', color: c.primaryOnTint },
  later:      { alignItems: 'center', justifyContent: 'center', minHeight: 44, marginTop: 4 },
  laterText:  { fontSize: 14.5, fontWeight: '800', color: c.muted },
});
