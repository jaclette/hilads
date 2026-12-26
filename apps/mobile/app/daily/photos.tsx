import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  ActivityIndicator, Animated, Dimensions, FlatList, Keyboard, Pressable, Text, TouchableOpacity, View, StyleSheet,
  type ListViewToken as ViewToken,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { prefetchProof, takeHandedChallenge, takeHandedList, takeHandedProof } from '@/lib/prefetch';
import { LinearGradient } from 'expo-linear-gradient';
import { Ionicons } from '@expo/vector-icons';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { fetchDailyProof, fetchDailyTodayProofs } from '@/api/daily';
import { track } from '@/services/analytics';
import { localizeCityName, shortCityName } from '@/i18n/cityName';
import { canAccessProfile } from '@/lib/profileAccess';
import { goBack } from '@/lib/nav';
import { Avatar, Button, DualPhoto, IconButton, ModeLabel, PhotoTime } from '@/ui';
import { usePhotoZoom } from '@/ui/usePhotoZoom';
import { GestureDetector } from 'react-native-gesture-handler';
import { selfieOf } from '@/features/daily/selfie';
import { Confetti, FlagSticker, onFillOf, themeColor } from '@/ui/joy';
import { AnswerChip } from '@/features/compare/AnswerChip';
import { answerText, captionRepeatsAnswer } from '@/features/compare/format';
import { HoldText, useTextMenu } from '@/features/chat/TextMenu';
import { TranslateLink } from '@/features/chat/TranslateLink';
import { seedProofs } from '@/features/daily/votes';
import { flushSeen, markSeen } from '@/features/daily/seen';
import { lastCountries } from '@/features/today/useTodayCountries';
import { rankCountryProofs } from '@/features/daily/countryOrder';
import { CommentButton } from '@/features/daily/CommentButton';
import { COMMENT_BAR_H, StoryCommentBar } from '@/features/daily/StoryCommentBar';
import { ReactionsHost } from '@/features/chat/ReactionsSheet';
import { commentsTargetOf, openPhotoComments, PhotoCommentsHost } from '@/features/daily/PhotoCommentsSheet';
import { PhotoCredit } from '@/features/map/PhotoCredit';
import { useCastVote } from '@/features/daily/DailyVoteButton';
import { LikesHost, openLikes, setNewLikers } from '@/features/daily/DailyVotersSheet';
import { takeHandedLikes } from '@/features/daily/openFeed';
import { LikeCount } from '@/features/daily/LikeCount';
import { LocalPassBadge } from '@/features/daily/LocalPassBadge';
import { proofShare, type ShareContent } from '@/features/share/content';
import { ShareSheet } from '@/features/share/ShareSheet';
import { useDailyToday, useHere } from '@/hooks/useDaily';
import type { DailyProof } from '@/types';
import { SeasonalScope } from '@/features/event/SeasonalArt';
import { askReportPhoto } from '@/features/daily/reportPhoto';

type Tab = 'world' | 'city';
type Item = { kind: 'photo'; proof: DailyProof } | { kind: 'end' };

const LIMIT = 60;
/** Two taps closer than this are a double tap (a vote). */
const DOUBLE_TAP_MS = 280;
// Dark in both themes, like every photo viewer (fixed photo tokens).
const SHADE_TOP = ['rgba(0,0,0,0.55)', 'rgba(0,0,0,0)'] as const;
const SHADE_BOTTOM = ['rgba(0,0,0,0)', 'rgba(0,0,0,0.55)', 'rgba(0,0,0,0.9)'] as const;
// The selected tab's ink on its white fill: fixed, else a dark theme (Halloween) writes off-white on white.
const TAB_ON_INK = '#2A1C13';

/**
 * Today's photos: what everyone posted today, one full-screen photo at a
 * time, newest first; swipe up for the next. World or my city on top, today's
 * challenge as a pill under them. Each photo: its player (a tap opens the
 * profile), city and flag, answer, caption and place; a big heart to vote
 * (a double tap on the photo votes too, with a heart burst; the first vote of
 * the visit throws confetti) and Share. The end: "Your turn" when I haven't
 * played. `proof` (the new-photo and first-vote pushes) opens on that photo,
 * the others follow; `country` (Today's stories row, a mosaic tile) plays that
 * country's photos best first, then the next countries' (Today's order), like a story.
 * Each photo shown counts as seen (the story rings).
 */
