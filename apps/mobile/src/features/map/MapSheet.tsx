import { createContext, forwardRef, useCallback, useContext, useEffect, useImperativeHandle, useMemo, useRef, useState, type ReactNode } from 'react';
import { AccessibilityInfo, Pressable, Text, View, StyleSheet, useWindowDimensions, type LayoutChangeEvent } from 'react-native';
import BottomSheet, { BottomSheetFlatList, BottomSheetFooter, type BottomSheetBackgroundProps, type BottomSheetFooterProps } from '@gorhom/bottom-sheet';
import Animated, { cancelAnimation, Easing, Extrapolation, interpolate, useAnimatedProps, useAnimatedStyle, useReducedMotion, useSharedValue, withDelay, withRepeat, withSequence, withTiming } from 'react-native-reanimated';
import Svg, { Defs, LinearGradient, Path, Stop } from 'react-native-svg';
import { Image } from 'expo-image';
import * as Haptics from 'expo-haptics';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useTranslation } from 'react-i18next';
import { useIsFocused } from 'expo-router/react-navigation';
import { Ionicons } from '@expo/vector-icons';
import { Space, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { track } from '@/services/analytics';
import type { Spot } from '@/api/spots';
import { thumbUrl } from '@/lib/imageThumb';
import { distance, meters } from '@/features/today/format';
import { SortChips, SpotRow, sortSpots, type SpotSort } from './SpotList';
import { Beat, BouncingDots, Sweep } from './MapLoading';

/** Peek height before the head is measured: the wave (with the handle on it) and the content row. */
export const SHEET_PEEK = 106;
// The wave across the top (the handle sits on its higher hump): the sheet's handle area.
const WAVE = 34;
const HANDLE_W = 44;
// The polaroid stack (as the mockup): offsets, tilts and the middle one a little higher.
const POL_LEFT = [0, 12, 22];
const POL_TOP = [6, 2, 6];
const TILT = ['-9deg', '3deg', '11deg'];
const HINT_KEY = 'hilads_map_sheet_hint_seen';
const LEGEND_KEY = 'hilads_map_area_legend_seen';

export type MapSheetHandle = { snapTo: (index: 0 | 1 | 2) => void };

/**
 * The map is loading (owner, 2026-12-19): a city bubble was tapped ('fly': "Flying to {place}", "{n} spots
 * coming up", the plane as the icon; no place in the user's language: "Finding spots…") or the scope changed
 * ('find': "Finding spots…", bouncing dots, a beating icon, a yellow line sweeping the top edge). 'error': the
 * load failed (a real error, or nothing after 20 s): a short message and Try again. slow: past 8 s the title says
 * "Still looking…" and the load goes on. null: the normal banner.
 */
export type MapLoadStatus =
  | { kind: 'fly'; place: string | null; count: number; slow?: boolean }
  | { kind: 'find'; slow?: boolean }
  | { kind: 'error'; onRetry: () => void }
  | null;

/**
 * The map's sticky bottom sheet (V6, replaces the List button): peek (a
 * playful ticket about the visible area), half (the list) and full. It lists the spots of
 * the visible area with the active filters, sorted Nearest · Most liked ·
 * Newest; a selected pin's card leads it (the sheet rises to half). The first
 * visit shows a "swipe up" hint.
 * The peek (V6.3) is an orange wave: one smooth asymmetric swell across the
 * width (the white handle on its higher hump), a gradient from the brand orange
 * to terracotta with a soft shadow above it; on it, a mini stack of the three
 * nearest spots' photos as tilted polaroids, "[6] spots to explore" in white
 * on one line (shrinking when a language needs it; the number in a white pill,
 * rolling to its new value when the area or the filters change), "Nearest 120 m
 * away · swipe up" ("No spots here yet, be the pioneer 📍" when empty) and a
 * white chevron. The wave undulates and the chevron bounces until the sheet is
 * opened once (remembered), neither with reduced motion. A tap opens it to half;
 * open, the wave header stays on top and the list keeps the light ground.
 * The sheet lives in the Map screen, which ends above the tab bar (the bar is
 * in the layout, its safe area included), so it never goes under it. The peek
 * is measured: the wave and the content row, nothing more, so nothing shows half cut at its edge
 * on a small phone. The sort chips (one row scrolling sideways) sit under the
 * head and fade in from the half position. onPeek: the peek's height (the
 * floating buttons sit above it).
 */
/** The middle stop with a selected card: at most this share of the map. */
const MIDDLE_MAX = 0.6;

export const MapSheet = forwardRef<MapSheetHandle, {
  spots: Spot[];
  me: [number, number] | null;
  origin: [number, number] | null;
  place: string | null;
  filterLabel: string | null;
  selectedCard: ReactNode;
  topNote: ReactNode;
  emptyArea: boolean;
  /** The Plans filter: how many plans (the sheet is about them, never "0 spots… be the pioneer"); null otherwise. */
  planCount?: number | null;
  /** The city's spots (an empty area offers to go back to them); 0 when unknown or in World. */
  cityCount?: number;
  /** The World view (zoomed out, one bubble per city): how many cities, and whether no city is picked yet. */
  world?: { cities: number; noCity: boolean } | null;
  /** Neighbourhood circles on screen: the first time, a one-line legend leads the list. */
  areas?: number;
  /** The selected spot's name: the lowered sheet still says which one is selected. */
  selectedName?: string | null;
  /** The spots are still loading: no count and no "be the pioneer" yet (an empty state only after the answer). */
  loading?: boolean;
  /** A load the user is waiting for (a bubble tapped, the scope changed) or its failure: the banner says so. */
  status?: MapLoadStatus;
  onPick: (s: Spot) => void;
  onPeek?: (height: number) => void;
  /** The selected spot's id: a new selection brings its card (the list's head) into view. */
  selectedId?: string | null;
  /** The sheet settled at a snap point (0 peek, 1 half, 2 full): the map keeps the selected pin above it. */
  onSnap?: (index: number) => void;
  /** The sheet fully open, in points: it stops under the map's top bar. */
  fullHeight?: number;
  /** The map area's height (the sheet's container), in points. */
  mapHeight?: number;
  /** The selected spot's actions, pinned at the sheet's bottom under its card (always in view). */
  selectedFooter?: ReactNode;
  /** The sheet's height at its middle stop (the selected card's height, or half the map), for the map's centring. */
  onMiddle?: (height: number) => void;
  /**
   * Toward World (owner, 2026-12-19; most new players come from cities with no spots yet). emptyCity: the city has
   * none at all, the banner says so ("No spots in {city} yet", "{n} spots around the world") with "Explore the world";
   * the banner and its button switch to World. onMoreWorld: a city with 1 to 4 spots, "More around the world" as a
   * link under the title. onSeenAll: "Seen them all? Explore the world" after the list's last spot (every city).
   */
  emptyCity?: { worldSpots: number | null; onWorld: () => void } | null;
  onMoreWorld?: (() => void) | null;
  onSeenAll?: (() => void) | null;
}>(function MapSheet({ spots, me, origin, place, filterLabel, selectedCard, topNote, emptyArea, planCount = null, cityCount = 0, world = null, areas = 0, selectedName = null, loading = false, status = null, onPick, onPeek, selectedId = null, onSnap, fullHeight, mapHeight, selectedFooter = null, onMiddle, emptyCity = null, onMoreWorld = null, onSeenAll = null }, ref) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const sheet = useRef<BottomSheet>(null);
  const [sort, setSort] = useState<SpotSort>('near');
  const [hint, setHint] = useState(false);
  const reduced = useReducedMotion();
  // The wave and the chevron loop on the UI thread: only while the Map tab is the one shown.
  const focused = useIsFocused();
  const [headH, setHeadH] = useState(0);
  const peek = headH > 0 ? Math.ceil(WAVE + headH) : SHEET_PEEK;
  // A selected spot: the middle stop fits its card (the head, the sort chips, the card, its pinned actions) and
  // never passes MIDDLE_MAX of the map; a longer card scrolls in the sheet, its actions stay pinned. Without one: half.
  // (A Hilads pick's card, with its caption and credit, was taller than half: its buttons sat under the tab bar.)
  const { height: winH } = useWindowDimensions();
  const [cardH, setCardH] = useState(0);
  const [chipsH, setChipsH] = useState(0);
  const [footH, setFootH] = useState(0);
  const mapArea = mapHeight ?? winH;
  const fitCard = selectedCard && cardH > 0
    ? Math.round(Math.min(peek + chipsH + cardH + footH + Space.md, Math.max(mapArea * MIDDLE_MAX, peek + 120), fullHeight ?? mapArea))
    : null;
  const middle = fitCard ?? Math.round(mapArea * 0.5);
  useEffect(() => { onMiddle?.(middle); }, [middle, onMiddle]);
  const snapPoints = useMemo(() => [peek, middle, Math.max(fullHeight ? Math.round(fullHeight) : Math.round(winH * 0.92), middle + 1)], [peek, middle, fullHeight, winH]);
  const renderFooter = useCallback((p: BottomSheetFooterProps) => (
    <BottomSheetFooter {...p}>
      <View onLayout={e => { const h = e.nativeEvent.layout.height; setFootH(prev => (Math.abs(prev - h) < 1 ? prev : h)); }}>{selectedFooter}</View>
    </BottomSheetFooter>
  ), [selectedFooter]);
  useEffect(() => { onPeek?.(peek); }, [peek, onPeek]);
  const onHead = useCallback((e: LayoutChangeEvent) => {
    const h = e.nativeEvent.layout.height;
    setHeadH(prev => (Math.abs(prev - h) < 1 ? prev : h));
  }, []);
  // 0 = peek, 1 = half: the sort chips fade in on the way up (hidden at the peek).
  const index = useSharedValue(0);
  const chipsStyle = useAnimatedStyle(() => ({ opacity: interpolate(index.value, [0.3, 0.9], [0, 1], Extrapolation.CLAMP) }));
  const data = useMemo(() => sortSpots(spots, sort, me ?? origin), [spots, sort, me, origin]);
  // "Validated by a local" in full only while it's the exception in this list.
  const localRare = spots.filter(s => s.validatedByLocal).length * 2 < spots.length;

  useImperativeHandle(ref, () => ({ snapTo: i => sheet.current?.snapToIndex(i) }), []);
  const [atPeek, setAtPeek] = useState(true);
  const openHalf = () => {
    Haptics.selectionAsync().catch(() => {});
    sheet.current?.snapToIndex(1);
  };
  useEffect(() => { AsyncStorage.getItem(HINT_KEY).then(v => setHint(v !== '1')).catch(() => {}); }, []);
  // The circles' legend: once, until dismissed.
  const [legendSeen, setLegendSeen] = useState(true);
  useEffect(() => { AsyncStorage.getItem(LEGEND_KEY).then(v => setLegendSeen(v === '1')).catch(() => {}); }, []);
  const dismissLegend = () => { setLegendSeen(true); AsyncStorage.setItem(LEGEND_KEY, '1').catch(() => {}); track('map_area_legend_dismissed'); };
  // A pin tapped while the list was scrolled down: its card (the list's head) was above the visible part
  // (2026-12-19: a Hilads pick tapped after scrolling showed no card). Back to the top on each new selection.
  const listRef = useRef<{ scrollToOffset: (o: { offset: number; animated?: boolean }) => void } | null>(null);
  useEffect(() => { if (selectedId) listRef.current?.scrollToOffset({ offset: 0, animated: false }); }, [selectedId]);
  const onChange = useCallback((i: number) => {
    onSnap?.(i);
    track('map_sheet_snap', { index: i });
    setAtPeek(i === 0);
    if (i > 0 && hint) { setHint(false); AsyncStorage.setItem(HINT_KEY, '1').catch(() => {}); }
  }, [hint, onSnap]);

  // The title: "[6] spots to explore", the number in its pill (§ marks where it goes in each language).
  // Plans: "[2] plans to join". An empty area: "Nothing here yet", no zero in a pill.
  const plansMode = planCount !== null;
  const worldMode = !plansMode && world !== null;
  const count = plansMode ? planCount : worldMode ? world.cities : spots.length;
  const empty = !plansMode && !worldMode && !loading && (emptyArea || count === 0);
  const [before, after = ''] = empty ? [t('map.sheet.emptyArea'), '']
    : t(plansMode ? 'map.sheet.planTitle' : worldMode ? 'map.sheet.citiesTitle' : 'map.sheet.peekTitle', { count: loading ? 2 : count, num: '§' }).split('§');
  const nearest = me && data.length && !emptyArea && !plansMode ? meters(me, [data[0].lng, data[0].lat]) : null;
  // 1 to 4 spots: "More around the world", a link to World in place of the subtitle (not over a selected spot's name).
  const moreLink = !!onMoreWorld && !loading && !plansMode && !worldMode && !empty && !filterLabel && !(selectedName && atPeek);
  const sub = loading ? ''
    : moreLink ? t('map.sheet.moreWorld')
    : selectedName && atPeek ? t('map.selected', { name: selectedName })
    : plansMode ? (atPeek ? t('map.sheet.peekSwipe') : '')
    : worldMode ? t(world.noCity ? 'map.sheet.pickCitySub' : 'map.sheet.worldSub')
    : empty ? (cityCount > 0 ? t('map.sheet.elsewhere', { count: cityCount, city: place ?? '' }) : t('map.sheet.peekEmpty'))
    // First visits (until the sheet has been opened once): what the spots are, before anything else.
    : hint && atPeek && !filterLabel && place ? [t('map.sheet.whatSpots', { city: place }), t('map.sheet.peekSwipe')].join(' · ')
    // A city with its first few spots says so.
    : !filterLabel && place && cityCount > 0 && cityCount <= 5 ? [t('map.sheet.firstSpots', { city: place }), atPeek ? t('map.sheet.peekSwipe') : null].filter(Boolean).join(' · ')
    : [filterLabel, nearest !== null ? t('map.sheet.peekNearest', { distance: distance(nearest) }) : null, atPeek ? t('map.sheet.peekSwipe') : null].filter(Boolean).join(' · ');
  // Nearest first, those with a photo: the polaroids.
  const near = useMemo(() => sortSpots(spots, 'near', me ?? origin).filter(s => s.cover.thumbUrl || s.cover.photoUrl).slice(0, 3), [spots, me, origin]);

  return (
    <PeekCtx.Provider value={{ headH, waving: hint && atPeek && !reduced && focused }}>
    <BottomSheet
      ref={sheet}
      index={0}
      snapPoints={snapPoints}
      onChange={onChange}
      animatedIndex={index}
      enablePanDownToClose={false}
      backgroundComponent={WaveBackground}
      handleComponent={WaveHandle}
      enableDynamicSizing={false}
      // The library makes the whole sheet ONE accessibility element by default: VoiceOver (and the
      // UI tests) could reach its head but not the spot rows. Its children are reachable one by one.
      accessible={false}
      footerComponent={selectedFooter ? renderFooter : undefined}
    >
      {status ? <LoadHead status={status} reduced={reduced} onLayout={onHead} minHeight={headH} /> : emptyCity && place && !plansMode ? (
      // A city without a single spot: say so, and offer the world (the banner and its button both go there).
      <Pressable onLayout={onHead} onPress={emptyCity.onWorld} style={styles.head} testID="map-sheet"
                 accessibilityRole="button" accessibilityLabel={[t('map.sheet.noSpotsIn', { city: place }), emptyCity.worldSpots ? t('map.sheet.worldSpots', { count: emptyCity.worldSpots }) : null, t('map.sheet.exploreWorld')].filter(Boolean).join('. ')}>
        <View style={styles.pinTile}><Ionicons name="globe-outline" size={26} color={colors.peekInk} /></View>
        <View style={styles.headText}>
          <Text style={styles.title} numberOfLines={2} adjustsFontSizeToFit minimumFontScale={0.75} maxFontSizeMultiplier={1.3}>{t('map.sheet.noSpotsIn', { city: place })}</Text>
          {!!emptyCity.worldSpots && <Text style={styles.sub} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('map.sheet.worldSpots', { count: emptyCity.worldSpots })}</Text>}
        </View>
        <Pressable onPress={emptyCity.onWorld} style={styles.retry} hitSlop={8} accessible={false} testID="map-explore-world">
          <Text style={styles.retryText} numberOfLines={2} maxFontSizeMultiplier={1.3}>{t('map.sheet.exploreWorld')}</Text>
        </Pressable>
      </Pressable>
      ) : (
      <Pressable onLayout={onHead} onPress={atPeek ? openHalf : undefined} disabled={!atPeek} style={styles.head} testID="map-sheet"
                 accessibilityRole="button" accessibilityLabel={`${before}${empty ? '' : count}${after}${place ? ` (${place})` : ''}. ${sub}`} accessibilityHint={t('map.sheet.hint')}>
        <Polaroids spots={plansMode || worldMode ? [] : near} icon={plansMode ? 'calendar' : worldMode ? 'globe' : 'location'} />
        <View style={styles.headText}>
          <View style={styles.titleRow}>
            {!!before.trim() && <Text style={[styles.title, styles.titlePart]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.3}>{before.trim()}</Text>}
            {loading ? <Text style={[styles.title, styles.titlePart]}>…</Text> : !empty && <RollingCount n={count} reduced={reduced} />}
            {!!after.trim() && <Text style={[styles.title, styles.titlePart]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.3}>{after.trim()}</Text>}
          </View>
          {moreLink ? (
            <Pressable onPress={onMoreWorld!} hitSlop={{ top: 8, bottom: 12, left: 4, right: 4 }} style={styles.moreLink} accessibilityRole="link" testID="map-more-world">
              <Ionicons name="globe-outline" size={14} color={colors.onPeek} />
              <Text style={[styles.sub, styles.moreText]} numberOfLines={1} maxFontSizeMultiplier={1.3}>{sub}</Text>
            </Pressable>
          ) : <Text style={styles.sub} numberOfLines={2} maxFontSizeMultiplier={1.3}>{sub}</Text>}
        </View>
        <Bounce active={hint && atPeek && focused} reduced={reduced} />
      </Pressable>
      )}
      {data.length > 1 && !plansMode && (
        <Animated.View style={chipsStyle} onLayout={e => { const h = e.nativeEvent.layout.height; setChipsH(prev => (Math.abs(prev - h) < 1 ? prev : h)); }}>
          <SortChips sort={sort} onSort={setSort} />
        </Animated.View>
      )}
      <BottomSheetFlatList
        ref={listRef as never}
        data={data}
        keyExtractor={(s: Spot) => s.id}
        keyboardShouldPersistTaps="handled"
        contentContainerStyle={[styles.list, selectedFooter ? { paddingBottom: footH + Space.lg } : null]}
        ListHeaderComponent={<View>
          {selectedCard && (
            <View onLayout={e => { const h = e.nativeEvent.layout.height; setCardH(prev => (Math.abs(prev - h) < 1 ? prev : h)); }}>{selectedCard}</View>
          )}
          {!legendSeen && areas > 0 && !plansMode && !worldMode && (
            <View style={styles.legend} accessibilityRole="text">
              <View style={styles.legendDot}><Ionicons name="camera" size={14} color={colors.primaryText} /></View>
              <Text style={styles.legendText} maxFontSizeMultiplier={1.5}>{t('map.sheet.areaLegend')}</Text>
              <Pressable onPress={dismissLegend} hitSlop={12} accessibilityRole="button" accessibilityLabel={t('close', { ns: 'common' })}>
                <Ionicons name="close" size={IconSize.md} color={colors.muted} />
              </Pressable>
            </View>
          )}
          {topNote}
        </View>}
        renderItem={({ item }: { item: Spot }) => <SpotRow spot={item} me={me} onPick={onPick} localRare={localRare} />}
        ListFooterComponent={onSeenAll && !plansMode && !worldMode && data.length > 0 ? (
          <Pressable onPress={onSeenAll} style={({ pressed }) => [styles.seenAll, pressed && styles.pressed]} accessibilityRole="button" testID="map-seen-all">
            <View style={styles.seenAllIcon}><Ionicons name="globe-outline" size={20} color={colors.primaryText} /></View>
            <Text style={styles.seenAllText} maxFontSizeMultiplier={1.5}>{t('map.sheet.seenAll')}</Text>
            <Ionicons name="chevron-forward" size={IconSize.md} color={colors.muted} />
          </Pressable>
        ) : undefined}
      />
    </BottomSheet>
    </PeekCtx.Provider>
  );
});

