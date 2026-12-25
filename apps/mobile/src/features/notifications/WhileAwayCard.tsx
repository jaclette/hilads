import { inboxLink } from './inboxLink';
import { useLikesCardShowing } from '@/features/review/LikesCard';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import Animated, { FadeInDown, FadeOutUp, runOnJS, useAnimatedStyle, useReducedMotion, useSharedValue, withSpring, withTiming } from 'react-native-reanimated';
import { Gesture, GestureDetector } from 'react-native-gesture-handler';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import * as Haptics from 'expo-haptics';
import { Ionicons } from '@expo/vector-icons';
import { Space, FontSizes, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { Avatar } from '@/ui';
import { shortCityName } from '@/i18n/cityName';
import { fetchInbox, markNotificationsRead, markNotificationsSeen, type InboxActor, type InboxItem } from '@/api/notifications';
import { canAccessProfile } from '@/lib/profileAccess';
import { track } from '@/services/analytics';
import { patchNotifCounts, refreshNotifCounts, useNotifCounts } from './counts';
import { setAwayCardShowing } from './awayResults';
import { holdScreen } from '@/lib/celebrationQueue';
import { commentLine } from './commentLine';
import { rowText } from './inboxText';
import { useContestOverview } from '@/features/contest/useContestTab';
import { ackRankAway, useRaceSignals } from '@/features/contest/raceSignals';
import { openRoute } from '@/lib/nav';

type TFn = (key: string, opts?: Record<string, unknown>) => string;

// What counts most, first: results, then comments, mentions, likes, friends, the Local Pass, profile views.
const PRIORITY = ['daily_result', 'daily_rank', 'photo_comment', 'photo_mention', 'mention', 'daily_vote',
  'friend_request_received', 'daily_local_pass', 'profile_view'];
const rank = (i: InboxItem) => { const r = PRIORITY.indexOf(i.type); return r < 0 ? PRIORITY.length : r; };

/** The unseen items, the most important first (newest first within a type). */
export function byImportance(items: InboxItem[]): InboxItem[] {
  return [...items].sort((a, b) => rank(a) - rank(b) || b.created_at.localeCompare(a.created_at));
}

/**
 * One item's fragment ("🏆 #2 in the world yesterday", "💬 Lan also commented on Maxime's photo"); likes are summed.
 * Comments and photo mentions: the same line as the Notifications rows and the push (commentLine).
 */
function fragment(i: InboxItem, items: InboxItem[], t: TFn): string | null {
  const d = i.data;
  const name = i.actors[0]?.name;
  switch (i.type) {
    case 'daily_result': {
      const city = shortCityName(d.cityName);
      return d.worldRank ? t('away.rankWorld', { rank: d.worldRank })
        : d.cityBest ? t('away.cityBest', { city })
        : d.cityRank ? t('away.rankCity', { rank: d.cityRank, city })
        : t('away.votes', { count: d.votes ?? 0 });
    }
    case 'daily_local_pass': return t('away.localPass', { city: shortCityName(d.cityName ?? '') });
    case 'photo_comment': case 'photo_mention': return commentLine(i, t);
    case 'daily_vote': return t('away.likes', { count: items.filter(x => x.type === 'daily_vote').reduce((n, x) => n + x.count, 0) });
    case 'mention': return name ? t('away.mention', { name }) : null;
    case 'friend_request_received': return name ? t('away.friend', { name }) : null;
    case 'profile_view': return name ? t('away.view', { name }) : null;
    // Every other type (a friend posted, accepted your request, waved back, a stamp, a liked answer, a rank…): the
    // inbox's own sentence for it, never "Something new for you" (owner, 2026-12-25).
    default: {
      const line = rowText(i, t).parts.map(p => p.text).join('').trim();
      return line || null;
    }
  }
}

/**
 * The one-liner: the fragments, most important first, each kind once ("💬 Lan also commented on Maxime's
 * photo · ❤️ +3"). The first one is always a readable sentence: likes alone say "❤️ 3 new likes on your
 * photo", not "❤️ +3". `race` (my rank changed in the campaign's race) comes right after yesterday's results.
 */
export function awayLine(items: InboxItem[], t: TFn, max = 3, race: string | null = null): string {
  const parts: string[] = [];
  const sorted = byImportance(items);
  for (const i of sorted) {
    if (race && i.type !== 'daily_result' && !parts.includes(race)) parts.push(race);
    let f = fragment(i, items, t);
    if (f && i.type === 'daily_vote' && parts.length === 0) {
      const likes = items.filter(x => x.type === 'daily_vote');
      const n = likes.reduce((sum, x) => sum + x.count, 0);
      f = sameObject(likes) !== null || likes.length === 1 ? t('away.likesLine', { count: n }) : t('away.likesLinePhotos', { count: n });
    }
    if (f && !parts.includes(f)) parts.push(f);
  }
  if (race && !parts.includes(race)) parts.push(race);
  if (!parts.length) parts.push(t('away.other'));
  return parts.slice(0, max).join(' · ');
}

/** The object every item is about, when they all are about the same one (a photo, a plan). */
function sameObject(items: InboxItem[]): string | null {
  const keys = items.map(i => (i.object && 'id' in i.object && i.object.id ? `${i.object.kind}:${i.object.id}` : null));
  return keys[0] && keys.every(k => k === keys[0]) ? keys[0] : null;
}

/**
 * "While you were away" (V6), at the top of Today: when there are unseen
 * Social or Game notifications, stacked avatars and a one-liner, most
 * important first, on one line (cut with an ellipsis). A tap on it opens that
 * most important thing itself (new comments: the photo with its comments open
 * on the latest; a like: the photo; results: Ranks; a plan: the plan); when
 * every item is about the same photo, the whole card goes there. The others
 * show as a "+3" pill next to ✕, which opens the notifications on just those.
 * Opening marks the related notifications read and the card slides away. ✕ or
 * a swipe sideways dismisses it (seen, not read).
 */
export function WhileAwayCard() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('notifications');
  const router = useRouter();
  const { account } = useApp();
  const { unseen } = useNotifCounts();
  const reduced = useReducedMotion();
  const pending = (unseen.social ?? 0) + (unseen.game ?? 0);
  const [allItems, setItems] = useState<InboxItem[] | null>(null);
  // The likes card (features/review) says the likes itself: they leave this card while it shows.
  const likesCard = useLikesCardShowing();
  const items = useMemo(() => (allItems && likesCard ? allItems.filter(i => i.type !== 'daily_vote') : allItems), [allItems, likesCard]);
  // My rank changed in the campaign's race (raceSignals): a line here until it's seen.
  const contest = useContestOverview();
  const { change } = useRaceSignals(contest?.season?.id ?? null);
  const tMe = useTranslation('me').t;
  const raceChange = account && change && !change.awayAck ? change : null;
  const race = raceChange ? tMe(raceChange.to < raceChange.from ? 'trip.away.up' : 'trip.away.down', { rank: raceChange.to }) : null;

  useEffect(() => {
    if (!account || pending === 0) { setItems(null); return; }
    let alive = true;
    fetchInbox({ categories: ['social', 'game'], unseen: true, limit: 8 })
      .then(r => { if (alive) setItems(r.items); })
      .catch(() => {});
    return () => { alive = false; };
  }, [account, pending]);

  const ids = useMemo(() => (items ?? []).flatMap(i => i.ids), [items]);
  const seen = useCallback(() => {
    ackRankAway();
    if (!ids.length) return;
    markNotificationsSeen({ ids });
    patchNotifCounts(c => ({ ...c, unseen: { ...c.unseen, social: 0, game: 0 } }));
    setItems(null);
  }, [ids]);
  const dismiss = useCallback(() => {
    Haptics.selectionAsync().catch(() => {});
    seen();
  }, [seen]);

  // No celebration pops over the card while it arrives (a moment to read it) or while it's being swiped.
  const showing = !!items?.length || !!race;
  useEffect(() => {
    if (!showing) return;
    const release = holdScreen('away-intro');
    const id = setTimeout(release, 2500);
    return () => { clearTimeout(id); release(); };
  }, [showing]);
  const panHold = useRef<(() => void) | null>(null);
  const holdPan = useCallback(() => { panHold.current?.(); panHold.current = holdScreen('away-pan'); }, []);
  const releasePan = useCallback(() => { panHold.current?.(); panHold.current = null; }, []);
  useEffect(() => releasePan, [releasePan]);

  // Swipe it away sideways; short of the threshold it springs back.
  const tx = useSharedValue(0);
  const pan = Gesture.Pan()
    .onBegin(() => { runOnJS(holdPan)(); })
    .onFinalize(() => { runOnJS(releasePan)(); })
    .activeOffsetX([-14, 14])
    .failOffsetY([-10, 10])
    .onUpdate(e => { tx.value = e.translationX; })
    .onEnd(e => {
      if (Math.abs(e.translationX) > 110 || Math.abs(e.velocityX) > 800) {
        tx.value = withTiming(Math.sign(e.translationX || 1) * 500, { duration: 180 }, () => runOnJS(dismiss)());
      } else {
        tx.value = withSpring(0);
      }
    });
  const move = useAnimatedStyle(() => ({ transform: [{ translateX: tx.value }], opacity: 1 - Math.min(0.6, Math.abs(tx.value) / 400) }));
  // One card at a time above the hero: while this one shows, the results card waits (it can
  // carry the results itself; once it's dismissed, unread results get their own card).
  useEffect(() => {
    setAwayCardShowing(!!items?.length || !!race);
    return () => setAwayCardShowing(false);
  }, [items, race]);
  // New items: the card comes back in place (a swipe left it off-screen).
  useEffect(() => { tx.value = 0; }, [items]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!items?.length && !race) return null;
  const list = items ?? [];
  const sorted = byImportance(list);
  // Only the race news (no notification): the card opens the Trip tab.
  const main: InboxItem | null = sorted[0] ?? null;
  const single = list.length <= 1 || sameObject(list) !== null;
  // The race line leads (no results): a tap goes to the Trip tab, every notification is in "+N".
  const raceFirst = !!race && sorted[0]?.type !== 'daily_result';
  const more = raceFirst ? list.length : single ? 0 : list.length - 1;
  const actors: InboxActor[] = [];
  for (const i of sorted) for (const a of i.actors) {
    if (actors.length < 3 && !actors.some(x => (x.id ?? x.name) === (a.id ?? a.name))) actors.push(a);
  }
  const line = awayLine(list, t, 3, race);

  // The card slides out, then the item opens (its notifications read: the related ones, or all on the same object).
  const leave = (then: () => void, readIds: number[] | null) => {
    Haptics.selectionAsync().catch(() => {});
    if (readIds?.length) markNotificationsRead(readIds).then(refreshNotifCounts);
    const go = () => { seen(); then(); };
    if (reduced) { go(); return; }
    tx.value = withTiming(-500, { duration: 200 }, () => runOnJS(go)());
  };
  const openMain = () => {
    if (!main || raceFirst) {
      track('away_card_opened', { type: 'trip_rank', single, more });
      leave(() => router.navigate('/(tabs)/trip' as never), null);
      return;
    }
    const link = inboxLink(main);
    const readIds = single ? ids : sorted.filter(i => i.type === main.type && sameKey(i, main)).flatMap(i => i.ids);
    track('away_card_opened', { type: main.type, single, more });
    leave(() => {
      if (!link || (link.startsWith('/user/') && !canAccessProfile(account))) { router.push('/notifications' as never); return; }
      // Results: yesterday's photos ranking, on my photo (with a little confetti).
      openRoute(main.type === 'daily_result' ? '/ranks?tab=photos&period=yesterday&focus=me' : link);
    }, readIds);
  };
  const openMore = () => {
    track('away_card_more', { count: more });
    // The notifications, on just the items the card stands for (the screen can show them all again).
    leave(() => router.push(`/notifications?only=${list.map(i => i.id).join(',')}` as never), null);
  };

  return (
    <GestureDetector gesture={pan}>
      <Animated.View entering={reduced ? undefined : FadeInDown.springify().damping(13)} exiting={reduced ? undefined : FadeOutUp}
                     style={[styles.card, move]} testID="while-away">
        <Pressable onPress={openMain} style={styles.row} accessibilityRole="button" accessibilityLabel={`${t('away.title')}. ${line}`}
                   accessibilityHint={t('away.open')} testID="while-away-main">
          {actors.length > 0 && (
            <View style={[styles.stack, { width: 30 + (actors.length - 1) * 18 }]}>
              {actors.map((a, i) => (
                <View key={a.id ?? a.name} style={[styles.avatar, { left: i * 18, zIndex: 3 - i }]}>
                  <Avatar uri={a.photoUrl} name={a.name} size={30} />
                </View>
              ))}
            </View>
          )}
          <View style={styles.body}>
            <Text style={styles.title} numberOfLines={1}>{t('away.title')}</Text>
            <Text style={styles.line} numberOfLines={1}>{line}</Text>
          </View>
        </Pressable>
        {more > 0 && (
          <Pressable onPress={openMore} hitSlop={8} style={styles.more} accessibilityRole="button"
                     accessibilityLabel={t('away.more', { count: more })} testID="while-away-more">
            <Text style={styles.moreText}>+{more}</Text>
          </Pressable>
        )}
        <Pressable onPress={dismiss} hitSlop={10} style={styles.close} accessibilityRole="button" accessibilityLabel={t('away.dismiss')}>
          <Ionicons name="close" size={18} color={colors.muted} />
        </Pressable>
      </Animated.View>
    </GestureDetector>
  );
}

