import { useCallback, useEffect, useRef, useState } from 'react';
import { pendingCount, useFriends } from '@/features/friends/store';
import { ScrollView, Text, View, StyleSheet } from 'react-native';
import type { ScrollViewInstance } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useFocusEffect, useLocalSearchParams, useRouter } from 'expo-router';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { BASE_URL, Space, Radius, Spacing, Type, buildCityUrl, sharePrefix, type ThemeColors } from '@/constants';
import { HeaderInbox } from '@/features/shell/HeaderInbox';
import { Avatar, AvatarSize, Button, Card, CityFlag, IconButton, InkStamp, ModeLabel, ScreenHeader, Segmented, Tappable } from '@/ui';
import { ShareSheet } from '@/features/share/ShareSheet';
import type { ShareContent } from '@/features/share/content';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { LogoHat } from '@/features/event/SeasonalArt';
import { useApp } from '@/context/AppContext';
import { shortCityName } from '@/i18n/cityName';
import { thumbUrl } from '@/lib/imageThumb';
import { useDailyToday } from '@/hooks/useDaily';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { fetchMyDailyPhotos, fetchMyProposals, fetchUserDaily } from '@/api/daily';
import { fetchUserFriends } from '@/api/users';
import { fetchLeaderboard } from '@/api/leaderboard';
import { fetchMySpots } from '@/api/passport';
import { fetchCrew, type Crew } from '@/features/invites/invite';
import { track } from '@/services/analytics';
import { IdentityCard } from '@/features/passport/IdentityCard';
import { CompletionCard } from '@/features/profile/CompletionCard';
import { NextStepsList } from '@/features/nextStep/NextStepCard';
import { STEPS, stepDone, useNextStep } from '@/features/nextStep/nextStep';
import { useProfileCompletion, type ProfileEditSource } from '@/features/profile/completion';
import { StampsTab } from '@/features/passport/StampsTab';
import { ProgressTab } from '@/features/passport/ProgressTab';
import { MineTab, type MineCounts } from '@/features/passport/MineTab';
import { FriendsTab } from '@/features/passport/FriendsTab';
import { PointsHelpSheet } from '@/features/passport/PointsHelpSheet';
import type { DailyLocalPassProgress, DailyProof, DailyUserStats } from '@/types';
import { themeName } from '@/features/daily/themes';

type Tab = 'stamps' | 'friends' | 'progress' | 'mine';
const TAB_KEY = 'hilads.passport.tab';
interface ProgressData { season: number | null; alltime: number | null; crew: Crew | null }

/**
 * PASSPORT (2026-12-01 redesign, docs/mockups): one identity card (dark by design: photo, @username,
 * "Local of <city>", "Since <month year>", photos / likes / cities, Share, a decorative passport line),
 * then three tabs, the tab bar sticking to the top once the card scrolls away:
 * - Stamps: one page per city (current city first, then by stamps), special stamps and Pioneer, "Your next page";
 * - Progress: the streak with the Perfect week, this season's rank with the all-time row and the medals,
 *   Bring your crew and "Invited by", How points work;
 * - Mine: My photos, My spots, Friends, My proposals; Propose a challenge; View as others see me.
 * The tab I opened last is remembered (Stamps the first time). Data: the identity card and Stamps need
 * GET /users/{id}/daily only; Progress adds the two ranks and the crew, Mine the three counts, each loaded
 * the first time its tab opens and kept while the screen lives (refreshed on focus after a minute).
 * Guests keep the sign-up card, no tabs.
 */
// The last visit's data, per account and city (in memory), and the tab I opened last.
const passportCache = new Map<string, { stats?: { at: number; v: DailyUserStats | null }; progress?: { at: number; v: ProgressData }; mine?: { at: number; v: MineCounts } }>();
const PASSPORT_FRESH_MS = 60_000;
let lastTab: Tab | null = null;

