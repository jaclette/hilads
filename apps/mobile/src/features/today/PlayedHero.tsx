import { useEffect, useRef, useState } from 'react';
import { Animated, Easing, Text, View, StyleSheet } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useRouter, useSegments } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, Button, CityFlag, Tappable } from '@/ui';
import { Photo } from '@/ui/Photo';
import { tint } from '@/ui/joy';
import { useReducedMotion } from '@/hooks/useReducedMotion';
import { api } from '@/api/client';
import { fetchDailyLikers, shareDailyProofInHiWorld, type DailyVoter } from '@/api/daily';
import { ApiError } from '@/api/client';
import { flash } from '@/ui/FlashToast';
import { useScope } from '@/context/ScopeContext';
import { RankMedal } from '@/features/daily/RankMedal';
import { DailyStatusChip } from '@/features/daily/DailyStatusChip';
import { newFirst, openLikes, setNewLikers } from '@/features/daily/DailyVotersSheet';
import { openPhotoFeed } from '@/features/daily/openFeed';
import { requestStoreReview } from '@/features/review/review';
import { setLikesCardShowing } from '@/features/review/LikesCard';
import { ordinal } from '@/lib/ordinal';
import { track } from '@/services/analytics';
import type { DailyChallenge, DailyProof, DailyStanding, HiWorldState } from '@/types';

// The likes card's batch (GET /me/likes-card): the likes since my last visit. Only today's photo merges here.
type LikesBatch = { batch: number; proofId: string; count: number; review: boolean; date?: string | null; today?: string | null;
  newIds?: string[]; faces: { id: string; name: string | null; photo: string | null; country: string | null }[] };
type Face = { id: string; name: string; photo: string | null; country: string | null; isNew: boolean };

let handledBatch = 0;   // once per batch (Today can mount twice at launch)

/**
 * Today, once I played (owner, 2026-12-26, docs/mockups/played-card.html): one compact card, the result and the likes.
 * My photo small with the "Played" stamp, my rank, the heart with my likes, "+N new" since my last visit, the comments,
 * up to four likers (the new ones first) and their flags; See my photo and Share; what it takes to climb and the next
 * challenge's countdown. New likes or comments: the orange border; nothing new: a quiet one. The card or "See my photo"
 * opens my photo in the viewer (the new likers first and marked, the comments, "Say thanks to …"); the faces open the
 * likers. It took over the old "N new likes on your photo" card (features/review/LikesCard): its "seen" mark, the
 * store's review window and the likes leaving "While you were away".
 */
