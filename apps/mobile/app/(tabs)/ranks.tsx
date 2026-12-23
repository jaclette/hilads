import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { LikeCount } from '@/features/daily/LikeCount';
import { ActivityIndicator, FlatList, Pressable, RefreshControl, ScrollView, Text, View, StyleSheet, useWindowDimensions, type StyleProp, type ViewStyle } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useFocusEffect, useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import * as Haptics from 'expo-haptics';
import { Space, Radius, Type, Gutter, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { AppHeader } from '@/features/shell/AppHeader';
import { SeasonalScope } from '@/features/event/SeasonalArt';
import { Ionicons } from '@expo/vector-icons';
import { Avatar, Button, Segmented, Tappable, ThemeIcon, PhotoTime } from '@/ui';
import { Photo } from '@/ui/Photo';
import { RankMedal } from '@/features/daily/RankMedal';
import { ScopeToggle } from '@/ui/ScopeToggle';
import { useDailyToday } from '@/hooks/useDaily';
import { ShareSheet } from '@/features/share/ShareSheet';
import { proofShare, todayShare, type ShareContent } from '@/features/share/content';
import { Confetti, FlagSticker, themeColor, tint } from '@/ui/joy';
import { shortCityName } from '@/i18n/cityName';
import { handOffList } from '@/lib/prefetch';
import { canAccessProfile } from '@/lib/profileAccess';
import { track } from '@/services/analytics';
import { onFresh } from '@/lib/freshness';
import {
  fetchRanks, type CitiesRanks, type PhotosRanks, type PlayersRanks, type RanksPeriod, type RanksScope, type RanksTab,
} from '@/api/ranks';
import type { DailyProof } from '@/types';
import { medalColor, Movement, Podium, RaceBar, RankRow, YouBar, YOU_BAR_CLEARANCE, type PodiumGhost, type PodiumItem } from '@/features/ranks/parts';
import { IndexCarousel } from '@/features/index/IndexCarousel';
import { RivalsBlock } from '@/features/ranks/RivalsBlock';
import { NoFriendCard } from '@/features/friends/TodayFriends';
import { useFriendsToday } from '@/features/friends/today';
import { seasonEnd, seasonStart } from '@/features/scoring/points';
import i18n from '@/i18n';
import { ordinal } from '@/lib/ordinal';

const nameOf = (u: { displayName: string | null; username: string | null }) => (u.username ? `@${u.username}` : u.displayName ?? '');

// The ranking's scope for this app session (World at launch).
let sessionScope: RanksScope = 'world';
// The last answer of each view (segment, period, scope, city), in memory.
const ranksCache = new Map<string, PlayersRanks | CitiesRanks | PhotosRanks>();

const PERIODS: Record<RanksTab, RanksPeriod[]> = {
  photos:  ['today', 'yesterday', 'week', 'alltime'],
  // Scoring v2: this season (the default, the ranking starts over every month) and all time (the glory).
  players: ['season', 'alltime'],
  cities:  ['today', 'week', 'alltime'],
};

/**
 * RANKS (V6), the game hub: 📸 Photos, 🙋 Players, 🌍 Cities, for today, this
 * week or all time (photos: also yesterday's results), in my city or the World.
 * A podium for the top 3, then a list with movement since yesterday, and a
 * sticky "You" bar. Deep links: /ranks?tab=&period=&scope=.
 * Filters (V6.4): the periods as equal chips across the width (no scrolling),
 * then the info line (time left to vote) with the scope toggle on its right
 * ("🇻🇳 Saigon | 🌍 World", the header's city; none on Cities). A podium short
 * of 3 shows the missing places as dashed ghosts that lead to the camera or Today.
 */
export default function RanksScreen() {
  return <SeasonalScope><RanksContent /></SeasonalScope>;
}

function RanksContent() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const router = useRouter();
  const { city, account } = useApp();
  const params = useLocalSearchParams<{ tab?: string; period?: string; scope?: string; cityId?: string; focus?: string }>();
  // ?focus=me (the results card): the photos ranking opens on my photo, with a little confetti.
  const [focusMe, setFocusMe] = useState(false);
  useEffect(() => { if (params.focus === 'me') setFocusMe(true); }, [params.focus]);
  const [tab, setTab] = useState<RanksTab>('photos');
  const [period, setPeriod] = useState<RanksPeriod>('today');
  // The ranking's own scope (World / my city), on this screen: World at every launch, the last choice kept for the
  // session; the header's city pill only names the toggle's second option. A link's scope (a push, Passport) sets it.
  const [scope, setScopeState] = useState<RanksScope>(sessionScope);
  const setScope = useCallback((v: RanksScope) => { sessionScope = v; setScopeState(v); }, []);
  // Each response is kept with what it was asked for: a view only ever gets its own shape (switching
  // tabs, or a slow answer for the previous tab, used to hand Cities rows to the Players view).
  const [resp, setResp] = useState<{ key: string; data: PlayersRanks | CitiesRanks | PhotosRanks } | null>(null);
  const [failed, setFailed] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const list = useRef<FlatList<unknown>>(null);
  // A rank-up notification names its city (cityId); else my city.
  const myCityId = city?.channelId ? Number(String(city.channelId).replace('city_', '')) || null : null;
  const cityId = Number(params.cityId) || myCityId;
  // Cities rank the cities of the world: no city scope there.
  // Friends (2026-12-23): signed in, Photos and Players; the city needs a city.
  const scopeNow: RanksScope = tab === 'cities' ? 'world' : scope === 'friends' ? (account ? 'friends' : 'world') : cityId ? scope : 'world';
  const key = `${tab}|${period}|${scopeNow}|${cityId}`;
  // A view seen before shows its last answer at once (stale-while-revalidate), refreshed below.
  const data = resp?.key === key ? resp.data : ranksCache.get(key) ?? null;

  // A deep link (push, Passport, a notification) picks the segment, period and scope.
  useEffect(() => {
    const tb = (['photos', 'players', 'cities'] as RanksTab[]).find(x => x === params.tab);
    if (tb) setTab(tb);
    const pd = (['today', 'yesterday', 'week', 'season', 'alltime'] as RanksPeriod[]).find(x => x === params.period);
    if (pd) setPeriod(pd);
    if (params.scope === 'city' || params.scope === 'world' || params.scope === 'friends') setScope(params.scope);
  }, [params.tab, params.period, params.scope, setScope]);
  // A period the segment doesn't have (Players: today / week from an old link) → the segment's first.
  useEffect(() => { if (!PERIODS[tab].includes(period)) setPeriod(PERIODS[tab][0]); }, [tab, period]);

  const loadedAt = useRef(0);
  const load = useCallback(async (fresh = false) => {
    setFailed(false);
    const asked = key;
    try {
      const o = { period, scope: scopeNow, cityId, fresh };
      const next = tab === 'players' ? await fetchRanks('players', o) : tab === 'cities' ? await fetchRanks('cities', o) : await fetchRanks('photos', o);
      ranksCache.set(asked, next);
      loadedAt.current = Date.now();
      setResp({ key: asked, data: next });
    } catch {
      setFailed(true);
    }
  }, [tab, period, scopeNow, cityId, key]);
  useEffect(() => { load(); track('ranks_viewed', { tab, period, scope: scopeNow }); }, [load]); // eslint-disable-line react-hooks/exhaustive-deps
  // The friends ranking opened (once per answer): how many friends it has.
  const friendsSeen = useRef<string | null>(null);
  useEffect(() => {
    if (scopeNow !== 'friends' || !data || friendsSeen.current === key) return;
    friendsSeen.current = key;
    track('friends_ranking_opened', { friends: data.friends ?? 0, tab, period });
  }, [scopeNow, data, key, tab, period]);
  // No friend yet: the Today suggestions (the same store).
  const friendsToday = useFriendsToday(scopeNow === 'friends').data;
  // The tab kept on screen (frozen while away): back on it after 10 s, back in the foreground, or a
  // push about new content: fetch again, the ranking stays shown meanwhile (stale-while-revalidate).
  const loadRef = useRef(load);
  loadRef.current = load;
  useFocusEffect(useCallback(() => { if (loadedAt.current && Date.now() - loadedAt.current > 10_000) loadRef.current(); }, []));
  useEffect(() => onFresh(() => { loadRef.current(); }), []);

  // Pull to refresh: always the latest (the server skips its cache).
  const onRefresh = async () => { setRefreshing(true); await load(true); setRefreshing(false); };
  const pick = <T,>(set: (v: T) => void, v: T) => { Haptics.selectionAsync().catch(() => {}); set(v); };

  // The info line (today's photos: the time left to vote), on the left of the scope toggle.
  const endsAt = tab === 'photos' && period === 'today' ? (data as PhotosRanks | null)?.endsAt ?? null : null;
  const hours = endsAt ? Math.max(0, Math.floor((endsAt * 1000 - Date.now()) / 3_600_000)) : null;
  // This season's players: the days left (its end in the user's own time on the last day), or the pre-season.
  const season = tab === 'players' && period === 'season' ? (data as PlayersRanks | null)?.season ?? null : null;
  const info = season
    ? season.pre ? t('ranks.preSeason', { date: seasonStart(season, i18n.language) })
      : season.daysLeft > 1 ? t('ranks.seasonEnds', { count: season.daysLeft }) : t('ranks.seasonEndsAt', { date: seasonEnd(season, i18n.language) })
    : hours === null ? '' : hours > 0 ? t('ranks.timeLeft', { count: hours }) : t('ranks.timeLeftMin');
  // An empty podium place sends to the camera (today's photos) or to Today.
  // An empty podium place depends on where I stand: a past period has nobody to call ("Nobody
  // took this spot"); today, before I've played: play (the camera, never the edit of a photo I
  // posted); once I've played: invite a friend (today's share card, "Your turn", and its link).
  const today = useDailyToday(city?.channelId);
  const [share, setShare] = useState<ShareContent | null>(null);
  const played = !!(data as { played?: boolean } | null)?.played;
  const tap = (action: string, go: () => void) => () => {
    Haptics.selectionAsync().catch(() => {});
    track('ranks_ghost_tapped', { tab, period, action });
    go();
  };
  const invite = () => {
    const d = today.data;
    if (d?.challenge && d.myProof) setShare(proofShare(d.myProof, d.challenge));
    else if (d?.challenge && city) setShare(todayShare(d.challenge, city));
    else router.navigate('/(tabs)/today' as never);
  };
  const ghost: PodiumGhost = (rank) => {
    // A past period has nobody to call; this season's players is still open: play.
    if (period !== 'today' && !(tab === 'players' && period === 'season')) return { label: t('ranks.ghost.empty'), icon: 'close-outline' };
    if (tab === 'cities') return { label: t('ranks.ghost.city'), icon: 'flag-outline', onPress: tap('today', () => router.navigate('/(tabs)/today' as never)) };
    if (played) return { label: t('ranks.ghost.invite', { rank }), icon: 'person-add-outline', onPress: tap('invite', invite) };
    if (tab === 'photos') {
      return { label: t('ranks.ghost.photo'), icon: 'camera-outline',
               onPress: tap('play', () => router.push((account ? '/daily/proof' : '/auth-gate?reason=daily_proof&returnTo=%2Fdaily%2Fproof') as never)) };
    }
    return { label: t('ranks.ghost.player'), icon: 'camera-outline', onPress: tap('play', () => router.navigate('/(tabs)/today' as never)) };
  };
  // The city race's bars: today's theme color for today's race, a neutral one for the week or all time
  // (many themes); my city's stays tangerine (critique 2026-11-29: was always the Drinks yellow, read as gold).
  const dayChallenge = today.data?.challenge ?? null;
  const barColor = period === 'today' && dayChallenge ? themeColor(dayChallenge.special ? 'special' : dayChallenge.theme?.key).fill : colors.muted;
  const loadMorePhotos = useCallback((offset: number) => fetchRanks('photos', { period, scope: scopeNow, cityId, offset }), [period, scopeNow, cityId]);

  const scopeOptions = [{ key: 'world', label: t('ranks.scope.world'), icon: 'globe-outline' },
                        ...(city && myCityId ? [{ key: 'city' as const, label: shortCityName(city.name), flag: city.country }] : []),
                        ...(account ? [{ key: 'friends' as const, label: t('ranks.scope.friends'), icon: 'people-outline' as const }] : [])];
  const scopeToggle = tab !== 'cities' && scopeOptions.length > 1
    ? <ScopeToggle<RanksScope> testID="ranks-scope" value={scopeNow} onChange={v => { setScope(v); track('ranks_scope', { scope: v, tab }); }}
                               options={scopeOptions as never} />
    : null;
  const header = (
    <View style={styles.controls}>
      <Segmented<RanksTab> value={tab} onChange={v => pick(setTab, v)} options={[
        // Icons, not emoji in the labels (one icon system: UX audit visual review).
        { key: 'photos', label: t('ranks.seg.photos'), icon: 'camera-outline' }, { key: 'players', label: t('ranks.seg.players'), icon: 'person-outline' },
        { key: 'cities', label: t('ranks.seg.cities'), icon: 'flag-outline' },
      ]} />
      {/* The periods: equal chips across the width, no scrolling (nothing hidden off screen). */}
      <View style={styles.periods} accessibilityRole="tablist">
        {PERIODS[tab].map(p => (
          <Chip key={p} on={period === p} label={t(`ranks.period.${p}`)} onPress={() => pick(setPeriod, p)} />
        ))}
      </View>
      {/* One row (critique 2026-11-29: four control rows were three too many): the scope toggle
          (World | my city), the info line (time left, the season), "How it works" as a "?". */}
      {/* Three choices (World | my city | Friends, 2026-12-23) take the whole width: the toggle gets its own
          row and the time left keeps a readable line below. */}
      {scopeToggle !== null && scopeOptions.length > 2 && scopeToggle}
      <View style={styles.infoBar}>
        {scopeToggle !== null && scopeOptions.length <= 2 && scopeToggle}
        {!!info && (
          <View style={styles.infoRow}>
            <Ionicons name="hourglass-outline" size={IconSize.sm} color={colors.muted} accessibilityElementsHidden importantForAccessibility="no" />
            <Text style={styles.info}>{info}</Text>
          </View>
        )}
        <Tappable onPress={() => { track('how_it_works_opened', { tab }); router.push('/how-it-works' as never); }}
                  style={styles.howBtn} accessibilityRole="button" accessibilityLabel={t('rules.open')} testID="ranks-how-it-works">
          <Ionicons name="help-circle-outline" size={22} color={colors.primaryText} accessibilityElementsHidden importantForAccessibility="no" />
        </Tappable>
      </View>
      {/* First-timers (no points yet) on Players: what "pts" and "Pre-season" mean, in one line that opens
          How it works (critique 2026-11-29). */}
      {tab === 'players' && !!data && !(data as PlayersRanks).me && (
        <Tappable onPress={() => { track('how_it_works_opened', { tab, from: 'points_hint' }); router.push('/how-it-works' as never); }}
                  style={styles.hint} accessibilityRole="button" testID="ranks-points-hint">
          <Ionicons name="help-circle-outline" size={IconSize.sm} color={colors.primaryText} accessibilityElementsHidden importantForAccessibility="no" />
          <Text style={styles.hintText}>{season?.pre ? t('ranks.hintPreSeason') : t('ranks.hintPoints')}</Text>
          <Ionicons name="chevron-forward" size={IconSize.sm} color={colors.muted} accessibilityElementsHidden importantForAccessibility="no" />
        </Tappable>
      )}
    </View>
  );

  return (
    <SafeAreaView style={styles.container} edges={['top', 'left', 'right']}>
      <View style={styles.header} testID="ranks-screen"><AppHeader /></View>
      <View style={styles.flex}>
        {scopeNow === 'friends' && data && data.friends === 0 ? (
          <ScrollView contentContainerStyle={styles.listPad}>
            {header}
            <View style={styles.noFriends}>
              <NoFriendCard suggestions={friendsToday?.suggestions ?? []} where="ranks"
                            title={t('ranks.friends.noneTitle')} body={t('ranks.friends.noneBody')} />
            </View>
          </ScrollView>
        ) : <>
        {tab === 'photos' && <PhotosView data={data as PhotosRanks | null} header={header} failed={failed} refreshing={refreshing} onRefresh={onRefresh} period={period} ghost={scopeNow === 'friends' ? undefined : ghost} friends={scopeNow === 'friends'}
                                         loadMore={loadMorePhotos} list={list} focusMe={focusMe} onFocused={() => setFocusMe(false)} />}
        {tab === 'players' && <PlayersView data={data as PlayersRanks | null} header={header} failed={failed} refreshing={refreshing} onRefresh={onRefresh} ghost={scopeNow === 'friends' ? undefined : ghost} friends={scopeNow === 'friends'}
                                           period={period} list={list} onOpen={id => { if (canAccessProfile(account)) router.push(`/user/${id}` as never); }} />}
        {tab === 'cities' && <CitiesView data={data as CitiesRanks | null} header={header} failed={failed} refreshing={refreshing} onRefresh={onRefresh} ghost={ghost} barColor={barColor}
                                         period={period} list={list} myCityId={cityId} />}
        </>}
      </View>
      <ShareSheet content={share} source="ranks_ghost" onClose={() => setShare(null)} />
    </SafeAreaView>
  );
}