/** Shared with the sheet's background and handle: the head's height (the orange ends under it) and whether the wave moves. */
const PeekCtx = createContext<{ headH: number; waving: boolean }>({ headH: 0, waving: false });
const AnimatedPath = Animated.createAnimatedComponent(Path);

/**
 * The wave's outline in pixels (reference path in a 360×30 box, scaled to the width and
 * WAVE high): one asymmetric swell, the higher hump at 140/360, the lower one at the right
 * edge, then straight down to `bottom`. `p` (0..1) undulates it a little (the crest and the
 * trough breathe in opposite ways, the control points drift).
 */
function wavePath(w: number, bottom: number, p: number, lift = 0) {
  'worklet';
  const sx = w / 360;
  const sy = WAVE / 30;
  const a = Math.sin(p * Math.PI * 2) * 1.6;
  const d = Math.cos(p * Math.PI * 2) * 5;
  const X = (x: number) => (x * sx).toFixed(1);
  const Y = (y: number) => (y * sy - lift).toFixed(1);
  return `M0 ${Y(24 - a / 2)} C${X(55 + d)} ${Y(26)} ${X(85 + d)} ${Y(2 + a)} ${X(140)} ${Y(3 + a)}`
    + ` C${X(195 - d)} ${Y(4 + a)} ${X(215 - d)} ${Y(20 - a)} ${X(262)} ${Y(19 - a)}`
    + ` C${X(302 + d)} ${Y(18 - a)} ${X(328 + d)} ${Y(9 + a / 2)} ${X(360)} ${Y(12 + a / 2)}`
    + ` L${w.toFixed(1)} ${bottom.toFixed(1)} L0 ${bottom.toFixed(1)}Z`;
}

