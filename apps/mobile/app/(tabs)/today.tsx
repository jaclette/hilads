import { useCallback, useEffect, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { RefreshControl, ScrollView, Text, View, StyleSheet, type NativeScrollEvent, type NativeSyntheticEvent } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useTranslation } from 'react-i18next';
import { useRouter } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { Space, Spacing, Type, type ThemeColors } from '@/constants';
import { Tappable } from '@/ui';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useDailyToday } from '@/hooks/useDaily';
import { prefetchHub } from '@/features/hi/hubStore';
import { AppHeader } from '@/features/shell/AppHeader';
import { TodayTicket } from '@/features/today/TodayTicket';
import { heroHeight, neverPosted, todayOrder, type TodayBlock } from '@/features/today/order';
import { useAwayCardShowing } from '@/features/notifications/awayResults';
import { FirstLikeAsk } from '@/features/pushAsk/PushAskHost';
import { NextStepCard } from '@/features/nextStep/NextStepCard';
import { useNextStep } from '@/features/nextStep/nextStep';
import { LikesCard } from '@/features/review/LikesCard';
import { PushAskTodayCard } from '@/features/pushAsk/PushAskTodayCard';
import { TodayWeek } from '@/features/today/TodayWeek';
import { TodayCountries } from '@/features/today/TodayCountries';
import { useTodayCountries } from '@/features/today/useTodayCountries';
import { StampCelebration } from '@/features/today/StampCelebration';
import { WinnerCard } from '@/features/winner/WinnerCard';
import { WinnerTrialLine } from '@/features/winner/WinnerTrialLine';
import { TodayFriends } from '@/features/friends/TodayFriends';
import { refreshFriendsToday } from '@/features/friends/today';
import { WinnerCelebration } from '@/features/winner/WinnerCelebration';
import { BrandLine } from '@/features/today/BrandLine';
import { WhileAwayCard } from '@/features/notifications/WhileAwayCard';
import { ResultsCard } from '@/features/ranks/ResultsCard';
import { LaunchSeasonCard } from '@/features/contest/LaunchSeasonCard';
import { useContestOverview } from '@/features/contest/useContestTab';
import { SeasonalScope, SeasonalTeaser } from '@/features/event/SeasonalArt';

/**
 * TODAY, the home (SPEC 9.3; UX audit 2026-11: four blocks, one place per concept):
 * 1. since you were away (one card at a time), 2. the Daily Challenge hero,
 * 3. around the world today (one card per city, "See all"), 4. your week (streak,
 * tomorrow, every past challenge), with the city's chat (Hi) as a row between 3 and 4. Never empty: without photos block 3 shows
 * yesterday's best cities and my city's slot. Elsewhere now: the city race and the
 * Index (Ranks › Cities), proposing a challenge (Passport), yesterday's tour (from
 * block 3 on an empty day, and the archive).
 */
export default function TodayScreen() {
  // A seasonal event's live look (Halloween...) re-colors the whole tab.
  return <SeasonalScope><TodayContent /></SeasonalScope>;
}

