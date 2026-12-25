import { useCallback, useEffect, useRef, useState } from 'react';
import { AccessibilityInfo, Animated, Easing, Pressable, Text, View, StyleSheet } from 'react-native';
import { useFocusEffect, useRouter } from 'expo-router';
import { LinearGradient } from 'expo-linear-gradient';
import { useTranslation } from 'react-i18next';
import { useApp } from '@/context/AppContext';
import { useDailyToday } from '@/hooks/useDaily';
import { track } from '@/services/analytics';
import type { ContestBanner, ContestSeason } from './contest';
import { ACTION_ICON, bannerText, type BannerProgress } from './bannerText';
import { hasCardContent, settledOpacity } from './cardContent';
import { useTripNotify } from './useTripNotify';
import { useCountryGate } from './CountryGate';
import { reloadContestOverview, useContestOverview } from './useContestTab';
import { LS } from './HalongArt';
import { PrizeCover } from './PrizePhotos';
import { TeaserCard, TeaserPill } from './TeaserCard';
import { StartStamp } from './StartStamp';
import { useNow } from './Countdown';
import { markBannerTapped, useTripOpens } from './tripOpens';
import { countTodayVisit, raceSignalsLoaded, useRaceSignals } from './raceSignals';
import { Ionicons } from '@expo/vector-icons';

/**
 * The campaign on Today, always in the same slot, in two sizes (the full postcard and the slim strip; full for the first
 * N Today visits and for H hours at each key moment, N and H from Admin; the change animates, none with reduce motion).
 * Since 2026-12-09 both sizes always say three things: one status line, one progress along the bottom edge (a bar or
 * one tick per day) and one action that does it at once (I'm in, Join, Post today's photo, See ranking, Vote...). The
 * state comes from the server (GET /contest banner, Contest::bannerState: the same on the web); this phone adds what it
 * knows sooner ("I'm in" tapped, today's photo posted, "I live elsewhere"). Tapping elsewhere opens the Trip tab.
 * Fixed colors: a photo / a printed strip in every theme; the excluded-country version is neutral, with no prize.
 */
type Size = 'full' | 'slim';
const FULL_H = 140;
const SLIM_H = 68;
// The guessing teaser's large card (the triptych band over the text band).
const TEASER_FULL_H = 244;

/** Full or slim for this visit: the visit's number, then the key moments (now within H hours). */
export function bannerSize(s: ContestSeason, visit: number, changeAt: number | null, now: number): Size {
  const cfg = s.tab?.banner ?? { fullVisits: 3, momentHours: 24 };
  if (visit > 0 && visit <= cfg.fullVisits) return 'full';
  const H = cfg.momentHours * 3_600_000;
  const at = (iso?: string | null) => (iso ? Date.parse(iso) : NaN);
  const after = (t: number) => Number.isFinite(t) && now >= t && now < t + H;
  const ends = at(s.endsAt);
  if (after(at(s.startsAt)) || after(at(s.finalAt))) return 'full';
  if (Number.isFinite(ends) && now >= ends - H && now < ends) return 'full';
  if (changeAt !== null && now - changeAt < H) return 'full';
  return 'slim';
}