/**
 * A photo on World: the shared Photo (its thumbnail, else the resize proxy, else the full photo)
 * over its city's flag on the card surface, so a photo that never loads still says where it's from
 * and is never an empty tile (critique 2026-11-29).
 */
function RankPhoto({ proof, style, flag }: { proof: DailyProof; style: StyleProp<ViewStyle>; flag: number }) {
  const styles = useThemedStyles(makeStyles);
  return (
    <View style={[style, styles.rankPhoto]}>
      {!!proof.city && <View style={styles.rankPhotoFlag}><FlagSticker country={proof.city.country} size={flag} /></View>}
      <Photo thumb={proof.thumbUrl} full={proof.photoUrl} hash={proof.thumbHash} style={StyleSheet.absoluteFill} contentFit="cover" />
    </View>
  );
}

function Chip({ on, label, onPress }: { on: boolean; label: string; onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  return (
    <Tappable onPress={onPress} hitSlop={{ top: 4, bottom: 4 }} style={[styles.chip, on && styles.chipOn]} accessibilityRole="tab" accessibilityState={{ selected: on }} accessibilityLabel={label}>
      <Text style={[styles.chipText, on && styles.chipTextOn]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7} maxFontSizeMultiplier={1.4}>{label}</Text>
    </Tappable>
  );
}

/**
 * Today's photos ranking while nobody has a like yet, as it really is: nobody played → "No photos yet
 * today. Be the first to play 📸" with the play button and yesterday's podium under it; photos but no
 * likes → those photos, "Be the first to vote".
 */
function TodayEmpty({ data, open }: { data: PhotosRanks; open: (proofs: DailyProof[], p: DailyProof) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account } = useApp();
  const unliked = data.unliked ?? [];
  const { width } = useWindowDimensions();
  const cell = Math.floor((width - Gutter * 2 - 12) / 3);
  if (unliked.length > 0) {
    return (
      <View style={styles.firstVote}>
        <Text style={styles.sectionTitle}>{t('ranks.empty.firstVote')}</Text>
        <Text style={styles.firstVoteText}>{t('ranks.empty.firstVoteText')}</Text>
        <View style={styles.grid}>
          {unliked.map(p => (
            <Pressable key={p.id} onPress={() => open(unliked, p)} style={[styles.gridCell, { width: cell, height: Math.round(cell * 1.25) }]} accessibilityRole="button"
                       accessibilityLabel={[p.user.username ? '@' + p.user.username : p.user.displayName, p.city?.name ? shortCityName(p.city.name) : null].filter(Boolean).join(', ')}>
              <Photo thumb={p.thumbUrl} full={p.photoUrl} hash={p.thumbHash} style={StyleSheet.absoluteFill} contentFit="cover" />
              {!!p.city && <View style={styles.gridFlag}><FlagSticker country={p.city.country} size={16} /></View>}
              {/* The flag holds the bottom-left corner: the time sits bottom-right. */}
              <PhotoTime time={p.localTime} small style={styles.gridTime} />
            </Pressable>
          ))}
        </View>
      </View>
    );
  }
  const top = data.yesterdayTop ?? [];
  const play = () => router.push((account ? '/daily/proof' : '/auth-gate?reason=daily_proof&returnTo=%2Fdaily%2Fproof') as never);
  return (
    <View>
      <View style={[styles.empty, styles.emptyToday]}>
        <View style={[styles.emptyDisc, { backgroundColor: tint(colors.medalGold, 0.28) }]}>
          <Ionicons name="camera-outline" size={34} color={colors.text} />
        </View>
        <Text style={styles.emptyText}>{t('ranks.empty.todayNone')}</Text>
        {!data.played && <Button icon="camera-outline" label={t('ranks.empty.play')} onPress={play} testID="ranks-empty-play" />}
      </View>
      {top.length > 0 && (
        <View style={styles.firstVote}>
          <Text style={styles.sectionTitle}>{t('ranks.empty.yesterday')}</Text>
          <View style={styles.yRow}>
            {top.map(({ rank, proof }) => (
              <Pressable key={proof.id} style={styles.yCell} onPress={() => open(top.map(x => x.proof), proof)} accessibilityRole="button"
                         accessibilityLabel={`${rank}. ${proof.user.username ? '@' + proof.user.username : proof.user.displayName ?? ''}`}>
                <RankPhoto proof={proof} flag={28} style={[styles.yPhoto, { borderColor: medalColor(colors, rank) }]} />
                <RankMedal rank={rank} podium size={24} />
                <Text style={styles.yName} numberOfLines={1}>{proof.user.username ? '@' + proof.user.username : proof.user.displayName ?? ''}</Text>
              </Pressable>
            ))}
          </View>
        </View>
      )}
    </View>
  );
}

function Empty({ text, failed }: { text: string; failed: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  return (
    <View style={styles.empty}>
      <View style={[styles.emptyDisc, { backgroundColor: failed ? colors.bg3 : tint(colors.medalGold, 0.28) }]}>
        <Ionicons name={failed ? 'cloud-offline-outline' : 'trophy'} size={34} color={failed ? colors.muted : colors.medalGold} />
      </View>
      <Text style={styles.emptyText}>{failed ? t('loadFailed') : text}</Text>
    </View>
  );
}

/** Open the photo feed on a photo, playing the ranking in order from it. */
function useOpenPhoto() {
  const router = useRouter();
  // `comments`: open on the photo's comments (its comment count was tapped).
  return (proofs: DailyProof[], p: DailyProof, comments = false) => {
    const key = `ranks-${Date.now()}`;
    handOffList(key, proofs);
    router.push(`/daily/photos?list=${key}&proof=${p.id}&source=ranks${comments ? '&comment=0' : ''}` as never);
  };
}

// ── Photos ──────────────────────────────────────────────────────────────────

function PhotosView({ data, header, failed, refreshing, onRefresh, period, ghost, loadMore, list, focusMe = false, onFocused, friends = false }: {
  data: PhotosRanks | null; header: React.ReactNode; failed: boolean; refreshing: boolean; onRefresh: () => void; period: RanksPeriod; ghost?: PodiumGhost;
  /** The friends ranking: "You're 2nd among friends. N likes to pass [name]." */
  friends?: boolean;
  loadMore: (offset: number) => Promise<PhotosRanks>; list: React.RefObject<FlatList<unknown> | null>;
  /** Open on my photo (scrolled to its row) with a confetti burst, once the data is here. */
  focusMe?: boolean; onFocused?: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const open = useOpenPhoto();
  // Later pages, appended as the list scrolls (each photo keeps the rank the server gave it).
  const [more, setMore] = useState<{ base: PhotosRanks; items: PhotosRanks['items']; next: number | null } | null>(null);
  const [loading, setLoading] = useState(false);
  const extra = more?.base === data ? more : null;
  const items = useMemo(() => [...(data?.items ?? []), ...(extra?.items ?? [])], [data, extra]);
  const next = extra ? extra.next : data?.nextOffset ?? null;
  const proofs = useMemo(() => items.map(i => i.proof), [items]);
  const onEnd = () => {
    if (!data || next === null || loading) return;
    setLoading(true);
    loadMore(next)
      .then(p => setMore(m => ({ base: data, items: [...(m?.base === data ? m.items : []), ...p.items.filter(x => !items.some(y => y.proof.id === x.proof.id))], next: p.nextOffset ?? null })))
      .catch(() => {})
      .finally(() => setLoading(false));
  };

  const top = items.filter(i => i.rank <= 3);
  const rest = items.filter(i => i.rank > 3);
  const podium: PodiumItem[] = top.map(i => ({
    key: i.proof.id, rank: i.rank, label: i.proof.user.username ? `@${i.proof.user.username}` : i.proof.user.displayName ?? '',
    lead: <RankPhoto proof={i.proof} flag={28} style={[styles.podiumPhoto, { borderColor: medalColor(colors, i.rank) }]} />,
    value: i.proof.voteCount, format: n => String(n), heart: true, onPress: () => open(proofs, i.proof),
    likesOf: { proofId: i.proof.id, own: !!i.proof.isMine },
    spoken: [t('a11y.likes', { count: i.proof.voteCount }), i.proof.city?.name ? shortCityName(i.proof.city.name) : null].filter(Boolean).join(', '),
    comments: i.proof.commentCount ?? 0, onComments: () => open(proofs, i.proof, true),
    commentsSpoken: t('comments.count', { count: i.proof.commentCount ?? 0 }),
    // Flag and city under the name, on its own line (the name is never cut for it); a long city name ends in "…".
    sub: i.proof.city ? (
      <>
        <FlagSticker country={i.proof.city.country} size={14} />
        <Text style={styles.podiumCity} numberOfLines={1}>{shortCityName(i.proof.city.name ?? '')}</Text>
      </>
    ) : undefined,
  }));

  // The "You" bar: my best photo of the period and the likes it needs to pass the one above.
  const me = data?.me ?? null;
  // One clear line: on top, one step from the crown, or how far to the next place.
  // Without a rank: "Play today to get on the board" while I haven't played today; otherwise no bar until I have a rank.
  const youText = me && friends
    ? me.rank === 1 ? t('ranks.friends.first')
      : t('ranks.friends.photoBehind', { rank: ordinal(me.rank, i18n.language), count: me.gap ?? 1, name: me.next ? nameOf(me.next) : ordinal(me.rank - 1, i18n.language) })
    : me
    ? me.rank === 1 ? t('ranks.you.lead')
      : me.rank === 2 ? t('ranks.you.photoCrown', { count: me.gap ?? 1 })
      : t('ranks.you.photoClimb', { rank: me.rank, count: me.gap ?? 1, next: me.rank - 1 })
    : period === 'today' && !data?.played ? t('ranks.you.none') : null;
  const onYou = () => {
    if (!me) return;
    const i = rest.findIndex(x => x.proof.id === me.proofId);
    if (i >= 0) list.current?.scrollToIndex({ index: i, viewPosition: 0.5 });
    else { const p = items.find(x => x.proof.id === me.proofId); if (p) open(proofs, p.proof); }
  };

  // The results card's tap: my photo's row in view, a burst of confetti, a success buzz.
  const [burst, setBurst] = useState(false);
  useEffect(() => {
    if (!focusMe || !data) return;
    onFocused?.();
    if (!me) return;
    Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
    setBurst(true);
    const i = rest.findIndex(x => x.proof.id === me.proofId);
    const id = i >= 0 ? setTimeout(() => list.current?.scrollToIndex({ index: i, viewPosition: 0.4 }), 350) : null;
    const end = setTimeout(() => setBurst(false), 2200);
    return () => { if (id) clearTimeout(id); clearTimeout(end); };
  }, [focusMe, data]); // eslint-disable-line react-hooks/exhaustive-deps

  const headerBlock = (
    <View>
      {header}
      {items.length > 0 && <Podium items={podium} ghost={ghost} />}
      {period === 'yesterday' && !!data?.cityBest?.length && (
        <View style={styles.cityBest}>
          <Text style={styles.sectionTitle}>{t('ranks.bestPerCity')}</Text>
          <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: Space.md }}>
            {data.cityBest.map(({ proof }) => (
              <Pressable key={proof.id} onPress={() => open(data.cityBest!.map(x => x.proof), proof)} style={styles.bestCard} accessibilityRole="button"
                         accessibilityLabel={shortCityName(proof.city?.name ?? '')}>
                <RankPhoto proof={proof} flag={36} style={styles.bestPhoto} />
                <View style={styles.bestFoot}>
                  <FlagSticker country={proof.city?.country} size={18} />
                  <Text style={styles.bestCity} numberOfLines={1}>{shortCityName(proof.city?.name ?? '')}</Text>
                </View>
              </Pressable>
            ))}
          </ScrollView>
        </View>
      )}
    </View>
  );

  return (
    <>
      <FlatList
        ref={list as React.RefObject<FlatList<typeof rest[number]>>}
        data={rest}
        keyExtractor={i => i.proof.id}
        ListHeaderComponent={headerBlock}
        contentContainerStyle={[styles.listPad, { paddingBottom: YOU_BAR_CLEARANCE }]}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={colors.primary} colors={[colors.primary]} />}
        ListEmptyComponent={items.length === 0 && (data || failed)
          ? period === 'today' && data && !failed ? <TodayEmpty data={data} open={open} />
          : <Empty text={t('ranks.empty.photos')} failed={failed} /> : undefined}
        ListFooterComponent={loading ? <ActivityIndicator style={{ marginVertical: Space.lg }} color={colors.primary} /> : undefined}
        onEndReached={onEnd}
        onEndReachedThreshold={0.6}
        onScrollToIndexFailed={() => {}}
        initialNumToRender={12}
        windowSize={9}
        renderItem={({ item }) => <PhotoRankRow item={item} mine={me?.proofId === item.proof.id} week={period === 'week'}
                                                single={period === 'today' || period === 'yesterday'} onPress={() => open(proofs, item.proof)}
                                                onComments={() => open(proofs, item.proof, true)} />}
      />
      {data && youText && <YouBar text={youText} onPress={me ? onYou : undefined} />}
      <View pointerEvents="none" style={StyleSheet.absoluteFill}><Confetti run={burst} count={36} /></View>
    </>
  );
}

