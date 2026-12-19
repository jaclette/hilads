import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { AccessibilityInfo, ActivityIndicator, Dimensions, Keyboard, Linking, ScrollView, Text, TouchableOpacity, View, StyleSheet } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useFocusEffect, useLocalSearchParams, useRouter } from 'expo-router';
import * as Location from 'expo-location';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { BackgroundLayer, Camera, CircleLayer, FillLayer, Images, LineLayer, MapView, MarkerView, ShapeSource, SymbolLayer, type MapState } from '@rnmapbox/maps';
import Animated, { cancelAnimation, useAnimatedStyle, useSharedValue, withRepeat, withSequence, withSpring, withTiming } from 'react-native-reanimated';
import { useIsFocused } from 'expo-router/react-navigation';
import * as Haptics from 'expo-haptics';
import { Space, FontSizes, Radius, Spacing, Gutter, Type, IconSize, Elevation, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { SeasonalMapSky } from '@/features/event/SeasonalArt';
import { useEventFeature } from '@/features/event/seasonal';
import { EVENT_CARD } from '@/features/event/EventFrame';
import { useApp } from '@/context/AppContext';
import { useScope, type Scope } from '@/context/ScopeContext';
import { track } from '@/services/analytics';
import { useDailyToday } from '@/hooks/useDaily';
import { requestFeatureLocation } from '@/lib/geoFeature';
import { CITY_ZOOM, MAP_STYLE, MIN_ZOOM, WORLD_HIDDEN_LAYERS, WORLD_MIN_ZOOM, WORLD_ZOOM, setupMapbox } from '@/lib/mapbox';
import { openDirections } from '@/lib/directions';
import { fetchMap, fetchMapCities, fetchSpot, searchSpots, type Bbox, type MapArea, type MapCity, type PlanPin, type Spot } from '@/api/spots';
import { fetchDailyProofsByIds } from '@/api/daily';
import { openPhotoFeed } from '@/features/daily/openFeed';
import { THEME_KEYS, isPlaceTheme, themeName } from '@/features/daily/themes';
import { meters, pinLabel } from '@/features/today/format';
import { ThemeIcon } from '@/ui/ThemeIcon';
import { themeColor } from '@/ui/joy';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { SpotActions, SpotSheet } from '@/features/map/SpotSheet';
import { ShareSheet } from '@/features/share/ShareSheet';
import { spotShare, type ShareContent } from '@/features/share/content';
import { MAP_FLAGS } from '@/features/map/mapFlags';
import { MapSheet, SHEET_PEEK, type MapLoadStatus, type MapSheetHandle } from '@/features/map/MapSheet';
import { PlaneOrbit } from '@/features/map/MapLoading';
import { HeaderInbox } from '@/features/shell/HeaderInbox';
import { ScopeSelector } from '@/features/shell/ScopeSelector';
import { shortCityName, translatedCityName } from '@/i18n/cityName';
import type { DailyThemeKey } from '@/types';
import { Avatar, Button, Chip, CityFlag, IconButton, ListRow, RowGroup, Tappable, TextField } from '@/ui';
import { useBackClose } from '@/lib/useBackClose';

const PLACE_THEMES = THEME_KEYS.filter(k => isPlaceTheme(k));
const IDLE_DEBOUNCE_MS = 400;
// A load the user waits for (a bubble tapped, a scope switch): its banner stays at least this long (no
// flash), and past LOAD_TIMEOUT_MS it turns into "Spots didn't load · Try again" (owner, 2026-12-19).
const LOAD_MIN_MS = 400;
// Past LOAD_SLOW_MS the banner says "Still looking…" and the request goes on (nothing is aborted); only a real
// error, or nothing after LOAD_FAIL_MS, says "Spots didn't load" (owner, 2026-12-19, second pass).
const LOAD_SLOW_MS = 8000;
const LOAD_FAIL_MS = 20000;
/** A tapped bubble, while its spots load: the camera holds it at this zoom (a country, still the World view). */
const BUBBLE_HOLD_ZOOM = 6;
/** The deepest the camera goes to show a city's spots (one spot, or spots a few metres apart). */
const BUBBLE_MAX_ZOOM = 15;
const BUBBLE_FIT_MS = 1000;
// Farther than this from the city's centre, my position is not "in" the city (Spots::AWAY_M).
const CITY_RADIUS_M = 30_000;
// Pin labels from this zoom (the city view), where they stay readable; Mapbox
// hides the ones that would collide, the pins stay.
const LABEL_MIN_ZOOM = 13.5;
// Tap target around a pin, in points (SPEC: 44 minimum).
const PIN_HITBOX = { width: 44, height: 44 };
/** A pin's color: its theme's (the ring color when the fill is too pale on the map), as on the filter chips. */
const pinColor = (k: string) => { const c = themeColor(k); return c.line ?? c.fill; };
/** Clusters count their spots per theme and wear the color of the theme they have most of. */
const CLUSTER_PROPS = {
  ...Object.fromEntries(THEME_KEYS.filter(k => isPlaceTheme(k)).map(k => [k, ['+', ['case', ['==', ['get', 'theme'], k], 1, 0]]])),
  // The cluster's best photo (owner decision 2026-12-01, clusters as photo stacks): each spot with a photo has a
  // score = its rank (photos, then likes, capped) × 10000 + its index in the pin images; the cluster keeps the
  // highest, and the index names its image (pinx-<index>). -1: no photo in the cluster.
  best: ['max', ['get', 'score']],
};
/** A cluster's photo, from its best score; '' when none of its spots has a photo. */
const CLUSTER_PHOTO = ['case', ['>=', ['get', 'best'], 0], ['concat', 'pinx-', ['to-string', ['%', ['get', 'best'], 10000]]], ''] as never;
const CLUSTER_COLOR = ['case',
  ...THEME_KEYS.filter(k => isPlaceTheme(k)).flatMap(k => [
    ['all', ...THEME_KEYS.filter(j => isPlaceTheme(j) && j !== k).map(j => ['>=', ['get', k], ['get', j]])], pinColor(k),
  ]),
  '#C9501A'];
const PIN_RADIUS = 11;
// A photo pin: the round cover (a 72 pt image, drawn at 30 pt) inside an 18 pt ring of its theme's color.
const PHOTO_RING = 18;
const PHOTO_ICON_SIZE = 0.42;
/** The event's filter (Halloween first): the spots of special-day photos, as pumpkin pins. */
const SPECIAL = 'special';
const PUMPKIN = EVENT_CARD.halloween.accent;
/** The "Today" pins breathe: their halo grows and fades every 1.2 s. */
const PULSE_MS = 1200;
// Plans show from this zoom, where clusters have mostly broken up (they never cover a cluster).
const PLAN_MIN_ZOOM = 14;
// Collision boxes (transparent): pins, plan cards and the selected spot block the labels' placement,
// so a label never covers them (Mapbox only knows its symbols; circles and RN markers it can't see).
const BLOCKERS = {
  blockDot: require('../../assets/map/block-dot.png'),
  blockPhoto: require('../../assets/map/block-photo.png'),
  blockPlan: require('../../assets/map/block-plan.png'),
  blockPlanSide: require('../../assets/map/block-plan-side.png'),
  blockSelected: require('../../assets/map/block-selected.png'),
};
// A neighbourhood photo's camera (white, recoloured per theme).
const AREA_IMAGES = {
  areaCamera: { image: require('../../assets/map/area-camera.png'), sdf: true },
  // A Hilads pick's star (was the ⭐ emoji).
  pickStar: { image: require('../../assets/map/pick-star.png'), sdf: true },
};
// The World view's city bubbles, as map layers (were up to 150 marker views, each a native
// view moved on every camera frame): a pill ring in the theme's primary, the pill in the card
// color, and inside it the flag and the spot count. The pills are white and recolored (sdf);
// they stretch in the middle (3x pixels) to fit the text.
const BUBBLE_IMAGES = {
  // Only @3x files: the image always resolves at scale 3, so the stretch columns (image pixels) hold on every phone.
  bubbleRing: { image: require('../../assets/map/bubble-pill-34.png'), sdf: true, stretchX: [[50, 55]] as [number, number][] },
  bubbleFill: { image: require('../../assets/map/bubble-pill-30.png'), sdf: true, stretchX: [[44, 49]] as [number, number][] },
};
const BUBBLE_FONT = ['DIN Pro Bold', 'Arial Unicode MS Bold'];
const BUBBLE_TEXT = ['case', ['!=', ['get', 'flag'], ''],
  ['format', ['image', ['get', 'flag']], { 'vertical-align': 'center' }, '  ', {}, ['to-string', ['get', 'spots']], {}],
  ['to-string', ['get', 'spots']]] as never;
type PlanSide = 'top' | 'bottom' | 'right' | 'left';
// Where a plan card goes, first that hides no pin: above its point, below, right, left (px boxes from the point).
const PLAN_BOXES: [PlanSide, [number, number, number, number]][] = [
  ['top', [-75, -66, 75, 0]], ['bottom', [-75, 0, 75, 66]], ['right', [0, -29, 158, 29]], ['left', [-158, -29, 0, 29]],
];
/** The side of a plan card that covers none of the spots' pins at this zoom (above when all are taken). */
function planSide(plan: { lat: number; lng: number }, spots: { lat: number; lng: number }[], zoom: number, edge: 'left' | 'right' | null = null): PlanSide {
  const w = 512 * 2 ** zoom;
  const px = (lng: number, lat: number) => {
    const s = Math.sin((lat * Math.PI) / 180);
    return [((lng + 180) / 360) * w, (0.5 - Math.log((1 + s) / (1 - s)) / (4 * Math.PI)) * w];
  };
  const [x0, y0] = px(plan.lng, plan.lat);
  const near = spots.map(s => { const [x, y] = px(s.lng, s.lat); return [x - x0, y - y0]; })
    .filter(([dx, dy]) => Math.abs(dx) < 200 && Math.abs(dy) < 120 && Math.hypot(dx, dy) > 8);   // a pin on the plan's own point stays under its stem
  const pad = PHOTO_RING;
  // Near the screen's edge, a card centred on its point (top, bottom) or on that side would be cut: the side away first.
  const boxes = edge === 'right' ? [PLAN_BOXES[3], PLAN_BOXES[0], PLAN_BOXES[1]]
    : edge === 'left' ? [PLAN_BOXES[2], PLAN_BOXES[0], PLAN_BOXES[1]] : PLAN_BOXES;
  for (const [side, [x1, y1, x2, y2]] of boxes) {
    if (!near.some(([dx, dy]) => dx > x1 - pad && dx < x2 + pad && dy > y1 - pad && dy < y2 + pad)) return side;
  }
  return edge === 'right' ? 'left' : edge === 'left' ? 'right' : 'top';
}
/** The Hilads palette over the standard Mapbox style (until a Studio style is set): warm land, soft water and parks, fewer POIs. */
const PALETTE = {
  light: { land: '#FBF1E6', water: '#BFE3F2', park: '#DDF0D3' },
  dark:  { land: '#1E1712', water: '#17303D', park: '#1E2A1C' },
};
const DEFAULT_STYLE = !process.env.EXPO_PUBLIC_MAPBOX_STYLE_LIGHT;

/** The sheet fully open: up to just under the top bar (it used to cover the scope selector, search, Hi and the bell). */
const fullSheetH = (mapH: number, topH: number) => (topH > 0 ? Math.max(mapH - topH - 8, mapH * 0.5) : mapH * 0.92);

/** [sw, ne] around some spots, or null without any. */
function spotsFrame(spots: Spot[]): [[number, number], [number, number]] | null {
  if (spots.length === 0) return null;
  const lngs = spots.map(s => s.lng), lats = spots.map(s => s.lat);
  return [[Math.min(...lngs), Math.min(...lats)], [Math.max(...lngs), Math.max(...lats)]];
}


/**
 * MAP (SPEC 9.5, map.html): the spots locals chose, never a third-party
 * catalog. The scope selector next to the search (the same as Today's: a city
 * centres the map on it, World zooms out to one bubble per city, flag and spot
 * count, a bubble opens its city), clustered spot pins, Hi plans as dated pins
 * (city scope), my position when location is allowed, a search over spot
 * names and dish tags, theme chips (today's flagged), the selected spot's
 * card, locate-me (back to my position and my city), and an empty-city card.
 * Readable without an account. ?spot=<id> selects a spot.
 */
export default function MapScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: uiTheme } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const insets = useSafeAreaInsets();
  const router = useRouter();
  const params = useLocalSearchParams<{ spot?: string; source?: string; theme?: string }>();
  const { city, account } = useApp();
  // The camera, or the sign-up sheet for a guest (like every other Play button).
  const playToday = (reason: string) => router.push((account ? '/daily/proof' : `/auth-gate?reason=${reason}&returnTo=%2Fdaily%2Fproof`) as never);
  const { scope: pickedScope, setScope } = useScope();
  // No city known yet (a first launch, a city that couldn't load): the map is the World view, as the
  // pill says ("Pick a city"), never a hard-coded city's streets; it flies to the city once it arrives.
  const scope: Scope = pickedScope === 'city' && !city ? 'world' : pickedScope;
  const today = useDailyToday(city?.channelId);
  const hasToken = useMemo(() => setupMapbox(), []);

  const cameraRef = useRef<Camera>(null);
  const sourceRef = useRef<ShapeSource>(null);
  const idleTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const lastBbox  = useRef<Bbox | null>(null);
  const centered  = useRef(false);
  const mapRef    = useRef<MapView>(null);

  const [themeFilter, setThemeFilter] = useState<DailyThemeKey | typeof SPECIAL | null>(null);
  const mapEvent = useEventFeature('mapPins');
  const pumpkins = mapEvent?.key === 'halloween';
  // The event ended (or its map switch went off) while its filter was on: back to all.
  useEffect(() => { if (!pumpkins && themeFilter === SPECIAL) setThemeFilter(null); }, [pumpkins, themeFilter]);
  // "Today": only the spots of today's challenge photos (a chip before the themes).
  const [todayOnly, setTodayOnly] = useState(false);
  // Plans (UX audit option B: the Map is the plans' home): only the Hi plans, pinned and listed.
  const [plansOnly, setPlansOnly] = useState(false);
  const reduceMotion = useReducedMotion();
  // The pins grow in once, when the first spots arrive.
  const [grown, setGrown] = useState(false);
  // ?theme=<key> (the challenge screen's "Places pinned"): open on that theme's spots.
  useEffect(() => {
    const k = params.theme as DailyThemeKey | undefined;
    if (k && PLACE_THEMES.includes(k)) setThemeFilter(k);
  }, [params.theme]);
  const [spots, setSpots]       = useState<Spot[]>([]);
  // Photos shown "around my neighborhood": soft ~400 m areas, never a person's spot.
  const [areas, setAreas]       = useState<MapArea[]>([]);
  const [plans, setPlans]       = useState<PlanPin[]>([]);
  // The city's plans (first load): the Plans chip, its list and count never depend on the part of the map in view.
  const [cityPlans, setCityPlans] = useState<PlanPin[]>([]);
  const [center, setCenter]     = useState<[number, number] | null>(null);
  // The city's spots as [sw, ne] (first load): where to look without my position.
  const [cityFrame, setCityFrame] = useState<[[number, number], [number, number]] | null>(null);
  const [cityCount, setCityCount] = useState(0);
  const [loaded, setLoaded]     = useState(false);
  const [cityEmpty, setCityEmpty] = useState(false);
  const [selected, setSelected] = useState<Spot | null>(null);
  // The selected spot's card is a layer over the map: Android back closes it first.
  useBackClose(selected !== null, () => setSelected(null));
  const [share, setShare]       = useState<ShareContent | null>(null);
  const [me, setMe]             = useState<[number, number] | null>(null);
  // My position has been looked up (found, refused or unknown): a city opens only then, so where it
  // opens never depends on which of the two answers came first (owner, 2026-12-19).
  const [meChecked, setMeChecked] = useState(false);
  useEffect(() => { const id = setTimeout(() => setMeChecked(true), 1500); return () => clearTimeout(id); }, []);
  const [query, setQuery]       = useState('');
  const [results, setResults]   = useState<Spot[] | null>(null);
  const [notice, setNotice]     = useState<{ text: string; settings: boolean } | null>(null);
  const sheet = useRef<MapSheetHandle>(null);
  // Centring a selected pin (2026-12-19): in the visible map, between the top bar (and its chips) and the sheet's
  // top edge in its current state. The sheet's snap points are its peek, 50% and 92% of the screen's map area.
  const [mapH, setMapH] = useState(Dimensions.get('window').height);
  const [sheetIndex, setSheetIndex] = useState(0);
  // The sheet's middle stop (the selected card's height, or half the map): it changes as the card is measured.
  const [middleH, setMiddleH] = useState(Dimensions.get('window').height * 0.5);
  const layoutRef = useRef({ topH: 0, peekH: SHEET_PEEK, mapH: Dimensions.get('window').height, middleH: Dimensions.get('window').height * 0.5 });
  const sheetHeight = (i: number) => (i <= 0 ? layoutRef.current.peekH : i === 1 ? layoutRef.current.middleH : fullSheetH(layoutRef.current.mapH, layoutRef.current.topH));
  /** Room above a pin for its name (the selected label sits over it). */
  const PIN_LABEL_ROOM = 56;
  // The sheet's measured peek: the floating buttons sit just above it.
  const [peekH, setPeekH] = useState(SHEET_PEEK);
  const [topH, setTopH]         = useState(0);
  const [zoom, setZoom]         = useState(CITY_ZOOM);
  const [bubbles, setBubbles]   = useState<MapCity[]>([]);
  // A scope change made by locate-me: the camera goes to me, not to the city.
  const scopeByLocate = useRef(false);
  // World scope zoomed out: city bubbles instead of pins, no base labels or borders.
  const worldView = scope === 'world' && zoom < MIN_ZOOM;
  const scopeRef = useRef(scope);
  scopeRef.current = scope;
  const centerRef = useRef(center);
  centerRef.current = center;

  // The load the user is waiting for (owner, 2026-12-19, docs/mockups/map-loading.html): 'fly' = a city bubble
  // was tapped (the plane circles it, "Flying to Saigon · 66 spots coming up"), 'find' = the scope changed
  // ("Finding spots…"). Shown at once, kept LOAD_MIN_MS at least; a failure or LOAD_TIMEOUT_MS turns it into
  // an error with Try again (loadError). Each load is numbered: a finished or replaced one is ignored.
  const [pending, setPending] = useState<{ kind: 'fly' | 'find'; place: string | null; count: number; at: [number, number] | null; slow?: boolean } | null>(null);
  const [loadError, setLoadError] = useState<{ retry: () => void } | null>(null);
  const loadSeq = useRef(0);
  const loadSince = useRef(0);
  const loadTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const slowTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const startLoad = useCallback((p: { kind: 'fly' | 'find'; place?: string | null; count?: number; at?: [number, number] | null }, retry: () => void) => {
    const id = ++loadSeq.current;
    loadSince.current = Date.now();
    if (loadTimer.current) clearTimeout(loadTimer.current);
    if (slowTimer.current) clearTimeout(slowTimer.current);
    setLoadError(null);
    setPending({ kind: p.kind, place: p.place ?? null, count: p.count ?? 0, at: p.at ?? null });
    slowTimer.current = setTimeout(() => {
      if (loadSeq.current !== id) return;
      setPending(q => (q ? { ...q, slow: true } : q));
      track('map_load_slow', { kind: p.kind });
    }, LOAD_SLOW_MS);
    loadTimer.current = setTimeout(() => {
      if (loadSeq.current !== id) return;
      loadSeq.current++;
      setPending(null);
      setLoadError({ retry });
      track('map_load_failed', { kind: p.kind, reason: 'timeout' });
    }, LOAD_FAIL_MS);
    return id;
  }, []);
  /** Load `id` is over: its banner goes (after LOAD_MIN_MS), or turns into an error when `retry` is given. */
  const finishLoad = useCallback((id: number, retry?: () => void) => {
    if (loadSeq.current !== id) return;
    const wait = Math.max(0, LOAD_MIN_MS - (Date.now() - loadSince.current));
    setTimeout(() => {
      if (loadSeq.current !== id) return;
      loadSeq.current++;
      if (loadTimer.current) clearTimeout(loadTimer.current);
      if (slowTimer.current) clearTimeout(slowTimer.current);
      setPending(null);
      if (retry) { setLoadError({ retry }); track('map_load_failed', { reason: 'error' }); }
    }, wait);
  }, []);
  useEffect(() => () => {
    if (loadTimer.current) clearTimeout(loadTimer.current);
    if (slowTimer.current) clearTimeout(slowTimer.current);
  }, []);
  // A tapped bubble's load (one request for its city's spots). Its answer is applied whatever the camera is doing;
  // the map's own idle event no longer decides when it is over (it waits for every tile and image, often past 8 s).
  const flight = useRef<{ id: number } | null>(null);
  // After a bubble's spots are in, the idle areas don't reload them until the user moves the map (one tap = one request).
  const flown = useRef(false);
  // A switch to World: the camera's flight out, until it is really zoomed out (see onIdle).
  const worldFly = useRef(0);
  // The city's load says "Finding spots…" when the map opens on a city, switches to one, or retries.
  const cityAnnounced = useRef<{ scope: Scope | null; key: number; cityId: string | null }>({ scope: null, key: 0, cityId: null });
  // A city's answer waiting for my position to decide where the camera opens; then the load waiting for the
  // first area answer once the camera has stopped (awaitArea: its load id).
  const opening = useRef<{ loadId: number; spots: Spot[]; centre: [number, number] | null; camera: boolean } | null>(null);
  const [openTick, setOpenTick] = useState(0);
  const awaitArea = useRef(0);
  // A ?spot= link is being shown: the city that opens with it leaves the camera on the spot.
  const keepCamera = useRef(false);
  // The camera is on its way somewhere we sent it: no "Nothing here yet" for the place it is leaving.
  const [settling, setSettling] = useState(false);
  const settleTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  // The area loader (declared further down), for settle.
  const loadAreaRef = useRef<(bbox: Bbox) => void>(() => {});
  const [cityKey, setCityKey] = useState(0);
  const [bubblesKey, setBubblesKey] = useState(0);

  const cityId = city?.channelId ?? null;
  const todayTheme = today.data?.challenge?.theme?.key ?? null;
  const todayDate = today.data?.challenge?.date ?? null;
  useEffect(() => {
    if (grown || spots.length === 0) return;
    const id = setTimeout(() => setGrown(true), reduceMotion ? 0 : 50);
    return () => clearTimeout(id);
  }, [spots.length, grown, reduceMotion]);

  // The pins drop in again when the filters change.
  const firstFilter = useRef(true);
  useEffect(() => {
    if (firstFilter.current) { firstFilter.current = false; return; }
    setGrown(false);
    const id = setTimeout(() => setGrown(true), reduceMotion ? 0 : 120);
    return () => clearTimeout(id);
  }, [themeFilter, todayOnly]); // eslint-disable-line react-hooks/exhaustive-deps

  // map_viewed once per focus, with where it was opened from.
  useFocusEffect(useCallback(() => {
    track('map_viewed', { source: params.source ?? (params.spot ? 'spot_link' : 'tab'), scope, city: city?.name ?? null });
  }, [params.source, params.spot, scope, city?.name]));

  // My position, only when location is already allowed (the map never asks by itself).
  useFocusEffect(useCallback(() => {
    Location.getForegroundPermissionsAsync().then(async p => {
      if (!p.granted) return;
      const last = await Location.getLastKnownPositionAsync({ maxAge: 10 * 60_000 });
      // Same place (within ~10 m) as last time: keep the same value, so coming back to the map
      // doesn't re-render it and re-sort the list for nothing.
      if (last) setMe(prev => (prev && Math.abs(prev[0] - last.coords.longitude) < 1e-4 && Math.abs(prev[1] - last.coords.latitude) < 1e-4
        ? prev : [last.coords.longitude, last.coords.latitude]));
    }).catch(() => {}).finally(() => setMeChecked(true));
  }, []));

  // The city's spots and centre (first load, city or theme change).
  useEffect(() => {
    let alive = true;
    setLoaded(false);
    const retry = () => setCityKey(k => k + 1);
    const prev = cityAnnounced.current;
    // A city opens (the map opens on it, the scope or the city changes, Try again): "Finding spots…" from the first
    // frame until the spots of the place the camera lands on are in (see the open effect and settle).
    const opens = scope === 'city' && (prev.scope !== 'city' || prev.key !== cityKey || prev.cityId !== cityId);
    const loadId = opens ? startLoad({ kind: 'find' }, retry) : 0;
    // Locate-me switched the scope (the camera goes to me) or a spot link is being shown: the city keeps the camera.
    const moveCamera = !scopeByLocate.current && !keepCamera.current;
    keepCamera.current = false;
    cityAnnounced.current = { scope, key: cityKey, cityId };
    fetchMap({ cityId, theme: themeFilter }).then(d => {
      if (!alive) return;
      if (d.city) setCenter([d.city.lng, d.city.lat]);
      if (loadId) {
        // The city's own spots on the map at once; the place the camera lands on decides the count (settle).
        setSpots(d.spots); setAreas(d.areas ?? []); setPlans(scope === 'city' ? d.plans : []);
        opening.current = { loadId, spots: d.spots, centre: d.city ? [d.city.lng, d.city.lat] : null, camera: moveCamera };
        setOpenTick(n => n + 1);
      }
      if (themeFilter === null) { setCityFrame(spotsFrame(d.spots)); setCityCount(d.spots.length); }
      setCityEmpty(themeFilter === null && d.spots.length === 0 && (d.areas ?? []).length === 0);
      if (themeFilter === null) setCityPlans(scope === 'city' ? d.plans : []);
      if (loadId) { /* placed above */ }
      else if (!lastBbox.current) { setSpots(d.spots); setAreas(d.areas ?? []); setPlans(scope === 'city' ? d.plans : []); }
      else if (themeFilter !== null && d.spots.length > 0) frameSpots(d.spots);
      setLoaded(true);
    }).catch(() => {
      // Never "Nothing here yet" after a failure: the banner says it, with Try again (loaded stays false).
      if (!alive) return;
      if (loadId) finishLoad(loadId, retry); else if (scope === 'city') setLoadError({ retry });
    });
    // Replaced by a newer load (a filter, the scope): its banner, if any, goes with it.
    return () => {
      alive = false;
      if (loadId) {
        if (opening.current?.loadId === loadId) opening.current = null;
        if (awaitArea.current === loadId) awaitArea.current = 0;
        finishLoad(loadId);
      }
    };
  }, [cityId, themeFilter, scope, cityKey]); // eslint-disable-line react-hooks/exhaustive-deps

  /** The camera on these spots, clear of the top bar and the sheet (one spot: centred, street zoom). */
  const frameSpots = useCallback((list: Spot[], extraTop = 0) => {
    const f = spotsFrame(list);
    if (!f) return;
    if (f[0][0] === f[1][0] && f[0][1] === f[1][1]) {
      cameraRef.current?.setCamera({ centerCoordinate: f[0], zoomLevel: Math.max(CITY_ZOOM + 1, 14.5), animationDuration: 700 });
    } else {
      cameraRef.current?.fitBounds(f[1], f[0], [insets.top + 150 + extraTop, 56, peekH + 72, 56], 700);
    }
  }, [insets.top, peekH]);

  /**
   * The camera on a city's spots, every one of them in the visible map (between the top bar and the sheet at `index`),
   * with padding; one spot or a tight group at street zoom; no spot: the city's centre. The server leaves out spots
   * farther than 50 km from the city's centre (Spots::FAR_M): Paris' frame used to run from Brittany to Lille,
   * wider than the city scope's lowest zoom (MIN_ZOOM 9) can show, so the camera stopped on its middle, Normandy.
   */
  const fitFrame = (frame: [[number, number], [number, number]] | null, centre: [number, number] | null, duration: number, index = 0) => {
    const { topH: top } = layoutRef.current;
    const bottom = sheetHeight(index);
    const pad = { paddingTop: top + 40, paddingBottom: bottom + 32, paddingLeft: 48, paddingRight: 48 };
    if (!frame) {
      if (centre) cameraRef.current?.setCamera({ centerCoordinate: centre, zoomLevel: CITY_ZOOM, padding: pad, animationDuration: duration });
      return duration;
    }
    const tight = Math.abs(frame[1][0] - frame[0][0]) < 0.004 && Math.abs(frame[1][1] - frame[0][1]) < 0.004;
    if (tight) {
      cameraRef.current?.setCamera({ centerCoordinate: [(frame[0][0] + frame[1][0]) / 2, (frame[0][1] + frame[1][1]) / 2],
        zoomLevel: BUBBLE_MAX_ZOOM, padding: pad, animationDuration: duration });
    } else {
      cameraRef.current?.fitBounds(frame[1], frame[0], [pad.paddingTop, pad.paddingRight, pad.paddingBottom, pad.paddingLeft], duration);
    }
    return duration;
  };

  /** Does any of these spots show around `at` at `zoom`, the camera centred there in the visible map? */
  const spotsInView = (list: Spot[], at: [number, number], z: number) => {
    const { topH: top, peekH: bottom, mapH: h } = layoutRef.current;
    const w = Dimensions.get('window').width;
    const mpp = (40075016.686 * Math.cos((at[1] * Math.PI) / 180)) / (512 * 2 ** z);   // metres per point
    const halfW = (w / 2) * mpp, halfH = (Math.max(h - top - bottom, 100) / 2) * mpp;
    const kx = 111320 * Math.cos((at[1] * Math.PI) / 180);
    return list.some(s => Math.abs((s.lng - at[0]) * kx) <= halfW && Math.abs((s.lat - at[1]) * 110540) <= halfH);
  };

  /**
   * The camera has been sent somewhere: once it is there (its animation's length, never the map's idle event, which
   * waits for every tile), the visible area's spots are asked for; until their answer "Nothing here yet" can't show.
   */
  const settle = (duration: number) => {
    setSettling(true);
    if (settleTimer.current) clearTimeout(settleTimer.current);
    settleTimer.current = setTimeout(async () => {
      try {
        const b = await mapRef.current?.getVisibleBounds();
        if (b) { const [ne, sw] = b; const bbox: Bbox = [sw[0], sw[1], ne[0], ne[1]]; lastBbox.current = bbox; loadAreaRef.current(bbox); }
      } catch { /* the idle event loads it */ }
      setSettling(false);
    }, duration + 200);
  };
  useEffect(() => () => { if (settleTimer.current) clearTimeout(settleTimer.current); }, []);

  // A city opens, once its spots and my position are known: on me when I am in the city and spots show around me
  // at the city zoom; else on the city's spots (never an empty place saying "Nothing here yet").
  useEffect(() => {
    const o = opening.current;
    if (!o || !meChecked || !cameraRef.current) return;
    opening.current = null;
    flown.current = false;   // a World bubble's flight no longer holds the area loads back
    centered.current = true;
    awaitArea.current = o.loadId;
    let ms = 0;
    if (o.camera) {
      const meHere = me && o.centre && meters(me, o.centre) <= CITY_RADIUS_M ? me : null;
      if (meHere && spotsInView(o.spots, meHere, CITY_ZOOM)) {
        ms = 300;
        cameraRef.current.setCamera({ centerCoordinate: meHere, zoomLevel: CITY_ZOOM, animationDuration: ms,
          padding: { paddingTop: layoutRef.current.topH, paddingBottom: layoutRef.current.peekH, paddingLeft: 0, paddingRight: 0 } });
      } else {
        ms = fitFrame(spotsFrame(o.spots), o.centre, 600);
      }
    }
    // Locate-me's own flight (600 ms) when the city kept the camera.
    settle(o.camera ? ms : 700);
  }, [openTick, meChecked]); // eslint-disable-line react-hooks/exhaustive-deps

  // World on opening: zoomed out around my city's longitude.
  useEffect(() => {
    if (centered.current || !cameraRef.current || scope !== 'world') return;
    centered.current = true;
    cameraRef.current.setCamera({ centerCoordinate: [(center ?? me ?? [106.7, 10.8])[0], 20], zoomLevel: WORLD_ZOOM, animationDuration: 0 });
  }, [me, center, scope]);


  /** World: around my city's longitude, where its bubble and its neighbours are. */
  const worldStop = (duration: number) => ({ centerCoordinate: [centerRef.current?.[0] ?? 0, 20] as [number, number], zoomLevel: WORLD_ZOOM, animationDuration: duration });

  // Toward World (owner, 2026-12-19): the empty city's banner and panel, the few-spots link, the row after the list.
  // One event with its source (the selector too). Arriving this way shows "Back to {city}" over the banner for the
  // session, until it is used or the scope changes another way. The scope stays a choice for this app session:
  // the next launch opens the Map on the player's city again.
  const [backPill, setBackPill] = useState(false);
  const viaAction = useRef(false);
  const goWorld = (source: 'empty_banner' | 'empty_panel' | 'few_spots_subtitle' | 'end_of_list') => {
    track('map_world_switch', { source, city: city?.name ?? null });
    viaAction.current = true;
    setBackPill(true);
    sheet.current?.snapTo(0);
    setScope('world');
  };
  const backToCity = () => {
    track('map_back_to_city', { city: city?.name ?? null });
    setBackPill(false);
    setScope('city');
  };
  useEffect(() => {
    if (scope === 'world' && viaAction.current) { viaAction.current = false; return; }
    setBackPill(false);
  }, [scope]);
  // An empty city's banner: how many spots the world has (the World bubbles' total, asked once).
  const [worldSpots, setWorldSpots] = useState<number | null>(null);
  useEffect(() => {
    if (!cityEmpty || worldSpots !== null) return;
    let alive = true;
    fetchMapCities(null).then(r => { if (alive) setWorldSpots(r.items.reduce((n, b) => n + (b.spots ?? 0), 0)); }).catch(() => {});
    return () => { alive = false; };
  }, [cityEmpty, worldSpots]);

  // A scope change (here or in another tab): a city centres the map on it, World zooms out.
  const lastScope = useRef<Scope>(scope);
  useEffect(() => {
    if (lastScope.current === scope) return;
    lastScope.current = scope;
    setSelected(null);
    if (scopeByLocate.current) { scopeByLocate.current = false; return; }
    if (scope === 'world') {
      // The cause of "World shows an empty map" (2026-12-19): this flight ran in the same commit as the
      // Camera's minZoomLevel going from the city's 9 to the World's 1, and could reach the map before it:
      // the camera stopped at zoom 9 at latitude 20 (the sea off Vietnam for Saigon), not zoomed out, so no
      // bubbles, the World pins of that empty square, and "Nothing here yet". Now the World view starts at
      // once (the bubbles, not the pins), the flight leaves a frame later, and onIdle flies again if the
      // camera still stopped at the city's zoom.
      setZoom(WORLD_ZOOM);
      worldFly.current = 2;
      requestAnimationFrame(() => requestAnimationFrame(() => cameraRef.current?.setCamera(worldStop(900))));
    } else {
      // Back to a city: its load opens it (the city effect: "Finding spots…", then the camera, see the open effect).
      worldFly.current = 0;
    }
  }, [scope]);

  // World: one bubble per city with spots (in the theme).
  // "Finding spots…" until they are in; a failure (it used to leave "0 cities") offers Try again.
  useEffect(() => {
    if (scope !== 'world') return;
    let alive = true;
    const retry = () => setBubblesKey(k => k + 1);
    const id = startLoad({ kind: 'find' }, retry);
    fetchMapCities(themeFilter).then(r => {
      if (!alive) return;
      setBubbles(r.items);
      finishLoad(id);
    }).catch(() => { if (alive) finishLoad(id, retry); });
    return () => { alive = false; finishLoad(id); };
  }, [scope, themeFilter, bubblesKey]); // eslint-disable-line react-hooks/exhaustive-deps

  // The bubbles' source: one point per city (flag image name, spot count), and the flags it uses.
  const bubbleShape = useMemo<GeoJSON.FeatureCollection>(() => ({
    type: 'FeatureCollection',
    features: bubbles.map(b => {
      const cc = (b.city.country ?? '').toUpperCase();
      return {
        type: 'Feature', id: String(b.city.id), geometry: { type: 'Point', coordinates: [b.city.lng, b.city.lat] },
        properties: { id: b.city.id, spots: b.spots, flag: MAP_FLAGS[cc] ? `flag-${cc}` : '' },
      };
    }),
  }), [bubbles]);
  const bubbleImages = useMemo(() => ({
    ...BUBBLE_IMAGES,
    ...Object.fromEntries([...new Set(bubbles.map(b => (b.city.country ?? '').toUpperCase()))]
      .filter(cc => MAP_FLAGS[cc]).map(cc => [`flag-${cc}`, { image: MAP_FLAGS[cc] }])),
  }), [bubbles]);
  // Map layers can't be focused by VoiceOver / TalkBack: with a screen reader on, the World
  // view's cities are also listed in the sheet, as buttons.
  const screenReader = useScreenReader();
  const onBubblePress = (e: { features: GeoJSON.Feature[] }) => {
    const id = e.features[0]?.properties?.id;
    const b = bubbles.find(x => x.city.id === id);
    if (b) openBubble(b);
  };

  // A bubble opens its city (2026-12-19, second pass): the camera keeps the tapped bubble centred in the visible map
  // (between the top bar and the banner) at a country's zoom while the plane circles it; the city's spots load (one
  // request); then the camera fits them once, with padding, never deeper than BUBBLE_MAX_ZOOM, and the bubble gives
  // way to its pins. Try again repeats the same request.
  const visiblePad = { paddingTop: topH, paddingBottom: peekH, paddingLeft: 0, paddingRight: 0 };
  useEffect(() => { layoutRef.current = { topH, peekH, mapH, middleH }; }, [topH, peekH, mapH, middleH]);
  const openBubble = (b: MapCity) => {
    track('map_city_bubble_tapped', { city: b.city.name, spots: b.spots });
    const at: [number, number] = [b.city.lng, b.city.lat];
    const id = startLoad({ kind: 'fly', place: translatedCityName(b.city.name), count: b.spots, at }, () => openBubble(b));
    const f = { id };
    flight.current = f;
    flown.current = true;
    if (idleTimer.current) clearTimeout(idleTimer.current);
    ++areaSeq.current;   // an area answer still on its way is dropped
    setAreaError(false);
    const hold = Math.max(BUBBLE_HOLD_ZOOM, Math.min(zoom, MIN_ZOOM - 1.5));
    setZoom(hold);   // still the World view: the bubble and its plane stay drawn
    cameraRef.current?.setCamera({ centerCoordinate: at, zoomLevel: hold, padding: visiblePad, animationDuration: 900 });
    const sent = Date.now();
    fetchMap({ cityId: b.city.id, theme: themeFilter }).then(d => {
      if (flight.current !== f) return;
      track('map_bubble_loaded', { spots: d.spots.length, ms: Date.now() - sent });
      ++areaSeq.current;
      setAreaLoading(false);
      setSpots(d.spots); setAreas(d.areas ?? []); setPlans([]);
      const frame = spotsFrame(d.spots) ?? (b.bounds ? [[b.bounds[0], b.bounds[1]], [b.bounds[2], b.bounds[3]]] as [[number, number], [number, number]] : null);
      const tight = !frame || (Math.abs(frame[1][0] - frame[0][0]) < 0.004 && Math.abs(frame[1][1] - frame[0][1]) < 0.004);
      const target = tight ? BUBBLE_MAX_ZOOM : null;
      if (tight) {
        cameraRef.current?.setCamera({ centerCoordinate: frame ? [(frame[0][0] + frame[1][0]) / 2, (frame[0][1] + frame[1][1]) / 2] : at,
          zoomLevel: BUBBLE_MAX_ZOOM, padding: visiblePad, animationDuration: BUBBLE_FIT_MS });
      } else {
        cameraRef.current?.fitBounds(frame![1], frame![0], [topH + 40, 48, peekH + 40, 48], BUBBLE_FIT_MS);
      }
      // The bubble gives way to its pins when the camera is there (the idle event may come much later).
      setTimeout(() => {
        if (flight.current !== f) return;
        flight.current = null;
        setZoom(z => Math.max(z, target ?? MIN_ZOOM));
        finishLoad(id);
      }, BUBBLE_FIT_MS);
    }).catch(e => {
      if (flight.current !== f) return;
      flight.current = null;
      flown.current = false;
      track('map_bubble_failed', { ms: Date.now() - sent, status: (e as { status?: number })?.status ?? null });
      finishLoad(id, () => openBubble(b));
    });
  };

  // Each area request is numbered: an older answer arriving after a newer one is dropped
  // (it showed the spots of the place you had just left, and their count in the sheet).
  const areaSeq = useRef(0);
  // An area is loading: no "Nothing here yet" meanwhile (it flashed after a filter moved the camera).
  const [areaLoading, setAreaLoading] = useState(false);
  // The last area request failed: Try again in the banner, never "Nothing here yet".
  const [areaError, setAreaError] = useState(false);
  const loadArea = useCallback((bbox: Bbox) => {
    const seq = ++areaSeq.current;
    // The whole world: the bubbles say it, no pins to load.
    if (scope === 'world' && bbox[2] - bbox[0] > 40) { setAreaLoading(false); setAreaError(false); return; }
    setAreaLoading(true);
    fetchMap({ bbox, cityId: scope === 'city' ? cityId : null, theme: themeFilter })
      .then(d => {
        if (seq !== areaSeq.current) return;
        setAreaError(false);
        setSpots(d.spots); setAreas(d.areas ?? []); setPlans(scope === 'city' ? d.plans : []);
        // The city that was opening: its banner goes now that the visible area's spots are in.
        if (awaitArea.current) { finishLoad(awaitArea.current); awaitArea.current = 0; }
      })
      .catch(() => {
        if (seq !== areaSeq.current) return;
        if (awaitArea.current) { finishLoad(awaitArea.current, () => setCityKey(k => k + 1)); awaitArea.current = 0; }
        else setAreaError(true);
      })
      .finally(() => { if (seq === areaSeq.current) setAreaLoading(false); });
  }, [cityId, scope, themeFilter]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { loadAreaRef.current = loadArea; }, [loadArea]);

  // Reload the area when the theme or scope changes.
  useEffect(() => { if (lastBbox.current) loadArea(lastBbox.current); }, [loadArea]);

  const onIdle = useCallback((state: MapState) => {
    const { ne, sw } = state.properties.bounds;
    const bbox: Bbox = [sw[0], sw[1], ne[0], ne[1]];
    const z = state.properties.zoom;
    // The World flight stopped at a city's zoom (see the scope change): fly out again (twice at most).
    if (worldFly.current > 0 && scopeRef.current === 'world') {
      if (z >= MIN_ZOOM) {
        worldFly.current--;
        cameraRef.current?.setCamera(worldStop(600));
        return;
      }
      worldFly.current = 0;
    }
    lastBbox.current = bbox;
    // A city still opening (its answer, or my position, on the way): its own settle asks for the area.
    if (opening.current) return;
    // A bubble's load sets the zoom itself (the bubble stays until its spots are framed).
    if (!flight.current) setZoom(z);
    // A bubble's spots are in (or coming): no area request until the user moves the map.
    if (flown.current) return;
    if (idleTimer.current) clearTimeout(idleTimer.current);
    idleTimer.current = setTimeout(() => loadArea(bbox), IDLE_DEBOUNCE_MS);
  }, [loadArea]); // eslint-disable-line react-hooks/exhaustive-deps
  // The user moves the map: areas load again as before.
  const onCamera = useCallback((st: { gestures?: { isGestureActive?: boolean } }) => {
    if (st.gestures?.isGestureActive && flown.current && !flight.current) flown.current = false;
  }, []);

  /** The pin in the middle of the visible map, its label above it included (the sheet at `index`). */
  const centerPin = useCallback((spot: Spot, index: number, zoomLevel?: number) => {
    const { topH: top, mapH: h } = layoutRef.current;
    const bottom = sheetHeight(index);
    // Too little map left (the sheet nearly full): leave the camera where it is.
    if (h - top - bottom - PIN_LABEL_ROOM < 80) return;
    cameraRef.current?.setCamera({
      centerCoordinate: [spot.lng, spot.lat], animationDuration: 500,
      padding: { paddingTop: top + PIN_LABEL_ROOM, paddingBottom: bottom, paddingLeft: 0, paddingRight: 0 },
      ...(zoomLevel !== undefined ? { zoomLevel } : {}),
    });
  }, []);
  const select = useCallback((spot: Spot, source: string, fly = false) => {
    setSelected(spot);
    // Its card leads the sheet: at half, or full on a small phone, where half hides the card's actions.
    // The middle stop fits the card (MapSheet), on every phone (a small one used to go full).
    const index = 1;
    sheet.current?.snapTo(index);
    track('spot_opened', { source, spot: spot.id, view: 'sheet' });
    // Every pin, a challenge's or a Hilads pick's, lands in the visible map (it was centred on the full screen, under the sheet).
    centerPin(spot, index, fly ? Math.max(CITY_ZOOM + 1, 15) : undefined);
  }, [centerPin]);

  // The sheet moved (dragged, or snapped by a selection): the selected pin stays in the visible map.
  // ...and again when the middle stop is resized to the selected card (measured once drawn).
  useEffect(() => {
    if (selected) centerPin(selected, sheetIndex);
  }, [sheetIndex, middleH]); // eslint-disable-line react-hooks/exhaustive-deps

  // ?spot=<id> (from Today or a spot screen): select it and fly to it, once per id.
  const handledSpot = useRef<string | null>(null);
  useEffect(() => {
    const id = params.spot;
    if (!id || handledSpot.current === id) return;
    handledSpot.current = id;
    centered.current = true;
    // The city opening with it keeps the camera on the spot.
    keepCamera.current = true;
    if (opening.current) opening.current.camera = false;
    const known = spots.find(x => x.id === id);
    if (known) { select(known, params.source ?? 'link', true); return; }
    fetchSpot(id).then(d => select(d.spot, params.source ?? 'link', true)).catch(() => {});
  }, [params.spot, params.source, spots, select]);

  // Search, debounced.
  useEffect(() => {
    const q = query.trim();
    if (q.length < 2) { setResults(null); return; }
    const id = setTimeout(() => {
      searchSpots(q, { cityId: scope === 'city' ? cityId : null, bbox: scope === 'world' ? lastBbox.current : null })
        .then(r => setResults(r.items)).catch(() => setResults([]));
    }, 300);
    return () => clearTimeout(id);
  }, [query, cityId, scope]);

  const pickTheme = (k: DailyThemeKey | typeof SPECIAL | null) => {
    setThemeFilter(k);
    setTodayOnly(false);
    setPlansOnly(false);
    setSelected(null);
    track('map_filter_used', { theme: k ?? 'all', is_today: k !== null && k === todayTheme });
  };

  // Back to my position and my city (World scope switches to the city).
  const pickToday = () => {
    setThemeFilter(null);
    setTodayOnly(true);
    if (todayDate) frameSpots(spots.filter(s => s.lastProofDate === todayDate));
    setPlansOnly(false);
    setSelected(null);
    track('map_filter_used', { theme: 'today', is_today: true });
  };

  const pickPlans = () => {
    setThemeFilter(null);
    setTodayOnly(false);
    setPlansOnly(true);
    setSelected(null);
    track('map_filter_used', { theme: 'plans', is_today: false });
    frameSpots(cityPlans as unknown as Spot[], 72);   // room for the cards above their points
  };

  const locate = async () => {
    const res = await requestFeatureLocation('map_locate');
    if (!res.ok || !res.coords) {
      const denied = !!res.permanentlyDenied || res.reason === 'denied';
      setNotice({ text: denied ? t('map.locationDenied') : t('map.locationFailed'), settings: denied });
      // A failure (no fix) goes by itself; a refusal stays until it's acted on: it needs the Settings app.
      if (!denied) setTimeout(() => setNotice(null), 4000);
      if (scope === 'world' && city) setScope('city');
      return;
    }
    const pos: [number, number] = [res.coords.lng, res.coords.lat];
    setMe(pos);
    if (scope === 'world' && city) { scopeByLocate.current = true; setScope('city'); }
    cameraRef.current?.setCamera({ centerCoordinate: pos, zoomLevel: Math.max(CITY_ZOOM, 14), animationDuration: 600 });
    // Its spots once there; none: "Nothing here yet" with the city's other spots and Back to them.
    if (scope === 'city') { flown.current = false; settle(600); }
  };

  const onSourcePress = async (e: { features: GeoJSON.Feature[] }) => {
    const f = e.features[0];
    if (!f || f.geometry.type !== 'Point') return;
    const coords = f.geometry.coordinates as [number, number];
    if (f.properties?.cluster) {
      try {
        const zoom = await sourceRef.current?.getClusterExpansionZoom(f);
        cameraRef.current?.setCamera({ centerCoordinate: coords, zoomLevel: (zoom ?? CITY_ZOOM) + 0.5, animationDuration: 500 });
      } catch { /* ignore */ }
      return;
    }
    const s = spots.find(x => x.id === f.properties?.id);
    if (s) select(s, 'map_pin');
  };

  // Today's spots: a photo of today's challenge (the spot's latest challenge is today's).
  const isToday = (s: Spot) => !!todayDate && s.lastProofDate === todayDate;
  const shown = useMemo(
    () => (plansOnly ? [] : todayOnly ? spots.filter(s => !!todayDate && s.lastProofDate === todayDate) : spots),
    [plansOnly, todayOnly, spots, todayDate],
  );
  const showPlans = plansOnly || zoom >= PLAN_MIN_ZOOM;
  // Zoom changes by fractions: the sides follow it in steps of a quarter level.
  const zoomStep = Math.round(zoom * 4) / 4;
  // Which plans sit near the screen's left or right edge (from the visible area: lng → x across the width).
  const edgeOf = (lng: number): 'left' | 'right' | null => {
    const b = lastBbox.current;
    if (!b) return null;
    const x = ((lng - b[0]) / (b[2] - b[0])) * Dimensions.get('window').width;
    return x > Dimensions.get('window').width - 90 ? 'right' : x < 90 ? 'left' : null;
  };
  const planPins = plansOnly ? cityPlans : plans;
  const planSides = useMemo(() => new Map(planPins.slice(0, 30).map(p => [`${p.id}@${p.startsAt}`, planSide(p, shown, zoomStep, edgeOf(p.lng))])), [planPins, shown, zoomStep]); // eslint-disable-line react-hooks/exhaustive-deps
  const blockers = useMemo(() => ({
    type: 'FeatureCollection' as const,
    features: [
      ...(showPlans ? planPins.slice(0, 30).map(p => {
        const side = planSides.get(`${p.id}@${p.startsAt}`) ?? 'top';
        const anchor = side === 'top' ? 'bottom' : side === 'bottom' ? 'top' : side === 'right' ? 'left' : 'right';
        return { type: 'Feature' as const, id: `plan-${p.id}-${p.startsAt}`, geometry: { type: 'Point' as const, coordinates: [p.lng, p.lat] },
                 properties: { img: side === 'top' || side === 'bottom' ? 'blockPlan' : 'blockPlanSide', anchor } };
      }) : []),
      ...(selected ? [{ type: 'Feature' as const, id: 'selected', geometry: { type: 'Point' as const, coordinates: [selected.lng, selected.lat] },
                        properties: { img: 'blockSelected', anchor: 'bottom' } }] : []),
    ],
  }), [planPins, planSides, showPlans, selected]);
  // Each photo spot's index in the pin images (the clusters' photo).
  const photoIndex = useMemo(() => new Map(spots.filter(s => s.cover.pinUrl).map((s, i) => [s.id, i])), [spots]);
  const shape = useMemo<GeoJSON.FeatureCollection>(() => ({
    type: 'FeatureCollection',
    features: worldView ? [] : shown.filter(s => s.id !== selected?.id).map(s => ({
      type: 'Feature', id: s.id,
      // rank: lower is placed first when labels collide (most proofs, then votes).
      // pick: a Hilads pick (editorial) gets its own pin: gold with a star.
      // img: the cover's round photo, shown before the label.
      // theme: the pin's color (the filter's theme, else the spot's first); today: a photo of today's challenge.
      properties: { id: s.id, label: pinLabel(s.name, s.priceRange, i18n.language), rank: -(s.proofCount * 1000 + s.votes), pick: !!s.pick,
                    score: photoIndex.has(s.id) ? Math.min(s.proofCount * 100 + Math.min(s.votes, 99), 9999) * 10000 + photoIndex.get(s.id)! : -1,
                    img: s.cover.pinUrl ? `pin-${s.id}` : '', theme: themeFilter ?? s.themes[0] ?? 'taste', today: isToday(s) },
      geometry: { type: 'Point', coordinates: [s.lng, s.lat] },
    })),
  }), [spots, selected?.id, i18n.language, worldView, todayOnly, todayDate, themeFilter, photoIndex]); // eslint-disable-line react-hooks/exhaustive-deps

  // The pin photos (216 px WebPs, drawn at 72 pt), each also under its index for the clusters (pinx-<i>).
  const pinImages = useMemo(() => Object.fromEntries(spots.filter(s => s.cover.pinUrl).flatMap((s, i) => {
    // WebP (2026-12-19): ~6 KB a pin instead of a ~56 KB PNG, the same transparent disc.
    const img = { url: `${s.cover.pinUrl}&s=216&fmt=webp`, scale: 3 };
    return [[`pin-${s.id}`, img], [`pinx-${i}`, img]];
  })), [spots]);

  // The neighborhood areas (Today: today's photos only; none with Plans or in the World view).
  const shownAreas = useMemo(
    () => (plansOnly || worldView ? [] : todayOnly ? areas.filter(a => !!todayDate && a.lastProofDate === todayDate) : areas),
    [plansOnly, worldView, todayOnly, areas, todayDate],
  );
  const areaShape = useMemo<GeoJSON.FeatureCollection>(() => ({
    type: 'FeatureCollection',
    features: shownAreas.map(a => ({
      type: 'Feature', id: a.id, geometry: { type: 'Point', coordinates: [a.lng, a.lat] },
      properties: { id: a.id, count: a.count },
    })),
  }), [shownAreas]);
  const onAreaPress = (e: { features: GeoJSON.Feature[] }) => {
    const a = areas.find(x => x.id === e.features[0]?.properties?.id);
    if (!a || a.proofIds.length === 0) return;
    track('map_area_tapped', { count: a.count });
    fetchDailyProofsByIds(a.proofIds).then(proofs => openPhotoFeed(proofs, null, 'map_area')).catch(() => {});
  };

  if (!hasToken) {
    return <View style={[styles.container, styles.center]}><Text style={styles.muted}>{t('map.noToken')}</Text></View>;
  }

  const showEmpty = loaded && cityEmpty && scope === 'city' && !selected && spots.length === 0 && areas.length === 0 && !plansOnly;
  // The list shares the map's state: the search hits (in the theme) or the area's spots.
  const listSpots = plansOnly ? [] : results !== null ? results.filter(s => themeFilter === null || themeFilter === SPECIAL || s.themes.includes(themeFilter)) : shown;
  const bboxCentre: [number, number] | null = lastBbox.current
    ? [(lastBbox.current[0] + lastBbox.current[2]) / 2, (lastBbox.current[1] + lastBbox.current[3]) / 2] : center;
  // Zoomed into a place with no spot (the city has some): "Nothing here yet. Be the pioneer 📍".
  const emptyArea = loaded && !settling && !areaLoading && !areaError && scope === 'city' && !cityEmpty && !worldView && shown.length === 0 && shownAreas.length === 0 && results === null && !plansOnly;

  // The banner: a load the user waits for, else a failure to retry (owner, 2026-12-19).
  const sheetStatus: MapLoadStatus = pending
    ? (pending.kind === 'fly' ? { kind: 'fly', place: pending.place, count: pending.count, slow: pending.slow } : { kind: 'find', slow: pending.slow })
    : loadError ? { kind: 'error', onRetry: () => { const r = loadError.retry; setLoadError(null); track('map_load_retry'); r(); } }
    : areaError ? { kind: 'error', onRetry: () => { setAreaError(false); track('map_load_retry'); if (lastBbox.current) loadArea(lastBbox.current); } }
    : null;

  // 🎲 Surprise me: fly to a random good spot of the area (a photo and some likes first) and open its card.
  const surprise = () => {
    const pool = shown.filter(x => x.id !== selected?.id);
    const good = pool.filter(x => (x.cover.photoUrl || x.cover.thumbUrl) && x.votes > 0);
    const list = good.length ? good : pool;
    if (!list.length) return;
    const pick = list[Math.floor(Math.random() * list.length)];
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Medium).catch(() => {});
    track('map_surprise', { spot: pick.id });
    select(pick, 'surprise', true);
  };

  return (
    <View style={styles.container} onLayout={e => setMapH(e.nativeEvent.layout.height)}>
      <MapView
        ref={mapRef}
        style={StyleSheet.absoluteFill}
        styleURL={uiTheme === 'dark' ? MAP_STYLE.dark : MAP_STYLE.light}
        scaleBarEnabled={false}
        compassEnabled={false}
        logoPosition={{ bottom: 8, left: 10 }}
        attributionPosition={{ bottom: 8, left: 96 }}
        onMapIdle={onIdle}
        onCameraChanged={onCamera}
        onPress={() => { Keyboard.dismiss(); setSelected(null); }}
      >
        <Camera ref={cameraRef} minZoomLevel={scope === 'world' ? WORLD_MIN_ZOOM : MIN_ZOOM} defaultSettings={center && scope === 'city' ? { centerCoordinate: center, zoomLevel: CITY_ZOOM } : { centerCoordinate: [me?.[0] ?? 0, 20], zoomLevel: WORLD_ZOOM }} />
        {/* Me: my avatar with a soft pulse (V6), instead of the blue dot. */}
        {me && (
          <MarkerView coordinate={me} anchor={{ x: 0.5, y: 0.5 }} allowOverlap>
            <MeMarker photo={account?.thumbAvatarUrl ?? account?.profile_photo_url ?? null} name={account?.display_name ?? ''} pulse={!reduceMotion} />
          </MarkerView>
        )}
        {/* The Hilads palette over the standard style: warm land, soft water and parks. */}
        {DEFAULT_STYLE && <BackgroundLayer id="land" existing style={{ backgroundColor: PALETTE[uiTheme === 'dark' ? 'dark' : 'light'].land }} />}
        {DEFAULT_STYLE && <FillLayer id="water" existing style={{ fillColor: PALETTE[uiTheme === 'dark' ? 'dark' : 'light'].water }} />}
        {DEFAULT_STYLE && <FillLayer id="landuse" existing style={{ fillColor: PALETTE[uiTheme === 'dark' ? 'dark' : 'light'].park, fillOpacity: 0.9 }} />}

        {/* Neighborhood photos (the player chose "around here"): a soft, feathered circle the size of their
            ~400 m area, never smaller than its label, with a camera and the count in the middle. No photo on
            the map: a round photo would read as an exact spot. A tap opens the photos. Under the spots. */}
        <ShapeSource id="areas" shape={areaShape} hitbox={{ width: 44, height: 44 }} onPress={onAreaPress}>
          <CircleLayer id="area-fill" style={{
            circleRadius: ['interpolate', ['exponential', 2], ['zoom'], 10, 20, 13, 26, 15, 48, 18, 384] as never,
            circleColor: colors.primary, circleOpacity: 0.14, circleBlur: 0.25,
            circleStrokeColor: colors.primary, circleStrokeOpacity: 0.35, circleStrokeWidth: 1,
          }} />
          <SymbolLayer id="area-count" minZoomLevel={11} style={{
            iconImage: 'areaCamera', iconColor: colors.primaryText, iconSize: 1.25,
            iconAnchor: ['case', ['>', ['get', 'count'], 1], 'right', 'center'] as never, iconOffset: [-1, 0],
            textField: ['case', ['>', ['get', 'count'], 1], ['to-string', ['get', 'count']], ''] as never,
            textAnchor: 'left', textOffset: [0.15, 0], textSize: 14, textFont: BUBBLE_FONT, textColor: colors.primaryText,
            iconAllowOverlap: true, iconIgnorePlacement: true, textAllowOverlap: true, textIgnorePlacement: true,
          }} />
        </ShapeSource>
        <ShapeSource id="spots" ref={sourceRef} shape={shape} cluster clusterRadius={44} clusterMaxZoomLevel={15} hitbox={PIN_HITBOX} onPress={onSourcePress}
                     clusterProperties={CLUSTER_PROPS}>
          {/* Clusters look like a little stack: a second disc peeking out behind. */}
          <CircleLayer id="spot-clusters-back" filter={['has', 'point_count']} style={{
            circleColor: CLUSTER_COLOR as never, circleOpacity: 0.45, circleRadius: grown ? 20 : 0, circleTranslate: [6, -6],
            circleRadiusTransition: { duration: 350, delay: 0 }, circleStrokeColor: '#FFFFFF', circleStrokeWidth: 2,
          }} />
          <CircleLayer id="spot-clusters" filter={['has', 'point_count']} style={{
            circleColor: CLUSTER_COLOR as never, circleRadius: grown ? 20 : 0, circleRadiusTransition: { duration: 350, delay: 0 },
            circleStrokeColor: '#FFFFFF', circleStrokeWidth: 2.5,
          }} />
          {/* Today's photos: a soft halo that breathes under the pin. */}
          <TodayHalo color={pinColor(todayTheme ?? 'taste')} grown={grown} run={!reduceMotion} />
          {/* A cluster with photos shows its best one on the front disc (inside the theme ring), its count as a
              badge on the corner; without any photo, the count stays in the middle. */}
          <SymbolLayer id="spot-cluster-photo" filter={['all', ['has', 'point_count'], ['>=', ['get', 'best'], 0]]} style={{
            iconImage: CLUSTER_PHOTO, iconSize: grown ? PHOTO_ICON_SIZE * 1.12 : 0.01, iconAllowOverlap: true, iconIgnorePlacement: true,
          }} />
          <CircleLayer id="spot-cluster-badge" filter={['all', ['has', 'point_count'], ['>=', ['get', 'best'], 0]]} style={{
            circleColor: colors.text, circleRadius: grown ? 11 : 0, circleTranslate: [15, -15], circleStrokeColor: '#FFFFFF', circleStrokeWidth: 2,
          }} />
          <SymbolLayer id="spot-cluster-count" filter={['all', ['has', 'point_count'], ['<', ['get', 'best'], 0]]} style={{
            textField: ['get', 'point_count_abbreviated'], textColor: '#FFFFFF', textSize: 15, textAllowOverlap: true, textIgnorePlacement: true,
          }} />
          <SymbolLayer id="spot-cluster-badge-count" filter={['all', ['has', 'point_count'], ['>=', ['get', 'best'], 0]]} style={{
            textField: ['get', 'point_count_abbreviated'], textColor: colors.bg2, textSize: 12, textTranslate: [15, -15],
            textAllowOverlap: true, textIgnorePlacement: true,
          }} />
          <CircleLayer id="spot-pins" filter={['!', ['has', 'point_count']]} style={{
            // A pin wears its theme's color; a Hilads pick stays gold with its star.
            circleColor: ['case', ['get', 'pick'], colors.gold, ['match', ['get', 'theme'],
              ...PLACE_THEMES.flatMap(k => [k, pinColor(k)]), SPECIAL, PUMPKIN, colors.primary]] as never,
            // A spot with a photo: a bigger ring in its theme's color around the round photo (mini polaroid).
            circleRadius: grown ? ['case', ['!=', ['get', 'img'], ''], PHOTO_RING, PIN_RADIUS] as never : 0,
            circleRadiusTransition: { duration: 350, delay: 0 },
            circleStrokeColor: ['case', ['==', ['get', 'theme'], SPECIAL], '#4A1F5E', '#FFFFFF'] as never, circleStrokeWidth: 2.5,
          }} />
          {/* The round photo inside its ring, at every zoom. */}
          <SymbolLayer id="spot-photos" filter={['all', ['!', ['has', 'point_count']], ['!=', ['get', 'img'], '']]} style={{
            iconImage: ['get', 'img'], iconSize: grown ? PHOTO_ICON_SIZE : 0.01, iconAllowOverlap: true, iconIgnorePlacement: true,
          }} />
          {/* A Hilads pick: a little ⭐ (on the photo's corner when it has one). */}
          <SymbolLayer id="spot-pick-stars" filter={['all', ['!', ['has', 'point_count']], ['get', 'pick']]} style={{
            iconImage: 'pickStar', iconColor: ['case', ['!=', ['get', 'img'], ''], colors.gold, '#FFFFFF'] as never, iconSize: 0.8,
            iconOffset: ['case', ['!=', ['get', 'img'], ''], ['literal', [17, -17]], ['literal', [0, 0]]] as never,
            iconAllowOverlap: true, iconIgnorePlacement: true,
          }} />
          {/* A spot with a photo: its label on the ring's right. */}
          <SymbolLayer id="spot-labels-photo" filter={['all', ['!', ['has', 'point_count']], ['!=', ['get', 'img'], '']]} minZoomLevel={LABEL_MIN_ZOOM} style={{
            textField: ['get', 'label'], textSize: 12, textColor: colors.text, textHaloColor: colors.bg2, textHaloWidth: 1.5,
            textAnchor: 'left', textOffset: [1.9, 0], textJustify: 'left', textMaxWidth: 20,
            textAllowOverlap: false, symbolSortKey: ['get', 'rank'],
          }} />
          <SymbolLayer id="spot-labels" filter={['all', ['!', ['has', 'point_count']], ['==', ['get', 'img'], '']]} minZoomLevel={LABEL_MIN_ZOOM} style={{
            textField: ['get', 'label'], textSize: 12, textColor: colors.text, textHaloColor: colors.bg2, textHaloWidth: 1.5,
            textVariableAnchor: ['left', 'right'], textRadialOffset: 1.3, textJustify: 'auto', textMaxWidth: 20,
            textAllowOverlap: false, textIgnorePlacement: false, symbolSortKey: ['get', 'rank'],
          }} />
          {/* Above the labels, so placed first: each pin's box (always shown, invisible) keeps labels off it. */}
          <SymbolLayer id="spot-blockers" filter={['!', ['has', 'point_count']]} minZoomLevel={LABEL_MIN_ZOOM} style={{
            iconImage: ['case', ['!=', ['get', 'img'], ''], 'blockPhoto', 'blockDot'] as never, iconAllowOverlap: true, iconIgnorePlacement: false,
          }} />
        </ShapeSource>
        <Images images={{ ...pinImages, ...BLOCKERS, ...AREA_IMAGES }} />

        {/* The plan cards' and the selected spot's boxes: labels never go under them (plans and the selection win). */}
        <ShapeSource id="label-blockers" shape={blockers}>
          <SymbolLayer id="label-blockers" minZoomLevel={LABEL_MIN_ZOOM} style={{
            iconImage: ['get', 'img'], iconAnchor: ['get', 'anchor'] as never, iconAllowOverlap: true, iconIgnorePlacement: false,
          }} />
        </ShapeSource>

        {/* Plans from PLAN_MIN_ZOOM, where they no longer sit on top of clusters; each on the side that hides no pin. */}
        {showPlans && (plansOnly ? cityPlans : plans).slice(0, 30).map(p => <PlanMarker key={`${p.id}@${p.startsAt}`} plan={p} side={planSides.get(`${p.id}@${p.startsAt}`) ?? 'top'} />)}

        {/* World view: the base style's labels and borders hidden, one bubble per city. */}
        {/* (Points of interest stay hidden on the standard style: the spots are the map's places.) */}
        {WORLD_HIDDEN_LAYERS.map(id => id.includes('boundary')
          ? <LineLayer key={id} id={id} existing style={{ visibility: worldView ? 'none' : 'visible' }} />
          : <SymbolLayer key={id} id={id} existing style={{ visibility: worldView || (DEFAULT_STYLE && id === 'poi-label') ? 'none' : 'visible' }} />)}
        {worldView && (
          <>
            <Images images={bubbleImages} />
            <ShapeSource id="city-bubbles" shape={bubbleShape} hitbox={{ width: 24, height: 24 }} onPress={onBubblePress}>
              <SymbolLayer id="city-bubble-ring" style={{
                iconImage: 'bubbleRing', iconColor: colors.primary, iconTextFit: 'width', iconTextFitPadding: [0, 12, 0, 12],
                textField: BUBBLE_TEXT, textFont: BUBBLE_FONT, textSize: 14, textOpacity: 0,
                iconAllowOverlap: true, textAllowOverlap: true, iconIgnorePlacement: true, textIgnorePlacement: true, symbolSortKey: ['get', 'spots'],
              }} />
              <SymbolLayer id="city-bubble" style={{
                iconImage: 'bubbleFill', iconColor: colors.bg2, iconTextFit: 'width', iconTextFitPadding: [0, 10, 0, 10],
                textField: BUBBLE_TEXT, textFont: BUBBLE_FONT, textSize: 14, textColor: colors.text,
                iconAllowOverlap: true, textAllowOverlap: true, iconIgnorePlacement: true, textIgnorePlacement: true, symbolSortKey: ['get', 'spots'],
              }} />
            </ShapeSource>
          </>
        )}

        {/* A tapped bubble: the plane circles it until its spots are drawn. */}
        {pending?.kind === 'fly' && pending.at && (
          <MarkerView coordinate={pending.at} anchor={{ x: 0.5, y: 0.5 }} allowOverlap>
            <PlaneOrbit reduced={reduceMotion} />
          </MarkerView>
        )}

        {selected && (
          <MarkerView coordinate={[selected.lng, selected.lat]} anchor={{ x: 0.5, y: 1 }} allowOverlap>
            <View style={styles.selectedWrap} pointerEvents="none">
              <Text style={styles.selectedLabel} numberOfLines={1}>{pinLabel(selected.name, selected.priceRange, i18n.language)}</Text>
              <BouncePin key={selected.id}>
                <View style={styles.selectedPin}>
                  <ThemeIcon theme={selected.themes[0] ?? 'taste'} size={22} color="#FFFFFF" />
                </View>
              </BouncePin>
            </View>
          </MarkerView>
        )}
      </MapView>

      {/* A seasonal event's live day: the night sky (moon, bats) over the map. */}
      <SeasonalMapSky top={topH} />

      {/* Top overlay: the Map's subtitle (no title bar over the map), search + theme chips. */}
      <View style={[styles.top, { paddingTop: insets.top + 10 }]} pointerEvents="box-none"
            onLayout={e => setTopH(e.nativeEvent.layout.height)}>
        <View style={styles.searchRow}>
          <ScopeSelector style={styles.scope} onPicked={s => { if (s === 'world') track('map_world_switch', { source: 'selector', city: city?.name ?? null }); }} />
          <View style={styles.search}>
            <TextField
              variant="search"
              value={query}
              testID="map-search"
              onChangeText={setQuery}
              placeholder={t('map.search')}
              returnKeyType="search"
              accessibilityLabel={t('map.searchA11y')}
              onClear={() => setQuery('')}
              clearLabel={t('map.clearSearch')}
            />
          </View>
          {/* Unread notifications and messages, from every tab. */}
          <HeaderInbox />
        </View>
        {results !== null && (
          <View style={styles.results}>
            {results.length === 0 ? (
              <View>
                <Text style={styles.resultEmpty}>{t('map.noResultsFor', { query: query.trim() })}</Text>
                {scope === 'city' && (
                  <TouchableOpacity style={styles.result} accessibilityRole="button" onPress={() => { Keyboard.dismiss(); playToday('search_empty'); }}>
                    <Ionicons name="camera-outline" size={IconSize.md} color={colors.primaryText} />
                    <Text style={[styles.resultName, styles.resultAction]}>{t('map.searchPioneer')}</Text>
                  </TouchableOpacity>
                )}
              </View>
            ) : results.slice(0, 6).map(s => (
              <TouchableOpacity key={s.id} style={styles.result} accessibilityRole="button"
                                onPress={() => { Keyboard.dismiss(); setQuery(''); setResults(null); select(s, 'search', true); }}>
                <ThemeIcon theme={s.themes[0] ?? 'taste'} size={18} color={colors.primaryText} />
                <View style={styles.resultBody}>
                  <Text style={styles.resultName} numberOfLines={1}>{s.name}</Text>
                  {s.tags.length > 0 && <Text style={styles.resultTags} numberOfLines={1}>{s.tags.join(' · ')}</Text>}
                </View>
              </TouchableOpacity>
            ))}
          </View>
        )}
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.chips} keyboardShouldPersistTaps="handled">
          <Chip variant="filter" label={t('map.all')} selected={themeFilter === null && !todayOnly && !plansOnly} onPress={() => pickTheme(null)} />
          {scope === 'city' && (cityPlans.length > 0 || plansOnly) && (
            <Chip variant="filter" label={t('inbox.cat.plans', { ns: 'notifications' })} selected={plansOnly} onPress={pickPlans} />
          )}
          {/* Not when today's challenge is off the map (a shoe, the sky): its chip would always be empty. */}
          {!!todayDate && today.data?.challenge?.onMap !== false && <Chip variant="filter" theme={todayTheme} label={t('map.todayChip')} selected={todayOnly} onPress={pickToday} />}
          {pumpkins && <Chip variant="filter" theme="special" label={t('map.halloween')} selected={themeFilter === SPECIAL} onPress={() => pickTheme(SPECIAL)} />}
          {PLACE_THEMES.map(k => (
            <Chip key={k} variant="filter" theme={k} label={themeName(k)} selected={themeFilter === k} badge={k === todayTheme ? t('map.today') : null} onPress={() => pickTheme(k)} />
          ))}
        </ScrollView>
      </View>

      {!loaded && <View style={[styles.loading, { top: insets.top + 120 }]}><ActivityIndicator color={colors.primary} /></View>}

      {/* Above the sheet: a notice, 🎲 Surprise me and locate-me. */}
      <View style={[styles.floating, { bottom: peekH + 12 }]} pointerEvents="box-none">
        {/* Arrived on World from one of the Map's own actions: the way back, for this session. */}
        {scope === 'world' && backPill && !!city?.name && (
          <Tappable style={styles.backPill} onPress={backToCity} accessibilityRole="button" testID="map-back-to-city">
            <Ionicons name="arrow-back" size={IconSize.sm} color={colors.text} />
            <Text style={styles.backPillText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('map.sheet.backToCity', { city: shortCityName(city.name) })}</Text>
          </Tappable>
        )}
        {notice && (
          <View style={styles.noticeBox} accessibilityLiveRegion="polite">
            <Text style={styles.noticeText}>{notice.text}</Text>
            <View style={styles.noticeRow}>
              {notice.settings && (
                <Tappable style={styles.noticeAction} accessibilityRole="button" onPress={() => { setNotice(null); Linking.openSettings().catch(() => {}); }}>
                  <Text style={styles.noticeActionText}>{t('openSettings', { ns: 'common' })}</Text>
                </Tappable>
              )}
              <IconButton icon="close" label={t('close', { ns: 'common' })} onPress={() => setNotice(null)} />
            </View>
          </View>
        )}
        <View style={styles.floatRow} pointerEvents="box-none">
          {!worldView && shown.length > 0 && (
            <Tappable style={styles.surprise} onPress={surprise} accessibilityRole="button" testID="map-surprise">
              <Ionicons name="dice-outline" size={IconSize.md} color={colors.primaryText} />
              <Text style={styles.surpriseText} maxFontSizeMultiplier={1.3}>{t('map.surprise')}</Text>
            </Tappable>
          )}
          <IconButton icon="locate-outline" label={t('map.locate')} onPress={locate} style={styles.float} />
        </View>
      </View>

      {/* The sticky sheet: the visible area's spots, a selected pin's card first. */}
      <MapSheet
        ref={sheet}
        onPeek={setPeekH}
        spots={listSpots}
        me={me}
        origin={bboxCentre}
        place={scope === 'city' && city?.name ? shortCityName(city.name) : null}
        filterLabel={plansOnly ? t('inbox.cat.plans', { ns: 'notifications' }) : todayOnly ? t('map.todayChip') : themeFilter === SPECIAL ? t('map.halloween') : themeFilter ? themeName(themeFilter) : null}
        emptyArea={emptyArea}
        planCount={plansOnly ? cityPlans.length : null}
        world={worldView ? { cities: bubbles.length, noCity: !city } : null}
        areas={shownAreas.length}
        selectedName={selected?.name ?? null}
        selectedId={selected?.id ?? null}
        fullHeight={fullSheetH(mapH, topH)}
        onSnap={setSheetIndex}
        cityCount={scope === 'city' ? cityCount : 0}
        loading={!loaded || (areaLoading && shown.length === 0)}
        status={sheetStatus}
        onPick={s => select(s, 'map_list', true)}
        selectedCard={selected ? (
          <SpotSheet
            spot={selected}
            distanceM={me ? meters(me, [selected.lng, selected.lat]) : null}
            onOpen={() => { track('spot_opened', { source: 'map_sheet', spot: selected.id, view: 'screen' }); router.push(`/spot/${selected.id}` as never); }}
            onShare={() => setShare(spotShare(selected))}
            onClose={() => setSelected(null)}
          />
        ) : null}
        selectedFooter={selected ? (
          <SpotActions
            onOpen={() => { track('spot_opened', { source: 'map_sheet', spot: selected.id, view: 'screen' }); router.push(`/spot/${selected.id}` as never); }}
            onDirections={() => openDirections(selected.lat, selected.lng)}
            onPlayToday={selected.themes.includes(todayTheme as DailyThemeKey) && today.data?.challenge?.isActive && !today.data?.myProof
              ? () => { track('map_play_here', { spot: selected.id }); playToday('daily_proof'); } : undefined}
          />
        ) : null}
        mapHeight={mapH}
        onMiddle={setMiddleH}
        emptyCity={showEmpty ? { worldSpots, onWorld: () => goWorld('empty_banner') } : null}
        onMoreWorld={scope === 'city' && cityCount > 0 && cityCount <= 4 && themeFilter === null && !todayOnly && results === null && !emptyArea ? () => goWorld('few_spots_subtitle') : null}
        onSeenAll={scope === 'city' && results === null ? () => goWorld('end_of_list') : null}
        topNote={plansOnly ? <PlanList plans={cityPlans} /> : worldView && screenReader ? <WorldCityList bubbles={bubbles} onOpen={openBubble} />
          // A city with no spots (2026-12-19): the world first, then "Be the pioneer: play here today".
          : showEmpty ? (
            <View style={styles.emptyActions}>
              <Button icon="globe-outline" label={t('map.sheet.exploreWorld')} onPress={() => goWorld('empty_panel')} style={styles.exploreBtn} />
              <TouchableOpacity style={styles.pioneer} onPress={() => playToday('first_spot')} accessibilityRole="button">
                <Text style={styles.pioneerText}>{t('map.sheet.pioneer')}</Text>
              </TouchableOpacity>
            </View>
          )
          : !emptyArea && scope === 'city' && cityCount > 0 && cityCount <= 5 && themeFilter === null && !todayOnly && results === null ? (
            <TouchableOpacity style={styles.pioneer} onPress={() => playToday('few_spots')} accessibilityRole="button">
              <Text style={styles.pioneerText}>{t('map.sheet.addNext')}</Text>
            </TouchableOpacity>
          ) : emptyArea ? (
          <View style={styles.emptyActions}>
            {scope === 'city' && cityCount > 0 && (
              <Tappable style={styles.backTo} onPress={() => { sheet.current?.snapTo(0); flown.current = false; settle(fitFrame(cityFrame, center, 800)); }} accessibilityRole="button">
                <Ionicons name="arrow-undo-outline" size={IconSize.md} color={colors.onSelected} />
                <Text style={styles.backToText}>{t('map.sheet.backTo', { count: cityCount })}</Text>
              </Tappable>
            )}
            <TouchableOpacity style={styles.pioneer} onPress={() => playToday('first_spot')} accessibilityRole="button">
              <Text style={styles.pioneerText}>{t('map.sheet.pioneer')}</Text>
            </TouchableOpacity>
          </View>
        ) : null}
      />
      <ShareSheet content={share} source="spot_sheet" onClose={() => setShare(null)} />
    </View>
  );
}