export default function PassportScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n: i18 } = useTranslation('me');
  const router = useRouter();
  // Friends (2026-12-23): the shared store, for the fourth tile and the requests row.
  const friendsState = useFriends();
  const openFriends = (tab: 'friends' | 'requests', what: 'tile' | 'row') => {
    track('friends_entry_tapped', { entry: 'passport', what });
    router.push(`/friends?tab=${tab}&from=passport` as never);
  };
  const reduceMotion = useReducedMotion();
  const { focus, tab: tabParam } = useLocalSearchParams<{ focus?: string; tab?: string }>();
  const scroller = useRef<ScrollViewInstance>(null);
  const contentY = useRef(0);
  const focused = useRef(false);
  const { account, identity, city } = useApp();
  const today = useDailyToday(city?.channelId);
  const cacheKey = account ? `${account.id}|${city?.channelId ?? ''}` : '';
  const cached = passportCache.get(cacheKey);
  const [stats, setStats]       = useState<DailyUserStats | null>(cached?.stats?.v ?? null);
  const [progressData, setProg] = useState<ProgressData | null>(cached?.progress?.v ?? null);
  const [mine, setMine]         = useState<MineCounts | null>(cached?.mine?.v ?? null);
  const [loadedKey, setLoadedKey] = useState<string | null>(cached?.stats ? cacheKey : null);
  const ready = loadedKey === cacheKey || !!cached?.stats;
  const [help, setHelp]   = useState(false);
  // Profile completion (2026-12-19): the card above the passport while the photo or the bio is missing.
  const completion = useProfileCompletion();
  const steps = useNextStep().state;
  const firstStepsLeft = !!steps && !STEPS.every(n => stepDone(steps, n));
  const editProfile = (source: ProfileEditSource, focus?: 'photo' | 'about' | 'username') =>
    router.push({ pathname: '/settings/profile', params: { source, ...(focus ? { focus } : {}) } } as never);
  const [share, setShare] = useState<ShareContent | null>(null);
  // The tab: "?focus=week" opens Progress; else the one I opened last (this session, then the device), Stamps the first time.
  const [tab, setTab] = useState<Tab | null>(focus === 'week' ? 'progress' : tabParam === 'friends' ? 'friends' : lastTab);
  useEffect(() => {
    if (tab !== null) return;
    AsyncStorage.getItem(TAB_KEY).then(v => setTab(v === 'progress' || v === 'mine' || v === 'friends' ? v : 'stamps')).catch(() => setTab('stamps'));
  }, [tab]);
  // A deep link while the screen is already open: switch to Progress (and scroll once it's laid out).
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => { if (focus === 'week') { setTab('progress'); focused.current = false; } }, [focus]);
  // eslint-disable-next-line react-hooks/set-state-in-effect
  useEffect(() => { if (tabParam === 'friends') setTab('friends'); }, [tabParam]);
  const choose = (k: Tab) => {
    setTab(k); lastTab = k;
    AsyncStorage.setItem(TAB_KEY, k).catch(() => {});
    track('passport_tab', { tab: k });
  };

  const cityKey = city?.channelId ? (String(city.channelId).startsWith('city_') ? String(city.channelId) : `city_${city.channelId}`) : null;
  const cityNum = cityKey ? Number(cityKey.slice(5)) : null;
  const cityName = city?.name ? shortCityName(city.name) : null;

  // One part of the Passport, fetched when missing or older than a minute; one request in flight per part.
  const inflight = useRef(new Set<string>());
  const load = useCallback((part: 'stats' | 'progress' | 'mine') => {
    if (!account) return;
    const entry = passportCache.get(cacheKey) ?? {};
    const prev = entry[part];
    if (prev && Date.now() - prev.at < PASSPORT_FRESH_MS) return;
    const flight = `${cacheKey}|${part}`;
    if (inflight.current.has(flight)) return;
    inflight.current.add(flight);
    const done = () => inflight.current.delete(flight);
    const val = <T,>(r: PromiseSettledResult<T>): T | null => (r.status === 'fulfilled' ? r.value : null);
    const save = <K extends 'stats' | 'progress' | 'mine'>(k: K, v: NonNullable<typeof entry[K]>['v']) => {
      passportCache.set(cacheKey, { ...(passportCache.get(cacheKey) ?? {}), [k]: { at: Date.now(), v } });
    };
    if (part === 'stats') {
      fetchUserDaily(account.id).then(v => { save('stats', v); setStats(v); })
        .catch(() => {}).finally(() => { setLoadedKey(cacheKey); done(); });
    } else if (part === 'progress') {
      Promise.allSettled([
        // Scoring v2: this season's rank (the leaderboard's "month" is the season, by challenge date).
        fetchLeaderboard({ scope: cityKey ? 'city' : 'world', period: 'month', limit: 1, cityId: cityKey ?? undefined }),
        fetchLeaderboard({ scope: cityKey ? 'city' : 'world', period: 'alltime', limit: 1, cityId: cityKey ?? undefined }),
        fetchCrew(),
      ]).then(([wk, at, cr]) => {
        const p = (prev?.v ?? null) as ProgressData | null;
        const v: ProgressData = { season: val(wk)?.me?.rank ?? p?.season ?? null, alltime: val(at)?.me?.rank ?? p?.alltime ?? null, crew: val(cr) ?? p?.crew ?? null };
        save('progress', v); setProg(v);
      }).finally(done);
    } else {
      Promise.allSettled([fetchMySpots(), fetchMyProposals(), fetchUserFriends(account.id, 1, 1)]).then(([sp, pr, fr]) => {
        const p = (prev?.v ?? null) as MineCounts | null;
        const items = val(pr)?.items;
        const v: MineCounts = {
          photos: null,
          spots: val(sp)?.length ?? p?.spots ?? null,
          proposals: items ? items.length : p?.proposals ?? null,
          inReview: items ? items.filter(x => x.status === 'pending').length : p?.inReview ?? 0,
          friends: val(fr)?.total ?? p?.friends ?? null,
        };
        save('mine', v); setMine(v);
      }).finally(done);
    }
  }, [account, cacheKey, cityKey]);

  // On focus: the identity card's data and the open tab's (a tab opened before keeps what it loaded).
  useFocusEffect(useCallback(() => {
    if (!account) return;
    const c = passportCache.get(cacheKey);
    if (c?.stats) setStats(c.stats.v);
    if (c?.progress) setProg(c.progress.v);
    if (c?.mine) setMine(c.mine.v);
    load('stats');
    if (tab === 'progress' || tab === 'mine') load(tab);
  }, [account, cacheKey, load, tab]));

  // The stamp's city: the home city, else the one I'm in.
  const stampCity = stats?.homeCity?.name ? shortCityName(stats.homeCity.name) : cityName;
  const header = (
    // The title is an ink stamp (owner, 2026-12-21): "PASSPORT", then HILADS · the home city · the year.
    <ScreenHeader variant="tab" title={t('passport.title')} art="passport"
                  titleArt={<InkStamp title={t('passport.title').toLocaleUpperCase(i18.language)}
                                      line={['HILADS', stampCity, String(new Date().getFullYear())].filter(Boolean).join(' · ').toLocaleUpperCase(i18.language)} />}
                  right={<View style={{ flexDirection: 'row', alignItems: 'center', gap: Space.sm }}>
                    <HeaderInbox />
                    <IconButton icon="settings-outline" iconSize={21} label={t('settings')} onPress={() => router.push('/settings' as never)} testID="passport-settings" />
                  </View>} />
  );

  if (!account) {
    return (
      <SafeAreaView style={styles.container} edges={['top']}>
        {header}
        <ScrollView contentContainerStyle={styles.body}>
          <Identity name={identity?.nickname ?? '-'} photo={null} mode={identity?.mode ?? null} cityName={cityName} cityCountry={city?.country ?? null} />
          <Card style={styles.guest}>
            <Text style={styles.guestTitle}>{t('passport.guestTitle')}</Text>
            <Text style={styles.guestBody}>{t('passport.guestBody')}</Text>
            <Button label={t('passport.signUp')} onPress={() => router.push('/sign-up?from=passport' as never)} />
            <Button variant="link" label={t('passport.signIn')} onPress={() => router.push('/sign-in' as never)} style={styles.center} />
          </Card>
        </ScrollView>
      </SafeAreaView>
    );
  }

  // City pages: every city with stamps, the current city first (even with none), then by stamps.
  const progress: DailyLocalPassProgress[] = [...(stats?.localPassProgress ?? [])];
  if (cityNum !== null && !progress.some(p => p.city.id === cityNum)) {
    progress.unshift({ city: { id: cityNum, name: city?.name ?? null, country: city?.country ?? null }, done: 0, total: 7, themes: [], earned: false });
  }
  progress.sort((a, b) => (a.city.id === cityNum ? -1 : b.city.id === cityNum ? 1 : b.done - a.done));
  // A special day earns its own stamp, not one of the 7.
  const todayKey = today.data?.challenge?.theme?.key ?? null;
  const todayTheme = todayKey === 'special' ? null : todayKey;
  const tomorrow = today.data?.tomorrow?.theme ?? null;
  const streak = stats?.currentStreak ?? today.data?.streak ?? 0;
  const canPlay = !!today.data?.challenge?.isActive && !today.data?.myProof;
  const home = stats?.homeCity ?? null;
  const cardCity = home?.name ? shortCityName(home.name) : cityName;
  const since = stats?.memberSince ? new Date(stats.memberSince * 1000).toLocaleDateString(i18.language, { month: 'long', year: 'numeric' }) : null;
  const openStamp = (s: { date: string; proofId: string }) => router.push(`/daily/${s.date}?proof=${s.proofId}` as never);
  const play = () => { track('passport_play', { tab: tab ?? 'stamps' }); router.push('/daily/today?source=passport' as never); };
  const ranks = (period: 'season' | 'alltime') => router.navigate(`/ranks?tab=players&period=${period}&scope=${cityKey ? 'city' : 'world'}` as never);
  // The postcard (2026-12-03): the card city's page of stamps, my three most-liked public photos with their theme,
  // and the link to my public passport (hilads.live/pp/<username>; my city's page when I'm hidden from member lists).
  const sharePassport = async () => {
    const page = progress.find(p => shortCityName(p.city.name) === cardCity) ?? progress[0];
    const mine = await fetchMyDailyPhotos().catch(() => [] as DailyProof[]);
    const best = [...mine].sort((a, b) => b.voteCount - a.voteCount || (b.createdAt ?? 0) - (a.createdAt ?? 0)).slice(0, 3)
      .map(p => ({ url: p.photoUrl, theme: p.context?.theme?.key ?? null, label: p.context?.theme?.key ? themeName(p.context.theme.key) : p.context?.theme?.name ?? null }));
    const cardCityRow = page ? { name: page.city.name, country: page.city.country ?? null } : city ? { name: city.name, country: city.country } : null;
    const hidden = account.showInMembers === false;
    const link = account.username && !hidden ? `${BASE_URL}${sharePrefix()}/pp/${encodeURIComponent(account.username)}`
      : cardCityRow?.name ? buildCityUrl(cardCityRow.name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')) : null;
    setShare({
      type: 'passport', photoUrl: account.profile_photo_url ?? null, theme: null, text: t('passport.title'),
      city: cardCityRow, username: account.username ?? null, stamps: page?.themes ?? [], earned: !!page?.earned,
      stats: { cities: stats?.citiesPlayed ?? 0, photos: stats?.photos ?? stats?.completed ?? 0, likes: stats?.likesReceived ?? 0 },
      photos: best, local: account.mode === 'local', link, ask: true, tier: page?.levels?.tierKey ?? null,   // the viewer's line ("How many can you get in your city?"): on, 2026-12-03
    });
  };
  const mineCounts: MineCounts = { photos: stats ? (stats.photos ?? stats.completed ?? 0) : null, spots: mine?.spots ?? null, friends: friendsState.loaded ? friendsState.friends.length : mine?.friends ?? null,
                                   proposals: mine?.proposals ?? null, inReview: mine?.inReview ?? 0 };
  // "?focus=week" (How it works › Perfect week): scroll to the Perfect week once laid out.
  const onWeekLayout = (y: number) => {
    if (focus !== 'week' || focused.current) return;
    focused.current = true;
    scroller.current?.scrollTo({ y: Math.max(0, contentY.current + y - 72), animated: !reduceMotion });
  };

  return (
    <SafeAreaView style={styles.container} edges={['top']}>
      {header}
      <ScrollView ref={scroller} contentContainerStyle={styles.scroll} stickyHeaderIndices={[1]}>
        <View style={styles.cardWrap}>
          {/* One to-do list for a new account (owner, 2026-12-25): "Your first steps" while one is left (it has the photo,
              the profile and a friend); "Your passport is missing a photo" only after. */}
          {completion.show && !firstStepsLeft && (
            <CompletionCard hasUsername={completion.hasUsername} hasPhoto={completion.hasPhoto} hasBio={completion.hasBio}
                            onUsername={() => editProfile('completion_card', 'username')}
                            onPhoto={() => editProfile('completion_card', completion.hasPhoto ? undefined : 'photo')}
                            onBio={() => editProfile('completion_card', 'about')} onClose={completion.dismiss} />
          )}
          <IdentityCard
            name={account.username ? `@${account.username}` : account.display_name}
            photo={account.thumbAvatarUrl ?? account.profile_photo_url ?? null}
            local={account.mode === 'local'}
            cityName={cardCity}
            country={home ? home.country : city?.country ?? null}
            since={since}
            early={stats?.earlyPlayer?.season ?? null}
            guessedIt={stats?.guessedIt?.season ?? null}
            stats={stats ? { photos: stats.photos ?? stats.completed, likes: stats.likesReceived ?? null, cities: stats.citiesPlayed ?? null }
              : ready ? null : { photos: null, likes: null, cities: null }}
            friends={{ n: friendsState.loaded ? friendsState.friends.length : (mine?.friends ?? null), pending: pendingCount(friendsState),
                       onPress: () => openFriends(pendingCount(friendsState) > 0 ? 'requests' : 'friends', 'tile') }}
            mrz={{ username: account.username ?? null, city: cardCity }}
            onShare={sharePassport}
            onEdit={from => editProfile(from === 'avatar' ? 'passport_avatar' : 'passport_edit_button')}
            completeMark={completion.celebrate}
            onCompleteShown={completion.celebrated}
            compact={tab === 'progress' || tab === 'mine'}
          />
          {/* Your next steps (2026-12-24): the three, done or to do, while one is left (the Today card can be closed). */}
          <NextStepsList />
          {/* Friend requests (2026-12-23): above the visitors, only while some wait. */}
          {pendingCount(friendsState) > 0 && (
            <Tappable style={styles.visitors} onPress={() => openFriends('requests', 'row')} accessibilityRole="button" testID="passport-friend-requests">
              <Ionicons name="person-add-outline" size={20} color={colors.primaryOnTint} />
              <Text style={styles.visitorsText} numberOfLines={1} maxFontSizeMultiplier={1.3}>
                {t('friends.requestsN', { ns: 'misc', count: pendingCount(friendsState) })}
              </Text>
              <Ionicons name="chevron-forward" size={18} color={colors.primaryOnTint} />
            </Tappable>
          )}
          {/* Profile visitors (2026-12-20): near the stats, only when someone came this week. */}
          {(stats?.profileVisitorsWeek ?? 0) > 0 && (
            <Tappable style={styles.visitors} onPress={() => router.push('/profile-visitors?source=profile_row' as never)} accessibilityRole="button"
                      testID="passport-visitors">
              <Ionicons name="eye-outline" size={20} color={colors.primaryOnTint} />
              <Text style={styles.visitorsText} numberOfLines={1} maxFontSizeMultiplier={1.3}>
                {t('visitors.row', { ns: 'members', count: stats!.profileVisitorsWeek! })}
              </Text>
              <Ionicons name="chevron-forward" size={18} color={colors.primaryOnTint} />
            </Tappable>
          )}
        </View>
        {/* Sticks to the top once the card scrolls away. */}
        <View style={styles.tabs}>
          <Segmented options={[{ key: 'stamps' as const, label: t('passport.tabStamps') }, { key: 'friends' as const, label: t('passport.tabFriends') },
                               { key: 'progress' as const, label: t('passport.tabProgress') },
                               { key: 'mine' as const, label: t('passport.tabMine') }]}
                     value={tab ?? 'stamps'} onChange={choose} />
        </View>
        <View style={styles.content} onLayout={e => { contentY.current = e.nativeEvent.layout.y; }}>
          {!ready || tab === null ? <PassportSkeleton /> : tab === 'stamps' ? (
            <StampsTab progress={progress} specials={stats?.specialStamps ?? []} pioneers={stats?.pioneerOf ?? []}
                       todayTheme={todayTheme} tomorrow={tomorrow} currentCity={cityNum} canPlay={canPlay} onStamp={openStamp} onPlay={play} />
          ) : tab === 'friends' ? (
            <FriendsTab userId={account.id} />
          ) : tab === 'progress' ? (
            <ProgressTab stats={stats} streak={streak} season={progressData?.season ?? null} alltime={progressData?.alltime ?? null} crew={progressData?.crew ?? null}
                         cityName={cityName} canPlay={canPlay} onPlay={play} onSeason={() => ranks('season')} onAllTime={() => ranks('alltime')}
                         onHowPoints={() => setHelp(true)} onWeekLayout={onWeekLayout} />
          ) : (
            <MineTab counts={mineCounts}
                     onOpen={to => router.push(({ photos: '/my-photos', spots: '/my-spots', friends: '/friends', proposals: '/daily/proposals' } as const)[to] as never)}
                     onPropose={() => router.push('/daily/propose?source=passport' as never)}
                     onViewAsOthers={() => router.push(`/user/${account.id}?preview=1` as never)} />
          )}
        </View>
      </ScrollView>
      <PointsHelpSheet visible={help} onClose={() => setHelp(false)} />
      <ShareSheet content={share} source="passport" onClose={() => setShare(null)} />
    </SafeAreaView>
  );
}