/**
 * The sheet's ground: the orange wave header (a gradient from the brand orange on the
 * crest to terracotta under the text, a soft shadow above the wave), then the normal
 * light ground for the list when the sheet is open. The wave undulates slowly (5 s loop)
 * until the sheet has been opened once, never with reduced motion.
 */
function WaveBackground({ style }: BottomSheetBackgroundProps) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { headH, waving } = useContext(PeekCtx);
  const [w, setW] = useState(0);
  const total = WAVE + Math.max(headH, SHEET_PEEK - WAVE);
  const phase = useSharedValue(0);
  useEffect(() => {
    if (!waving) { cancelAnimation(phase); phase.value = withTiming(0, { duration: 400 }); return; }
    phase.value = 0;
    phase.value = withRepeat(withTiming(1, { duration: 5000, easing: Easing.linear }), -1, false);
    return () => cancelAnimation(phase);
  }, [waving]); // eslint-disable-line react-hooks/exhaustive-deps
  const wave = useAnimatedProps(() => ({ d: wavePath(w, total, phase.value) }));
  const shadow1 = useAnimatedProps(() => ({ d: wavePath(w, total, phase.value, 2) }));
  const shadow2 = useAnimatedProps(() => ({ d: wavePath(w, total, phase.value, 4) }));
  return (
    <Animated.View pointerEvents="none" style={style} onLayout={e => setW(e.nativeEvent.layout.width)}>
      <View style={[styles.ground, { top: total - 1 }]} />
      {w > 0 && (
        <Svg width={w} height={total} style={styles.wave}>
          <Defs>
            <LinearGradient id="peekWave" x1="0" y1="0" x2="0" y2={total} gradientUnits="userSpaceOnUse">
              <Stop offset="0" stopColor={colors.peekTop} />
              <Stop offset={String((WAVE - 6) / total)} stopColor={colors.peekMid} />
              <Stop offset="1" stopColor={colors.peekBottom} />
            </LinearGradient>
          </Defs>
          <AnimatedPath animatedProps={shadow2} fill={colors.peekShadow} opacity={0.5} />
          <AnimatedPath animatedProps={shadow1} fill={colors.peekShadow} />
          <AnimatedPath animatedProps={wave} fill="url(#peekWave)" />
        </Svg>
      )}
    </Animated.View>
  );
}

