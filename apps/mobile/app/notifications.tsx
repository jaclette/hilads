/**
 * Notifications (V6): filter chips per category with their unread counts,
 * sections (New, Today, Yesterday, This week, Earlier), grouped rows ("Lan and
 * 3 others liked your photo") that open their target, swipe right to mark
 * read / unread, swipe left to delete, pull to refresh, endless scroll, an
 * empty state per filter (its icon). "Mark all read" sweeps the list; ⚙️ opens
 * the preferences (their own screen). New notifications slide in at the top.
 */

import { inboxLink } from '@/features/notifications/inboxLink';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, SectionList, Text, View, StyleSheet, useWindowDimensions } from 'react-native';
import Animated, { FadeInDown, useAnimatedStyle, useReducedMotion, useSharedValue, withSequence, withTiming, Easing } from 'react-native-reanimated';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { fetchWaveStates } from '@/api/members';
import { setWaveStates } from '@/features/members/wave';
import { useTranslation } from 'react-i18next';
import * as Haptics from 'expo-haptics';
import { useApp } from '@/context/AppContext';
import { canAccessProfile } from '@/lib/profileAccess';
import {
  deleteNotifications, fetchInbox, markNotificationCategoriesRead, markNotificationsRead, markNotificationsSeen, markNotificationTypesRead,
  markNotificationsUnread, NOTIF_CATEGORIES, type InboxItem, type NotifCategory,
} from '@/api/notifications';
import { Space, FontSizes, Radius, type ThemeColors } from '@/constants';
import { Avatar, Button, IconButton, Screen, ScreenHeader } from '@/ui';
import { thumbUrl } from '@/lib/imageThumb';
import { track } from '@/services/analytics';
import { pendingCount, useFriends } from '@/features/friends/store';
import { tint } from '@/ui/joy';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { InboxRow } from '@/features/notifications/InboxRow';
import { sectionOf, type SectionKey } from '@/features/notifications/inboxText';
import { CATEGORY_ICON } from '@/features/notifications/categories';
import { Ionicons } from '@expo/vector-icons';
import { patchNotifCounts, refreshNotifCounts, useNotifCounts } from '@/features/notifications/counts';
import { PushOffBanner } from '@/features/notifications/PushOffBanner';
import { openRoute } from '@/lib/nav';

type Filter = 'all' | 'friends' | NotifCategory;
/** The Friends filter (2026-12-23): requests and accepts, whatever their category. */
const FRIEND_TYPES = ['friend_request_received', 'friend_request_accepted'];
const SECTIONS: SectionKey[] = ['new', 'today', 'yesterday', 'week', 'earlier'];
const EMPTY_ICON: Record<Filter, React.ComponentProps<typeof Ionicons>['name']> = { all: 'notifications-outline', friends: 'people-outline', ...CATEGORY_ICON };