/**
 * A photo from #4: the big rank, the thumbnail, the author (avatar, @handle, city), and the likes and
 * comments as icons, a tap on the comments opening them (ties: the earliest posted first, as on the server). On a board of several
 * challenges (Week, All time) the challenge's text and theme too; on a one-challenge board (`single`:
 * Today, Yesterday) every row would say the same challenge again, so the player leads (design pass).
 */
const PhotoRankRow = memo(function PhotoRankRow({ item, mine, week, single, onPress, onComments }: {
  item: PhotosRanks['items'][number]; mine: boolean; week: boolean; single: boolean; onPress: () => void; onComments: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { theme: mode, colors } = useTheme();
  const { t } = useTranslation('daily');
  const p = item.proof;
  const theme = p.context?.theme?.key ?? null;
  // The theme's text color, not its fill: the peach ones (Taste, Only here, and the retired themes of
  // older challenges, which fall back to the special day's peach) vanished on their own peach tint.
  const ink = theme ? (mode === 'dark' ? themeColor(theme).textDark : themeColor(theme).textLight) : null;
  const who = p.user.username ? `@${p.user.username}` : p.user.displayName ?? '';
  return (
    <Tappable onPress={onPress} style={[styles.pRow, mine && styles.pRowMine]} accessibilityRole="button"
              accessibilityLabel={[ordinal(item.rank, i18n.language), who, p.city?.name ? shortCityName(p.city.name) : null, t('a11y.likes', { count: p.voteCount }),
                                  p.commentCount ? t('comments.count', { count: p.commentCount }) : null].filter(Boolean).join(', ')}>
      <View style={styles.pRankBox}>
        <Text style={styles.pRank} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.6}>{item.rank}</Text>
        {/* Week: since yesterday (▲2, ▼1, new), when the server sends it. */}
        {week && item.prevRank !== undefined && <Movement rank={item.rank} prevRank={item.prevRank ?? null} show />}
      </View>
      <RankPhoto proof={p} flag={22} style={styles.pThumb} />
      <View style={styles.pBody}>
        {single ? (
          <>
            <View style={styles.pMeta}>
              <Avatar uri={p.user.photoUrl} name={p.user.displayName ?? p.user.username ?? ''} size={AVATAR_ROW} />
              <Text style={styles.pTitle} numberOfLines={1}>{who}</Text>
            </View>
            {!!p.city && (
              <View style={styles.pMeta}>
                <FlagSticker country={p.city.country} size={14} />
                <Text style={styles.sub} numberOfLines={1}>{shortCityName(p.city.name ?? '')}</Text>
              </View>
            )}
          </>
        ) : (
          <>
            {!!p.context?.text && <Text style={styles.pTitle} numberOfLines={1}>{p.context.text}</Text>}
            {!!theme && ink && (
              <View style={styles.pMeta}>
                <View style={[styles.pChip, { backgroundColor: tint(ink, 0.14) }]}>
                  <ThemeIcon theme={theme} size={12} color={ink} />
                  <Text style={styles.pChipText} numberOfLines={1}>{p.context?.theme?.name}</Text>
                </View>
              </View>
            )}
            <View style={styles.pMeta}>
              <Avatar uri={p.user.photoUrl} name={p.user.displayName ?? p.user.username ?? ''} size={AVATAR_ROW} />
              <Text style={styles.sub} numberOfLines={1}>{who}</Text>
              <FlagSticker country={p.city?.country} size={14} />
            </View>
          </>
        )}
      </View>
      <View style={styles.pill}>
        {/* The likes: who liked it (2026-12-21), a 44 pt target with its slop. */}
        <LikeCount proofId={p.id} count={p.voteCount} surface="ranks_row" own={!!p.isMine} style={styles.pLikes}
                   hitSlop={{ top: 12, bottom: 12, left: 12, right: 2 }} testID="ranks-row-likes">
          <Ionicons name="heart" size={IconSize.sm} color={colors.primary} />
          <Text style={styles.pillText} numberOfLines={1}>{p.voteCount}</Text>
        </LikeCount>
        {(p.commentCount ?? 0) > 0 && (
          <Tappable onPress={onComments} hitSlop={{ top: 12, bottom: 12, left: 4, right: 12 }} style={[styles.pComments, styles.pillGap]}
                    accessibilityRole="button" accessibilityLabel={t('comments.count', { count: p.commentCount ?? 0 })}>
            <Ionicons name="chatbubble" size={14} color={colors.muted} />
            <Text style={styles.pillText} numberOfLines={1}>{p.commentCount}</Text>
          </Tappable>
        )}
      </View>
    </Tappable>
  );
});