/** The handle: a white pill on the wave's higher hump. */
function WaveHandle() {
  const styles = useThemedStyles(makeStyles);
  const [w, setW] = useState(0);
  return (
    <View style={styles.handleBox} onLayout={e => setW(e.nativeEvent.layout.width)}>
      {w > 0 && <View style={[styles.handle, { left: Math.round((w * 140) / 360 - HANDLE_W / 2) }]} />}
    </View>
  );
}

/**
 * The banner while the map loads, or after a failed load (see MapLoadStatus). Its title is announced to
 * screen readers each time it changes. The wave, the handle and the peek height stay as they are.
 */
function LoadHead({ status, reduced, onLayout, minHeight }: { status: NonNullable<MapLoadStatus>; reduced: boolean; onLayout: (e: LayoutChangeEvent) => void; minHeight: number }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const flying = status.kind === 'fly' && !!status.place;
  const finding = t('map.load.finding');
  const slow = status.kind !== 'error' && !!status.slow;
  const title = status.kind === 'error' ? t('map.load.failed') : slow ? t('map.load.slow') : flying ? t('map.load.flying', { place: status.place }) : finding;
  const sub = status.kind === 'fly' && flying && status.count > 0 ? t('map.load.coming', { count: status.count }) : '';
  // "Finding spots…": the dots replace its ellipsis while they bounce.
  const dots = status.kind !== 'error' && (!flying || slow) && !reduced;
  const shown = dots ? title.replace(/(\.\.\.|…|⋯|。。。)\s*$/u, '') : title;
  useEffect(() => { AccessibilityInfo.announceForAccessibility(title); }, [title]);
  const icon = status.kind === 'error' ? 'cloud-offline-outline' : status.kind === 'fly' ? 'airplane' : 'globe-outline';
  return (
    // Never shorter than the banner it replaces: the sheet and the buttons above it don't jump.
    <View onLayout={onLayout} style={[styles.head, { minHeight }]} testID="map-sheet" accessibilityLiveRegion="polite"
          accessible={status.kind !== 'error'} accessibilityLabel={status.kind !== 'error' ? [title, sub].filter(Boolean).join('. ') : undefined}>
      {status.kind !== 'error' && !reduced && <Sweep color={colors.medalGold} />}
      <Beat active={status.kind === 'find' && !reduced}>
        <View style={styles.pinTile}><Ionicons name={icon} size={26} color={colors.peekInk} /></View>
      </Beat>
      <View style={styles.headText}>
        <View style={styles.titleRow}>
          <Text style={[styles.title, styles.titlePart]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.3}>{shown}</Text>
          {dots && <BouncingDots color={colors.onPeek} />}
        </View>
        {!!sub && <Text style={styles.sub} numberOfLines={2} maxFontSizeMultiplier={1.3}>{sub}</Text>}
      </View>
      {status.kind === 'error' && (
        <Pressable onPress={status.onRetry} style={styles.retry} hitSlop={8} accessibilityRole="button" testID="map-retry">
          <Text style={styles.retryText} maxFontSizeMultiplier={1.3}>{t('map.load.retry')}</Text>
        </Pressable>
      )}
    </View>
  );
}