/** A plan's time and attendance: "now", "in 2 hours" soon, else the day and time; "10 going". */
function planTime(plan: PlanPin, t: (k: string, o?: Record<string, unknown>) => string, lang: string) {
  const start = new Date(plan.startsAt * 1000);
  const now = Date.now();
  const ongoing = plan.startsAt * 1000 <= now && (plan.endsAt ? plan.endsAt * 1000 > now : true);
  const hours = (plan.startsAt * 1000 - now) / 3_600_000;
  // Soon: relative ("in 2 hours", localized); later: the day and time.
  // Hermes on Android has no Intl.RelativeTimeFormat (new undefined → crash): the time instead.
  const time = ongoing ? t('map.planNow')
    : hours < 6 && typeof Intl.RelativeTimeFormat === 'function' ? new Intl.RelativeTimeFormat(lang, { numeric: 'auto' }).format(Math.max(1, Math.round(hours * (hours < 1 ? 60 : 1))), hours < 1 ? 'minute' : 'hour')
    : start.toLocaleString(lang, start.toDateString() === new Date().toDateString()
        ? { hour: 'numeric', minute: '2-digit' } : { weekday: 'short', hour: 'numeric', minute: '2-digit' });
  const going = plan.participantCount > 1 ? t('map.planGoing', { count: plan.participantCount }) : null;
  return { start, ongoing, time, going };
}