const AVATAR_ROW = 24;

// ── Players ─────────────────────────────────────────────────────────────────

function PlayersView({ data, header, failed, refreshing, onRefresh, period, list, onOpen, ghost, friends = false }: {
  data: PlayersRanks | null; header: React.ReactNode; failed: boolean; refreshing: boolean; onRefresh: () => void; period: RanksPeriod; ghost?: PodiumGhost;
  /** The friends ranking: "You're 2nd among friends. N points to pass [name]." */
  friends?: boolean;
  list: React.RefObject<FlatList<unknown> | null>; onOpen: (userId: string) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const entries = data?.entries ?? [];
  const pts = (n: number) => t('ranks.pts', { count: n });
  const podium: PodiumItem[] = entries.slice(0, 3).map(e => ({
    key: e.user.id, rank: e.rank, label: nameOf(e.user), value: e.points, format: pts, onPress: () => onOpen(e.user.id),
    spoken: t('a11y.points', { count: e.points }),
    lead: <View style={[styles.podiumAvatar, { borderColor: medalColor(colors, e.rank) }]}><Avatar uri={e.user.photoUrl} name={e.user.displayName ?? e.user.username ?? ''} size={56} /></View>,
  }));
  const me = data?.me ?? null;
  // This season: "You're 2nd this season, 15 pts behind @kitty_3" (gap = the points to pass them).
  const behind = Math.max(0, (me?.gap ?? 1) - 1);
  const youText = me && friends
    ? me.rank === 1 ? t('ranks.friends.first')
      : t('ranks.friends.pointsBehind', { rank: ordinal(me.rank, i18n.language), count: Math.max(1, me.gap ?? 1), name: me.next ? nameOf(me.next) : ordinal(me.rank - 1, i18n.language) })
    : me
    ? period === 'season'
      ? me.rank === 1 ? t('ranks.you.seasonLead')
        : behind > 0 ? t('ranks.you.seasonBehind', { rank: me.rank, count: behind, name: me.next ? nameOf(me.next) : ordinal(me.rank - 1, i18n.language) })
        : t('ranks.you.seasonTied', { rank: me.rank, name: me.next ? nameOf(me.next) : ordinal(me.rank - 1, i18n.language) })
      : me.rank === 1 ? t('ranks.you.lead')
      : me.rank === 2 ? t('ranks.you.playerCrown', { count: Math.max(1, me.gap ?? 1) })
      : t('ranks.you.playerClimb', { rank: me.rank, count: Math.max(1, me.gap ?? 1), next: me.rank - 1 })
    // No rank: the nudge while I haven't played today, else no bar until I have a rank.
    : data?.played ? null : period === 'season' ? t('ranks.you.seasonNone') : t('ranks.you.none');
  const rest = entries.slice(3);
  // Most players new to the ranking (a season's first days): "new" on every row says nothing, so none.
  const mostNew = entries.filter(e => e.prevRank === null).length > entries.length / 2;

  return (
    <>
      <FlatList
        ref={list as React.RefObject<FlatList<typeof rest[number]>>}
        data={rest}
        keyExtractor={e => e.user.id}
        ListHeaderComponent={<View>{header}{entries.length > 0 && <Podium items={podium} ghost={ghost} />}</View>}
        contentContainerStyle={[styles.listPad, { paddingBottom: YOU_BAR_CLEARANCE }]}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={colors.primary} colors={[colors.primary]} />}
        ListEmptyComponent={entries.length === 0 && (data || failed) ? <Empty text={t('ranks.empty.players')} failed={failed} /> : undefined}
        onScrollToIndexFailed={() => {}}
        renderItem={({ item: e }) => (
          <View style={styles.rowPad}>
            <RankRow rank={e.rank} title={nameOf(e.user)} value={pts(e.points)} spoken={t('a11y.points', { count: e.points })} mine={me?.user.id === e.user.id} onPress={() => onOpen(e.user.id)}
                     movement={<Movement rank={e.rank} prevRank={e.prevRank} show={period !== 'today'} hideNew={mostNew} />}
                     lead={<Avatar uri={e.user.photoUrl} name={e.user.displayName ?? e.user.username ?? ''} size={40} />}
                     sub={<>
                       {!!e.city && <FlagSticker country={e.city.country} size={14} />}
                       {!!e.city?.name && <Text style={styles.sub} numberOfLines={1}>{shortCityName(e.city.name)}</Text>}
                       {/* "Traveler" only: local is the default, the exception is what tells (critique 2026-11-29). */}
                       {!e.user.isLocal && <Text style={[styles.badge, styles.badgeTraveler]}>{t('traveler')}</Text>}
                     </>} />
          </View>
        )}
      />
      {data && youText && <YouBar text={youText} onPress={me && me.rank > 3 && me.rank - 4 < rest.length
        ? () => list.current?.scrollToIndex({ index: me.rank - 4, viewPosition: 0.5 }) : undefined} />}
    </>
  );
}