/** The three nearest spots' photos as a mini stack of tilted polaroids (crossfading when they change). */
function Polaroids({ spots, icon = 'location' }: { spots: Spot[]; icon?: 'location' | 'calendar' | 'globe' }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  if (!spots.length) return <View style={styles.pinTile}><Ionicons name={icon} size={26} color={colors.peekInk} /></View>;
  return (
    <View style={[styles.stack, { width: 40 + POL_LEFT[spots.length - 1] }]} accessible={false}>
      {spots.map((s, i) => (
        <View key={i} style={[styles.polaroid, { left: POL_LEFT[i], top: POL_TOP[i], zIndex: 3 - i, transform: [{ rotate: TILT[i] }] }]}>
          <Image source={{ uri: thumbUrl(s.cover.thumbUrl ?? s.cover.photoUrl) ?? undefined }} style={styles.polaroidImg}
                 contentFit="cover" transition={250} cachePolicy="memory-disk" />
        </View>
      ))}
    </View>
  );
}

// The count rolls like an odometer: the old number goes up and out, the new one comes up from below.
const rollIn = () => {
  'worklet';
  return { initialValues: { opacity: 0, transform: [{ translateY: 16 }] },
           animations: { opacity: withTiming(1, { duration: 220 }), transform: [{ translateY: withTiming(0, { duration: 220 }) }] } };
};
const rollOut = () => {
  'worklet';
  return { initialValues: { opacity: 1, transform: [{ translateY: 0 }] },
           animations: { opacity: withTiming(0, { duration: 220 }), transform: [{ translateY: withTiming(-16, { duration: 220 }) }] } };
};