/** The Plans filter's list in the sheet: each plan with its time and who's going; a tap opens it. */
function PlanList({ plans }: { plans: PlanPin[] }) {
  const { i18n, t } = useTranslation('daily');
  const router = useRouter();
  return (
    <RowGroup>
      {plans.slice(0, 30).map((p, i) => {
        const { time, going } = planTime(p, t, i18n.language);
        return (
          <ListRow key={`${p.id}@${p.startsAt}`} divider={i > 0} icon="calendar-outline" title={p.title}
                   value={[time, going].filter(Boolean).join(' · ')}
                   onPress={() => { track('plan_opened', { source: 'map_plans' }); router.push(`/event/${p.id}` as never); }} />
        );
      })}
    </RowGroup>
  );
}

/** A Hi plan as a dated pin: "Birdy, now · 10 going", "Birdy, in 2 hours". Caramel; opens the plan. */
function PlanMarker({ plan, side }: { plan: PlanPin; side: PlanSide }) {
  const styles = useThemedStyles(makeStyles);
  const { i18n, t } = useTranslation('daily');
  const router = useRouter();
  const { start, ongoing, time, going } = planTime(plan, t, i18n.language);
  const day = start.toLocaleDateString(i18n.language, { day: 'numeric', month: 'short' });
  return (
    // A little calendar page on a stem: the day on top, then the title, the time and who's going.
    // Its stem points at the plan's place from the side that hides no pin (planSide).
    <MarkerView coordinate={[plan.lng, plan.lat]} anchor={PLAN_ANCHOR[side]}>
      <TouchableOpacity style={[styles.planWrap, PLAN_LAYOUT[side]]} onPress={() => router.push(`/event/${plan.id}` as never)} accessibilityRole="button"
                        accessibilityLabel={[t('map.planA11y', { title: plan.title, time }), going].filter(Boolean).join(', ')}>
        <View style={[styles.plan, ongoing && styles.planNow]}>
          <View style={[styles.planTop, ongoing && styles.planTopNow]}>
            <Ionicons name={ongoing ? 'radio-button-on' : 'calendar'} size={11} color="#FFFFFF" />
            <Text style={styles.planDay} numberOfLines={1}>{ongoing ? time : day}</Text>
          </View>
          <Text style={styles.planText} numberOfLines={1}>{plan.title}</Text>
          <Text style={styles.planMeta} numberOfLines={1}>{[ongoing ? null : time, going].filter(Boolean).join(' · ')}</Text>
        </View>
        <View style={[styles.planStem, (side === 'left' || side === 'right') && styles.planStemSide, ongoing && styles.planStemNow]} />
      </TouchableOpacity>
    </MarkerView>
  );
}