// ── Cities ──────────────────────────────────────────────────────────────────

function CitiesView({ data, header, failed, refreshing, onRefresh, period, list, myCityId, ghost, barColor }: {
  data: CitiesRanks | null; header: React.ReactNode; failed: boolean; refreshing: boolean; onRefresh: () => void; period: RanksPeriod; ghost: PodiumGhost;
  list: React.RefObject<FlatList<unknown> | null>; myCityId: number | null; barColor: string;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const router = useRouter();
  const entries = data?.entries ?? [];
  const leader = entries[0]?.photos ?? 1;
  // Most cities new to the ranking: no "new" on every row (as on Players).
  const mostNew = entries.filter(e => e.prevRank === null).length > entries.length / 2;
  const mine = data?.mine ?? null;
  const name = (c: { name: string }) => shortCityName(c.name);
  const openCity = (c: { id: number; country: string | null }) => {
    if (period === 'today') router.push(`/daily/stories?city=${c.id}&source=ranks` as never);
    else router.push(`/daily/countries?country=${c.country ?? ''}&source=ranks` as never);
  };
  const line = mine
    ? mine.rank === 1 ? t('ranks.city.lineTop', { city: name(mine.city) })
      : t('ranks.city.line', { city: name(mine.city), rank: mine.rank, count: mine.gap ?? 1, next: mine.next ? shortCityName(mine.next.name) : '' })
    : null;
  const podium: PodiumItem[] = entries.slice(0, 3).map(e => ({
    key: String(e.city.id), rank: e.rank, label: name(e.city), value: e.photos, format: n => t('today.proofs', { count: n }),
    lead: <FlagSticker country={e.city.country} size={52} />, onPress: () => openCity(e.city),
  }));
  const color = barColor;

  return (
    <>
      <FlatList
        ref={list as React.RefObject<FlatList<typeof entries[number]>>}
        data={entries}
        keyExtractor={e => String(e.city.id)}
        ListHeaderComponent={(
          <View>
            {header}
            {!!line && (
              <View style={styles.funLine}>
                {!!mine && <FlagSticker country={mine.city.country} size={22} />}
                <Text style={styles.funText}>{line}</Text>
              </View>
            )}
            {entries.length > 0 && <Podium items={podium} ghost={ghost} />}
          </View>
        )}
        contentContainerStyle={[styles.listPad, { paddingBottom: YOU_BAR_CLEARANCE }]}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={colors.primary} colors={[colors.primary]} />}
        ListEmptyComponent={data || failed ? <Empty text={t('ranks.empty.cities')} failed={failed} /> : undefined}
        // Under the city ranking: my rivals (moved from Passport), then how the cities answered (the Hilads Index).
        ListFooterComponent={<View style={styles.indexFoot}><RivalsBlock /><IndexCarousel /></View>}
        onScrollToIndexFailed={() => {}}
        renderItem={({ item: e, index }) => (
          <View style={styles.rowPad}>
            <RankRow rank={e.rank} title={name(e.city)} value={t('today.proofs', { count: e.photos })} mine={e.city.id === myCityId}
                     onPress={() => openCity(e.city)}
                     movement={<Movement rank={e.rank} prevRank={e.prevRank} show={period !== 'today'} hideNew={mostNew} />}
                     lead={<FlagSticker country={e.city.country} size={34} />}
                     sub={<>
                       <Text style={styles.sub}>{t('mosaic.players', { count: e.players })}</Text>
                       <Ionicons name="heart" size={13} color={colors.primary} />
                       <Text style={styles.sub}>{e.likes}</Text>
                     </>}
                     extra={<RaceBar ratio={e.photos / Math.max(1, leader)} color={e.city.id === myCityId ? colors.cta : color} delay={Math.min(index, 8) * 60} />} />
          </View>
        )}
      />
      {/* #1: the line at the top already says so (the bar would repeat it, over the Index). */}
      {mine && mine.rank !== 1 && (
        <YouBar text={mine.rank === 1 ? t('ranks.city.lineTop', { city: name(mine.city) })
          : t('ranks.city.youBar', { city: name(mine.city), rank: mine.rank, count: mine.gap ?? 1, next: mine.next ? shortCityName(mine.next.name) : '' })}
                onPress={() => list.current?.scrollToIndex({ index: Math.max(0, mine.rank - 1), viewPosition: 0.5 })} />
      )}
    </>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container:    { flex: 1, backgroundColor: c.bg },
  header:       { paddingHorizontal: Gutter, backgroundColor: c.bg },
  flex:         { flex: 1 },
  controls:     { paddingHorizontal: Gutter, paddingTop: Space.sm, gap: Space.md },
  periods:      { flexDirection: 'row', gap: Space.sm },
  // The first-timer line: a 44 pt row to How it works.
  hint:         { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 44, marginTop: -Space.xs },
  hintText:     { flex: 1, ...Type.caption, color: c.text },
  infoBar:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  // The info sits between the toggle and the "?", wrapping by whole words when it's long.
  infoRow:      { flex: 1, minWidth: 0, flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  // The rules button: a 44 pt tap target on the right of the info line.
  howBtn:       { marginLeft: 'auto', flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.xs, minHeight: 44, minWidth: 44,
                  borderRadius: Radius.control, backgroundColor: c.primaryTint },
  howText:      { ...Type.caption, fontWeight: '800', color: c.primaryOnTint },
  info:         { flex: 1, minWidth: 0, ...Type.caption, color: c.muted },
  // The periods wear the shared selected state (design pass): peach, like the segments above them.
  chip:         { flex: 1, minWidth: 0, alignItems: 'center', minHeight: 36, paddingHorizontal: Space.sm, borderRadius: Radius.control, borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2, justifyContent: 'center' },
  chipOn:       { backgroundColor: c.selected, borderColor: c.selected },
  chipText:     { ...Type.caption, fontWeight: '700', color: c.muted },
  chipTextOn:   { fontWeight: '800', color: c.onSelected },
  listPad:      { paddingBottom: 32 },
  noFriends:    { paddingHorizontal: Gutter, paddingTop: Space.md },
  indexFoot:    { marginTop: Space.xl, paddingHorizontal: Gutter, gap: Space.xl },
  // Rows sit Space.sm in, with Space.sm inside: their content lines up on the gutter.
  rowPad:       { paddingHorizontal: Space.sm },
  rankPhoto:    { overflow: 'hidden', backgroundColor: c.bg3 },
  rankPhotoFlag: { position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, alignItems: 'center', justifyContent: 'center' },
  podiumPhoto:  { width: 72, height: 72, borderRadius: Radius.inner, borderWidth: 3, backgroundColor: c.bg3 },
  podiumAvatar: { borderRadius: 32, borderWidth: 3, padding: 1 },
  sub:          { ...Type.caption, fontWeight: '500', color: c.muted, flexShrink: 1 },
  badge:        { ...Type.caption, fontSize: 11, fontWeight: '800', paddingHorizontal: Space.sm, paddingVertical: 1, borderRadius: Radius.control, overflow: 'hidden' },
  badgeTraveler: { backgroundColor: c.travelerBg, color: c.travelerText },
  sectionTitle: { ...Type.label, color: c.text, marginBottom: Space.sm },
  cityBest:     { paddingHorizontal: Gutter, paddingTop: Space.md },
  bestCard:     { width: 112, borderRadius: Radius.card, overflow: 'hidden', backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line },
  bestPhoto:    { width: 112, height: 112, backgroundColor: c.bg3 },
  bestFoot:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, padding: Space.sm },
  bestCity:     { flex: 1, ...Type.caption, fontWeight: '800', color: c.text },
  pRow:         { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingVertical: Space.sm, paddingHorizontal: Space.sm, marginHorizontal: Space.sm, borderRadius: Radius.card },
  pRowMine:     { backgroundColor: c.selected },
  pRankBox:     { width: 32, alignItems: 'center', gap: 1 },
  pRank:        { width: 32, ...Type.title, color: c.text, textAlign: 'center' },
  pThumb:       { width: 56, height: 56, borderRadius: Radius.inner, backgroundColor: c.bg3 },
  pBody:        { flex: 1, minWidth: 0, gap: Space.xs },
  pTitle:       { flexShrink: 1, ...Type.body, fontWeight: '800', color: c.text },
  pMeta:        { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minWidth: 0 },
  pChip:        { flexDirection: 'row', alignItems: 'center', gap: Space.xs, paddingHorizontal: Space.sm, height: 20, borderRadius: Radius.control, maxWidth: '100%' },
  pChipText:    { ...Type.caption, fontWeight: '800', color: c.text, flexShrink: 1 },
  pill:         { flexDirection: 'row', alignItems: 'center', gap: Space.xs, paddingHorizontal: Space.md, height: 28, borderRadius: Radius.control, backgroundColor: c.bg3 },
  pillGap:      { marginLeft: Space.xs },
  pLikes:       { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minWidth: 32, height: 28 },
  pComments:    { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  podiumCity:   { ...Type.caption, color: c.muted, flexShrink: 1 },
  pillText:     { ...Type.caption, fontWeight: '800', color: c.text },
  funLine:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm, marginHorizontal: Gutter, marginTop: Space.md, paddingVertical: Space.md, paddingHorizontal: Space.lg,
                  borderRadius: Radius.card, backgroundColor: tint(c.medalGold, 0.22) },
  funText:      { flex: 1, ...Type.body, fontWeight: '800', color: c.text },
  empty:        { alignItems: 'center', paddingVertical: Space.xxl * 1.5, paddingHorizontal: Space.xxl, gap: Space.lg },
  emptyDisc:    { width: 76, height: 76, borderRadius: 38, alignItems: 'center', justifyContent: 'center' },
  emptyText:    { ...Type.label, color: c.text, textAlign: 'center' },
  firstVote:    { gap: Space.sm, paddingTop: Space.md, paddingHorizontal: Gutter },
  emptyToday:   { paddingVertical: Space.xl },
  firstVoteText:{ ...Type.caption, color: c.muted },
  grid:         { flexDirection: 'row', flexWrap: 'wrap', gap: 6 },
  gridCell:     { borderRadius: 14, overflow: 'hidden', backgroundColor: c.bg3 },
  gridFlag:     { position: 'absolute', left: 6, bottom: 6 },
  gridTime:     { left: 'auto', right: 6 },
  yRow:         { flexDirection: 'row', gap: Space.md, justifyContent: 'center' },
  yCell:        { alignItems: 'center', gap: 4, width: 96 },
  yPhoto:       { width: 88, height: 110, borderRadius: 16, borderWidth: 3 },
  yName:        { ...Type.caption, fontWeight: '700', color: c.text, maxWidth: 96 },
});