export default function NotificationsScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('notifications');
  const { t: tc } = useTranslation('common');
  const { t: tm } = useTranslation('misc');
  const router = useRouter();
  // ?only=<item ids>: just the items the "While you were away" card stood for (its "+3"), until "All".
  const params = useLocalSearchParams<{ only?: string }>();
  const [only, setOnly] = useState<Set<number> | null>(() => {
    const ids = (params.only ?? '').split(',').map(Number).filter(Boolean);
    return ids.length ? new Set(ids) : null;
  });
  const { account } = useApp();
  const counts = useNotifCounts();
  const reduced = useReducedMotion();
  const { width } = useWindowDimensions();

  const [filter, setFilter] = useState<Filter>('all');
  const [items, setItems] = useState<InboxItem[] | null>(null);
  const [cursor, setCursor] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [loadingMore, setLoadingMore] = useState(false);
  // The first page failed (offline, server down): an error with Retry, never the "all quiet" empty state.
  const [failed, setFailed] = useState(false);
  const known = useRef(new Set<number>());   // ids already shown: new ones slide in
  const fresh = useRef(new Set<number>());

  const categories = filter === 'all' || filter === 'friends' ? undefined : [filter];
  const types = filter === 'friends' ? FRIEND_TYPES : undefined;
  // The filter shown now: an answer for another one (a chip tapped while loading) is dropped.
  const current = useRef(filter);
  current.current = filter;
  const load = useCallback(async (mode: 'first' | 'refresh' | 'more') => {
    if (mode === 'more' && (!cursor || loadingMore)) return;
    if (mode === 'more') setLoadingMore(true);
    const asked = filter;
    try {
      const page = await fetchInbox({ categories, types, cursor: mode === 'more' ? cursor : null, limit: 30 });
      if (current.current !== asked) return;
      if (mode !== 'first') page.items.forEach(i => { if (!known.current.has(i.id)) fresh.current.add(i.id); });
      page.items.forEach(i => known.current.add(i.id));
      setItems(prev => (mode === 'more' && prev ? [...prev, ...page.items.filter(i => !prev.some(p => p.id === i.id))] : page.items));
      // Wave rows: the real state with each waver (answered already? expired?), so "Wave back" is right.
      const wavers = [...new Set(page.items.filter(i => i.type === 'wave' || i.type === 'wave_back' || i.type === 'welcome').map(i => i.actors[0]?.id).filter((x): x is string => !!x))];
      if (wavers.length && account) fetchWaveStates(wavers).then(setWaveStates).catch(() => {});
      setCursor(page.nextCursor);
      setFailed(false);
    } catch {
      if (current.current === asked) {
        setItems(prev => prev ?? []);
        if (mode === 'first') setFailed(true);
      }
    } finally {
      setLoadingMore(false);
    }
  }, [filter, cursor, loadingMore]); // eslint-disable-line react-hooks/exhaustive-deps

  // Another filter: a pending delete is committed first (its undo belongs to the list it left).
  useEffect(() => { if (pendingRef.current) commit(); setItems(null); setCursor(null); setFailed(false); known.current.clear(); load('first'); }, [filter]); // eslint-disable-line react-hooks/exhaustive-deps

  // Once the first page is on screen (its "New" section drawn), everything is seen:
  // the "While you were away" card won't show it again.
  const markedSeen = useRef(false);
  useEffect(() => {
    if (items === null || markedSeen.current) return;
    markedSeen.current = true;
    markNotificationsSeen({ categories: NOTIF_CATEGORIES });
    patchNotifCounts(c => ({ ...c, unseen: { social: 0, game: 0, plans: 0, city: 0, hilads: 0 } }));
  }, [items]);

  // New notifications while the screen is open (the counts store polls): they slide in at the top.
  const lastTotal = useRef(counts.total);
  useEffect(() => {
    if (counts.total > lastTotal.current && items) load('refresh');
    lastTotal.current = counts.total;
  }, [counts.total]); // eslint-disable-line react-hooks/exhaustive-deps

  const onRefresh = async () => {
    setRefreshing(true);
    await Promise.all([load('refresh'), refreshNotifCounts()]);
    setRefreshing(false);
  };

  const readLocally = (ids: number[], read: boolean) => {
    setItems(prev => prev?.map(i => (i.ids.some(id => ids.includes(id)) ? { ...i, read } : i)) ?? prev);
  };
  const open = (item: InboxItem) => {
    if (!item.read) {
      readLocally(item.ids, true);
      markNotificationsRead(item.ids).then(refreshNotifCounts);
    }
    const link = inboxLink(item);
    if (!link) return;
    if (link.startsWith('/user/') && !canAccessProfile(account)) return;
    openRoute(link);
  };
  const toggleRead = (item: InboxItem) => {
    readLocally(item.ids, !item.read);
    (item.read ? markNotificationsUnread(item.ids) : markNotificationsRead(item.ids)).then(refreshNotifCounts);
  };
  // Delete: the row leaves at once, "Notification deleted · Undo" for 5 s, then it's deleted on the server
  // (a swipe while scrolling could delete by mistake; critique fix 5). A second delete commits the first.
  const [pending, setPending] = useState<{ item: InboxItem; index: number } | null>(null);
  const pendingTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const pendingRef = useRef(pending);
  pendingRef.current = pending;
  const commit = useCallback(() => {
    const p = pendingRef.current;
    if (pendingTimer.current) clearTimeout(pendingTimer.current);
    pendingTimer.current = null;
    if (p) deleteNotifications(p.item.ids).then(refreshNotifCounts);
    setPending(null);
  }, []);
  useEffect(() => () => { const p = pendingRef.current; if (p) deleteNotifications(p.item.ids).then(refreshNotifCounts); if (pendingTimer.current) clearTimeout(pendingTimer.current); }, []);
  const remove = (item: InboxItem) => {
    if (pendingRef.current) commit();
    const index = items?.findIndex(i => i.id === item.id) ?? -1;
    setItems(prev => prev?.filter(i => i.id !== item.id) ?? prev);
    setPending({ item, index });
    pendingTimer.current = setTimeout(commit, 5000);
  };
  const undo = () => {
    const p = pendingRef.current;
    if (!p) return;
    if (pendingTimer.current) clearTimeout(pendingTimer.current);
    pendingTimer.current = null;
    setItems(prev => {
      if (!prev) return prev;
      const next = [...prev];
      next.splice(Math.max(0, Math.min(p.index, next.length)), 0, p.item);
      return next;
    });
    setPending(null);
  };

  // "Mark all read": a light sweeps across the list, a success haptic, every row turns calm.
  const sweep = useSharedValue(-1);
  const sweepStyle = useAnimatedStyle(() => ({ transform: [{ translateX: sweep.value * width }], opacity: sweep.value > -1 && sweep.value < 1 ? 1 : 0 }));
  const markAll = () => {
    Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
    if (!reduced) sweep.value = withSequence(withTiming(-1, { duration: 0 }), withTiming(1, { duration: 650, easing: Easing.out(Easing.cubic) }));
    setItems(prev => prev?.map(i => ({ ...i, read: true })) ?? prev);
    if (filter === 'friends') { markNotificationTypesRead(FRIEND_TYPES).then(refreshNotifCounts); return; }
    patchNotifCounts(c => ({ ...c, total: filter === 'all' ? 0 : Math.max(0, c.total - (c.unread[filter] ?? 0)),
      unread: filter === 'all' ? { social: 0, game: 0, plans: 0, city: 0, hilads: 0 } : { ...c.unread, [filter]: 0 } }));
    (filter === 'all' ? markNotificationsRead() : markNotificationCategoriesRead([filter])).then(refreshNotifCounts);
  };

  const sections = useMemo(() => {
    const by = new Map<SectionKey, InboxItem[]>();
    for (const i of items ?? []) {
      if (only && !only.has(i.id)) continue;
      const k = sectionOf(i);
      by.set(k, [...(by.get(k) ?? []), i]);
    }
    return SECTIONS.filter(k => by.has(k)).map(k => ({ key: k, data: by.get(k)! }));
  }, [items, only]);

  // The counts come from their own call: the list itself also says whether something is unread (critique fix 5).
  const anyUnread = (filter === 'all' ? counts.total > 0 : filter === 'friends' ? false : (counts.unread[filter] ?? 0) > 0) || !!items?.some(i => !i.read);
  const chips: Filter[] = ['all', 'friends', ...NOTIF_CATEGORIES];
  const friends = useFriends();
  const pendingFriends = pendingCount(friends);
  // A declined request's row leaves for good (its notification deleted, no undo).
  const gone = useCallback((item: InboxItem) => { setItems(prev => prev?.filter(i => i.id !== item.id) ?? prev); deleteNotifications(item.ids).then(refreshNotifCounts); }, []);

  return (
    <Screen>
      <ScreenHeader title={tc('notifications')} testID="notifications-screen" right={(
        <View style={styles.headerRight}>
          {anyUnread && (
            <Pressable onPress={markAll} hitSlop={8} accessibilityRole="button" testID="mark-all-read">
              <Text style={styles.markAll}>{t('markAllRead')}</Text>
            </Pressable>
          )}
          <IconButton icon="settings-outline" label={t('inbox.settings')} onPress={() => router.push('/notification-settings' as never)} />
        </View>
      )} />

      {/* Filters, always in view above the list. */}
      <View>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.chips}>
          {chips.map(f => {
            const on = filter === f;
            const n = f === 'all' ? counts.total : f === 'friends' ? pendingFriends : counts.unread[f] ?? 0;
            return (
              <Pressable key={f} onPress={() => { Haptics.selectionAsync().catch(() => {}); setOnly(null); setFilter(f); }} accessibilityRole="tab"
                         accessibilityState={{ selected: on }} testID={`inbox-chip-${f}`}
                         style={[styles.chip, on && styles.chipOn]}>
                {f !== 'all' && <Ionicons name={f === 'friends' ? 'people-outline' : CATEGORY_ICON[f]} size={16} color={on ? colors.onSelected : colors.muted} />}
                <Text style={[styles.chipText, on && styles.chipTextOn]}>{f === 'all' ? t('inbox.all') : f === 'friends' ? tm('friends.filter') : t(`inbox.cat.${f}`)}</Text>
                {n > 0 && (
                  <View style={[styles.chipCount, on && styles.chipCountOn]}>
                    <Text style={[styles.chipCountText, on && styles.chipTextOn]}>{n > 99 ? '99+' : n}</Text>
                  </View>
                )}
              </Pressable>
            );
          })}
        </ScrollView>
      </View>

      <PushOffBanner />
      {/* While requests are pending (2026-12-23): "N friend requests · first names · See all", always on top. */}
      {pendingFriends > 0 && (
        <Pressable style={styles.friendStrip} accessibilityRole="button" testID="inbox-friends-strip"
                   onPress={() => { track('friends_entry_tapped', { entry: 'notifications', what: 'strip' }); router.push('/friends?tab=requests&from=notifications' as never); }}>
          <View style={styles.stripFaces}>
            {friends.incoming.slice(0, 2).map((r, i) => (
              <View key={r.id} style={[styles.stripFace, { marginLeft: i ? -10 : 0, borderColor: colors.primaryTint }]}>
                <Avatar uri={r.user.photo ? thumbUrl(r.user.photo) : null} name={r.user.displayName} size={30} fallback="color" />
              </View>
            ))}
          </View>
          <View style={styles.flex}>
            <Text style={styles.stripTitle} numberOfLines={1}>{tm('friends.requestsN', { count: pendingFriends })}</Text>
            <Text style={styles.stripNames} numberOfLines={1}>{friends.incoming.slice(0, 3).map(r => r.user.displayName).join(', ')}</Text>
          </View>
          <Text style={styles.stripLink} maxFontSizeMultiplier={1.3}>{tm('friends.seeAll')}</Text>
        </Pressable>
      )}
      {only && (
        <View style={styles.onlyBar}>
          <Text style={styles.onlyText} numberOfLines={1}>{t('away.title')}</Text>
          <Pressable onPress={() => setOnly(null)} hitSlop={8} accessibilityRole="button" style={styles.onlyAll} testID="inbox-only-all">
            <Text style={styles.onlyAllText}>{t('inbox.all')}</Text>
          </Pressable>
        </View>
      )}

      <View style={styles.flex}>
        {items === null ? <Skeleton /> : (
          <SectionList
            sections={sections}
            keyExtractor={i => String(i.id)}
            stickySectionHeadersEnabled={false}
            renderSectionHeader={({ section }) => <Text style={styles.section}>{t(`inbox.sec.${section.key}`)}</Text>}
            renderItem={({ item }) => {
              const row = <InboxRow item={item} onPress={open} onToggleRead={toggleRead} onDelete={remove} onGone={gone} />;
              if (!fresh.current.has(item.id) || reduced) return row;
              fresh.current.delete(item.id);
              return <Animated.View entering={FadeInDown.springify().damping(14)}>{row}</Animated.View>;
            }}
            onEndReached={() => load('more')}
            onEndReachedThreshold={0.5}
            refreshControl={<RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={colors.primary} colors={[colors.primary]} />}
            contentContainerStyle={!items.length ? styles.emptyWrap : styles.list}
            ListEmptyComponent={failed ? (
              <View style={styles.empty} testID="inbox-error">
                <View style={styles.emptyBubble}><Ionicons name="cloud-offline-outline" size={40} color={colors.primaryOnTint} /></View>
                <Text style={styles.emptyText}>{t('inbox.loadError')}</Text>
                <Button variant="secondary" size="sm" label={tc('retry')} onPress={() => { setItems(null); load('first'); }} testID="inbox-retry" />
              </View>
            ) : (
              <View style={styles.empty} testID="inbox-empty">
                <View style={styles.emptyBubble}>
                  <Ionicons name={EMPTY_ICON[filter]} size={40} color={colors.primaryOnTint} />
                </View>
                <Text style={styles.emptyText}>{filter === 'friends' ? tm('friends.emptyFilter') : t(`inbox.empty.${filter}`)}</Text>
              </View>
            )}
          />
        )}
        {pending && (
          <Animated.View entering={reduced ? undefined : FadeInDown.duration(180)} style={styles.undoBar} testID="inbox-undo-bar" accessibilityLiveRegion="polite">
            <Text style={styles.undoText} numberOfLines={2}>{t('inbox.deleted')}</Text>
            <Pressable onPress={undo} hitSlop={10} accessibilityRole="button" style={styles.undoBtn} testID="inbox-undo">
              <Text style={styles.undoBtnText}>{t('inbox.undo')}</Text>
            </Pressable>
          </Animated.View>
        )}
        <Animated.View pointerEvents="none" style={[styles.sweep, { width: width * 0.5, backgroundColor: tint(colors.cta, 0.18) }, sweepStyle]} />
      </View>
    </Screen>
  );
}