function TodayContent() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { city, account, identity } = useApp();
  const { t } = useTranslation('daily');
  const daily = useDailyToday(city?.channelId, { countdown: true });
  // Hi opens from the header's message icon: its hub starts loading now, so it's there when tapped (2026-12-21).
  // After Today's own request, so Today never waits for it.
  const hiOwner = account?.id ?? (identity?.guestId ? `guest:${identity.guestId}` : null);
  useEffect(() => {
    if (!hiOwner) return;
    const timer = setTimeout(() => prefetchHub({ owner: hiOwner, guestId: account ? null : identity?.guestId ?? null, cityId: city?.channelId ?? null }), 800);
    return () => clearTimeout(timer);
  }, [hiOwner, city?.channelId]); // eslint-disable-line react-hooks/exhaustive-deps
  const [refreshing, setRefreshing] = useState(false);
  const [refreshKey, setRefreshKey] = useState(0);
  // Today's cities (the hero knows whether my city is in; block 3 shows them).
  const countries = useTodayCountries(daily.data, refreshKey);
  // The campaign holds the slot under the hero only while it runs; once over ("See the winner") it
  // steps below the world's photos, until the server stops sending it (7 days after its end).
  const contestPhase = useContestOverview()?.season?.phase;
  const contestOver = contestPhase === 'over' || contestPhase === 'ended';
  // The card's "I'm in" pulses only while the card is on screen.
  const [ticketVisible, setTicketVisible] = useState(true);
  const ticketBottom = useRef(Number.POSITIVE_INFINITY);
  const onScroll = useCallback((e: NativeSyntheticEvent<NativeScrollEvent>) => {
    const next = e.nativeEvent.contentOffset.y < ticketBottom.current - 24;
    setTicketVisible(v => (v === next ? v : next));
  }, []);

  const onRefresh = useCallback(async () => {
    setRefreshing(true);
    setRefreshKey(k => k + 1);
    await Promise.all([daily.reload(), account ? refreshFriendsToday() : null]);
    setRefreshing(false);
  }, [daily]);

  // No photo today yet (or not loaded yet), for every account: the day's challenge comes first, then the friends bar,
  // the day's photos, the trip card and What's Hilads, then the rest. Once posted, the cards lead (owner, 2026-12-25;
  // features/today/order.ts, tested). Every block is a keyed sibling: switching the order moves them, never remounts them.
  const challengeFirst = !daily.data?.myProof;
  // Never posted (no first photo yet): no next-step card (step 1 = the challenge button above) and no "Add a friend
  // to start a streak" on Today, until the first photo (owner, 2026-12-25). The Passport's list stays complete.
  const steps = useNextStep().state;
  const firstTime = neverPosted(!!account, !!daily.data?.myProof, steps ? steps.photo : null);
  // The band above the challenge must not push its button below the fold on a small phone: the cover shrinks to the
  // room left (features/today/order.ts heroHeight, tested), only while the band shows and nothing is posted today.
  const [viewportH, setViewportH] = useState(0);
  const [awayH, setAwayH] = useState(0);
  const awayShowing = useAwayCardShowing() && !firstTime && challengeFirst;
  const heroRoom = awayShowing && viewportH > 0 && awayH > 0 ? viewportH - awayH - Space.xs - Space.lg - Space.md : null;
  const whats = !account || (!!daily.data && !daily.data.myProof && !daily.data.hasProof && !(daily.data.streak ?? 0));
  const blocks: Record<Exclude<TodayBlock, 'ticket'>, ReactNode> = {
    // Once posted today the played card carries the likes (2026-12-26): this card only before I post.
    likes:    account && challengeFirst ? <LikesCard key="likes" photoRemoved={daily.data?.myProof?.status === 'removed' || daily.data?.myProof?.status === 'rejected'} /> : null,
    nextStep: account && !firstTime ? <NextStepCard key="nextStep" /> : null,
    friends:  <TodayFriends key="friends" signedIn={!!account} suggestions={!firstTime} />,
    winner:   <WinnerCard key="winner" today={daily.data} />,
    // While you were away (2026-12-26): at the very top, above the challenge; never for an account that has never posted.
    away:     firstTime ? null : (
      <View key="away" onLayout={e => setAwayH(Math.round(e.nativeEvent.layout.height))}><WhileAwayCard /></View>
    ),
    results:  <ResultsCard key="results" />,
    // Notifications off, from the day after sign-up (2026-12-24): our own small ask, dismissible.
    push:     <PushAskTodayCard key="push" today={daily.data?.challenge?.date ?? null} />,
    // What's Hilads? (2026-12-19): a quiet link for a guest, or an account that hasn't played (no photo today, no streak).
    whats:    whats ? <WhatsHiladsLink key="whats" /> : null,
    // The campaign: while one runs, the full postcard or the slim strip; once ended, its winner below the day's photos.
    season:   <LaunchSeasonCard key="season" />,
    // A seasonal event's countdown (teaser days).
    teaser:   <SeasonalTeaser key="teaser" />,
    // Around the world today: one card per city (the mosaic), "See all"; yesterday's best on an empty day.
    countries: <TodayCountries key="countries" today={daily.data} data={countries} />,
  };
  const ticketBlock = (
      <View key="ticket" onLayout={e => { ticketBottom.current = e.nativeEvent.layout.y + e.nativeEvent.layout.height; }}>
        <TodayTicket data={daily.data} countries={countries} loading={daily.loading} error={daily.error} secondsLeft={daily.secondsLeft} visible={ticketVisible} onReload={daily.reload}
                     heroMax={heroRoom} />
        {/* The daily winner trial (2026-12-23): "Today's winner sets the challenge of [day]", for everyone. */}
        <WinnerTrialLine target={daily.data?.challenge?.winnerSets} />
      </View>
  );

  return (
    <SafeAreaView style={styles.container} edges={['top', 'left', 'right']}>
      {/* The header, fixed: the logo row, then the brand line (stays visible while scrolling). */}
      <View style={styles.header} testID="today-screen"><AppHeader /><BrandLine /></View>
      <ScrollView
        onLayout={e => setViewportH(Math.round(e.nativeEvent.layout.height))}
        contentContainerStyle={styles.content}
        onScroll={onScroll}
        scrollEventThrottle={100}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={colors.primary} colors={[colors.primary]}
                                        title={t('today.refreshing')} titleColor={colors.muted} />}
      >
        {/* Since you were away (one card at a time): unseen comments, likes and results, else
            yesterday's unread results on their own (never over the hero). */}
        {/* The day's winner (2026-12-22): their right to set a challenge, or their challenge live today. */}
        {/* Friends today (2026-12-23): who posted, the streaks for two; no friend yet, three suggestions. */}
        {/* Your next step (2026-12-24): accounts only, above the friends bar and the day's challenge. */}
        {/* Rate Hilads (2026-12-24): "N people loved your photo", the happy moment for the store's own review window. */}
        {/* The guest reminder card left on 2026-12-24 (1 tap for 84 views): the guest welcome screen replaces it (features/guestWelcome). */}
        {/* No photo today (2026-12-25, owner): the challenge first, its button visible without scrolling on a small phone,
            the cards right after it. Keyed siblings: switching the order moves them, never remounts them. */}
        {todayOrder(!challengeFirst, contestOver).map(b => (b === 'ticket' ? ticketBlock : blocks[b]))}
        {/* A quiet footer, set apart: your week (the streak, tomorrow's theme, the week strip, every past
            challenge). The city's chat lives in Hi now (the header icon, 2026-11-30). The hero and the
            world's photos above stay the screen's two beats. */}
        <View style={styles.footer}>
          <TodayWeek today={daily.data} />
        </View>
      </ScrollView>
      <StampCelebration progress={daily.data?.localPass} userId={account?.id ?? null} />
      <WinnerCelebration />
      <FirstLikeAsk />
    </SafeAreaView>
  );
}

/** "New here? What's Hilads?": one line under the hero, opens the explainer. */
function WhatsHiladsLink() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const router = useRouter();
  return (
    <Tappable style={styles.whats} accessibilityRole="link" testID="today-whats-hilads"
              onPress={() => router.push('/whats-hilads?source=today' as never)}>
      <Ionicons name="help-circle-outline" size={20} color={colors.primaryText} />
      <Text style={styles.whatsText}>{t('whatsHilads.todayEntry')}</Text>
      <Ionicons name="chevron-forward" size={16} color={colors.primaryText} />
    </Tappable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container: { flex: 1, backgroundColor: c.bg },
  header:    { paddingHorizontal: Spacing.md, backgroundColor: c.bg },
  content:   { paddingHorizontal: Spacing.md, paddingTop: Space.xs, paddingBottom: Spacing.xl, gap: Space.lg },
  footer:    { gap: Space.md, marginTop: Space.lg },
  whats:     { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.xs, minHeight: 44, marginTop: -Space.sm },
  whatsText: { ...Type.caption, fontSize: 15, fontWeight: '700', color: c.primaryText, flexShrink: 1 },
});