const PLAN_ANCHOR: Record<PlanSide, { x: number; y: number }> = { top: { x: 0.5, y: 1 }, bottom: { x: 0.5, y: 0 }, right: { x: 0, y: 0.5 }, left: { x: 1, y: 0.5 } };
// The card, then its stem towards the point: column above, reversed below, row-reversed on the right, row on the left.
const PLAN_LAYOUT: Record<PlanSide, object> = {
  top: { flexDirection: 'column' }, bottom: { flexDirection: 'column-reverse' },
  right: { flexDirection: 'row-reverse', alignItems: 'center' }, left: { flexDirection: 'row', alignItems: 'center' },
};

/** True while VoiceOver / TalkBack is on. */
function useScreenReader(): boolean {
  const [on, setOn] = useState(false);
  useEffect(() => {
    let alive = true;
    AccessibilityInfo.isScreenReaderEnabled().then(v => { if (alive) setOn(v); }).catch(() => {});
    const sub = AccessibilityInfo.addEventListener('screenReaderChanged', setOn);
    return () => { alive = false; sub.remove(); };
  }, []);
  return on;
}

/**
 * The World view's cities as a list of buttons (screen readers: the bubbles are map layers,
 * which can't be focused): flag, name and spot count, most spots first; one opens its city.
 */