/** Placeholder rows while the first page loads, gently breathing. */
function Skeleton() {
  const styles = useThemedStyles(makeStyles);
  const reduced = useReducedMotion();
  const o = useSharedValue(0.5);
  useEffect(() => {
    if (!reduced) o.value = withSequence(withTiming(1, { duration: 600 }), withTiming(0.5, { duration: 600 }), withTiming(1, { duration: 600 }), withTiming(0.5, { duration: 600 }));
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  const style = useAnimatedStyle(() => ({ opacity: o.value }));
  return (
    <Animated.View style={[styles.list, style]} accessibilityLabel="…">
      {Array.from({ length: 7 }, (_, i) => (
        <View key={i} style={styles.skelRow}>
          <View style={styles.skelAvatar} />
          <View style={styles.skelBody}><View style={[styles.skelLine, { width: '80%' }]} /><View style={[styles.skelLine, { width: '45%' }]} /></View>
        </View>
      ))}
    </Animated.View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  flex:          { flex: 1 },
  friendStrip:   { flexDirection: 'row', alignItems: 'center', gap: Space.md, marginHorizontal: Space.lg, marginBottom: Space.sm, paddingVertical: Space.sm,
                   paddingLeft: Space.md, paddingRight: Space.lg, minHeight: 56, borderRadius: Radius.card, backgroundColor: c.primaryTint },
  stripFaces:    { flexDirection: 'row' },
  stripFace:     { borderWidth: 2, borderRadius: 17 },
  stripTitle:    { fontSize: FontSizes.sm, lineHeight: 19, fontWeight: '800', color: c.primaryOnTint },
  stripNames:    { fontSize: FontSizes.xs, lineHeight: 16, fontWeight: '600', color: c.primaryOnTint },
  stripLink:     { fontSize: FontSizes.sm, fontWeight: '800', color: c.primaryOnTint },
  headerRight:   { flexDirection: 'row', alignItems: 'center', gap: Space.md },
  markAll:       { fontSize: FontSizes.sm, fontWeight: '800', color: c.primaryText },
  chips:         { paddingHorizontal: Space.lg, paddingBottom: Space.md, gap: Space.sm },
  chip:          { flexDirection: 'row', alignItems: 'center', gap: Space.sm, height: 38, paddingHorizontal: Space.lg, borderRadius: Radius.full,
                   borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2 },
  // Selected: the shared peach (the One Peach Rule), never a category colour (critique fix 2, 2026-12-03).
  chipOn:        { backgroundColor: c.selected, borderColor: c.selected },
  chipText:      { fontSize: FontSizes.sm, lineHeight: 18, fontWeight: '800', color: c.text },
  chipTextOn:    { color: c.onSelected },
  chipCount:     { minWidth: 20, height: 20, paddingHorizontal: Space.xs, borderRadius: 10, alignItems: 'center', justifyContent: 'center', backgroundColor: c.primaryTint },
  chipCountOn:   { backgroundColor: c.bg2 },
  chipCountText: { fontSize: FontSizes.tiny, lineHeight: 14, fontWeight: '800', color: c.primaryOnTint },
  list:          { paddingBottom: 32 },
  onlyBar:       { flexDirection: 'row', alignItems: 'center', gap: Space.md, marginHorizontal: Space.lg, marginTop: Space.sm, paddingVertical: Space.sm, paddingLeft: Space.lg, paddingRight: Space.sm,
                   borderRadius: Radius.card, backgroundColor: c.primaryTint },
  onlyText:      { flex: 1, fontSize: FontSizes.sm, fontWeight: '800', color: c.primaryOnTint },
  onlyAll:       { height: 30, paddingHorizontal: Space.md, borderRadius: 15, backgroundColor: c.bg2, justifyContent: 'center' },
  onlyAllText:   { fontSize: FontSizes.xs, fontWeight: '800', color: c.text },
  section:       { paddingHorizontal: Space.lg, paddingTop: Space.lg, paddingBottom: Space.xs, fontSize: FontSizes.xs, lineHeight: 17, fontWeight: '800', color: c.muted, backgroundColor: c.bg },
  emptyWrap:     { flexGrow: 1 },
  empty:         { flex: 1, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 40, paddingVertical: 60, gap: Space.lg },
  emptyBubble:   { width: 96, height: 96, borderRadius: 48, alignItems: 'center', justifyContent: 'center', backgroundColor: c.primaryTint },
  emptyText:     { fontSize: FontSizes.body, lineHeight: 22, fontWeight: '700', color: c.text, textAlign: 'center' },
  sweep:         { position: 'absolute', top: 0, bottom: 0, left: 0 },
  // The undo bar: ink on the ground's opposite, at the bottom, thumb height (critique fix 5).
  undoBar:       { position: 'absolute', left: Space.lg, right: Space.lg, bottom: Space.xl, flexDirection: 'row', alignItems: 'center', gap: Space.md,
                   paddingLeft: Space.lg, paddingRight: Space.xs, minHeight: 52, borderRadius: Radius.card, backgroundColor: c.text,
                   shadowColor: c.shadow, shadowOpacity: 0.16, shadowRadius: 22, shadowOffset: { width: 0, height: 10 }, elevation: 6 },
  undoText:      { flex: 1, fontSize: FontSizes.sm, lineHeight: 19, fontWeight: '700', color: c.bg },
  undoBtn:       { minHeight: 44, paddingHorizontal: Space.lg, justifyContent: 'center' },
  undoBtnText:   { fontSize: FontSizes.sm, fontWeight: '800', color: c.primaryTint },
  skelRow:       { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingHorizontal: Space.lg, paddingVertical: Space.md },
  skelAvatar:    { width: 46, height: 46, borderRadius: 23, backgroundColor: c.bg3 },
  skelBody:      { flex: 1, gap: Space.sm },
  skelLine:      { height: 12, borderRadius: 6, backgroundColor: c.bg3 },
});