export function LaunchSeasonCard() {
  const router = useRouter();
  const { t, i18n } = useTranslation('me');
  const { account, city } = useApp();
  const data = useContestOverview();
  const now = useNow(30_000);
  const s = data?.season;
  const { tapped } = useTripOpens(s?.id ?? null);
  const { change } = useRaceSignals(s?.id ?? null);
  const notify = useTripNotify(data);
  const gate = useCountryGate(data);
  const daily = useDailyToday(city?.channelId);
  // "I'm in" shows "You're in ✓" at once, before the server answers.
  const [justIn, setJustIn] = useState(false);

  // One Today visit per focus, counted once the campaign is known; the size is decided for the visit.
  const [focusKey, setFocusKey] = useState(0);
  const counted = useRef(-1);
  const [visit, setVisit] = useState(0);
  useFocusEffect(useCallback(() => { reloadContestOverview(); setFocusKey(k => k + 1); }, []));
  useEffect(() => {
    if (!s || counted.current === focusKey || !raceSignalsLoaded()) return;
    counted.current = focusKey;
    setVisit(countTodayVisit(s.id));
  }, [focusKey, s?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  const live = !!s && ['teaser', 'upcoming', 'season', 'final', 'over', 'ended'].includes(s.phase);
  // The neutral version (excluded country) is always the slim strip.
  const raw = data?.banner ? (gate.gated || !data.banner.ungated ? data.banner : data.banner.ungated) : null;
  // The guessing teaser (2026-12-10): the size follows the step, not the visits: large until I've guessed, then small.
  const teaserTone = raw?.tone === 'teaser';
  const size: Size = raw?.tone === 'neutral' ? 'slim'
    : teaserTone ? (raw?.state === 'teaserGuess' ? 'full' : 'slim')
    // The reveal (2026-12-10): the answer on the full card while it shows.
    : raw?.state === 'revealed' ? 'full'
    : live && visit > 0 ? bannerSize(s!, visit, change?.at ?? null, now) : 'full';
  const fullH = teaserTone ? TEASER_FULL_H : FULL_H;

  // The change of size: the slot's height and a fade (none with reduce motion).
  const [still, setStill] = useState(false);
  useEffect(() => { AccessibilityInfo.isReduceMotionEnabled().then(setStill).catch(() => {}); }, []);
  const height = useRef(new Animated.Value(size === 'full' ? fullH : SLIM_H)).current;
  const fade = useRef(new Animated.Value(1)).current;
  const shown = useRef<Size>(size);
  // 2026-12-25 (a guest's empty orange block): the content's fade could stop at 0. Another run of this effect (the
  // reduce-motion answer arriving, a new height) called height.setValue, which stopped the fade too (Animated.parallel
  // stops together). Now the height and the fade run apart, and whatever stops the fade, the content is shown.
  useEffect(() => {
    const to = size === 'full' ? fullH : SLIM_H;
    if (shown.current === size) { height.setValue(to); fade.setValue(settledOpacity()); return; }
    shown.current = size;
    if (still) { height.setValue(to); fade.setValue(settledOpacity()); return; }
    fade.setValue(0);
    Animated.timing(height, { toValue: to, duration: 320, easing: Easing.out(Easing.cubic), useNativeDriver: false }).start();
    Animated.timing(fade, { toValue: 1, duration: 320, delay: 80, useNativeDriver: false }).start(() => fade.setValue(settledOpacity()));
  }, [size, fullH, still, height, fade]);

  // The teaser's entrances hidden in Admin (2026-12-14): the server sends no banner then; this guards a cached answer.
  if (!s || !live || !data?.banner || (s.phase === 'teaser' && s.tab?.entrances === false)) return null;

  // The server's banner, with what this phone knows sooner: "I live elsewhere", "I'm in" tapped, today's photo posted.
  let b: ContestBanner = gate.gated || !data.banner.ungated ? data.banner : data.banner.ungated;
  if ((b.state === 'teaser' || b.state === 'teaserGuessed') && (notify.notified || justIn)) b = { ...b, state: 'teaserIn', title: 'youreIn', action: 'invite', params: {} };
  if (b.action === 'post' && daily.data?.myProof) b = { ...b, action: 'ranking' };
  const text = bannerText(b, s, t, i18n.language, now);
  // Nothing to say (a missing string, an unknown state): no card at all, never an empty block.
  if (!hasCardContent(text)) return null;
  const neutral = b.tone === 'neutral';
  // The guessing teaser: the "?" art, never the prize's photo or drawing (2026-12-09).
  const teaser = b.tone === 'teaser';
  const pulse = !tapped && !neutral;

  const open = () => { markBannerTapped(s.id); router.navigate('/(tabs)/trip' as never); };
  const act = () => {
    markBannerTapped(s.id);
    track('trip_banner_action', { action: b.action, state: b.state });
    switch (b.action) {
      case 'notify': setJustIn(true); void notify.notify(); return;
      case 'invite': router.push('/invite' as never); return;
      case 'join': router.push('/contest-join' as never); return;
      case 'signup': router.push('/auth-gate?reason=contest&returnTo=%2Ftrip' as never); return;
      case 'post': router.push((account ? '/daily/proof' : '/auth-gate?reason=daily_proof&returnTo=%2Fdaily%2Fproof') as never); return;
      case 'vote': router.push('/ranks?tab=photos&period=today&scope=world' as never); return;
      case 'ranking': router.navigate('/(tabs)/trip?section=ranking' as never); return;
      case 'result': router.navigate('/(tabs)/trip' as never); return;
      case 'elsewhere': gate.liveElsewhere(); return;
      case 'guess': router.navigate('/(tabs)/trip' as never); return;
      case 'seeTrip': router.navigate('/(tabs)/trip' as never); return;
    }
  };
  const label = [s.name, text.title, text.sub, text.count, s.isTest ? t('contest.test') : null].filter(Boolean).join('. ');
  // The full postcard: the action in words; the slim strip: a round icon button (its words as the label), so the
  // status line stays whole; the neutral version: a text link.
  const iconOnly = size === 'slim' && !neutral;
  const button = text.action ? (
    <Pressable onPress={act} hitSlop={6} accessibilityRole="button" accessibilityLabel={text.action} testID="launch-season-action"
               style={({ pressed }) => [neutral ? styles.linkBtn : iconOnly ? styles.iconBtn : styles.pill, pressed && { opacity: 0.85 }]}>
      {iconOnly
        ? <Ionicons name={(ACTION_ICON[b.action ?? ''] ?? 'chevron-forward') as never} size={20} color="#FFFFFF" />
        : <Text style={neutral ? styles.linkText : styles.pillText} numberOfLines={1}
                adjustsFontSizeToFit minimumFontScale={0.8} maxFontSizeMultiplier={1.2}>{text.action}</Text>}
    </Pressable>
  ) : null;

  // The guessing teaser: its own card (the same design as the Trip screen's header), the action always in words.
  if (teaser) {
    const words = size === 'slim' && b.action === 'invite' ? t('trip.bn.act.inviteShort') : text.action;
    // The headline with its "*word*" marks (2026-12-10), when the server sent them.
    const marked = b.title === 'text' && typeof b.params?.marked === 'string' ? b.params.marked : null;
    return (
      <Animated.View style={{ height }} testID="launch-season-slot">
        <Pressable onPress={open} style={({ pressed }) => [styles.teaserShadow, { flex: 1 }, pressed && { transform: [{ scale: 0.985 }] }]}
                   testID="launch-season-card" accessibilityRole="button" accessibilityLabel={label}>
          <Animated.View style={{ flex: 1, opacity: fade }}>
            <TeaserCard size={size === 'full' ? 'large' : 'small'} height={size === 'full' ? TEASER_FULL_H : SLIM_H} testID={`launch-season-${b.state}`}
                        tag={size === 'full' ? t('trip.teaser.tag') : null} stamp={size === 'full' && s.startDate ? <StartStamp date={s.startDate} size="sm" /> : null} test={s.isTest ? t('contest.test') : null}
                        title={text.title} marked={marked} chip={text.sub} flags={data.teaser?.options?.map(o => o.emoji) ?? null}
                        progress={text.progress?.kind === 'bar' ? text.progress.fraction : null}
                        action={words ? <Pulse on={pulse}><TeaserPill label={words} onPress={act} testID="launch-season-action" /></Pulse> : null} />
          </Animated.View>
        </Pressable>
      </Animated.View>
    );
  }

  return (
    <Animated.View style={{ height }} testID="launch-season-slot">
      <Pressable onPress={open} style={({ pressed }) => [size === 'full' && !neutral ? styles.shadow : styles.slimShadow, neutral && styles.neutralShadow, { flex: 1 }, pressed && { transform: [{ scale: 0.985 }] }]}
                 testID="launch-season-card" accessibilityRole="button" accessibilityLabel={label}>
        <Animated.View style={{ flex: 1, opacity: fade }}>
          {size === 'full' && !neutral ? (
            <View style={styles.card} testID={`launch-season-${b.state}`}>
              <View style={StyleSheet.absoluteFill}><PrizeCover photos={s.photos} width="100%" height="100%" /></View>
              <LinearGradient pointerEvents="none" colors={['rgba(15,8,4,0.8)', 'rgba(15,8,4,0.25)']} locations={[0, 0.8]}
                              start={{ x: 0, y: 0.5 }} end={{ x: 1, y: 0.5 }} style={StyleSheet.absoluteFill} />
              <View style={styles.tagRow}>
                <Text style={styles.tag} numberOfLines={1}>{s.name.toUpperCase()}</Text>
                {s.isTest && <Text style={styles.test}>{t('contest.test')}</Text>}
              </View>
              <View>
                <Text style={styles.title} numberOfLines={2} maxFontSizeMultiplier={1.25}>{text.title}</Text>
                {!!text.sub && <Text style={styles.sub} numberOfLines={1} maxFontSizeMultiplier={1.25}>{text.sub}</Text>}
              </View>
              <View style={styles.bottom}>
                <Text style={styles.count} numberOfLines={1}>{text.count ?? ''}</Text>
                {button && <Pulse on={pulse}>{button}</Pulse>}
              </View>
              <Progress p={text.progress} dark />
            </View>
          ) : (
            <View style={[styles.slim, neutral ? styles.neutral : null]} testID={`launch-season-${b.state}`}>
              {!neutral && <LinearGradient colors={['#FFE48A', '#FFC93C']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={StyleSheet.absoluteFill} />}
              {neutral
                ? <View style={[styles.slimThumb, styles.neutralIcon]}><Ionicons name="earth-outline" size={22} color="#6E5D4E" /></View>
                : <View style={styles.slimThumb}><PrizeCover photos={s.photos} width={40} height={40} /></View>}
              <View style={{ flex: 1 }}>
                {/* The neutral version: its one sentence on two lines, no second line. */}
                <Text style={styles.slimText} numberOfLines={neutral ? 2 : 1} adjustsFontSizeToFit={!neutral} minimumFontScale={0.85} maxFontSizeMultiplier={1.2}>{text.title}</Text>
                {!neutral && !!(text.sub || text.count) && <Text style={styles.slimSub} numberOfLines={1} maxFontSizeMultiplier={1.2}>{text.sub ?? text.count}</Text>}
              </View>
              {s.isTest && <Text style={styles.test}>{t('contest.test')}</Text>}
              {button ?? <Ionicons name="chevron-forward" size={18} color="#2B1A12" />}
              {!neutral && <Progress p={text.progress} />}
            </View>
          )}
        </Animated.View>
      </Pressable>
    </Animated.View>
  );
}

/** The action's gentle pulse until the banner is first tapped (none with reduce motion). */
function Pulse({ on, children }: { on: boolean; children: React.ReactNode }) {
  const scale = useRef(new Animated.Value(1)).current;
  const [still, setStill] = useState(false);
  useEffect(() => { AccessibilityInfo.isReduceMotionEnabled().then(setStill).catch(() => {}); }, []);
  useEffect(() => {
    if (!on || still) { scale.setValue(1); return; }
    const loop = Animated.loop(Animated.sequence([
      Animated.timing(scale, { toValue: 1.06, duration: 1200, easing: Easing.inOut(Easing.sin), useNativeDriver: true }),
      Animated.timing(scale, { toValue: 1, duration: 1200, easing: Easing.inOut(Easing.sin), useNativeDriver: true }),
    ]));
    loop.start();
    return () => loop.stop();
  }, [on, still, scale]);
  return <Animated.View style={{ transform: [{ scale }], marginLeft: 'auto' }}>{children}</Animated.View>;
}

/** The banner's progress along its bottom edge: a bar, or one tick per day (today highlighted). */
function Progress({ p, dark }: { p: BannerProgress | null; dark?: boolean }) {
  if (!p) return null;
  const track = dark ? 'rgba(255,255,255,0.28)' : 'rgba(43,26,18,0.16)';
  const fill = dark ? '#FFD84A' : '#2B1A12';
  if (p.kind === 'days') {
    return (
      <View style={styles.ticks} pointerEvents="none">
        {Array.from({ length: p.total }, (_, i) => (
          <View key={i} style={[styles.tick, { backgroundColor: i + 1 < p.day ? fill : i + 1 === p.day ? '#E86520' : track }]} />
        ))}
      </View>
    );
  }
  return (
    <View style={[styles.bar, { backgroundColor: track }]} pointerEvents="none">
      <View style={{ width: `${Math.round(Math.max(0, Math.min(1, p.fraction)) * 100)}%`, height: '100%', backgroundColor: fill }} />
    </View>
  );
}

const styles = StyleSheet.create({
  teaserShadow: { borderRadius: 22, backgroundColor: '#E8532A', shadowColor: '#783C00', shadowOpacity: 0.22, shadowRadius: 10, shadowOffset: { width: 0, height: 6 }, elevation: 4 },
  slimShadow: { borderRadius: 18, backgroundColor: '#D9A10F', shadowColor: '#783C00', shadowOpacity: 0.18, shadowRadius: 8, shadowOffset: { width: 0, height: 4 }, elevation: 3 },
  neutralShadow: { backgroundColor: '#D8CFC4', shadowOpacity: 0.08 },
  slim:   { flex: 1, borderRadius: 18, flexDirection: 'row', alignItems: 'center', gap: 10, paddingLeft: 8, paddingRight: 8, overflow: 'hidden' },
  neutral: { backgroundColor: '#EFE9E2' },
  neutralIcon: { alignItems: 'center', justifyContent: 'center', backgroundColor: '#E2D8CC' },
  slimThumb: { width: 40, height: 40, borderRadius: 12, overflow: 'hidden' },
  slimText: { fontSize: 14, lineHeight: 18, fontWeight: '900', color: '#2B1A12' },
  slimSub:  { fontSize: 12, lineHeight: 16, fontWeight: '700', color: '#4A3426', fontVariant: ['tabular-nums'] },
  iconBtn: { width: 42, height: 42, borderRadius: 21, backgroundColor: '#2B1A12', alignItems: 'center', justifyContent: 'center' },
  linkBtn: { minHeight: 36, justifyContent: 'center', paddingHorizontal: 4, maxWidth: 140 },
  linkText: { fontSize: 13, lineHeight: 16, fontWeight: '900', color: '#2B1A12', textDecorationLine: 'underline' },
  shadow: { borderRadius: 22, backgroundColor: '#1D3B33', shadowColor: '#14402F', shadowOpacity: 0.3, shadowRadius: 12, shadowOffset: { width: 0, height: 8 }, elevation: 6 },
  card:   { flex: 1, borderRadius: 22, overflow: 'hidden', paddingHorizontal: 14, paddingTop: 10, paddingBottom: 14, justifyContent: 'space-between' },
  tagRow: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  tag:    { fontSize: 10, lineHeight: 13, fontWeight: '900', letterSpacing: 0.6, color: '#2B1A12', backgroundColor: '#FFC93C', borderRadius: 9,
            paddingHorizontal: 8, paddingVertical: 3, overflow: 'hidden', transform: [{ rotate: '-3deg' }], flexShrink: 1 },
  test:   { fontSize: 10, lineHeight: 13, fontWeight: '800', color: '#FFFFFF', backgroundColor: LS.lantern, borderRadius: 8, paddingHorizontal: 6, paddingVertical: 2, overflow: 'hidden' },
  title:  { fontSize: 19, lineHeight: 23, fontWeight: '900', color: '#FFFFFF', letterSpacing: -0.3, maxWidth: '90%',
            textShadowColor: 'rgba(0,0,0,0.35)', textShadowRadius: 6, textShadowOffset: { width: 0, height: 2 } },
  sub:    { fontSize: 13, lineHeight: 17, fontWeight: '700', color: '#FFFFFF', opacity: 0.92, fontVariant: ['tabular-nums'] },
  bottom: { flexDirection: 'row', alignItems: 'center', gap: 8 },
  count:  { flex: 1, fontSize: 12, lineHeight: 15, fontWeight: '800', color: '#FFFFFF' },
  pill:   { backgroundColor: '#FFFFFF', borderRadius: 14, paddingHorizontal: 14, minHeight: 34, justifyContent: 'center' },
  pillText: { fontSize: 14, lineHeight: 17, fontWeight: '900', color: '#C24E1C' },
  bar:    { position: 'absolute', left: 0, right: 0, bottom: 0, height: 4 },
  ticks:  { position: 'absolute', left: 12, right: 12, bottom: 5, flexDirection: 'row', gap: 4 },
  tick:   { flex: 1, height: 4, borderRadius: 2 },
});