function WorldCityList({ bubbles, onOpen }: { bubbles: MapCity[]; onOpen: (b: MapCity) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('daily');
  return (
    <View style={styles.worldList}>
      {bubbles.map(b => {
        const name = shortCityName(b.city.name);
        return (
          <TouchableOpacity key={b.city.id} style={styles.worldRow} onPress={() => onOpen(b)} accessibilityRole="button"
                            accessibilityLabel={t('map.cityBubbleA11y', { city: name, count: b.spots })}>
            <CityFlag country={b.city.country} size={20} />
            <Text style={styles.worldName} numberOfLines={1}>{name}</Text>
            <Text style={styles.worldCount}>{b.spots}</Text>
          </TouchableOpacity>
        );
      })}
    </View>
  );
}

/**
 * Today's photos: a soft halo that breathes under the pin (V6). Its own little component, so
 * the breathing (a state flip every PULSE_MS, the map eases the radius and opacity) re-renders
 * this one layer, not the whole map screen; it only runs while the Map tab is shown. Inside the
 * ShapeSource, which hands it its sourceID.
 */
function TodayHalo({ color, grown, run: canRun, sourceID }: { color: string; grown: boolean; run: boolean; sourceID?: string }) {
  // Asked here, not in the map screen: a focus change re-renders this layer only.
  const run = useIsFocused() && canRun;
  const [pulse, setPulse] = useState(false);
  useEffect(() => {
    if (!run) { setPulse(false); return; }
    const id = setInterval(() => setPulse(p => !p), PULSE_MS);
    return () => clearInterval(id);
  }, [run]);
  return (
    <CircleLayer id="spot-today-halo" sourceID={sourceID} filter={['all', ['!', ['has', 'point_count']], ['get', 'today']]} style={{
      circleColor: color, circleRadius: grown ? (pulse ? 30 : 20) : 0,
      circleOpacity: pulse ? 0 : 0.4,
      circleRadiusTransition: { duration: PULSE_MS, delay: 0 }, circleOpacityTransition: { duration: PULSE_MS, delay: 0 },
    }} />
  );
}

/** Me on the map: my avatar, a soft ring breathing around it. */
function MeMarker({ photo, name, pulse: canPulse }: { photo: string | null; name: string; pulse: boolean }) {
  const styles = useThemedStyles(makeStyles);
  // Only while the Map tab is shown (asked here so a focus change re-renders this marker only).
  const pulse = useIsFocused() && canPulse;
  const ring = useSharedValue(0);
  useEffect(() => {
    if (!pulse) { cancelAnimation(ring); ring.value = 0; return; }
    ring.value = withRepeat(withTiming(1, { duration: 1600 }), -1, false);
    return () => cancelAnimation(ring);
  }, [pulse]); // eslint-disable-line react-hooks/exhaustive-deps
  const st = useAnimatedStyle(() => ({ opacity: 0.5 * (1 - ring.value), transform: [{ scale: 1 + ring.value * 0.9 }] }));
  return (
    <View style={styles.me} pointerEvents="none">
      <Animated.View style={[styles.meRing, st]} />
      <View style={styles.meAvatar}><Avatar uri={photo} name={name || '🙂'} size={30} /></View>
    </View>
  );
}

/** The selected pin bounces in when a list row or 🎲 picks it. */
function BouncePin({ children }: { children: React.ReactNode }) {
  const y = useSharedValue(-18);
  useEffect(() => { y.value = withSequence(withSpring(0, { damping: 6, stiffness: 220 })); }, []); // eslint-disable-line react-hooks/exhaustive-deps
  const st = useAnimatedStyle(() => ({ transform: [{ translateY: y.value }] }));
  return <Animated.View style={st}>{children}</Animated.View>;
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container:     { flex: 1, backgroundColor: c.bg },
  center:        { alignItems: 'center', justifyContent: 'center', padding: Spacing.lg },
  muted:         { fontSize: FontSizes.md, color: c.muted, textAlign: 'center' },
  top:           { position: 'absolute', left: 0, right: 0, top: 0, paddingHorizontal: Gutter, gap: Space.md, paddingBottom: Space.md,
                   backgroundColor: c.bg + 'E6', borderBottomLeftRadius: Radius.hero, borderBottomRightRadius: Radius.hero },
  results:       { backgroundColor: c.bg2, borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, paddingVertical: Space.xs, ...Elevation(c, 'float') },
  result:        { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 48, paddingHorizontal: Space.lg },
  resultBody:    { flex: 1 },
  resultName:    { ...Type.body, fontWeight: '700', color: c.text },
  resultTags:    { ...Type.caption, fontWeight: '500', color: c.muted },
  resultEmpty:   { ...Type.body, color: c.muted, paddingHorizontal: Space.lg, paddingTop: Space.md, paddingBottom: Space.xs },
  resultAction:  { flex: 1, color: c.primaryText },
  chips:         { gap: Space.sm, paddingRight: Gutter },
  searchRow:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  scope:         { flex: 0, maxWidth: 150, height: 48 },
  search:        { flex: 1 },
  loading:       { position: 'absolute', alignSelf: 'center' },
  floating:      { position: 'absolute', left: Gutter, right: Gutter, gap: Space.md },
  floatRow:      { flexDirection: 'row', alignItems: 'center', justifyContent: 'flex-end', gap: Space.md },
  // The floating buttons over the map (design pass): the surface, a hairline and the floating elevation,
  // the same in both themes (no more ink pill turning light in dark mode).
  float:         { ...Elevation(c, 'float') },
  surprise:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 44, paddingHorizontal: Space.lg, borderRadius: Radius.control,
                   backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line, ...Elevation(c, 'float') },
  surpriseText:  { ...Type.body, fontWeight: '800', color: c.text },
  worldList:     { paddingHorizontal: Spacing.md, paddingBottom: Space.sm },
  worldRow:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 48, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: c.line },
  worldName:     { flex: 1, fontSize: FontSizes.body, fontWeight: '700', color: c.text },
  worldCount:    { fontSize: FontSizes.body, fontWeight: '800', color: c.muted },
  emptyActions:  { gap: Space.sm, paddingVertical: Space.sm },
  exploreBtn:    { marginHorizontal: Spacing.md },
  backPill:      { flexDirection: 'row', alignItems: 'center', alignSelf: 'flex-start', gap: Space.xs, minHeight: 40, maxWidth: '80%', paddingHorizontal: Space.md,
                   borderRadius: Radius.full, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line, ...Elevation(c, 'float') },
  backPillText:  { ...Type.label, fontWeight: '800', color: c.text, flexShrink: 1 },
  backTo:        { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.sm, minHeight: 48, marginHorizontal: Spacing.md,
                   paddingHorizontal: Space.lg, borderRadius: Radius.control, backgroundColor: c.selected },
  backToText:    { ...Type.body, fontWeight: '800', color: c.onSelected },
  pioneer:       { marginHorizontal: Spacing.md, padding: 14, borderRadius: Radius.card, backgroundColor: c.primaryTint },
  pioneerText:   { fontSize: FontSizes.sm, fontWeight: '800', color: c.primaryOnTint, textAlign: 'center' },
  me:            { width: 56, height: 56, alignItems: 'center', justifyContent: 'center' },
  meRing:        { position: 'absolute', width: 40, height: 40, borderRadius: 20, backgroundColor: c.primary },
  meAvatar:      { borderRadius: 19, borderWidth: 3, borderColor: '#FFFFFF', backgroundColor: c.bg2 },
  noticeBox:     { gap: Space.sm, padding: Space.md, paddingLeft: Space.lg, borderRadius: Radius.card, backgroundColor: c.bg2,
                   borderWidth: 1, borderColor: c.line, ...Elevation(c, 'float') },
  noticeText:    { ...Type.body, color: c.text },
  noticeRow:     { flexDirection: 'row', alignItems: 'center', justifyContent: 'flex-end', gap: Space.sm },
  noticeAction:  { minHeight: 44, paddingHorizontal: Space.lg, borderRadius: Radius.control, backgroundColor: c.selected,
                   alignItems: 'center', justifyContent: 'center' },
  noticeActionText: { ...Type.body, fontWeight: '800', color: c.onSelected },
  selectedWrap:  { alignItems: 'center', gap: Space.sm },
  selectedLabel: { maxWidth: 220, ...Type.caption, fontWeight: '700', color: c.text, backgroundColor: c.bg2, borderRadius: Radius.control,
                   borderWidth: 1, borderColor: c.line, paddingHorizontal: Space.md, paddingVertical: Space.sm, overflow: 'hidden' },
  selectedPin:   { width: 50, height: 50, borderRadius: Radius.full, backgroundColor: c.primary, borderWidth: 4, borderColor: c.primaryTint,
                   alignItems: 'center', justifyContent: 'center' },
  planWrap:      { alignItems: 'center' },
  plan:          { minWidth: 96, maxWidth: 170, borderRadius: 12, borderWidth: 2, borderColor: '#FFFFFF', backgroundColor: c.bg2, overflow: 'hidden' },
  planNow:       { borderColor: c.primary },
  planTop:       { flexDirection: 'row', alignItems: 'center', gap: Space.xs, paddingHorizontal: Space.sm, paddingVertical: Space.xxs, backgroundColor: c.caramel },
  planTopNow:    { backgroundColor: c.primary },
  planDay:       { fontSize: FontSizes.xs, fontWeight: '800', color: '#FFFFFF' },
  planText:      { fontSize: FontSizes.xs, fontWeight: '800', color: c.text, paddingHorizontal: Space.sm, paddingTop: Space.xs },
  planMeta:      { fontSize: FontSizes.xs, fontWeight: '700', color: c.muted, paddingHorizontal: Space.sm, paddingBottom: Space.xs },
  planStem:      { width: 2, height: 8, backgroundColor: c.caramel },
  planStemSide:  { width: 8, height: 2 },
  planStemNow:   { backgroundColor: c.primary },
});