// A seasonal event's live look (Halloween...) re-colors the screen.
export default function PhotosScreen() {
  return <SeasonalScope><PhotosScreenContent /></SeasonalScope>;
}

function PhotosScreenContent() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const insets = useSafeAreaInsets();
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account, identity, city } = useApp();
  const guestId = account ? null : identity?.guestId ?? null;
  const { proof: pinnedId, source, tab: tabParam, country, list: listKey, share: shareParam, comment: commentParam, voters: votersParam, likes: likesParam } =
    useLocalSearchParams<{ proof?: string; source?: string; tab?: string; country?: string; list?: string; share?: string; comment?: string; voters?: string; likes?: string }>();
  // A handed list (openPhotoFeed: a ranking, a day's or a profile's photos…): played in its order,
  // opening on the tapped photo (the ones before it a scroll up), no tabs; with its challenge when
  // it isn't today's (Share).
  const [ranked] = useState<DailyProof[] | null>(() => takeHandedList(listKey));
  const [handedChallenge] = useState(() => takeHandedChallenge(listKey));
  // From the likes card (2026-12-25): my photo, its new likers first in the likes list, and "Say thanks to…".
  const [handedLikes] = useState(() => (likesParam === '1' ? takeHandedLikes(listKey) : null));
  const [focusComment, setFocusComment] = useState(0);
  const rankedStart = ranked ? Math.max(0, ranked.findIndex(p => p.id === pinnedId)) : 0;
  const today = useDailyToday(city?.channelId).data;
  const here = useHere();
  const challenge = today?.challenge ?? null;
  const cityId = today?.city?.id ?? null;
  const cityName = today?.city?.name ? shortCityName(today.city.name) : null;

  const [tab, setTab] = useState<Tab>(tabParam === 'city' ? 'city' : 'world');
  const [proofs, setProofs] = useState<DailyProof[] | null>(null);
  // Opened from a grid: the tapped photo is there from the first frame (the feed loads under it).
  const [pinned, setPinned] = useState<DailyProof | null>(() => takeHandedProof(pinnedId));
  const [failed, setFailed] = useState(false);
  const [height, setHeight] = useState(() => Dimensions.get('window').height);
  const [index, setIndex] = useState(rankedStart);
  const [composing, setComposing] = useState(false);
  const [share, setShare] = useState<ShareContent | null>(null);
  const [confetti, setConfetti] = useState(false);
  const voted = useRef(false);
  // A photo is pinch-zoomed: the feed holds still and its overlays hide.
  const [zooming, setZooming] = useState(false);
  const list = useRef<FlatList<Item>>(null);
  const seen = useRef(new Set<string>());

  useEffect(() => {
    track('daily_photos_opened', { source: source ?? 'today', pinned: !!pinnedId, country: country ?? null });
    if (handedLikes && pinnedId) setNewLikers(pinnedId, handedLikes.newIds);
    return () => { flushSeen(); if (handedLikes) setNewLikers(null); };
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  // The push's photo leads; one from another day opens on its own challenge instead.
  useEffect(() => {
    if (!pinnedId || ranked) return;   // a handed list already holds it (any day)
    fetchDailyProof(pinnedId).then(p => {
      if (challenge && p.date !== challenge.date) {
        router.replace(`/daily/${p.date}?source=push&proof=${encodeURIComponent(p.id)}` as never);
        return;
      }
      seedProofs([p], true);
      setPinned(p);
    }).catch(() => {});
  }, [pinnedId, challenge?.date]); // eslint-disable-line react-hooks/exhaustive-deps

  const load = useCallback(async () => {
    setFailed(false);
    if (ranked) { setProofs(ranked); return; }
    try {
      const res = await fetchDailyTodayProofs({ scope: tab, cityId: tab === 'city' ? cityId : null, guestId, order: 'new', limit: LIMIT });
      // A city with no photo yet falls back to World on the server: here it's an empty city.
      const items = tab === 'city' && res.scope !== 'city' ? [] : res.proofs.filter(p => !p.suggestion);
      seedProofs(items, challenge?.isActive ?? true);
      setProofs(items);
    } catch {
      setFailed(true);
    }
  }, [tab, cityId, guestId, challenge?.isActive, ranked]);
  useEffect(() => { setProofs(null); load(); }, [load]);

  // A country's story (Today's stories row, a mosaic tile): its photos best first (its top photo
  // leading, rankCountryProofs), then the next countries' the same way, in Today's order.
  const story = useMemo(() => {
    const groups = country ? lastCountries()?.items ?? [] : [];
    const at = groups.findIndex(g => g.country === country);
    if (at < 0 || !proofs) return null;
    const byId = new Map(proofs.map(p => [p.id, p]));
    const ids = [...groups.slice(at), ...groups.slice(0, at)].flatMap(g =>
      rankCountryProofs(g.ids.map(id => byId.get(id)).filter((p): p is DailyProof => !!p), g.top.id).map(p => p.id));
    return new Map(ids.map((id, i) => [id, i]));
  }, [country, proofs]);

  const items: Item[] = useMemo(() => {
    if (ranked) return [...ranked.map(p => ({ kind: 'photo' as const, proof: p })), { kind: 'end' as const }];
    if (proofs === null) return pinned ? [{ kind: 'photo' as const, proof: pinned }] : [];
    if (story && tab === 'world') {
      // Photos posted since Today loaded follow the story.
      const ordered = [...(proofs ?? [])].sort((a, b) => (story.get(a.id) ?? 1e9) - (story.get(b.id) ?? 1e9));
      return [...ordered.map(p => ({ kind: 'photo' as const, proof: p })), { kind: 'end' as const }];
    }
    const rest = (proofs ?? []).filter(p => p.id !== pinned?.id);
    const photos = pinned && tab === 'world' ? [pinned, ...rest] : pinned && pinned.city?.id === cityId ? [pinned, ...rest] : rest;
    return [...photos.map(p => ({ kind: 'photo' as const, proof: p })), { kind: 'end' as const }];
  }, [proofs, pinned, tab, cityId, story, ranked]);

  // A photo's challenge for Share: today's, or the handed list's (another day's).
  const shareChallengeOf = (p: DailyProof) => (challenge && p.challengeId === challenge.id ? challenge
    : handedChallenge && p.challengeId === handedChallenge.id ? handedChallenge : null);
  // ?share=1 (yesterday's podium, "Share"): the share sheet on the start photo at once; ?comment=<id>
  // (a comment notification): its comments, on that comment.
  const startOpened = useRef(false);
  useEffect(() => {
    if (startOpened.current || !ranked) return;
    const start = ranked[rankedStart];
    if (!start) return;
    startOpened.current = true;
    const c = shareChallengeOf(start);
    if (shareParam === '1' && c) setShare(proofShare(start, c));
    if (commentParam !== undefined) setTimeout(() => openPhotoComments(commentsTargetOf(start, Number(commentParam) || null)), 450);
    // ?voters=1 (several people liked it): "Who voted" over the photo at once.
    else if (votersParam === '1') setTimeout(() => openLikes(start.id, 'notification', !!start.isMine), 450);
  }, [challenge?.id]); // eslint-disable-line react-hooks/exhaustive-deps

  const switchTab = (next: Tab) => {
    if (next === tab) return;
    track('daily_photos_tab', { tab: next });
    setTab(next);
    setIndex(0);
    list.current?.scrollToOffset({ offset: 0, animated: false });
  };

  const onViewable = useRef(({ viewableItems }: { viewableItems: (ViewToken & { item: Item })[] }) => {
    const first = viewableItems[0];
    if (first?.index != null) setIndex(first.index);
  }).current;

  // Tracking each photo once, and preloading the next two.
  useEffect(() => {
    const item = items[index];
    if (item?.kind === 'photo' && !seen.current.has(item.proof.id)) {
      seen.current.add(item.proof.id);
      markSeen(item.proof.id, !!account);   // Today's story ring turns neutral once a country is all seen
      track('daily_photos_viewed', { index, city: item.proof.city?.name ?? null, tab });
    }
    // The size the viewer shows (DualPhoto's medium, not the original), and the selfie.
    items.slice(index + 1, index + 3).forEach(i => { if (i.kind === 'photo') prefetchProof(i.proof); });
  }, [index, items]); // eslint-disable-line react-hooks/exhaustive-deps

  const openProfile = (userId: string) => {
    if (!canAccessProfile(account)) { router.push('/auth-gate?reason=view_profile' as never); return; }
    router.push(`/user/${userId}` as never);
  };
  const onVoted = () => {
    if (voted.current) return;
    voted.current = true;
    setConfetti(true);
    setTimeout(() => setConfetti(false), 1600);
  };
  const play = () => {
    goBack();
    router.push((account ? '/daily/proof' : '/auth-gate?reason=daily_proof&returnTo=%2Fdaily%2Fproof') as never);
  };

  const pill = challenge ? themeColor(challenge.special ? 'special' : challenge.theme?.key) : null;
  const canPlay = !!challenge?.isActive && !today?.myProof;
  const photoCount = items.length - 1;
  // The inline comment bar, for the photo on screen; typing: the feed holds still, the photo dims.
  const currentItem = items[index];
  const barProof = currentItem?.kind === 'photo' && currentItem.proof.status === 'approved' ? currentItem.proof : null;

  return (
    <View style={styles.wrap} onLayout={e => setHeight(e.nativeEvent.layout.height)} testID="daily-photos">
      {height > 0 && (proofs !== null || !!pinned) && (
        <FlatList
          ref={list}
          data={items}
          keyExtractor={(it, i) => (it.kind === 'photo' ? it.proof.id : `end-${i}`)}
          pagingEnabled
          scrollEnabled={!composing && !zooming}
          showsVerticalScrollIndicator={false}
          decelerationRate="fast"
          getItemLayout={(_, i) => ({ length: height, offset: height * i, index: i })}
          initialScrollIndex={rankedStart}
          onViewableItemsChanged={onViewable}
          viewabilityConfig={{ itemVisiblePercentThreshold: 60 }}
          windowSize={3}
          initialNumToRender={2}
          maxToRenderPerBatch={2}
          renderItem={({ item, index: i }) => item.kind === 'photo' ? (
            <Slide proof={item.proof} height={height} first={i === 0 && photoCount > 1}
                   insetBottom={insets.bottom + (item.proof.status === 'approved' ? COMMENT_BAR_H : 0)}
                   onProfile={openProfile} onVoted={onVoted} onZoom={setZooming}
                   thanks={handedLikes?.thanks && item.proof.id === pinnedId && item.proof.status === 'approved' ? handedLikes.thanks : null}
                   onThanks={() => { track('likes_thanks_tapped', { others: handedLikes?.thanks?.others ?? 0 }); setFocusComment(n => n + 1); }}
                   onShare={shareChallengeOf(item.proof) ? () => setShare(proofShare(item.proof, shareChallengeOf(item.proof)!)) : null} />
          ) : (
            <End height={height} empty={photoCount === 0} tab={tab} cityName={cityName}
                 playLabel={canPlay ? (here?.name ? t('ctaAnswer', { city: shortCityName(here.name) }) : t('ctaAnswerNoCity')) : null}
                 onPlay={play} onClose={goBack} />
          )}
        />
      )}
      {composing && <Pressable style={[StyleSheet.absoluteFill, styles.dim]} onPress={() => Keyboard.dismiss()} accessibilityRole="button" accessibilityLabel={t('back')} />}
      {barProof && height > 0 && (
        <View style={[StyleSheet.absoluteFill, zooming && styles.hidden]} pointerEvents={zooming ? 'none' : 'box-none'}>
          <StoryCommentBar key={barProof.id} proof={barProof} onComposing={setComposing} focusKey={barProof.id === pinnedId ? focusComment : 0} />
        </View>
      )}
      {((proofs === null && !pinned) || height === 0) && (
        <View style={[StyleSheet.absoluteFill, styles.center]}>
          {failed ? (
            <View style={styles.centerBox}>
              <Text style={styles.endBody}>{t('loadFailed')}</Text>
              <Button label={t('place.retry')} onPress={load} />
            </View>
          ) : <ActivityIndicator color={colors.white} />}
        </View>
      )}

      {/* On top: close, World / my city, and today's challenge as a pill (hidden while a photo is zoomed). */}
      <LinearGradient colors={SHADE_TOP} style={[styles.shadeTop, zooming && styles.hidden]} pointerEvents="none" />
      <View style={[styles.top, { paddingTop: insets.top + 6 }, zooming && styles.hidden]} pointerEvents={zooming ? 'none' : 'box-none'}>
        <View style={styles.head}>
          <IconButton icon="close" tone="onPhoto" onPress={goBack} label={t('back')} testID="photos-close" />
          <View style={styles.tabs}>
            {!ranked && <TabPill label={t('feed.world')} icon="earth" on={tab === 'world'} onPress={() => switchTab('world')} />}
            {!ranked && !!cityName && (
              <TabPill label={cityName} country={today?.city?.country ?? null} on={tab === 'city'} onPress={() => switchTab('city')} />
            )}
          </View>
          <View style={styles.headSide} />
        </View>
        {challenge && pill && !ranked && (
          <TouchableOpacity style={[styles.pill, { backgroundColor: pill.fill }]} activeOpacity={0.85} accessibilityRole="button"
                            onPress={() => { track('daily_photos_challenge_opened', {}); router.push('/daily/today?source=photos' as never); }}>
            <Text style={[styles.pillText, { color: onFillOf(pill.fill) }]} numberOfLines={1}>
              {challenge.compare?.question ?? challenge.text}
            </Text>
            <Ionicons name="chevron-forward" size={14} color={onFillOf(pill.fill)} />
          </TouchableOpacity>
        )}
      </View>

      <Confetti run={confetti} count={36} />
      {/* Who liked a photo: its own layer inside this native modal, as the comments. */}
      <LikesHost />
      <ReactionsHost />
      <ShareSheet content={share} source="photos" onClose={() => setShare(null)} />
      {/* A native full-screen modal: comments open in its own layer. */}
      <PhotoCommentsHost />
    </View>
  );
}

function TabPill({ label, icon, country, on, onPress }: {
  label: string; icon?: keyof typeof Ionicons.glyphMap; country?: string | null; on: boolean; onPress: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  return (
    <TouchableOpacity style={[styles.tab, on && styles.tabOn]} onPress={onPress} accessibilityRole="tab" accessibilityState={{ selected: on }}>
      {icon ? <Ionicons name={icon} size={15} color={on ? TAB_ON_INK : colors.white} /> : <FlagSticker country={country} size={16} />}
      <Text style={[styles.tabText, on && styles.tabTextOn]} numberOfLines={1}>{label}</Text>
    </TouchableOpacity>
  );
}

/** One photo, full screen: the photo (blurred around it), its player and answer, the heart and Share. */
function Slide({ proof, height, first, insetBottom, onProfile, onVoted, onShare, onZoom, thanks = null, onThanks }: {
  proof: DailyProof; height: number; first: boolean; insetBottom: number;
  onProfile: (id: string) => void; onVoted: () => void; onShare: (() => void) | null;
  onZoom: (zooming: boolean) => void;
  thanks?: { name: string; others: number } | null; onThanks?: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const { identity, account } = useApp();
  // The selfie inset sits below the feed's tabs.
  const insetTop = useSafeAreaInsets().top + 64;
  const { state, canVote, voteLabel, press } = useCastVote({
    proofId: proof.id, date: proof.date, cityName: proof.city?.name ?? null, cityId: proof.city?.id ?? null, source: 'photos',
  });
  // Long-press on the answer or the caption: Translate + Copy (2026-12-21).
  const menu = useTextMenu('feed');
  const mine = !!state?.isMine || proof.user.id === account?.id;
  const answer = proof.answer && !proof.backHome ? proof.answer : null;
  const lastTap = useRef(0);
  const burst = useRef(new Animated.Value(0)).current;
  const pop = useRef(new Animated.Value(1)).current;
  const name = proof.user.displayName || proof.user.username || '';
  // A neighbourhood photo has no place by design: "Around here", never a spot's name.
  const around = !proof.spot && !proof.place && proof.locationPrecision === 'area';
  const title = proof.spot?.name ?? proof.place?.name ?? (around ? t('map.aroundHere') : null);
  // Pinch-to-zoom on the big picture (springs back on release); the feed and its overlays wait meanwhile.
  const zoom = usePhotoZoom();
  useEffect(() => { onZoom(zoom.zooming); }, [zoom.zooming]); // eslint-disable-line react-hooks/exhaustive-deps

  const celebrate = () => {
    burst.setValue(0);
    Animated.timing(burst, { toValue: 1, duration: 750, useNativeDriver: true }).start();
    pop.setValue(0.6);
    Animated.spring(pop, { toValue: 1, friction: 3, useNativeDriver: true }).start();
  };
  const vote = async (withdraw: boolean) => {
    // My own photo: the heart can't like it, it lists who did (as before).
    if (state?.isMine) { if (state.voteCount > 0) openLikes(proof.id, 'viewer', true); return; }
    const wasVoted = !!state?.myVote;
    if (!wasVoted) celebrate();
    const ok = await press({ withdraw });
    if (ok && !wasVoted) onVoted();
  };
  const onTap = () => {
    const now = Date.now();
    if (now - lastTap.current < DOUBLE_TAP_MS) {
      lastTap.current = 0;
      if (canVote && !state?.myVote) vote(false);
      else if (state?.myVote) celebrate();
      return;
    }
    lastTap.current = now;
  };

  return (
    <GestureDetector gesture={zoom.gesture}>
    <View style={{ height }} onLayout={zoom.onLayout}>
      {/* The picture whole over a blurred copy of itself (DualPhoto fit="screen"), the photo or the selfie swapped big. */}
      <Pressable style={StyleSheet.absoluteFill} onPress={onTap} accessibilityRole="image"
                 accessibilityLabel={[name, proof.city?.name, title, t('a11y.likes', { count: state?.voteCount ?? proof.voteCount })].filter(Boolean).join(', ')} accessibilityHint={t('feed.doubleTap')}>
        <DualPhoto main={{ uri: proof.photoUrl, thumb: proof.thumbUrl, hash: proof.thumbHash }} selfie={selfieOf(proof)} style={StyleSheet.absoluteFill}
                   fit="screen" zoomStyle={zoom.style} sharp={zoom.zooming} insetTop={insetTop} />
      </Pressable>
      <Animated.View pointerEvents="none" style={[styles.burst, {
        opacity: burst.interpolate({ inputRange: [0, 0.15, 0.7, 1], outputRange: [0, 1, 1, 0] }),
        transform: [{ scale: burst.interpolate({ inputRange: [0, 0.3, 1], outputRange: [0.4, 1.15, 1.35] }) }],
      }]}>
        <Ionicons name="heart" size={120} color={colors.primary} />
      </Animated.View>
      <LinearGradient colors={SHADE_BOTTOM} style={[styles.shadeBottom, zoom.zooming && styles.hidden]} pointerEvents="none" />

      <View style={[styles.bottom, { paddingBottom: insetBottom + 18 }, zoom.zooming && styles.hidden]} pointerEvents={zoom.zooming ? 'none' : 'box-none'}>
        <View style={styles.info} pointerEvents="box-none">
          {/* Posted at, on the city's clock: above the author (the photo's bottom-left is under this block). */}
          <PhotoTime time={proof.localTime} style={styles.timeInline} />
          <TouchableOpacity style={styles.who} onPress={() => onProfile(proof.user.id)} accessibilityRole="button" hitSlop={6}>
            <Avatar uri={proof.user.photoUrl} name={name} size={40} ring />
            <View style={styles.flex}>
              <View style={styles.nameRow}>
                <Text style={styles.name} numberOfLines={1}>{name}</Text>
                {proof.user.localPass && <LocalPassBadge onDark />}
              </View>
              {!!proof.city?.name && (
                <View style={styles.cityRow}>
                  <FlagSticker country={proof.city.country} size={16} />
                  <Text style={styles.city} numberOfLines={1}>{localizeCityName(proof.city.name)}</Text>
                  <ModeLabel mode={proof.isLocal ? 'local' : 'traveler'} label={proof.isLocal ? t('local') : t('traveler')} />
                </View>
              )}
            </View>
          </TouchableOpacity>
          {answer && (
            <>
              <HoldText onHold={() => menu.open(answerText(answer, i18n.language), 'answer')} style={styles.holdChip} testID="photos-answer">
                <AnswerChip answer={answer} onDark />
              </HoldText>
              {/* The answer is what the player typed (a text answer): the same Translate as the caption. */}
              {answer.type === 'text' && !proof.suggestion && <TranslateLink text={String(answer.value)} mine={mine} place="photo_answer" ink />}
            </>
          )}
          {/* A Hilads suggestion (a real place we picked): its photo credit. */}
          {proof.suggestion && !!proof.credit && <PhotoCredit by={null} credit={proof.credit} url={proof.creditUrl} overlay />}
          {!!proof.caption && !captionRepeatsAnswer(proof.caption, proof.backHome ? null : proof.answer, i18n.language) && (
            <>
              <HoldText onHold={() => menu.open(proof.caption, 'caption')} testID="photos-caption">
                <Text style={styles.caption} numberOfLines={3}>{proof.caption}</Text>
              </HoldText>
              {!proof.suggestion && <TranslateLink text={proof.caption} mine={mine} place="caption" ink />}
            </>
          )}
          {!!title && (
            <View style={styles.placeRow}>
              <Ionicons name={around ? 'ellipse-outline' : 'location'} size={14} color={colors.white} />
              <Text style={styles.place} numberOfLines={1}>{title}</Text>
            </View>
          )}
          {/* "Say thanks to [name] and N others" (the likes card, 2026-12-25): opens the comment field, nothing is sent. */}
          {!!thanks && (
            <TouchableOpacity style={styles.thanks} onPress={onThanks} accessibilityRole="button" testID="photos-thanks">
              <Ionicons name="chatbubble-ellipses-outline" size={16} color={colors.white} />
              <Text style={styles.thanksText} numberOfLines={1}>
                {thanks.others > 0 ? t('likesCard.thanksMany', { name: thanks.name, count: thanks.others }) : t('likesCard.thanks1', { name: thanks.name })}
              </Text>
            </TouchableOpacity>
          )}
          {first && (
            <View style={styles.hint}>
              <Ionicons name="chevron-up" size={16} color={colors.white} />
              <Text style={styles.hintText}>{t('feed.swipe')}</Text>
            </View>
          )}
        </View>

        {menu.sheet}
        {/* The actions column: the heart (with its count), the comments and Share. */}
        <View style={styles.actions}>
          {proof.status === 'approved' && (
            <TouchableOpacity onPress={() => vote(true)} accessibilityRole="button" testID="photos-vote"
                              disabled={!state || (!!state && !canVote && !state.isMine)}
                              accessibilityState={{ selected: !!state?.myVote }}
                              accessibilityLabel={state?.isMine ? t('vote.votersTitle') : state?.myVote ? t('vote.withdraw') : voteLabel}>
              <Animated.View style={[styles.heart, state?.myVote && styles.heartOn, { transform: [{ scale: pop }] }]}>
                <Ionicons name={state?.myVote || state?.isMine ? 'heart' : 'heart-outline'} size={30}
                          color={state?.myVote ? colors.white : colors.white} />
              </Animated.View>
            </TouchableOpacity>
          )}
          {/* The count: its own 44 pt target under the heart (never overlapping it), who liked it. */}
          {proof.status === 'approved' && (
            <LikeCount proofId={proof.id} count={state?.voteCount ?? proof.voteCount} surface="viewer" own={!!state?.isMine}
                       style={styles.countBox} testID="photos-likes">
              <Text style={styles.count}>{state?.voteCount ?? proof.voteCount}</Text>
            </LikeCount>
          )}
          {proof.status === 'approved' && <CommentButton target={commentsTargetOf(proof)} variant="side" />}
          {onShare && (
            <TouchableOpacity onPress={onShare} accessibilityRole="button" accessibilityLabel={t('share.shareProof')}>
              <View style={styles.heart}><Ionicons name="paper-plane" size={24} color={colors.white} /></View>
            </TouchableOpacity>
          )}
          {/* Report: someone else's photo (the web's flag). */}
          {proof.status === 'approved' && !state?.isMine && proof.user.id !== account?.id && (
            <TouchableOpacity onPress={() => askReportPhoto('daily', proof.id, account ? null : identity?.guestId)}
                              accessibilityRole="button" accessibilityLabel={t('report.title')} testID="photos-report">
              <View style={styles.flagBtn}><Ionicons name="flag-outline" size={20} color={colors.white} /></View>
            </TouchableOpacity>
          )}
        </View>
      </View>
    </View>
    </GestureDetector>
  );
}

/** The last page: everyone seen (or nobody yet), then "Your turn" when I haven't played. */
function End({ height, empty, tab, cityName, playLabel, onPlay, onClose }: {
  height: number; empty: boolean; tab: Tab; cityName: string | null; playLabel: string | null; onPlay: () => void; onClose: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('daily');
  const title = empty
    ? (tab === 'city' && cityName ? t('feed.emptyCity', { city: cityName }) : t('feed.emptyWorld'))
    : t('feed.endTitle');
  return (
    <View style={[styles.end, { height }]}>
      <Text style={styles.endEmoji}>{empty ? '📸' : '🎉'}</Text>
      <Text style={styles.endTitle}>{title}</Text>
      <Text style={styles.endBody}>{playLabel ? t('feed.endPlay') : t('feed.endBody')}</Text>
      <View style={styles.endActions}>
        {playLabel && <Button icon="camera-outline" label={playLabel} onPress={onPlay} />}
        <Button variant="secondary" label={t('feed.backToday')} onPress={onClose} />
      </View>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  dim:         { backgroundColor: 'rgba(0,0,0,0.35)' },
  wrap:        { flex: 1, backgroundColor: c.photoScrim },
  flex:        { flex: 1 },
  center:      { alignItems: 'center', justifyContent: 'center' },
  centerBox:   { alignItems: 'center', gap: Space.md, paddingHorizontal: Space.xl },
  shadeTop:    { position: 'absolute', top: 0, left: 0, right: 0, height: 170 },
  shadeBottom: { position: 'absolute', bottom: 0, left: 0, right: 0, height: '45%' },
  hidden:      { opacity: 0 },
  top:         { position: 'absolute', top: 0, left: 0, right: 0, paddingHorizontal: Space.md, gap: Space.md },
  head:        { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  headSide:    { width: 44 },
  tabs:        { flex: 1, flexDirection: 'row', justifyContent: 'center', gap: Space.sm },
  tab:         { flexDirection: 'row', alignItems: 'center', gap: Space.sm, maxWidth: 160, height: 36, paddingHorizontal: Space.lg, borderRadius: 18, backgroundColor: c.photoControl },
  tabOn:       { backgroundColor: c.white },
  tabText:     { flexShrink: 1, fontSize: FontSizes.sm, fontWeight: '800', color: c.white },
  tabTextOn:   { color: TAB_ON_INK },
  pill:        { alignSelf: 'center', flexDirection: 'row', alignItems: 'center', gap: Space.xs, maxWidth: '92%', paddingHorizontal: Space.lg, paddingVertical: Space.sm, borderRadius: 999 },
  pillText:    { flexShrink: 1, fontSize: FontSizes.sm, fontWeight: '800' },
  burst:       { position: 'absolute', top: 0, bottom: 0, left: 0, right: 0, alignItems: 'center', justifyContent: 'center' },
  bottom:      { position: 'absolute', left: 0, right: 0, bottom: 0, flexDirection: 'row', alignItems: 'flex-end', gap: Space.md, paddingHorizontal: Space.lg },
  info:        { flex: 1, gap: Space.sm },
  timeInline:  { position: 'relative', left: 0, bottom: 0, alignSelf: 'flex-start' },
  who:         { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  nameRow:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  name:        { flexShrink: 1, fontSize: FontSizes.lg, fontWeight: '800', color: c.white },
  cityRow:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, marginTop: Space.xxs },
  city:        { flexShrink: 1, fontSize: FontSizes.sm, fontWeight: '700', color: c.white },
  holdChip:    { alignSelf: 'flex-start', maxWidth: '100%' },
  caption:     { fontSize: FontSizes.md, fontWeight: '500', color: c.white },
  placeRow:    { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  place:       { flexShrink: 1, fontSize: FontSizes.sm, fontWeight: '700', color: c.white },
  thanks:      { flexDirection: 'row', alignItems: 'center', gap: Space.xs, alignSelf: 'flex-start', marginTop: Space.sm, minHeight: 44,
                 paddingHorizontal: Space.md, borderRadius: 999, backgroundColor: 'rgba(0,0,0,0.45)', borderWidth: 1, borderColor: 'rgba(255,255,255,0.35)' },
  thanksText:  { fontSize: FontSizes.sm, fontWeight: '700', color: c.white, flexShrink: 1 },
  hint:        { flexDirection: 'row', alignItems: 'center', gap: Space.xs, alignSelf: 'center', marginTop: Space.xs },
  hintText:    { fontSize: FontSizes.xs, fontWeight: '700', color: c.onCaramelMuted },
  actions:     { alignItems: 'center', gap: 18, paddingBottom: Space.sm },
  heart:       { width: 56, height: 56, borderRadius: 28, alignItems: 'center', justifyContent: 'center', backgroundColor: c.photoControl },
  flagBtn:     { width: 44, height: 44, borderRadius: 22, alignItems: 'center', justifyContent: 'center', backgroundColor: c.photoControl, alignSelf: 'center' },
  heartOn:     { backgroundColor: c.primary },
  countBox:    { minWidth: 56, minHeight: 44, marginTop: -14, alignItems: 'center', justifyContent: 'center' },
  count:       { textAlign: 'center', fontSize: FontSizes.sm, fontWeight: '800', color: c.white },
  end:         { alignItems: 'center', justifyContent: 'center', paddingHorizontal: 28, gap: Space.md },
  endEmoji:    { fontSize: 56 },
  endTitle:    { fontSize: FontSizes.xxl, fontWeight: '800', color: c.white, textAlign: 'center' },
  endBody:     { fontSize: FontSizes.md, fontWeight: '500', color: c.onCaramelMuted, textAlign: 'center' },
  endActions:  { alignSelf: 'stretch', gap: Space.sm, marginTop: Space.lg },
});