export function PlayedHero({ proof, standing, hiWorld = null, challenge, secondsLeft, formatTime, onShare }: {
  proof: DailyProof;
  standing: DailyStanding | null;
  /** Share my photo in Hi World (2026-12-26): null for guests, an older server or a photo not approved. */
  hiWorld?: HiWorldState | null;
  challenge: DailyChallenge;
  secondsLeft: number;
  formatTime: (s: number) => string;
  onShare: (what: 'photo' | 'challenge', state: string) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme: mode } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const dark = mode === 'dark';
  const approved = proof.status === 'approved';
  const s = approved ? standing : null;
  const alone = !!s && s.total <= 1;
  const state = !approved ? proof.status : !s ? 'unknown' : alone ? 'first' : s.onPodium ? `podium${s.rank}` : 'off';
  const shareWhat: 'photo' | 'challenge' = approved && !alone ? 'photo' : 'challenge';
  const likes = s?.likes ?? proof.voteCount ?? 0;
  const comments = proof.commentCount ?? 0;
  const onTodayNow = useSegments().join('/').includes('today');
  const onToday = useRef(onTodayNow);
  onToday.current = onTodayNow;

  // New likes since my last visit: the likes card's batch, when it is about today's photo.
  const [batch, setBatch] = useState<LikesBatch | null>(null);
  useEffect(() => {
    let alive = true;
    api.get<{ card: LikesBatch | null }>('/me/likes-card').then(r => {
      const c = r?.card;
      if (alive && c && c.proofId === proof.id) setBatch(c);
    }).catch(() => {});
    return () => { alive = false; setLikesCardShowing(false); };
  }, [proof.id]);
  // New comments since my last visit (this phone): the count seen last time.
  const [newComments, setNewComments] = useState(0);
  useEffect(() => {
    const key = `hilads.playedComments.${proof.id}`;
    AsyncStorage.getItem(key).then(v => {
      const seen = v === null ? 0 : Number(v) || 0;
      setNewComments(Math.max(0, comments - seen));
      AsyncStorage.setItem(key, String(comments)).catch(() => {});
    }).catch(() => {});
  }, [proof.id, comments]);
  // The faces: the latest likers, the new ones first.
  const [likers, setLikers] = useState<DailyVoter[] | null>(null);
  useEffect(() => {
    if (likes <= 0) { setLikers([]); return; }
    let alive = true;
    fetchDailyLikers(proof.id).then(r => { if (alive) setLikers(r.items.filter(v => !v.isMe)); }).catch(() => {});
    return () => { alive = false; };
  }, [proof.id, likes]);

  const newIds = batch?.newIds ?? [];
  const newCount = batch?.count ?? 0;
  const faces: Face[] = likers
    ? newFirst(likers, new Set(newIds)).slice(0, 4).map(v => ({ id: v.id, name: v.displayName || v.username, photo: v.photoUrl, country: v.country ?? null, isNew: newIds.includes(v.id) }))
    : (batch?.faces ?? []).slice(0, 4).map(f => ({ id: f.id, name: f.name ?? '?', photo: f.photo, country: f.country, isNew: true }));
  const flags = [...new Set(faces.map(f => f.country).filter((c): c is string => !!c))].slice(0, 3);
  const fresh = newCount > 0 || newComments > 0;

  // Shown: once per photo per visit; the batch once (seen, the old likes card's event, the store's review window).
  const shownFor = useRef<string | null>(null);
  useEffect(() => {
    if (shownFor.current === proof.id) return;
    shownFor.current = proof.id;
    track('today_played_card_shown', { rank: s?.rank ?? null, likes, new_likes: 0, state });
  }, [proof.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (!batch) return;
    setLikesCardShowing(true);   // "While you were away" leaves these likes to this card
    if (batch.batch <= handledBatch) return;
    handledBatch = batch.batch;
    track('likes_card_shown', { likes: batch.count, countries: flags.join(','), n_countries: flags.length, merged: true });
    track('today_played_card_shown', { rank: s?.rank ?? null, likes, new_likes: batch.count, state, batch: true });
    void api.post('/me/likes-card/seen', { batch: batch.batch }).catch(() => {});
    if (!batch.review || batch.count < 3 || !approved) return;
    const id = setTimeout(() => { if (onToday.current) void requestStoreReview('likes_card', batch.proofId); }, 2000);
    return () => clearTimeout(id);
  }, [batch]); // eslint-disable-line react-hooks/exhaustive-deps

  // The headline, and the line at the bottom: what it takes to climb.
  const podiumPoints = s ? [s.points.top1, s.points.top2, s.points.top3][s.rank - 1] ?? 0 : 0;
  let headline: string | null = null;
  let climb: string | null = null;
  if (s && alone) {
    headline = t('heroPlayed.first');
    climb = t('heroPlayed.subFirst');
  } else if (s) {
    headline = s.onPodium ? t(`heroPlayed.now${s.rank}`) : t('cardPlayed.rank', { rank: ordinal(s.rank, i18n.language) });
    climb = !s.onPodium ? t('cardPlayed.toTop3', { count: s.toPodium })
      : s.rank > 1 && s.leader?.city ? t('cardPlayed.lead', { city: s.leader.city, leader: s.leader.likes, points: podiumPoints })
      : s.next?.city ? t('cardPlayed.next', { city: s.next.city, next: s.next.likes, points: podiumPoints })
      : t('cardPlayed.hold', { points: podiumPoints });
  }

  // Share in Hi World (2026-12-26, docs/mockups/played-share-hi-world.html): until my photo of today is there, the
  // card's last line is the green block; one tap shares (no form), then the card has its line back and a band under it.
  const router = useRouter();
  const { setScope } = useScope();
  const [hw, setHw] = useState<HiWorldState | null>(hiWorld);
  useEffect(() => { if (hiWorld) setHw(hiWorld); }, [hiWorld?.shared, hiWorld?.newLikes, hiWorld?.members]); // eslint-disable-line react-hooks/exhaustive-deps
  const [sharing, setSharing] = useState(false);
  const offer = approved && !!hw && !hw.shared;
  const people = (hw?.members ?? 0).toLocaleString(i18n.language);
  const behind = s && !alone && s.rank > 1 && s.leader ? Math.max(0, s.leader.likes - s.likes) : 0;
  const offerLine = !s || alone ? t('cardPlayed.hwPlain', { people })
    : behind > 0 && s.leader?.city ? t('cardPlayed.hwBehind', { count: behind, city: s.leader.city, people })
    : t('cardPlayed.hwAhead', { people });
  const offerState = !s || alone ? 'plain' : behind > 0 ? 'behind' : 'ahead';
  const shownOffer = useRef(false);
  useEffect(() => {
    if (!offer || shownOffer.current) return;
    shownOffer.current = true;
    track('hi_world_share_shown', { state: offerState, rank: s?.rank ?? null, likes });
  }, [offer]); // eslint-disable-line react-hooks/exhaustive-deps
  const shareInHiWorld = async () => {
    if (sharing) return;
    setSharing(true);
    track('hi_world_share_tapped', { state: offerState, rank: s?.rank ?? null, likes });
    try {
      const r = await shareDailyProofInHiWorld(proof.id);
      setHw(r.state);
      flash(t('cardPlayed.hwShared'));
    } catch (e) {
      const st = e instanceof ApiError ? (e.body?.state as HiWorldState | undefined) : undefined;
      if (st) setHw(st);
      else flash(t('cardPlayed.hwFailed'));
    } finally {
      setSharing(false);
    }
  };
  const openShared = () => {
    if (!hw?.messageId) return;
    track('hi_world_share_opened', { new_likes: hw.newLikes });
    setScope('world');
    router.push({ pathname: '/channel', params: { scope: 'world', message: hw.messageId } } as never);
  };

  const opening = useRef(false);
  const openPhoto = async (how: 'card' | 'button') => {
    if (opening.current) return;
    opening.current = true;
    track(how === 'card' ? 'today_played_card_tapped' : 'today_played_see_photo', { rank: s?.rank ?? null, likes, new_likes: newCount });
    if (newCount > 0) track('likes_card_tapped', { likes: newCount, day: 'today', merged: true });
    const first = faces[0]?.name ?? null;
    openPhotoFeed([proof], proof.id, newCount > 0 ? 'likes_card' : 'today_played', { challenge, likes: {
      newIds, thanks: first && likes > 0 ? { name: first, others: Math.max(0, likes - 1) } : null } });
    setTimeout(() => { opening.current = false; }, 800);
  };
  const openLikers = () => {
    track('today_played_likers_opened', { likes, new_likes: newCount });
    setNewLikers(proof.id, newIds);
    openLikes(proof.id, 'today', true);
  };

  // The stamp lands once per photo (scale + fade), then stays still; reduce motion: still from the start.
  const reduced = useReducedMotion();
  const [land] = useState(() => new Animated.Value(1));
  useEffect(() => {
    if (reduced) return;
    const key = `hilads.heroStamp.${proof.id}`;
    let alive = true;
    AsyncStorage.getItem(key).then(seen => {
      if (!alive || seen) return;
      land.setValue(0);
      Animated.timing(land, { toValue: 1, duration: 420, easing: Easing.out(Easing.back(2.2)), useNativeDriver: true }).start();
      AsyncStorage.setItem(key, '1').catch(() => {});
    }).catch(() => {});
    return () => { alive = false; };
  }, [proof.id, reduced]); // eslint-disable-line react-hooks/exhaustive-deps
  const stampStyle = { opacity: land, transform: [{ scale: land.interpolate({ inputRange: [0, 1], outputRange: [1.8, 1] }) }, { rotate: '-14deg' }] };
  const ink = colors.primaryText;

  const label = [headline, t('cardPlayed.likesA11y', { count: likes }), newCount > 0 ? t('cardPlayed.newLikes', { count: newCount }) : null,
                 t('cardPlayed.commentsA11y', { count: comments })].filter(Boolean).join('. ');

  const shared = approved && !!hw?.shared;
  return (
    <View style={styles.wrap}>
    <Tappable style={[styles.card, fresh && styles.cardFresh]} onPress={() => void openPhoto('card')} accessibilityRole="button"
              accessibilityLabel={label} testID="today-hero-played">
      <View style={styles.top}>
        <View style={styles.photoWrap} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          <View style={styles.polaroid}>
            <Photo thumb={proof.thumbUrl} full={proof.photoUrl} hash={proof.thumbHash} style={styles.photo} contentFit="cover" transition={150} />
          </View>
          <Animated.View style={[styles.stamp, { borderColor: ink, backgroundColor: dark ? tint(colors.bg2, 0.94) : colors.bg }, stampStyle]}>
            <Text style={[styles.stampText, { color: ink }]} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.6} allowFontScaling={false}>
              {t('heroPlayed.stamp').toUpperCase()}
            </Text>
          </Animated.View>
        </View>
        <View style={styles.body}>
          {!approved && <DailyStatusChip status={proof.status} />}
          {!!headline && (
            <View style={styles.headRow} accessibilityRole="header">
              {s && !alone && <RankMedal rank={s.rank} podium size={28} />}
              <Text style={styles.headline} maxFontSizeMultiplier={1.5} numberOfLines={2}>{headline}</Text>
            </View>
          )}
          {approved && (
            <View style={styles.statsRow}>
              <View style={styles.stat}>
                <Ionicons name="heart" size={18} color={colors.primary} />
                <Text style={styles.statBig} maxFontSizeMultiplier={1.4}>{likes}</Text>
              </View>
              {newCount > 0 && (
                <View style={styles.newPill}><Text style={styles.newPillText} maxFontSizeMultiplier={1.3}>{t('cardPlayed.newLikes', { count: newCount })}</Text></View>
              )}
              <View style={styles.stat}>
                <Ionicons name="chatbubble-outline" size={16} color={colors.muted} />
                <Text style={styles.statSmall} maxFontSizeMultiplier={1.4}>{comments}</Text>
              </View>
            </View>
          )}
          {faces.length > 0 && (
            <Tappable style={styles.facesRow} onPress={openLikers} accessibilityRole="button" testID="today-played-likers"
                      accessibilityLabel={t('cardPlayed.likersA11y', { count: likes })} hitSlop={6}>
              <View style={styles.faces}>
                {faces.map((f, i) => (
                  <View key={f.id} style={[styles.face, i > 0 && { marginLeft: -9 }, f.isNew && { borderColor: colors.primary }]}>
                    <Avatar uri={f.photo} name={f.name} size={26} />
                  </View>
                ))}
              </View>
              <View style={styles.flags}>{flags.map(c => <CityFlag key={c} country={c} size={14} />)}</View>
            </Tappable>
          )}
        </View>
      </View>
      <View style={styles.actions}>
        <View style={{ flex: 1 }}>
          <Button variant="secondary" icon="chevron-forward" label={t('cardPlayed.see')} onPress={() => void openPhoto('button')} testID="today-played-see" />
        </View>
        <View style={{ flex: 1 }}>
          <Button icon="share-outline" label={t('cardPlayed.share')} onPress={() => onShare(shareWhat, state)} testID="today-hero-share" />
        </View>
      </View>
      {offer && (
        <View style={styles.hw} testID="today-hi-world-offer">
          <View style={styles.hwHead}>
            <View style={styles.hwIcon} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
              <Ionicons name="globe-outline" size={20} color={colors.onHiWorld} />
            </View>
            <View style={{ flex: 1, minWidth: 0 }}>
              <Text style={styles.hwTitle} maxFontSizeMultiplier={1.4} accessibilityRole="header">{t('cardPlayed.hwTitle')}</Text>
              <Text style={styles.hwLine} maxFontSizeMultiplier={1.4}>{offerLine}</Text>
            </View>
          </View>
          <Tappable style={[styles.hwBtn, sharing && { opacity: 0.6 }]} onPress={() => void shareInHiWorld()} disabled={sharing}
                    accessibilityRole="button" accessibilityLabel={t('cardPlayed.hwButton')} accessibilityState={{ busy: sharing }}
                    testID="today-hi-world-share">
            <Ionicons name="paper-plane-outline" size={17} color={colors.hiWorldBg} />
            <Text style={styles.hwBtnText} maxFontSizeMultiplier={1.3} numberOfLines={2}>{t('cardPlayed.hwButton')}</Text>
          </Tappable>
        </View>
      )}
      <View style={[styles.foot, offer && styles.footEnd]}>
        {!offer && !!climb && <Text style={styles.footText} maxFontSizeMultiplier={1.4}>{climb}</Text>}
        <Text style={[styles.footText, styles.footTime]} maxFontSizeMultiplier={1.4}>{t('cardPlayed.nextIn', { time: formatTime(secondsLeft) })}</Text>
      </View>
    </Tappable>
    {shared && (
      <Tappable style={styles.band} onPress={openShared} disabled={!hw?.messageId} accessibilityRole="button" testID="today-hi-world-band"
                accessibilityLabel={`${(hw?.newLikes ?? 0) > 0 ? t('cardPlayed.hwSharedLikes', { count: hw?.newLikes ?? 0 }) : t('cardPlayed.hwShared')}. ${t('cardPlayed.hwOpen')}`}>
        <View style={styles.bandCheck}><Ionicons name="checkmark" size={16} color={colors.onHiWorld} /></View>
        <Text style={styles.bandText} maxFontSizeMultiplier={1.4}>
          {(hw?.newLikes ?? 0) > 0 ? t('cardPlayed.hwSharedLikes', { count: hw?.newLikes ?? 0 }) : t('cardPlayed.hwShared')}
        </Text>
        {!!hw?.messageId && <Text style={styles.bandOpen} maxFontSizeMultiplier={1.3}>{t('cardPlayed.hwOpen')}</Text>}
      </Tappable>
    )}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:      { backgroundColor: c.bg2, borderRadius: Radius.hero, padding: Space.md + 2, gap: Space.md, borderWidth: 1.5, borderColor: c.line },
  cardFresh: { borderWidth: 2, borderColor: c.primary },
  top:       { flexDirection: 'row', alignItems: 'center', gap: Space.md + 2 },
  photoWrap: { width: 76, height: 92, marginLeft: Space.xs, marginBottom: Space.xs },
  polaroid:  { flex: 1, backgroundColor: '#FFFFFF', padding: 3, borderRadius: 10, transform: [{ rotate: '-4deg' }],
               shadowColor: '#5A3418', shadowOpacity: 0.2, shadowRadius: 7, shadowOffset: { width: 0, height: 5 }, elevation: 4 },
  photo:     { flex: 1, borderRadius: 7, backgroundColor: c.bg3 },
  stamp:     { position: 'absolute', left: -10, bottom: -10, width: 46, height: 46, borderRadius: 23, borderWidth: 1.5, borderStyle: 'dashed',
               alignItems: 'center', justifyContent: 'center', paddingHorizontal: 3 },
  stampText: { fontSize: 8, fontWeight: '800', letterSpacing: 0.5 },
  body:      { flex: 1, minWidth: 0, gap: Space.sm },
  headRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  headline:  { ...Type.title, fontSize: 18, lineHeight: 22, color: c.text, flexShrink: 1 },
  statsRow:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm, flexWrap: 'wrap' },
  stat:      { flexDirection: 'row', alignItems: 'center', gap: 4 },
  statBig:   { ...Type.label, fontSize: 17, fontWeight: '800', color: c.text },
  statSmall: { ...Type.label, fontSize: 15, fontWeight: '800', color: c.muted },
  newPill:   { borderRadius: 999, backgroundColor: c.ctaBottom, paddingHorizontal: Space.sm + 2, paddingVertical: 4 },
  newPillText: { ...Type.caption, fontSize: 12.5, fontWeight: '800', color: c.onCtaFill },
  facesRow:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm, alignSelf: 'flex-start' },
  faces:     { flexDirection: 'row' },
  face:      { borderRadius: 16, borderWidth: 2, borderColor: c.bg2 },
  flags:     { flexDirection: 'row', gap: 3 },
  actions:   { flexDirection: 'row', gap: Space.sm },
  foot:      { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: Space.sm },
  footText:  { ...Type.caption, fontSize: 12.5, lineHeight: 17, color: c.muted, flexShrink: 1 },
  footTime:  { flexShrink: 0 },
  footEnd:   { justifyContent: 'flex-end' },
  wrap:      { gap: Space.sm },
  hw:        { backgroundColor: c.hiWorldBg, borderRadius: Radius.lg, padding: Space.md, gap: Space.md },
  hwHead:    { flexDirection: 'row', alignItems: 'flex-start', gap: Space.sm + 2 },
  hwIcon:    { width: 36, height: 36, borderRadius: 18, alignItems: 'center', justifyContent: 'center', backgroundColor: 'rgba(255,255,255,0.14)' /* theme-fixed: a light veil on the green block, both themes */ },
  hwTitle:   { ...Type.label, fontSize: 16, fontWeight: '800', color: c.onHiWorld },
  hwLine:    { ...Type.caption, fontSize: 13.5, lineHeight: 18, color: c.onHiWorld, marginTop: 2 },
  hwBtn:     { minHeight: 48, borderRadius: 999, backgroundColor: c.onHiWorld, flexDirection: 'row', alignItems: 'center', justifyContent: 'center',
               gap: Space.sm, paddingHorizontal: Space.md, paddingVertical: Space.sm },
  hwBtnText: { ...Type.label, fontSize: 15, fontWeight: '800', color: c.hiWorldBg, flexShrink: 1, textAlign: 'center' },
  band:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm + 2, minHeight: 52, borderRadius: Radius.lg, borderWidth: 1,
               borderColor: c.hiWorldLine, backgroundColor: c.hiWorldTint, paddingHorizontal: Space.md, paddingVertical: Space.sm },
  bandCheck: { width: 26, height: 26, borderRadius: 13, backgroundColor: c.hiWorldBg, alignItems: 'center', justifyContent: 'center' },
  bandText:  { ...Type.label, fontSize: 14, fontWeight: '700', color: c.text, flex: 1 },
  bandOpen:  { ...Type.label, fontSize: 14, fontWeight: '800', color: c.hiWorldText },
});
