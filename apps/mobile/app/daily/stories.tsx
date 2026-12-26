import { useEffect, useMemo, useRef, useState } from 'react';
import {
  AccessibilityInfo, ActivityIndicator, Animated, Easing, Keyboard, PanResponder, Pressable, Text, TouchableOpacity, View, StyleSheet,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { GestureDetector } from 'react-native-gesture-handler';
import { LinearGradient } from 'expo-linear-gradient';
import { Ionicons } from '@expo/vector-icons';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { fetchDailyProofsByIds, fetchDailyTodayCountries } from '@/api/daily';
import { track } from '@/services/analytics';
import { localizeCityName } from '@/i18n/cityName';
import { canAccessProfile } from '@/lib/profileAccess';
import { goBack } from '@/lib/nav';
import { Avatar, DualPhoto, IconButton, PhotoTime } from '@/ui';
import { usePhotoZoom } from '@/ui/usePhotoZoom';
import { selfieOf } from '@/features/daily/selfie';
import { prefetchProof } from '@/lib/prefetch';
import { FlagSticker , themeColor } from '@/ui/joy';
import { AnswerChip } from '@/features/compare/AnswerChip';
import { captionRepeatsAnswer } from '@/features/compare/format';
import { TranslateLink } from '@/features/chat/TranslateLink';
import { HoldText, useTextMenu } from '@/features/chat/TextMenu';
import { answerText } from '@/features/compare/format';
import { seedProofs } from '@/features/daily/votes';
import { flushSeen, markSeen } from '@/features/daily/seen';
import { useCastVote } from '@/features/daily/DailyVoteButton';
import { LikesHost, openLikes, useLikesOpen } from '@/features/daily/DailyVotersSheet';
import { LikeCount } from '@/features/daily/LikeCount';
import { LocalPassBadge } from '@/features/daily/LocalPassBadge';
import { CommentButton } from '@/features/daily/CommentButton';
import { askReportPhoto } from '@/features/daily/reportPhoto';
import { commentsTargetOf, PhotoCommentsHost, useCommentsOpen } from '@/features/daily/PhotoCommentsSheet';
import { COMMENT_BAR_H, StoryCommentBar } from '@/features/daily/StoryCommentBar';
import { ReactionsHost } from '@/features/chat/ReactionsSheet';
import { lastCountries, todayCities } from '@/features/today/useTodayCountries';
import { cachedPileProof } from '@/features/today/TodayCountries';
import { SeasonalScope } from '@/features/event/SeasonalArt';
import { getLastToday } from '@/hooks/useDaily';
import { proofShare, type ShareContent } from '@/features/share/content';
import { ShareSheet } from '@/features/share/ShareSheet';
import * as Haptics from 'expo-haptics';
import type { DailyCityGroup, DailyProof } from '@/types';

/** How long a photo stays before the next one (no auto-advance with reduce motion). */
const PHOTO_MS = 5000;
const DOUBLE_TAP_MS = 280;
// Dark in both themes, like every photo viewer (fixed photo tokens).
const SHADE_TOP = ['rgba(0,0,0,0.55)', 'rgba(0,0,0,0)'] as const;
const SHADE_BOTTOM = ['rgba(0,0,0,0)', 'rgba(0,0,0,0.55)', 'rgba(0,0,0,0.9)'] as const;

/**
 * Today's stories (V3 polish 2.1): the compare experience. One city at a
 * time, all its photos (best first) with a segment each at the top; tap the
 * right side for the next photo, the left third to go back, hold to pause,
 * swipe down to close; after a city's last photo the next city follows
 * (Today's order), auto-advancing every 5 s (never with Reduce motion). Each
 * photo: its player (a tap opens the profile), the answer, the caption and a
 * heart (a double tap votes too). Each photo shown counts as seen (the rings).
 * The photo shows whole over a blurred copy of itself (DualPhoto fit="screen");
 * a pinch zooms it (up to 4×, springs back on release, Instagram style): the
 * story waits, the taps and the swipe down rest and the overlays hide meanwhile.
 * `city` = the city to start with.
 */
export default function StoriesScreen() {
  return <SeasonalScope><Stories /></SeasonalScope>;
}

function Stories() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const insets = useSafeAreaInsets();
  const { t } = useTranslation('daily');
  const router = useRouter();
  const { account, identity } = useApp();
  const guestId = account ? null : identity?.guestId ?? null;
  const { city: startCity, name: startName, source, photo: startPhoto } = useLocalSearchParams<{ city?: string; name?: string; source?: string; photo?: string }>();
  const [cities, setCities] = useState<DailyCityGroup[] | null>(() => {
    const list = todayCities(lastCountries());
    return list.length ? list : null;
  });
  const [failed, setFailed] = useState(false);
  const [cityIndex, setCityIndex] = useState(0);
  // Opened from Today (its cities already loaded): the first frame is the photo tapped, never a
  // loader nor the city's top photo first; the photos Today has are there from the start.
  const first = cities?.find(c => String(c.city.id) === String(startCity)) ?? cities?.[0] ?? null;
  const [photoIndex, setPhotoIndex] = useState(() => Math.max(0, startPhoto && first ? first.ids.indexOf(startPhoto) : 0));
  const [proofs, setProofs] = useState<Record<string, DailyProof>>(() => {
    const known: Record<string, DailyProof> = {};
    (cities ?? []).forEach(c => { known[c.top.id] = c.top; });
    first?.ids.forEach(id => { const p = cachedPileProof(id); if (p) known[id] = p; });
    return known;
  });
  // Photos that couldn't load (removed, a network error): skipped, never a stuck loader.
  const [gone, setGone] = useState<Set<string>>(new Set());
  const [paused, setPaused] = useState(false);
  // Share (2026-12-05, owner: the same paper plane as the photo feed opened from "See all"): today's photos only.
  const [share, setShare] = useState<ShareContent | null>(null);
  const [reduceMotion, setReduceMotion] = useState(false);
  const progress = useRef(new Animated.Value(0)).current;

  // Start at the city asked for; the cities before it come at the end.
  const order = useMemo(() => {
    if (!cities) return [];
    const at = Math.max(0, cities.findIndex(c => String(c.city.id) === String(startCity)));
    return [...cities.slice(at), ...cities.slice(0, at)];
  }, [cities, startCity]);

  useEffect(() => {
    AccessibilityInfo.isReduceMotionEnabled().then(setReduceMotion).catch(() => {});
    track('today_stories_opened', { source: source ?? 'today', city: startCity ?? null });
    if (cities) return;
    fetchDailyTodayCountries({ guestId })
      .then(d => setCities(todayCities(d)))
      .catch(() => setFailed(true));
    return () => flushSeen();
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  // The city asked for hasn't played today (a Passport flag): say so, never another city's photos.
  const absent = !!startCity && !!cities && !cities.some(c => String(c.city.id) === String(startCity));
  const group = absent ? null : order[cityIndex] ?? null;
  const ids = (group?.ids ?? []).filter(id => !gone.has(id));
  const proof = ids[photoIndex] ? proofs[ids[photoIndex]] ?? null : null;
  // Every photo of the city failed to load: say so instead of spinning forever.
  const nothing = !!group && ids.length === 0;
  // Photos dropped out (removed, failed): stay on the last one there is.
  useEffect(() => { if (ids.length > 0 && photoIndex >= ids.length) setPhotoIndex(ids.length - 1); }, [ids.length, photoIndex]);

  // Opened from a mosaic pile: start at the photo that was on top of it.
  const startedAt = useRef(!!first);
  useEffect(() => {
    if (startedAt.current || !startPhoto || !group || cityIndex !== 0) return;
    startedAt.current = true;
    const i = ids.indexOf(startPhoto);
    if (i > 0) setPhotoIndex(i);
  }, [group?.city.id]); // eslint-disable-line react-hooks/exhaustive-deps

  // A city's photos, the first time it shows (its top one is already there).
  useEffect(() => {
    if (!group) return;
    const missing = group.ids.filter(id => !proofs[id] && id !== group.top.id);
    const seed = { [group.top.id]: proofs[group.top.id] ?? group.top };
    if (!missing.length) { setProofs(p => ({ ...seed, ...p })); return; }
    const skip = (lost: string[]) => { if (lost.length) setGone(g => new Set([...g, ...lost])); };
    fetchDailyProofsByIds(missing, guestId).then(list => {
      seedProofs(list, true);
      setProofs(p => ({ ...seed, ...p, ...Object.fromEntries(list.map(x => [x.id, x])) }));
      skip(missing.filter(id => !list.some(x => x.id === id)));
    }).catch(() => { setProofs(p => ({ ...seed, ...p })); skip(missing); });
  }, [group?.city.id]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => { if (proof) markSeen(proof.id, !!account); }, [proof?.id]); // eslint-disable-line react-hooks/exhaustive-deps

  // The next two photos (the next city's best after the last one) load meanwhile: a tap shows them at once.
  useEffect(() => {
    if (!proof) return;
    const after = ids.slice(photoIndex + 1, photoIndex + 3).map(id => proofs[id]);
    if (after.length < 2) after.push(order[cityIndex + 1]?.top);
    after.forEach(prefetchProof);
  }, [proof?.id, proofs]); // eslint-disable-line react-hooks/exhaustive-deps

  const close = () => goBack();
  const next = () => {
    if (photoIndex + 1 < ids.length) { setPhotoIndex(photoIndex + 1); return; }
    if (cityIndex + 1 < order.length) { setCityIndex(cityIndex + 1); setPhotoIndex(0); return; }
    track('today_stories_completed', { cities: order.length });
    close();
  };
  const prev = () => {
    if (photoIndex > 0) { setPhotoIndex(photoIndex - 1); return; }
    if (cityIndex > 0) {
      const before = order[cityIndex - 1];
      setCityIndex(cityIndex - 1);
      setPhotoIndex(Math.max(0, before.ids.length - 1));
    }
  };

  // The current photo's segment fills, then the next photo (paused while held, while a finger is on the
  // selfie inset, while its comments or its likes are open, or with reduce motion). A pause resumes where it stopped;
  // only another photo starts the segment over.
  const commentsOpen = useCommentsOpen();
  // The likes list open: the story waits.
  const votersOf = useLikesOpen();
  // Typing in the inline comment bar: the story waits, the photo dims, the viewer's gestures rest.
  const [composing, setComposing] = useState(false);
  // While the comments sheet is open or a comment is being typed, the viewer's own gestures are off.
  const gesturesOff = useRef(false);
  gesturesOff.current = commentsOpen || composing;
  const [interacting, setInteracting] = useState(false);
  // Pinch-to-zoom on the big picture (photo or selfie): not while typing or with the comments open.
  const zoom = usePhotoZoom(!!proof && !composing && !commentsOpen);
  const zooming = useRef(false);
  zooming.current = zoom.zooming;
  useEffect(() => { progress.setValue(0); }, [proof?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (!proof || paused || interacting || commentsOpen || composing || votersOf || share || reduceMotion || zoom.zooming) return;
    let anim: Animated.CompositeAnimation | null = null;
    progress.stopAnimation(at => {
      anim = Animated.timing(progress, { toValue: 1, duration: Math.max(0, (1 - at) * PHOTO_MS), easing: Easing.linear, useNativeDriver: false });
      anim.start(({ finished }) => { if (finished) next(); });
    });
    return () => { anim?.stop(); };
  }, [proof?.id, paused, interacting, commentsOpen, composing, votersOf, share, reduceMotion, zoom.zooming]); // eslint-disable-line react-hooks/exhaustive-deps

  // Swipe down closes; never with two fingers (a pinch) nor while zoomed.
  const pan = useRef(PanResponder.create({
    onMoveShouldSetPanResponder: (_, g) => !gesturesOff.current && !zooming.current && g.numberActiveTouches < 2
      && g.dy > 12 && Math.abs(g.dy) > Math.abs(g.dx),
    onPanResponderRelease: (_, g) => { if (g.dy > 80) goBack(); },
  })).current;

  if (!group) {
    return (
      <View style={[styles.wrap, styles.center]}>
        {failed ? <Text style={styles.caption}>{t('loadFailed')}</Text>
          : cities && (absent || !cities.length) ? <Text style={styles.caption}>{startName ? t('represent.emptyThere', { city: localizeCityName(startName) }) : t('hero.firstCity')}</Text>
          : <ActivityIndicator color={colors.white} />}
        <IconButton icon="close" tone="onPhoto" onPress={close} label={t('back')} style={[styles.close, { top: insets.top + 8 }]} />
      </View>
    );
  }

  // The segments fill in today's theme color (the theme color system, V3 polish 7).
  const tc = themeColor(getLastToday()?.challenge?.special ? 'special' : getLastToday()?.challenge?.theme?.key);
  // Today's challenge (the stories are today's photos): what Share puts on the card.
  const shareChallenge = getLastToday()?.challenge ?? null;
  const barColor = { backgroundColor: tc.line ?? tc.fill };
  const openProfile = (p: DailyProof) => {
    if (!canAccessProfile(account)) { router.push('/auth-gate?reason=view_profile' as never); return; }
    router.push(`/user/${p.user.id}` as never);
  };

  return (
    <GestureDetector gesture={zoom.gesture}>
    <View style={styles.wrap} {...pan.panHandlers} onLayout={zoom.onLayout} testID="today-stories">
      {/* The tap zones first: the photo over them lets touches through, its selfie inset catches its own (swap, drag to a corner). */}
      {proof && !composing && !commentsOpen && <TapZones proof={proof} onPrev={prev} onNext={next} onHold={setPaused} />}
      {proof
        ? <DualPhoto main={{ uri: proof.photoUrl, thumb: proof.thumbUrl, hash: proof.thumbHash }} selfie={selfieOf(proof)} style={StyleSheet.absoluteFill}
                     draggable={!zoom.zooming} insetTop={insets.top + 76} onInteract={setInteracting}
                     fit="screen" zoomStyle={zoom.style} sharp={zoom.zooming} />
        : nothing ? <View style={[StyleSheet.absoluteFill, styles.center]}><Text style={styles.caption}>{t('loadFailed')}</Text></View>
        : <ActivityIndicator style={StyleSheet.absoluteFill} color={colors.white} />}
      {/* The overlays (shades only at the top and the bottom): hidden while zoomed. */}
      <View style={[StyleSheet.absoluteFill, zoom.zooming && styles.hidden]} pointerEvents={zoom.zooming ? 'none' : 'box-none'}>
      <LinearGradient colors={SHADE_TOP} style={styles.shadeTop} pointerEvents="none" />
      <LinearGradient colors={SHADE_BOTTOM} style={styles.shadeBottom} pointerEvents="none" />

      <View style={[styles.top, { paddingTop: insets.top + 8 }]} pointerEvents="box-none">
        {/* One segment per photo of the city: done, filling, to come. */}
        <View style={styles.bars} accessibilityLabel={t('stories.of', { index: photoIndex + 1, total: ids.length })}>
          {ids.map((id, i) => (
            <View key={id} style={styles.bar}>
              {i < photoIndex && <View style={[styles.barFill, barColor, { width: '100%' }]} />}
              {i === photoIndex && (
                <Animated.View style={[styles.barFill, barColor, {
                  width: reduceMotion ? '100%' : progress.interpolate({ inputRange: [0, 1], outputRange: ['0%', '100%'] }),
                }]} />
              )}
            </View>
          ))}
        </View>
        <View style={styles.head}>
          <FlagSticker country={group.city.country} size={26} />
          <View style={styles.flex}>
            <Text style={styles.cityName} numberOfLines={1}>{localizeCityName(group.city.name)}</Text>
            <Text style={styles.cityMeta} numberOfLines={1}>
              {t('stories.cityOf', { index: cityIndex + 1, total: order.length })}
            </Text>
          </View>
          <IconButton icon="close" tone="onPhoto" onPress={close} label={t('back')} />
        </View>
      </View>

      {/* Typing a comment: the photo dims; a tap on it closes the keyboard. */}
      {composing && <Pressable style={[StyleSheet.absoluteFill, styles.dim]} onPress={() => Keyboard.dismiss()} accessibilityRole="button" accessibilityLabel={t('back')} />}
      {proof && <Bottom proof={proof} onMenu={setPaused} insetBottom={insets.bottom + (proof.status === 'approved' ? COMMENT_BAR_H : 0)} onProfile={() => openProfile(proof)}
                        onShare={shareChallenge && proof.challengeId === shareChallenge.id ? () => setShare(proofShare(proof, shareChallenge)) : null} />}
      {/* The inline comment bar (on my own photo too: people reply there). */}
      {proof?.status === 'approved' && <StoryCommentBar proof={proof} onComposing={setComposing} />}
      </View>
      <ShareSheet content={share} source="stories" onClose={() => setShare(null)} />
      {/* The comments sheet inside this native modal (2026-12-20): from the root host it opened under the viewer on iOS. */}
      <PhotoCommentsHost />
      {/* Who liked a photo: its own layer inside this native modal, as the comments. */}
      <LikesHost />
      <ReactionsHost />
    </View>
    </GestureDetector>
  );
}

/** Tap zones: the left third goes back, the rest forward; a double tap votes; hold to pause. */
function TapZones({ proof, onPrev, onNext, onHold }: {
  proof: DailyProof; onPrev: () => void; onNext: () => void; onHold: (held: boolean) => void;
}) {
  const { t } = useTranslation('daily');
  const { state, canVote, press } = useCastVote({
    proofId: proof.id, date: proof.date, cityName: proof.city?.name ?? null, cityId: proof.city?.id ?? null, source: 'stories',
  });
  const lastTap = useRef(0);
  const pending = useRef<ReturnType<typeof setTimeout> | null>(null);
  useEffect(() => () => { if (pending.current) clearTimeout(pending.current); }, []);
  const onPress = (x: number) => {
    const now = Date.now();
    if (now - lastTap.current < DOUBLE_TAP_MS) {
      lastTap.current = 0;
      if (pending.current) { clearTimeout(pending.current); pending.current = null; }
      if (canVote && !state?.myVote) {
        Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Medium).catch(() => {});
        press({ withdraw: false });
      }
      return;
    }
    lastTap.current = now;
    // Wait out a possible second tap before moving on.
    pending.current = setTimeout(() => { pending.current = null; (x < 120 ? onPrev : onNext)(); }, DOUBLE_TAP_MS);
  };
  return (
    <Pressable style={StyleSheet.absoluteFill} onPress={e => onPress(e.nativeEvent.locationX)}
               onLongPress={() => onHold(true)} onPressOut={() => onHold(false)} delayLongPress={250}
               accessibilityRole="button" accessibilityLabel={t('stories.next')} accessibilityHint={t('feed.doubleTap')} />
  );
}

/** The photo's player, answer, caption and heart (on my own photo: who liked it). */
function Bottom({ proof, insetBottom, onProfile, onShare, onMenu }: {
  proof: DailyProof; insetBottom: number; onProfile: () => void; onShare: (() => void) | null;
  onMenu?: (open: boolean) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const { state, canVote, voteLabel, press } = useCastVote({
    proofId: proof.id, date: proof.date, cityName: proof.city?.name ?? null, cityId: proof.city?.id ?? null, source: 'stories',
  });
  const pop = useRef(new Animated.Value(1)).current;
  const { account, identity } = useApp();
  const name = proof.user.displayName || proof.user.username || '';
  // Long-press on the answer or the caption: Translate + Copy (2026-12-21); the photo waits while it's open.
  const menu = useTextMenu('viewer', onMenu);
  const mine = !!state?.isMine || proof.user.id === account?.id;
  const answer = proof.answer && !proof.backHome ? proof.answer : null;
  const vote = () => {
    // My own photo: the heart can't like it, it lists who did (as before).
    if (state?.isMine) { if (state.voteCount > 0) openLikes(proof.id, 'stories', true); return; }
    if (!state || (!canVote && !state.myVote)) return;
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Medium).catch(() => {});
    pop.setValue(0.6);
    Animated.spring(pop, { toValue: 1, friction: 3, useNativeDriver: true }).start();
    press({ withdraw: !!state.myVote });
  };
  return (
    <View style={[styles.bottom, { paddingBottom: insetBottom + 18 }]} pointerEvents="box-none">
      <View style={styles.info} pointerEvents="box-none">
        {/* Posted at, on the city's clock: above the author (the photo's bottom-left is under this block). */}
        <PhotoTime time={proof.localTime} style={styles.timeInline} />
        <TouchableOpacity style={styles.who} onPress={onProfile} accessibilityRole="button" hitSlop={6}>
          <Avatar uri={proof.user.photoUrl} name={name} size={38} ring />
          <Text style={styles.name} numberOfLines={1}>{proof.user.username ? `@${proof.user.username}` : name}</Text>
          {proof.user.localPass && <LocalPassBadge onDark />}
        </TouchableOpacity>
        {answer && (
          <>
            <HoldText onHold={() => menu.open(answerText(answer, i18n.language), 'answer')} style={styles.holdChip} testID="stories-answer">
              <AnswerChip answer={answer} onDark />
            </HoldText>
            {/* The answer is what the player typed (a text answer): the same Translate as the caption. */}
            {answer.type === 'text' && <TranslateLink text={String(answer.value)} mine={mine} place="photo_answer" ink />}
          </>
        )}
        {!!proof.caption && !captionRepeatsAnswer(proof.caption, proof.backHome ? null : proof.answer, i18n.language) && (
          <>
            <HoldText onHold={() => menu.open(proof.caption, 'caption')} testID="stories-caption">
              <Text style={styles.caption} numberOfLines={3}>{proof.caption}</Text>
            </HoldText>
            {!proof.suggestion && <TranslateLink text={proof.caption} mine={mine} place="caption" ink />}
          </>
        )}
      </View>
      {menu.sheet}
      {proof.status === 'approved' && (
        <View style={styles.rail}>
        <TouchableOpacity onPress={vote} accessibilityRole="button" testID="stories-vote" disabled={!state || (state.isMine && state.voteCount === 0)}
                          accessibilityState={{ selected: !!state?.myVote }}
                          accessibilityLabel={state?.isMine ? t('vote.votersTitle') : state?.myVote ? t('vote.withdraw') : voteLabel}>
          <Animated.View style={[styles.heart, state?.myVote && styles.heartOn, { transform: [{ scale: pop }] }]}>
            <Ionicons name={state?.myVote || state?.isMine ? 'heart' : 'heart-outline'} size={28} color={colors.white} />
          </Animated.View>
        </TouchableOpacity>
        {/* The count: its own 44 pt target under the heart (never overlapping it), who liked it. */}
        <LikeCount proofId={proof.id} count={state?.voteCount ?? proof.voteCount} surface="stories" own={!!state?.isMine}
                   style={styles.countBox} testID="stories-likes">
          <Text style={styles.count}>{state?.voteCount ?? proof.voteCount}</Text>
        </LikeCount>
        <CommentButton target={commentsTargetOf(proof)} variant="side" />
        {onShare && (
          <TouchableOpacity onPress={onShare} accessibilityRole="button" accessibilityLabel={t('share.shareProof')} testID="stories-share" hitSlop={6}>
            <View style={styles.heart}><Ionicons name="paper-plane" size={24} color={colors.white} /></View>
          </TouchableOpacity>
        )}
        {/* Report: someone else's photo (the photo feed's flag). */}
        {!state?.isMine && proof.user.id !== account?.id && (
          <TouchableOpacity onPress={() => askReportPhoto('daily', proof.id, account ? null : identity?.guestId)}
                            accessibilityRole="button" accessibilityLabel={t('report.title')} testID="stories-report" hitSlop={6}>
            <View style={styles.flagBtn}><Ionicons name="flag-outline" size={20} color={colors.white} /></View>
          </TouchableOpacity>
        )}
        </View>
      )}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:        { flex: 1, backgroundColor: c.photoScrim },
  center:      { alignItems: 'center', justifyContent: 'center' },
  flex:        { flex: 1 },
  close:       { position: 'absolute', right: 12 },
  hidden:      { opacity: 0 },
  shadeTop:    { position: 'absolute', top: 0, left: 0, right: 0, height: 170 },
  dim:         { backgroundColor: 'rgba(0,0,0,0.35)' },
  shadeBottom: { position: 'absolute', bottom: 0, left: 0, right: 0, height: '45%' },
  top:         { position: 'absolute', top: 0, left: 0, right: 0, paddingHorizontal: Space.md, gap: Space.md },
  bars:        { flexDirection: 'row', gap: Space.xs },
  // A dark edge keeps each segment (and the gap between them) visible on a bright photo.
  bar:         { flex: 1, height: 3, borderRadius: 2, backgroundColor: c.photoControl, overflow: 'hidden',
                 borderWidth: StyleSheet.hairlineWidth, borderColor: c.photoButton },
  barFill:     { height: 3, backgroundColor: c.white },
  head:        { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingLeft: Space.xs },
  cityName:    { fontSize: FontSizes.lg, fontWeight: '800', color: c.white },
  cityMeta:    { fontSize: FontSizes.xs, fontWeight: '700', color: c.onCaramelMuted },
  bottom:      { position: 'absolute', left: 0, right: 0, bottom: 0, flexDirection: 'row', alignItems: 'flex-end', gap: Space.md, paddingHorizontal: Space.lg },
  info:        { flex: 1, gap: Space.sm },
  timeInline:  { position: 'relative', left: 0, bottom: 0, alignSelf: 'flex-start' },
  who:         { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  name:        { flexShrink: 1, fontSize: FontSizes.md, fontWeight: '800', color: c.white },
  holdChip:    { alignSelf: 'flex-start', maxWidth: '100%' },
  caption:     { fontSize: FontSizes.md, fontWeight: '500', color: c.white },
  rail:        { alignItems: 'center', gap: Space.lg },
  heart:       { width: 54, height: 54, borderRadius: 27, alignItems: 'center', justifyContent: 'center', backgroundColor: c.photoControl },
  heartOn:     { backgroundColor: c.primary },
  flagBtn:     { width: 42, height: 42, borderRadius: 21, alignItems: 'center', justifyContent: 'center', backgroundColor: c.photoControl, alignSelf: 'center' },
  countBox:    { minWidth: 54, minHeight: 44, marginTop: -16, alignItems: 'center', justifyContent: 'center' },
  count:       { textAlign: 'center', fontSize: FontSizes.sm, fontWeight: '800', color: c.white },
});