/** While the Passport's first answer is on its way: its two cards and a stamp page, as quiet blocks. */
function PassportSkeleton() {
  const styles = useThemedStyles(makeStyles);
  return (
    <View accessibilityLabel="…" style={{ gap: Space.md }}>
      <View style={[styles.skelBlock, { height: 300 }]} />
      <View style={[styles.skelBlock, { height: 80 }]} />
    </View>
  );
}

function Identity({ name, photo, mode, cityName, cityCountry, since = null, stats = null }: {
  name: string; photo: string | null; mode: string | null; cityName: string | null; cityCountry: string | null;
  /** "Local of Saigon since March 2026". */
  since?: string | null;
  stats?: { cities: number | null; photos: number | null; likes: number | null } | null;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const local = mode === 'local';
  return (
    <View style={styles.identityWrap}>
      <View style={styles.identity}>
        {/* A seasonal event's live day: the passport photo wears the hat. */}
        <View><Avatar uri={photo ? thumbUrl(photo) : null} name={name} size={AvatarSize.lg} ring /><LogoHat logoSize={AvatarSize.lg} /></View>
        <View style={styles.identityBody}>
          <Text style={styles.name} numberOfLines={1}>{name}</Text>
          {!!since && <Text style={styles.since} numberOfLines={1}>{since}</Text>}
          <View style={styles.chips}>
            {mode && <ModeLabel mode={local ? 'local' : 'traveler'} label={t(`mode.${local ? 'local' : 'exploring'}.label`)} />}
            {cityName && (
              <View style={[styles.chip, styles.chipCity]}>
                {cityCountry ? <CityFlag country={cityCountry} size={14} /> : <Ionicons name="location-outline" size={13} color={colors.muted} />}
                <Text style={styles.chipCityText} numberOfLines={1}>{cityName}</Text>
              </View>
            )}
          </View>
        </View>
      </View>
      {/* Cities, photos, likes: the passport's numbers, large (design pass), under the identity. */}
      {stats && (
        <View style={styles.stats}>
          {([['cities', stats.cities], ['photos', stats.photos], ['likes', stats.likes]] as const).map(([k, n], i) => (
            <View key={k} style={[styles.stat, i > 0 && styles.statDivider]}>
              <Text style={styles.statN}>{n ?? '–'}</Text>
              <Text style={styles.statLabel} numberOfLines={1}>{t(`passportStats.${k}`, { ns: 'me', count: n ?? 0 })}</Text>
            </View>
          ))}
        </View>
      )}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  visitors:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 48, marginTop: Space.md, paddingHorizontal: Space.lg,
                  borderRadius: Radius.card, backgroundColor: c.primaryTint },
  visitorsText: { ...Type.label, fontSize: 15, fontWeight: '800', color: c.primaryOnTint, flex: 1 },
  skelBlock: { borderRadius: Radius.card, backgroundColor: c.bg3 },
  container:      { flex: 1, backgroundColor: c.bg },
  body:           { paddingHorizontal: Spacing.md, paddingBottom: Spacing.xl, gap: Space.lg },
  scroll:         { paddingBottom: Spacing.xl },
  cardWrap:       { paddingHorizontal: Spacing.md, paddingBottom: Space.md, gap: Space.md },
  tabs:           { paddingHorizontal: Spacing.md, paddingVertical: Space.sm, backgroundColor: c.bg },
  content:        { paddingHorizontal: Spacing.md, paddingTop: Space.sm },
  identityWrap:   { gap: Space.lg },
  identity:       { flexDirection: 'row', alignItems: 'center', gap: Space.lg },
  identityBody:   { flex: 1, gap: Space.sm },
  name:           { ...Type.title, color: c.text },
  chips:          { flexDirection: 'row', gap: Space.sm, flexWrap: 'wrap' },
  chip:           { flexDirection: 'row', alignItems: 'center', gap: Space.xs, height: 26, paddingHorizontal: Space.md, borderRadius: Radius.control },
  chipCity:       { backgroundColor: c.bg3, maxWidth: 200 },
  chipCityText:   { ...Type.caption, color: c.muted },
  cards:          { flexDirection: 'row', gap: Space.md, alignItems: 'stretch' },
  card:           { flex: 1, padding: Space.lg, gap: Space.xs },
  cardDisc:       { width: 36, height: 36, borderRadius: Radius.full, alignItems: 'center', justifyContent: 'center', marginBottom: Space.xs },
  cardTap:        { flex: 1 },
  cardFill:       { flex: 1 },
  cardTitle:      { ...Type.label, color: c.text },
  cardSub:        { ...Type.caption, fontWeight: '500', color: c.muted },
  pagesWrap:      { gap: Space.sm },
  dots:           { flexDirection: 'row', justifyContent: 'center', gap: Space.sm },
  dot:            { width: 7, height: 7, borderRadius: 4, backgroundColor: c.line },
  dotOn:          { backgroundColor: c.primary, width: 18 },
  since:          { ...Type.caption, fontWeight: '500', color: c.muted },
  stats:          { flexDirection: 'row', paddingVertical: Space.md, borderRadius: Radius.card, backgroundColor: c.bg2, borderWidth: 1, borderColor: c.line },
  stat:           { flex: 1, alignItems: 'center', gap: Space.xxs, paddingHorizontal: Space.sm },
  statDivider:    { borderLeftWidth: 1, borderLeftColor: c.line },
  statN:          { ...Type.display, color: c.text },
  statLabel:      { ...Type.caption, color: c.muted },
  pages:          { gap: Space.md },
  center:         { alignSelf: 'center' },
  guest:          { gap: Space.md, padding: Space.lg, borderRadius: Radius.card },
  guestTitle:     { ...Type.title, color: c.text },
  guestBody:      { ...Type.body, color: c.muted },
});