/** Same thing: the same photo / plan, else the same type. */
function sameKey(a: InboxItem, b: InboxItem): boolean {
  const k = (i: InboxItem) => (i.object && 'id' in i.object ? `${i.object.kind}:${i.object.id}` : i.type);
  return k(a) === k(b);
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:   { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingLeft: Space.md, paddingRight: Space.sm, paddingVertical: Space.md,
            borderRadius: Radius.card, backgroundColor: c.primaryTint, borderWidth: 1.5, borderColor: c.primary },
  row:    { flex: 1, flexDirection: 'row', alignItems: 'center', gap: Space.md },
  stack:  { height: 34 },
  avatar: { position: 'absolute', top: 0, borderRadius: 17, borderWidth: 2, borderColor: c.primaryTint },
  body:   { flex: 1 },
  title:  { fontSize: FontSizes.xs, lineHeight: 16, fontWeight: '800', color: c.primaryOnTint },
  line:   { fontSize: FontSizes.sm, lineHeight: 19, fontWeight: '700', color: c.text, marginTop: 1 },
  more:   { minWidth: 34, height: 26, paddingHorizontal: Space.sm, borderRadius: 13, backgroundColor: c.primary, alignItems: 'center', justifyContent: 'center' },
  moreText: { fontSize: FontSizes.xs, lineHeight: 17, fontWeight: '800', color: c.white },
  close:  { width: 32, height: 32, borderRadius: 16, alignItems: 'center', justifyContent: 'center' },
});