/** The number in its orange pill, rolling to each new value (still with reduced motion). */
function RollingCount({ n, reduced }: { n: number; reduced: boolean }) {
  const styles = useThemedStyles(makeStyles);
  return (
    <View style={styles.pill}>
      {/* Sizes the pill to the number; the animated copies sit over it. */}
      <Text style={[styles.pillText, styles.pillSizer]} maxFontSizeMultiplier={1.3}>{n}</Text>
      <Animated.Text key={n} entering={reduced ? undefined : rollIn} exiting={reduced ? undefined : rollOut} style={[styles.pillText, styles.pillNum]} maxFontSizeMultiplier={1.3}>{n}</Animated.Text>
    </View>
  );
}

/** The up chevron (a white circle, terracotta arrow): a bounce every ~2.5 s until the sheet has been opened once. */
function Bounce({ active, reduced }: { active: boolean; reduced: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const y = useSharedValue(0);
  useEffect(() => {
    if (!active || reduced) { cancelAnimation(y); y.value = withTiming(0, { duration: 150 }); return; }
    y.value = withRepeat(withSequence(
      withDelay(1800, withTiming(-7, { duration: 200 })), withTiming(0, { duration: 220 }),
      withTiming(-3, { duration: 140 }), withTiming(0, { duration: 160 }),
    ), -1);
    return () => cancelAnimation(y);
  }, [active, reduced]); // eslint-disable-line react-hooks/exhaustive-deps
  const st = useAnimatedStyle(() => ({ transform: [{ translateY: y.value }] }));
  return (
    <Animated.View style={[styles.chevron, st]}>
      <Ionicons name="chevron-up" size={IconSize.md} color={colors.peekInk} />
    </Animated.View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wave:        { position: 'absolute', top: 0, left: 0 },
  ground:      { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: c.bg },
  handleBox:   { height: WAVE },
  handle:      { position: 'absolute', top: 11, width: HANDLE_W, height: 5, borderRadius: 3, backgroundColor: c.onPeek },
  head:        { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingLeft: Space.lg, paddingRight: Space.md, paddingTop: Space.xxs, paddingBottom: Space.lg },
  headText:    { flex: 1, minWidth: 0, gap: Space.xs },
  titleRow:    { flexDirection: 'row', alignItems: 'center', columnGap: Space.sm },
  title:       { ...Type.title, color: c.onPeek },
  titlePart:   { flexShrink: 1 },
  sub:         { ...Type.caption, fontWeight: '700', color: c.onPeekMuted },
  pill:        { flexShrink: 0, minWidth: 30, height: 26, paddingHorizontal: Space.sm, borderRadius: Radius.control, backgroundColor: c.onPeek, alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  pillText:    { ...Type.body, fontWeight: '800', lineHeight: 20, color: c.peekInk, textAlign: 'center' },
  pillSizer:   { opacity: 0 },
  pillNum:     { position: 'absolute', left: 0, right: 0, top: 3 },
  stack:       { height: 56 },
  polaroid:    { position: 'absolute', width: 40, padding: 3, paddingBottom: 8, borderRadius: 3, backgroundColor: c.onPeek,
                 shadowColor: '#000000', shadowOpacity: 0.25, shadowRadius: 4, shadowOffset: { width: 0, height: 3 }, elevation: 4 },
  polaroidImg: { width: 34, height: 35, borderRadius: 2, backgroundColor: c.bg3 },
  pinTile:     { width: 48, height: 48, borderRadius: Radius.inner, backgroundColor: c.onPeek, alignItems: 'center', justifyContent: 'center' },
  chevron:     { width: 36, height: 36, borderRadius: 18, backgroundColor: c.onPeek, alignItems: 'center', justifyContent: 'center' },
  retry:       { minHeight: 40, paddingHorizontal: Space.lg, borderRadius: 20, backgroundColor: c.onPeek, alignItems: 'center', justifyContent: 'center' },
  retryText:   { ...Type.body, fontWeight: '800', color: c.peekInk, textAlign: 'center' },
  moreLink:    { flexDirection: 'row', alignItems: 'center', alignSelf: 'flex-start', gap: Space.xs, minHeight: 24 },
  moreText:    { color: c.onPeek, textDecorationLine: 'underline' },
  seenAll:     { flexDirection: 'row', alignItems: 'center', gap: Space.md, marginHorizontal: Space.lg, marginTop: Space.sm, minHeight: 56,
                 paddingHorizontal: Space.md, borderRadius: Radius.inner, borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2 },
  seenAllIcon: { width: 36, height: 36, borderRadius: 18, alignItems: 'center', justifyContent: 'center', backgroundColor: c.primaryTint },
  seenAllText: { flex: 1, ...Type.body, fontWeight: '700', color: c.text },
  pressed:     { opacity: 0.7 },
  list:        { paddingBottom: 40 },
  legend:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, marginHorizontal: Space.lg, marginBottom: Space.sm,
                 paddingVertical: Space.md, paddingHorizontal: Space.md, borderRadius: Radius.inner, backgroundColor: c.bg2,
                 borderWidth: 1, borderColor: c.line },
  legendDot:   { width: 30, height: 30, borderRadius: 15, alignItems: 'center', justifyContent: 'center',
                 backgroundColor: c.primary + '24', borderWidth: 1, borderColor: c.primary + '59' },
  legendText:  { flex: 1, ...Type.caption, color: c.text },
});
