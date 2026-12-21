import { memo, useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import Animated, {
  FadeInDown, interpolateColor, runOnJS, runOnUI, useAnimatedStyle, useSharedValue, withDelay, withRepeat, withSequence, withSpring, withTiming, type SharedValue,
} from 'react-native-reanimated';
import { Image as ExpoImage } from 'expo-image';
import { Gesture, GestureDetector } from 'react-native-gesture-handler';
import AsyncStorage from '@react-native-async-storage/async-storage';
import * as Haptics from 'expo-haptics';
import { useRouter } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { useTranslation } from 'react-i18next';
import { Space, Radius, FontSizes, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { fetchDailyProofsByIds, fetchDailyTour } from '@/api/daily';
import { shortCityName } from '@/i18n/cityName';
import { proofTitle, TITLE_FIT } from '@/features/compare/format';
import { hasUnseen, useSeen } from '@/features/daily/seen';
import { LikeCount } from '@/features/daily/LikeCount';
import { seedProofs, useVoteState } from '@/features/daily/votes';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { useHere } from '@/hooks/useDaily';
import { useSeasonalLive } from '@/features/event/seasonal';
import { rememberTour, useLastTour } from '@/features/tour/store';
import { openPhotoFeed } from '@/features/daily/openFeed';
import { track } from '@/services/analytics';
import { Avatar, AvatarSize, DualPhoto, Photo, PhotoTime, SectionTitle, Tappable, ThemeIcon } from '@/ui';
import { selfieOf } from '@/features/daily/selfie';
import { prefetchProof } from '@/lib/prefetch';
import { FlagSticker, themeColor, tint } from '@/ui/joy';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';
import { thumbUrl } from '@/lib/imageThumb';
import { themeName } from '@/features/daily/themes';
import type { DailyChallenge, DailyCityGroup, DailyProof, DailyToday, DailyTodayCountries, DailyTour } from '@/types';
import { todayCities } from './useTodayCountries';

const MAX_SEGMENTS = 8;   // a pile's dots, at most
const MOSAIC_MAX = 6;
/** "N more cities played" (2026-12-20): each tap unfolds this many more cards under the grid. */
const MORE_BATCH = 6;

/**
 * Around the world today (Today's block 3; the stories row of rings went in the UX
 * audit, 2026-11): today's photos by city, right under the hero, from the hero's
 * own list (useTodayCountries), titled "[n] cities played today" with "See all".
 * - The mosaic: one card per city (its most liked photo), a polaroid pile
 *   behind it when the city has several photos (top right, clear of a selfie:
 *   "2 players", or "3 · 2 players" when someone posted twice), its answer
 *   large, its players' avatars and its likes; cards sit square in the grid (design pass).
 * - Nobody played yet: yesterday's top 3 cities, greyed ("Yesterday the world
 *   said…"; a tap plays yesterday's photos in the feed). The hero is the call to play: no slot tile
 *   here any more (design pass: "Represent your city" said the hero's CTA again).
 */
export function TodayCountries({ today, data }: { today: DailyToday | null; data: DailyTodayCountries | null }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account, identity } = useApp();
  const here = useHere();
  useSeen();
  const challenge = today?.challenge ?? null;
  // A seasonal event's live day: its copy ("3 cities are haunted 🎃") and a badge on each card.
  const seasonal = useSeasonalLive();
  const copy = seasonal?.theme.copy;
  const cities = todayCities(data);
  // Nobody played yet: yesterday's best cities teach the idea (the tour Today already loads).
  // Only the tour of the challenge just before today's: one kept from an earlier day
  // (the app left open overnight) showed the day before yesterday.
  const remembered = useLastTour();
  const swiped = useSwipedStack();
  const tour = remembered && (!remembered.today || remembered.today.id === challenge?.id) ? remembered : null;
  useEffect(() => {
    if (!challenge || cities.length > 0 || tour) return;
    fetchDailyTour({ cityId: here?.id ?? today?.city?.id ?? null, guestId: account ? null : identity?.guestId ?? null })
      .then(rememberTour).catch(() => {});
  }, [challenge?.id, cities.length > 0, !!tour]); // eslint-disable-line react-hooks/exhaustive-deps

  // How many cards the grid shows: MOSAIC_MAX, then MORE_BATCH more per tap of "N more cities played" (back to
  // MOSAIC_MAX on a new challenge). `fresh`: where the last batch starts (its cards come in staggered).
  const [shownCount, setShownCount] = useState(MOSAIC_MAX);
  const [fresh, setFresh] = useState<number | null>(null);
  const [moreState, setMoreState] = useState<'idle' | 'loading' | 'failed'>('idle');
  const [moreFor, setMoreFor] = useState(challenge?.id ?? null);
  if (moreFor !== (challenge?.id ?? null)) { setMoreFor(challenge?.id ?? null); setShownCount(MOSAIC_MAX); setFresh(null); setMoreState('idle'); }

  // One handler for every card (the cards are memoized): it reads the latest openCity.
  const openRef = useRef<(g: DailyCityGroup, photo: string) => void>(() => {});
  const openTile = useCallback((g: DailyCityGroup, photo: string) => openRef.current(g, photo), []);

  if (!challenge || !data) return null;
  const myProof = today?.myProof ?? null;
  const canPlay = challenge.isActive && !myProof;
  // My photo leads its city's pile, labelled "You", for me only (others still see the most liked
  // first): the order is mine, on my phone. Owner decision, critique 2026-11-29.
  const mineId = myProof?.status === 'approved' ? myProof.id : null;
  const withMine = (g: DailyCityGroup): DailyCityGroup => (mineId && g.ids.includes(mineId) && myProof
    ? { ...g, top: myProof, ids: [mineId, ...g.ids.filter(id => id !== mineId)] } : g);
  // The mosaic: my city first, then the most liked (all its photos' likes), then the most photos. The first
  // MOSAIC_MAX, then the batches "N more cities played" unfolded; the title's count and the button's come from
  // the same list (`cities`), so they always add up.
  const ranked = [...cities].sort((a, b) =>
    Number(b.city.id === here?.id) - Number(a.city.id === here?.id)
    || (b.totalLikes ?? b.top.voteCount) - (a.totalLikes ?? a.top.voteCount)
    || b.count - a.count);
  const cards = ranked.slice(0, shownCount).map(withMine);
  const rest = ranked.slice(shownCount);
  // The next batch's photos are fetched before its cards unfold (no grey squares); a failure (offline) says so.
  const showMore = async () => {
    if (moreState === 'loading' || rest.length === 0) return;
    track('today_more_cities', { remaining: rest.length, shown: cards.length });
    setMoreState('loading');
    const urls = rest.slice(0, MORE_BATCH).map(g => thumbUrl(g.top.thumbUrl ?? g.top.photoUrl)).filter((u): u is string => !!u);
    const ok = urls.length === 0 || await Promise.race([
      ExpoImage.prefetch(urls).catch(() => false),
      new Promise<boolean>(r => setTimeout(() => r(true), 6000)),   // slow: unfold anyway, the cards load their photos
    ]);
    if (!ok) { setMoreState('failed'); setTimeout(() => setMoreState(m => (m === 'failed' ? 'idle' : m)), 3000); return; }
    setFresh(shownCount);
    setShownCount(n => n + MORE_BATCH);
    setMoreState('idle');
  };
  const theme = themeColor(challenge.special ? 'special' : challenge.theme?.key);
  const openCity = (g: DailyCityGroup, photo?: string) => {
    track('today_countries_tile', { country: g.city.country, unseen: hasUnseen(g) });
    router.push(`/daily/stories?city=${g.city.id}&source=today_mosaic${photo ? `&photo=${photo}` : ''}` as never);
  };
  openRef.current = (g, photo) => openCity(g, photo);
  // Yesterday's cards only with yesterday's challenge above them: photos without their question read as noise.
  const before = tour?.challenge ?? null;
  // One card per city (a city on the podium twice showed twice), as on the web.
  const yesterday = before ? (tour?.slides ?? []).slice().sort((a, b) => (a.podium ?? 99) - (b.podium ?? 99))
    .filter((x, k, all) => all.findIndex(y => y.city.id === x.city.id) === k).slice(0, 3) : [];
  const beforeTheme = themeColor(before?.special ? 'special' : before?.theme?.key);
  const openYesterday = () => {
    if (!before) return;
    track('today_yesterday_opened', { date: before.date });
    router.push(`/daily/${before.date}?source=today_yesterday` as never);
  };

  return (
    <View style={styles.wrap} testID="today-countries">
      {(cities.length > 0 || canPlay) && (
        <View style={styles.block}>
          {/* The screen's second beat after the hero: a section title, not a card's. */}
          {/* Nobody played yet and yesterday had photos: yesterday's challenge as a card in its theme color (option B,
              2026-12-11), its eyebrow standing for the section title. No yesterday: the tagline and the invite. */}
          {cities.length === 0 && yesterday.length > 0 && before
            ? <YesterdayCard challenge={before} slides={tour?.slides ?? []} onPress={openYesterday} />
            : <SectionTitle title={cities.length > 0 ? t(copy?.played ?? 'stories.played', { count: cities.length }) : t('worlds.tagline')}
                            action={cities.length > 0 ? { label: t('today.seeAll'), onPress: () => router.push('/daily/countries?source=today_mosaic' as never) } : undefined} />}
          <View style={styles.grid}>
            {cities.length > 0
              ? cards.map((g, i) => fresh !== null && i >= fresh ? (
                  // A batch just unfolded: its cards come in one after another.
                  <Animated.View key={g.city.id} style={styles.cardWrap} entering={FadeInDown.delay((i - fresh) * 70).duration(260)}>
                    <CityCard group={g} pileColor={theme.fill} badge={seasonal?.theme.emoji} onOpen={openTile} mineId={mineId} fill />
                  </Animated.View>
                ) : <CityCard key={g.city.id} group={g} pileColor={theme.fill} badge={seasonal?.theme.emoji} onOpen={openTile} mineId={mineId} />)
              : yesterday.map(s => <CityCard key={s.proof.id} faded pileColor={beforeTheme.fill} group={{
                  city: { id: s.city.id, name: s.city.name, country: s.city.country ?? '' }, count: s.count, authorCount: null,
                  authors: [], totalLikes: null, latestAt: 0, unseen: false, ids: [s.proof.id], top: s.proof,
                }} onOpen={() => openPhotoFeed((tour?.slides ?? []).map(x => x.proof), s.proof.id, 'today_empty')} />)}
          </View>
          {/* The cities the grid doesn't show yet (2026-12-20, docs/mockups/today-more-cities.html): gone once all are in. */}
          {cities.length > 0 && rest.length > 0 && <MoreCities rest={rest} state={moreState} onPress={showMore} />}
          {/* Until the first swipe ever: the piles can be swiped. */}
          {cities.length > 0 && swiped === false && hintViewsAtLaunch !== null && hintViewsAtLaunch < HINT_MAX_VIEWS && cards.some(g => g.count > 1)
            && <SwipeHint text={t('mosaic.swipeHint')} />}
          {cities.length === 0 && yesterday.length === 0 && <Text style={styles.invite}>{t('countries.emptyBody')}</Text>}
        </View>
      )}
    </View>
  );
}

/**
 * Yesterday's challenge as a card (option B, docs/mockups/hilads_yesterday_block_mockup.html, 2026-12-11): a small
 * eyebrow, then a card filled with yesterday's theme color (the Month calendar's and the stamps' colors, so it changes
 * every day), white text: the theme icon in a translucent chip and "Yesterday's challenge · <Theme>", the question in
 * full (it wraps, never cut), then the cities that played (their best photos, stacked) with their real count and a
 * white "See" pill. Every theme fill gives white text 5.6:1 or more (Taste is the lightest), the gradient only darkens.
 * The whole card opens yesterday's comparison.
 */
function YesterdayCard({ challenge, slides, onPress }: { challenge: DailyChallenge; slides: DailyTour['slides']; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const key = challenge.special ? 'special' : challenge.theme?.key;
  const c = themeColor(key);
  // The dot stays with the word before it (never alone on a line).
  const label = t('worlds.yesterday', { theme: themeName(challenge.theme?.key, { special: challenge.special }) }).replace(' · ', '\u00A0· ');
  // One face per city, its best photo (the tour lists each city's photos best first).
  const faces = slides.filter((s, i, all) => all.findIndex(x => x.city.id === s.city.id) === i);
  const played = t('recap.cities', { count: faces.length });
  return (
    <View style={styles.yWrap}>
      <Text style={styles.yEyebrow}>{t('worlds.eyebrow')}</Text>
      <Tappable onPress={onPress} accessibilityRole="button" testID="today-yesterday"
                accessibilityLabel={[label, challenge.text, played].join('. ')} accessibilityHint={t('all.seeWorld')}>
        <LinearGradient colors={[c.fill, shade(c.fill, 0.8)]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={styles.yCard}>
          <View style={styles.yMark} pointerEvents="none">
            <ThemeIcon theme={key} special={challenge.special?.icon} size={132} color={colors.white} />
          </View>
          <View style={styles.yTop}>
            <View style={styles.yIcon}><ThemeIcon theme={key} special={challenge.special?.icon} size={17} color={colors.white} /></View>
            <Text style={styles.yLabel} maxFontSizeMultiplier={1.6}>{label}</Text>
          </View>
          <Text style={styles.yQuestion}>{challenge.text}</Text>
          <View style={styles.yFoot}>
            <View style={styles.yFaces}>
              {faces.slice(0, 3).map((s, i) => (
                <View key={s.city.id} style={[styles.yFace, i > 0 && styles.yFaceNext, { backgroundColor: shade(c.fill, 0.7) }]}>
                  <Photo thumb={s.proof.thumbUrl} full={s.proof.photoUrl} hash={s.proof.thumbHash} style={StyleSheet.absoluteFill} contentFit="cover" />
                </View>
              ))}
            </View>
            <Text style={styles.yPlayed} maxFontSizeMultiplier={1.4}>{played}</Text>
            <View style={styles.yPill}><Text style={[styles.yPillText, { color: c.fill }]} maxFontSizeMultiplier={1.4}>{t('worlds.see')}</Text></View>
          </View>
        </LinearGradient>
      </Tappable>
    </View>
  );
}

/** A hex color darkened toward black (`f` = how much of it stays). */
function shade(hex: string, f: number): string {
  const n = parseInt(hex.slice(1), 16);
  const ch = (v: number) => Math.round(v * f).toString(16).padStart(2, '0');
  return `#${ch((n >> 16) & 255)}${ch((n >> 8) & 255)}${ch(n & 255)}`;
}

// The pile's back poses (x, y, degrees): the next photo, then the one after; deeper ones are hidden.
const BACK1 = [3, -3, 2.5] as const;
const BACK2 = [-3, 3, -2.5] as const;

/**
 * A city's card: its most liked photo, and when the city has several, a pile of
 * them (the next ones peek out behind, theme-colored edges): swipe sideways to
 * bring the next to the front, endlessly; its answer, player, likes, comments
 * and selfie follow the photo on top, and a tap opens the stories at it. A
 * nudge shows the swipe once a visit. `faded`: yesterday's card in the empty state.
 *
 * Smoothness: every photo of the pile is mounted once (keyed by photo, card-sized
 * thumbnails) and never reloads; a swipe only changes transforms and z-order. The
 * drag runs on the UI thread (gesture handler + worklets): no React render while
 * dragging; the front index reaches React once the photo has flown off.
 */
const CityCard = memo(function CityCard({ group, onOpen, pileColor, badge, faded = false, mineId = null, fill = false }: {
  group: DailyCityGroup; onOpen: (g: DailyCityGroup, photoId: string) => void; pileColor: string; badge?: string; faded?: boolean; mineId?: string | null;
  /** In a wrapper that already takes the grid cell (an unfolded card's entrance): the card fills it. */
  fill?: boolean;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const { account, identity } = useApp();
  const guestId = account ? null : identity?.guestId ?? null;
  const reduced = useReducedMotion();
  const photos = usePilePhotos(group, guestId);
  const n = Math.max(1, photos.length);
  const pile = group.count > 1;
  const swipeable = photos.length > 1 && !faded;

  // The front photo: `top` on the UI thread (drives the pile), `front` in React (labels, the tap),
  // updated once a swipe has landed. Kept on the same photo when the pile's photos arrive.
  const top = useSharedValue(0);
  const count = useSharedValue(n);
  const settle = useSharedValue(1);   // the photo just swiped away, settling back at the bottom of the pile
  const [front, setFront] = useState(0);
  const frontId = useRef(group.top.id);
  // A new top photo (my photo arriving to lead my city's pile) becomes the front.
  const lastTop = useRef(group.top.id);
  if (lastTop.current !== group.top.id) { lastTop.current = group.top.id; frontId.current = group.top.id; }
  useEffect(() => {
    const i = Math.max(0, photos.findIndex(x => x.id === frontId.current));
    count.value = n;
    top.value = i;
    setFront(i);
  }, [photos.map(x => x.id).join(',')]); // eslint-disable-line react-hooks/exhaustive-deps
  const p: DailyProof = photos[front % n] ?? group.top;
  // The photo just swiped away fades back in at the bottom of the pile, once React has re-stacked the
  // layers (the z-order follows `front`): it never shows over the new front photo, even for a frame.
  useEffect(() => {
    if (settle.value < 1) settle.value = withDelay(34, withTiming(1, { duration: 220 }));
  }, [front]); // eslint-disable-line react-hooks/exhaustive-deps

  // The top photo follows the thumb sideways (a slight tilt) while the next one rises from the pile;
  // past a third of the card, or a flick, it flies off and the next is on top, endlessly; short of
  // it, it springs back. Horizontal moves only: a vertical one fails the gesture, the page scrolls.
  const w = useSharedValue(160);
  const tx = useSharedValue(0);
  const fade = useSharedValue(1);
  const dragging = useRef(false);
  const setDragging = (v: boolean) => { dragging.current = v; };
  const landed = (i: number) => {
    Haptics.selectionAsync().catch(() => {});
    markSwiped();
    track('today_pile_swipe', { city: group.city.id, photos: photos.length });
    frontId.current = photos[i]?.id ?? frontId.current;
    setFront(i);
  };
  const fly = (dir: number) => {
    'worklet';
    const done = (finished?: boolean) => {
      'worklet';
      if (!finished) return;
      const next = (top.value + 1) % count.value;
      top.value = next;
      tx.value = 0;
      fade.value = 1;
      settle.value = 0;   // hidden until React has put it at the bottom of the pile (below)
      runOnJS(landed)(next);
    };
    if (reduced) fade.value = withTiming(0, { duration: 150 }, done);
    else tx.value = withTiming(dir * w.value * 1.4, { duration: 200 }, done);
  };
  const pan = Gesture.Pan()
    .enabled(swipeable)
    .activeOffsetX([-12, 12])
    .failOffsetY([-10, 10])
    .onStart(() => { runOnJS(setDragging)(true); })
    .onUpdate(e => { tx.value = e.translationX; })
    .onEnd(e => {
      if (Math.abs(e.translationX) > w.value * 0.33 || (Math.abs(e.velocityX) > 600 && Math.abs(e.translationX) > 24)) fly(e.translationX > 0 ? 1 : -1);
      else tx.value = withSpring(0, { damping: 15, stiffness: 200 });
    })
    .onFinalize(() => { runOnJS(setDragging)(false); });

  // Every visit, for everyone: a second after it shows, the first pile of the visit nudges
  // aside and springs back, the next photo's edge in view.
  useEffect(() => {
    if (!swipeable || reduced || !claimNudge()) return;
    tx.value = withDelay(1000, withSequence(withTiming(-35, { duration: 300 }), withSpring(0, { damping: 12, stiffness: 160 })));
  }, [swipeable, reduced, tx]);

  const line = lineOf(p, i18n.language);
  const state = useVoteState(p.id, guestId);
  const likes = state?.voteCount ?? p.voteCount;
  const comments = p.commentCount ?? 0;
  const players = group.authorCount ?? 0;
  const motion = useMemo(() => ({ top, count, tx, w, fade, settle, reduced }), [reduced]); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <GestureDetector gesture={pan}>
      <View style={[fill ? styles.cardOne : styles.cardWrap, faded && styles.faded]}
            onLayout={e => { w.value = e.nativeEvent.layout.width; }}>
        <Tappable onPress={() => { if (!dragging.current) onOpen(group, p.id); }} onPressIn={() => prefetchProof(p)}
                  accessibilityRole="button" testID="mosaic-tile"
                          accessibilityLabel={[shortCityName(group.city.name), line, pile ? t('mosaic.players', { count: players }) : null,
                                              swipeable ? t('stories.of', { index: front + 1, total: photos.length }) : null, t('a11y.likes', { count: likes }),
                                              comments ? t('comments.count', { count: comments }) : null].filter(Boolean).join(', ')}
                          accessibilityActions={swipeable ? [{ name: 'next', label: t('stories.next') }] : undefined}
                          onAccessibilityAction={e => { if (e.nativeEvent.actionName === 'next') runOnUI(fly)(1); }}>
          {/* Plain theme-colored sheets while the pile's photos load. */}
          {pile && !faded && photos.length < Math.min(group.count, 3) && (
            <>
              {group.count > 2 && photos.length < 3 && <View pointerEvents="none" style={[styles.layer, styles.layerBack2, { backgroundColor: pileColor }]} />}
              {photos.length < 2 && <View pointerEvents="none" style={[styles.layer, styles.layerBack, { backgroundColor: pileColor }]} />}
            </>
          )}
          {(photos.length ? photos : [group.top]).map((x, i) => (
            <PileLayer key={x.id} proof={x} index={i} n={n} front={front} motion={motion} pileColor={pileColor} lineColor={colors.line} guestId={guestId}
                       city={group} badge={badge}
                       dots={swipeable ? photos.length : 0} mine={x.id === mineId} />
          ))}
        </Tappable>
        {/* The likes corner (bottom right): its own 44 pt target over the card, who liked the photo on top (2026-12-21). */}
        {!faded && likes > 0 && (
          <LikeCount proofId={p.id} count={likes} surface="today" own={p.id === mineId} style={styles.likesHit} testID="mosaic-likes">
            <View />
          </LikeCount>
        )}
      </View>
    </GestureDetector>
  );
});

type PileMotion = {
  top: SharedValue<number>; count: SharedValue<number>; tx: SharedValue<number>; w: SharedValue<number>;
  fade: SharedValue<number>; settle: SharedValue<number>; reduced: boolean;
};

const lineOf = proofTitle;

/**
 * One photo of a pile, mounted for good, a whole opaque card (photo, selfie, caption, author,
 * counts) moving as one block: in front it follows the drag; just behind, it rises to the front as
 * the drag goes on; further back it waits, hidden. Its z-order follows the front photo in React,
 * changed once a swipe lands (the drag itself never re-renders).
 * `n` (the pile's size) is a prop, not the shared count: a photo mounting as the pile loads gets
 * its depth right on its first frame.
 */
const PileLayer = memo(function PileLayer({ proof, index, n, front, motion, pileColor, lineColor, guestId, city, badge, dots, mine = false }: {
  proof: DailyProof; index: number; n: number; front: number; motion: PileMotion; pileColor: string; lineColor: string; guestId: string | null;
  city: DailyCityGroup; badge?: string; dots: number; mine?: boolean;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const { top, tx, w, fade, settle, reduced } = motion;
  const state = useVoteState(proof.id, guestId);
  const depth = () => {
    'worklet';
    return ((index - top.value) % n + n) % n;
  };
  // The z-order is a plain React style, set when a swipe lands: an animated zIndex isn't applied
  // on Android (the swiped photo stayed drawn over the new front one, tilted, its footer blank).
  const order = { zIndex: n - (((index - front) % n + n) % n) };
  const move = useAnimatedStyle(() => {
    const d = depth();
    const p = Math.min(1, Math.abs(tx.value) / Math.max(1, w.value));
    if (d === 0) {
      return {
        opacity: fade.value, borderColor: lineColor,
        transform: [{ translateX: tx.value }, { translateY: 0 }, { rotate: `${reduced ? 0 : (tx.value / Math.max(1, w.value)) * 10}deg` }],
      };
    }
    // The photo just swiped away comes back at the bottom of the pile, fading in.
    const back = d === n - 1 ? settle.value : 1;
    if (d > 2) return { opacity: 0, borderColor: pileColor, transform: [{ translateX: 0 }, { translateY: 0 }, { rotate: '0deg' }] };
    const from = d === 1 ? BACK1 : BACK2;
    const to = d === 1 ? [0, 0, 0] : BACK1;
    const at = (k: number) => from[k] + (to[k] - from[k]) * p;
    return {
      opacity: back, borderColor: d === 1 ? interpolateColor(p, [0, 1], [pileColor, lineColor]) : pileColor,
      transform: [{ translateX: at(0) }, { translateY: at(1) }, { rotate: `${at(2)}deg` }],
    };
  });

  const players = city.authorCount ?? 0;
  const likes = state?.voteCount ?? proof.voteCount;
  const comments = proof.commentCount ?? 0;
  return (
    <View pointerEvents="none" style={[index > 0 && styles.layerAbs, order]}>
      <Animated.View style={[styles.card, index > 0 && styles.cardFill, move]}>
        <View style={styles.photo}>
          {/* Under the photo, seen while it loads or if it never does: the city as a stamp in the
              theme's color, never a blank tile. The theme's tint on light grounds; on dark ones (dark,
              Halloween) a tint turns muddy, so the plain surface, the ring carrying the color. */}
          <View style={[StyleSheet.absoluteFill, styles.fallback, { backgroundColor: mode === 'dark' ? colors.bg3 : tint(pileColor, 0.28) }]}>
            <View style={[styles.fallbackRing, { borderColor: pileColor }]}>
              <FlagSticker country={city.city.country} size={40} />
            </View>
            <Text style={styles.fallbackCity} numberOfLines={1}>{shortCityName(city.city.name)}</Text>
          </View>
          {proof.selfieUrl
            ? <DualPhoto main={{ uri: proof.thumbUrl ?? proof.photoUrl, hash: proof.thumbHash }} selfie={selfieOf(proof)} style={StyleSheet.absoluteFill} inset="small" interactive={false} />
            : <Photo thumb={proof.thumbUrl} full={proof.photoUrl} hash={proof.thumbHash} style={StyleSheet.absoluteFill} contentFit="cover" transition={150} />}
          <View style={StyleSheet.absoluteFill}>
            {/* Top-right, clear of the selfie inset (top-left): the count, then the event badge. */}
            {(city.count > 1 || !!badge) && (
              <View style={styles.corner}>
                {city.count > 1 && (
                  <View style={styles.pill}>
                    {/* The players (the dots below say where the pile is: one position indicator). */}
                    <Ionicons name={players > 0 && players >= city.count ? 'people' : 'camera'} size={12} color={colors.white} />
                    <Text style={styles.pillText} numberOfLines={1}>
                      {players <= 0 ? city.count
                        : players >= city.count ? t('mosaic.players', { count: players })
                        : `${city.count} · ${t('mosaic.players', { count: players })}`}
                    </Text>
                  </View>
                )}
                {!!badge && <View style={styles.badge} accessibilityElementsHidden importantForAccessibility="no-hide-descendants"><Text style={styles.badgeText}>{badge}</Text></View>}
              </View>
            )}
            {/* Posted at, on the city's clock (bottom-left; above the pile's dots when they show). */}
            <PhotoTime time={proof.localTime} small style={dots > 1 ? styles.timeAboveDots : undefined} />
            {/* Which photo of the pile is on top. */}
            {dots > 1 && (
              <View style={styles.dots}>
                {Array.from({ length: Math.min(dots, MAX_SEGMENTS) }, (_, i) => <View key={i} style={[styles.dot, i === index % MAX_SEGMENTS && styles.dotOn]} />)}
              </View>
            )}
          </View>
        </View>
        <View style={styles.tileBody}>
          <View style={styles.cityRow}>
            <FlagSticker country={city.city.country} size={16} />
            <Text style={styles.city} numberOfLines={1}>{shortCityName(city.city.name)}</Text>
          </View>
          <Text style={styles.answer} {...TITLE_FIT}>{lineOf(proof, i18n.language)}</Text>
          <View style={styles.foot}>
            <View style={styles.avatars}>
              <View style={styles.avatar}>
                <Avatar uri={proof.user.photoUrl ?? null} name={proof.user.displayName || proof.user.username || ''} size={AvatarSize.sm} />
              </View>
              {mine && <Text style={styles.you}>{t('rivals.you')}</Text>}
            </View>
            <View style={styles.votes}>
              {comments > 0 && (
                <>
                  <Ionicons name="chatbubble-outline" size={IconSize.sm} color={colors.muted} />
                  <Text style={[styles.votesText, styles.commentsText]}>{comments}</Text>
                </>
              )}
              <Ionicons name={state?.myVote ? 'heart' : 'heart-outline'} size={IconSize.sm} color={state?.myVote ? colors.primary : colors.muted} />
              <Text style={styles.votesText}>{likes}</Text>
            </View>
          </View>
        </View>
      </Animated.View>
    </View>
  );
});

// The city's photos for its pile (best first, the top one already there), fetched once per
// city and kept for the session: the card's back photos and what a swipe brings to the front.
const pileCache = new Map<string, DailyProof>();
/** A pile photo already loaded on Today (the story viewer opens on it at once). */
export const cachedPileProof = (id: string): DailyProof | undefined => pileCache.get(id);
const pileAsked = new Set<string>();
const PILE_MAX = 8;
function usePilePhotos(group: DailyCityGroup, guestId: string | null): DailyProof[] {
  const ids = group.ids.slice(0, PILE_MAX);
  const [, bump] = useState(0);
  const key = ids.join(',');
  useEffect(() => {
    const missing = ids.filter(id => id !== group.top.id && !pileCache.has(id) && !pileAsked.has(id));
    if (!missing.length) return;
    missing.forEach(id => pileAsked.add(id));
    let live = true;
    fetchDailyProofsByIds(missing, guestId)
      .then(list => { seedProofs(list, true); list.forEach(x => pileCache.set(x.id, x)); if (live) bump(v => v + 1); })
      .catch(() => missing.forEach(id => pileAsked.delete(id)));
    return () => { live = false; };
  }, [key]); // eslint-disable-line react-hooks/exhaustive-deps
  return ids.map(id => (id === group.top.id ? group.top : pileCache.get(id))).filter((x): x is DailyProof => !!x);
}

// "Swipe to travel": on a few visits only (app launches), and never once a pile has been swiped.
// The count is read with the swiped flag at launch, so the hint stays put for the whole visit.
// Critique 2026-11-29.
const HINT_KEY = 'swipe_hint_views';
const HINT_MAX_VIEWS = 3;
let hintViewsAtLaunch: number | null = null;
let hintCounted = false;
function SwipeHint({ text }: { text: string }) {
  const styles = useThemedStyles(makeStyles);
  useEffect(() => {
    if (hintCounted) return;
    hintCounted = true;
    AsyncStorage.setItem(HINT_KEY, String((hintViewsAtLaunch ?? 0) + 1)).catch(() => {});
  }, []);
  return <Text style={styles.hint}>{text}</Text>;
}

// Has this phone ever swiped a pile? Until then, the hint shows the swipe.
// null while the flag is read.
const SWIPED_KEY = 'has_swiped_stack';
let swipedStack: boolean | null = null;
let swipedRead = false;
const swipedListeners = new Set<() => void>();
const setSwiped = (v: boolean) => { swipedStack = v; swipedListeners.forEach(l => l()); };
const subscribeSwiped = (l: () => void) => {
  swipedListeners.add(l);
  if (!swipedRead) {
    swipedRead = true;
    AsyncStorage.multiGet([SWIPED_KEY, HINT_KEY]).then(([[, swipedValue], [, views]]) => {
      hintViewsAtLaunch = Number(views) || 0;
      if (swipedStack === null) setSwiped(swipedValue === '1'); else swipedListeners.forEach(l => l());
    }).catch(() => {});
  }
  return () => { swipedListeners.delete(l); };
};
function useSwipedStack(): boolean | null {
  return useSyncExternalStore(subscribeSwiped, () => swipedStack);
}
function markSwiped() {
  if (swipedStack === true) return;
  setSwiped(true);
  AsyncStorage.setItem(SWIPED_KEY, '1').catch(() => {});
}
// One nudge a visit: the first swipeable pile shown.
let nudged = false;
function claimNudge(): boolean {
  if (nudged) return false;
  nudged = true;
  return true;
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:      { gap: Space.lg },
  block:     { gap: Space.sm },
  grid:      { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'space-between', rowGap: Space.md, paddingTop: Space.xs },
  cardWrap:  { width: '48%' },
  cardOne:   { width: '100%' },
  more:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 68, marginTop: Space.xs, paddingLeft: Space.md, paddingRight: Space.lg,
               borderRadius: 999, ...ctaSurface(c) },
  moreFlags: { flexDirection: 'row', flexShrink: 0 },
  moreFlag:  { marginLeft: -10 },
  moreText:  { flex: 1, minWidth: 0 },
  moreTitle: { ...Type.label, fontSize: 17, fontWeight: '800', color: c.onCtaFill },
  moreNames: { ...Type.caption, fontWeight: '600', color: c.onCtaFill },
  moreError: { ...Type.caption, fontWeight: '700', color: c.red, textAlign: 'center' },
  faded:     { opacity: 0.92 },   // yesterday's cards stay readable (V6: 0.55 read washed out)
  // The polaroid pile: theme-colored sheets peeking out behind the card.
  layer:     { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, borderRadius: Radius.card, opacity: 0.55 },
  layerBack: { transform: [{ rotate: '5deg' }, { translateX: 8 }, { translateY: -2 }] },
  layerBack2: { opacity: 0.3, transform: [{ rotate: '-5deg' }, { translateX: -7 }, { translateY: 3 }] },
  // A back sheet showing its photo: opaque, its edge in the theme color.
  // Every photo of a pile but the first lies over it (the first gives the card its size).
  layerAbs:  { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0 },
  dots:      { position: 'absolute', bottom: 6, alignSelf: 'center', flexDirection: 'row', gap: Space.xs, paddingHorizontal: Space.sm, paddingVertical: Space.xs,
               borderRadius: 8, backgroundColor: c.photoPill },
  dot:       { width: 5, height: 5, borderRadius: 3, backgroundColor: c.photoControl },
  dotOn:     { backgroundColor: c.white },
  timeAboveDots: { bottom: 30 },
  card:      { borderRadius: Radius.card, overflow: 'hidden', backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line },
  cardFill:  { flex: 1 },
  photo:     { width: '100%', aspectRatio: 1, backgroundColor: c.bg3 },
  fallback:  { alignItems: 'center', justifyContent: 'center', gap: Space.sm, padding: Space.md },
  fallbackRing: { width: 56, height: 56, borderRadius: 28, borderWidth: 2, alignItems: 'center', justifyContent: 'center' },
  fallbackCity: { ...Type.label, color: c.text, textAlign: 'center' },
  // Leaves the left 30 % to the selfie inset (24 % + its margin); a long count truncates.
  corner:    { position: 'absolute', top: 6, right: 6, left: '30%', flexDirection: 'row', justifyContent: 'flex-end', alignItems: 'center', gap: Space.xs },
  pill:      { flexDirection: 'row', alignItems: 'center', gap: Space.xs, paddingHorizontal: Space.sm, paddingVertical: Space.xs, flexShrink: 1,
               borderRadius: Radius.control, backgroundColor: c.photoPill },
  pillText:  { ...Type.caption, fontWeight: '800', color: c.white, flexShrink: 1 },
  badge:     { width: 28, height: 28, borderRadius: 14, backgroundColor: c.photoControl,
               alignItems: 'center', justifyContent: 'center' },
  badgeText: { fontSize: FontSizes.body },
  tileBody:  { padding: Space.md, gap: Space.sm },
  cityRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  city:      { flexShrink: 1, ...Type.caption, color: c.muted },
  // Two lines kept even for a short answer: the tiles of a row end level.
  answer:    { ...Type.label, color: c.text, minHeight: Type.label.lineHeight * 2 },
  foot:      { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Space.sm },
  avatars:   { flexDirection: 'row', alignItems: 'center', flexShrink: 1 },
  avatar:    { borderRadius: Radius.full },
  // My photo, in my city's pile: "You" next to my avatar.
  you:       { ...Type.caption, fontWeight: '800', color: c.primaryText, marginLeft: Space.xs, flexShrink: 1 },
  votes:     { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  likesHit:  { position: 'absolute', right: 0, bottom: 0, width: 60, height: 48 },
  votesText: { ...Type.caption, color: c.muted },
  commentsText: { marginRight: Space.sm },
  invite:    { ...Type.body, color: c.muted },
  // Yesterday's challenge card (option B): the theme fill, white text.
  yWrap:     { gap: Space.sm },
  yEyebrow:  { ...Type.caption, fontWeight: '800', color: c.muted, textTransform: 'uppercase', letterSpacing: 0.4 },
  yCard:     { borderRadius: Radius.hero, padding: Space.lg, gap: Space.md, overflow: 'hidden' },
  yMark:     { position: 'absolute', right: -26, top: -24, opacity: 0.12 },
  yTop:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  yIcon:     { width: 30, height: 30, borderRadius: 9, backgroundColor: tint(c.white, 0.22), alignItems: 'center', justifyContent: 'center' },
  yLabel:    { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.white, flexShrink: 1 },
  yQuestion: { ...Type.title, fontSize: 21, lineHeight: 27, color: c.white },
  // Large text: the pill drops to its own line rather than squeezing the count into broken words.
  yFoot:     { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: Space.sm },
  yFaces:    { flexDirection: 'row' },
  yFace:     { width: 26, height: 26, borderRadius: 13, borderWidth: 2, borderColor: c.white, overflow: 'hidden' },
  yFaceNext: { marginLeft: -8 },
  yPlayed:   { ...Type.caption, fontSize: 14, fontWeight: '700', color: c.white, flexGrow: 1, flexShrink: 1, minWidth: 110 },
  yPill:     { minHeight: 36, justifyContent: 'center', paddingHorizontal: Space.md, borderRadius: Radius.control, backgroundColor: c.white },
  yPillText: { ...Type.label, fontSize: 15 },
  hint:      { ...Type.caption, color: c.muted, textAlign: 'center' },
});

/**
 * "5 more cities played" (owner, 2026-12-20, docs/mockups/today-more-cities.html): under the grid, an orange pill
 * with the next cities' flags (up to 4, one per country, in their order; they hop one after another every 2.4 s),
 * "{n} more cities played" and their names on one line, a chevron nudging down; still with reduced motion. A tap
 * unfolds the next batch in the grid ("Loading…" while its photos come; a short message if that fails).
 */
function MoreCities({ rest, state, onPress }: { rest: DailyCityGroup[]; state: 'idle' | 'loading' | 'failed'; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const reduced = useReducedMotion();
  const flags = rest.map(g => (g.city.country ?? '').toUpperCase()).filter((c, i, all) => !!c && all.indexOf(c) === i).slice(0, 4);
  const names = rest.map(g => shortCityName(g.city.name)).join(', ');
  const title = state === 'loading' ? t('today.moreLoading') : t('today.moreCities', { count: rest.length });
  return (
    <View>
      <Tappable onPress={onPress} disabled={state === 'loading'} style={styles.more} testID="today-more-cities"
                accessibilityRole="button" accessibilityState={{ busy: state === 'loading' }}
                accessibilityLabel={`${t('today.moreCities', { count: rest.length })}. ${names}`}>
        <CtaFill />
        <View style={styles.moreFlags} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          {flags.map((c, i) => <Hop key={c} index={i} reduced={reduced}><FlagSticker country={c} size={36} style={i > 0 ? styles.moreFlag : undefined} /></Hop>)}
        </View>
        <View style={styles.moreText}>
          <Text style={styles.moreTitle} numberOfLines={1} maxFontSizeMultiplier={1.3}>{title}</Text>
          {state !== 'loading' && <Text style={styles.moreNames} numberOfLines={1} ellipsizeMode="tail" maxFontSizeMultiplier={1.3}>{names}</Text>}
        </View>
        <Nudge reduced={reduced}><Ionicons name="chevron-down" size={IconSize.md} color={colors.onCtaFill} /></Nudge>
      </Tappable>
      {state === 'failed' && <Text style={styles.moreError} accessibilityLiveRegion="polite">{t('today.moreFailed')}</Text>}
    </View>
  );
}

/** A flag's hop: up 7 and back, one after another (index), every 2.4 s. */
function Hop({ index, reduced, children }: { index: number; reduced: boolean; children: React.ReactNode }) {
  const y = useSharedValue(0);
  useEffect(() => {
    if (reduced) { y.value = 0; return; }
    const lead = index * 150;
    y.value = withRepeat(withSequence(
      withDelay(lead, withTiming(-7, { duration: 280 })), withTiming(0, { duration: 280 }), withTiming(0, { duration: 2400 - 560 - lead }),
    ), -1);
  }, [index, reduced]); // eslint-disable-line react-hooks/exhaustive-deps
  const st = useAnimatedStyle(() => ({ transform: [{ translateY: y.value }] }));
  return <Animated.View style={st}>{children}</Animated.View>;
}

/** The chevron's gentle nudge down. */
function Nudge({ reduced, children }: { reduced: boolean; children: React.ReactNode }) {
  const y = useSharedValue(0);
  useEffect(() => {
    if (reduced) { y.value = 0; return; }
    y.value = withRepeat(withSequence(withTiming(3, { duration: 700 }), withTiming(0, { duration: 700 })), -1);
  }, [reduced]); // eslint-disable-line react-hooks/exhaustive-deps
  const st = useAnimatedStyle(() => ({ transform: [{ translateY: y.value }] }));
  return <Animated.View style={st}>{children}</Animated.View>;
}
