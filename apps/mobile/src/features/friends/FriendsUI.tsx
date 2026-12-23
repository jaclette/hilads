import { useEffect } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import Animated, { FadeInDown, FadeOutDown, useReducedMotion } from 'react-native-reanimated';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useRouter, usePathname } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import i18n from '@/i18n';
import { Space, Radius, Type, Gutter, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, CityFlag, Tappable } from '@/ui';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';
import { thumbUrl } from '@/lib/imageThumb';
import { track } from '@/services/analytics';
import type { FriendPerson, FriendReq } from '@/api/friendRequests';
import {
  acceptRequest, clearJustFriends, declineRequest, pendingCount, useFriends, useJustFriends, type FriendsWhere,
} from './store';

/**
 * The friends pieces shared by Hi › People, Notifications, the Passport and the Friends screen
 * (2026-12-23, docs/mockups/friend-requests.html): a request row (Accept + decline), the requests card,
 * the "Your friends · N" row and the "You're friends · Say hi" confirmation.
 */

/** "just now", "12 min ago", "4 h ago", "3 days ago" (unix seconds). */
export function agoText(sec: number | null | undefined): string {
  if (!sec) return '';
  const s = Math.max(0, Date.now() / 1000 - sec);
  const t = (k: string, count?: number) => i18n.t(`friends.ago.${k}`, { ns: 'misc', count });
  if (s < 300) return t('now');
  if (s < 3600) return t('min', Math.floor(s / 60));
  if (s < 86400) return t('h', Math.floor(s / 3600));
  return t('d', Math.floor(s / 86400));
}

/** "🇫🇷 Paris · 4 h ago": flag, city, then whatever comes after. */
export function PlaceLine({ person, after }: { person: FriendPerson; after?: string }) {
  const styles = useThemedStyles(makeStyles);
  const text = [person.cityName, after].filter(Boolean).join(' · ');
  if (!text && !person.country) return null;
  return (
    <View style={styles.place}>
      {person.country ? <CityFlag country={person.country} size={13} /> : null}
      <Text style={styles.placeText} numberOfLines={1}>{text}</Text>
    </View>
  );
}

export function openProfile(router: ReturnType<typeof useRouter>, p: FriendPerson) {
  router.push({ pathname: '/user/[id]', params: { id: p.id, name: p.displayName } } as never);
}

/** One request I received: avatar, name, place · when, Accept and a round decline. The row opens the profile. */
export function RequestRow({ req, where, divider = true }: { req: FriendReq; where: FriendsWhere; divider?: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('misc');
  const router = useRouter();
  const p = req.user;
  return (
    <Tappable style={[styles.reqRow, divider && styles.divider]} onPress={() => openProfile(router, p)} accessibilityRole="button"
              accessibilityLabel={p.displayName} testID="friend-request-row">
      <Avatar uri={p.photo ? thumbUrl(p.photo) : null} name={p.displayName} size={44} fallback="color" />
      <View style={styles.reqBody}>
        <Text style={styles.name} numberOfLines={1}>{p.displayName}</Text>
        <PlaceLine person={p} after={agoText(req.createdAt)} />
      </View>
      <AcceptButton onPress={() => acceptRequest(req.id, where)} />
      <Tappable style={styles.decline} onPress={() => declineRequest(req.id, where)} hitSlop={6} accessibilityRole="button"
                accessibilityLabel={t('friendReq.decline')} testID="friend-request-decline">
        <Ionicons name="close" size={18} color={colors.muted} />
      </Tappable>
    </Tappable>
  );
}

export function AcceptButton({ onPress }: { onPress: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('misc');
  return (
    <Tappable style={[styles.accept, ctaSurface(colors)]} onPress={onPress} hitSlop={4} accessibilityRole="button" testID="friend-request-accept">
      <CtaFill />
      <Ionicons name="checkmark" size={16} color={colors.onCtaFill} />
      <Text style={[styles.acceptText, { color: colors.onCtaFill }]} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('friendReq.accept')}</Text>
    </Tappable>
  );
}

/**
 * Hi › People, on top: "Friend requests (n) · Sent · N" with up to three rows, only while one is pending.
 * More than three: "See all n" opens the Friends screen on Requests.
 */
export function FriendRequestsCard({ where }: { where: FriendsWhere }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('misc');
  const router = useRouter();
  const s = useFriends();
  const n = pendingCount(s);
  if (n === 0) return null;
  const go = (tab: 'requests' | 'sent', what: string) => {
    track('friends_entry_tapped', { entry: where, what });
    router.push(`/friends?tab=${tab}&from=${where}` as never);
  };
  return (
    <View style={[styles.card, { borderColor: colors.cta }]} testID="friend-requests-card">
      <View style={styles.cardHead}>
        <Ionicons name="person-add-outline" size={18} color={colors.primaryText} />
        <Text style={styles.cardTitle} numberOfLines={1}>{t('friendReq.title')}</Text>
        <View style={[styles.count, { backgroundColor: colors.cta }]}><Text style={[styles.countText, { color: colors.onCta }]}>{n}</Text></View>
        <View style={styles.flex} />
        {s.outgoing.length > 0 && (
          <Tappable onPress={() => go('sent', 'sent')} hitSlop={10} accessibilityRole="button" testID="friend-requests-sent">
            <Text style={styles.link} maxFontSizeMultiplier={1.3}>{t('friends.sentN', { count: s.outgoing.length })}</Text>
          </Tappable>
        )}
      </View>
      {s.incoming.slice(0, 3).map(r => <RequestRow key={r.id} req={r} where={where} />)}
      {n > 3 && (
        <Tappable style={[styles.more, styles.divider]} onPress={() => go('requests', 'see_all')} accessibilityRole="button">
          <Text style={styles.link}>{t('friends.seeAllN', { count: n })}</Text>
        </Tappable>
      )}
    </View>
  );
}

/** "Your friends · N" with a few faces; opens the Friends screen. Shown even with no friend yet (it says 0). */
export function FriendsRow({ where, style }: { where: FriendsWhere; style?: object }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('misc');
  const router = useRouter();
  const s = useFriends();
  return (
    <Tappable style={[styles.friendsRow, style]} accessibilityRole="button" testID="friends-row"
              onPress={() => { track('friends_entry_tapped', { entry: where, what: 'friends' }); router.push(`/friends?tab=friends&from=${where}` as never); }}>
      {s.friends.length > 0 && (
        <View style={styles.faces}>
          {s.friends.slice(0, 3).map((f, i) => (
            <View key={f.id} style={[styles.face, { marginLeft: i ? -8 : 0, borderColor: colors.bg2 }]}>
              <Avatar uri={f.photo ? thumbUrl(f.photo) : null} name={f.displayName} size={26} fallback="color" />
            </View>
          ))}
        </View>
      )}
      <Text style={styles.friendsText} numberOfLines={1}>
        {t('friends.yourFriends')}{s.loaded ? <Text style={styles.friendsN}>{` · ${s.friends.length}`}</Text> : null}
      </Text>
      <Ionicons name="chevron-forward" size={18} color={colors.muted} />
    </Tappable>
  );
}

/**
 * After an accept, anywhere (mounted once at the root): "You're friends with @x" and "Say hi" (the private chat).
 * Leaves after 6 s, on Say hi, or on the ×.
 */
export function JustFriendsBanner() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('misc');
  const router = useRouter();
  const path = usePathname();
  const insets = useSafeAreaInsets();
  const reduced = useReducedMotion();
  const just = useJustFriends();
  useEffect(() => {
    if (!just) return;
    const id = setTimeout(clearJustFriends, 6000);
    return () => clearTimeout(id);
  }, [just]);
  if (!just) return null;
  const p = just.person;
  // Above the tab bar on the tabs, near the bottom elsewhere.
  const onTabs = !path || ['/today', '/map', '/trip', '/passport', '/challenges', '/chat', '/ranks', '/'].includes(path);
  return (
    <Animated.View entering={reduced ? undefined : FadeInDown.duration(220)} exiting={reduced ? undefined : FadeOutDown.duration(180)}
                   style={[styles.banner, { bottom: insets.bottom + (onTabs ? 72 : Space.lg) }]} testID="just-friends" accessibilityLiveRegion="polite">
      <Avatar uri={p.photo ? thumbUrl(p.photo) : null} name={p.displayName} size={36} fallback="color" />
      <Text style={styles.bannerText} numberOfLines={2}>{t('friends.youreFriendsWith', { name: p.displayName })}</Text>
      <Tappable style={[styles.sayHi, ctaSurface(colors)]} accessibilityRole="button" testID="just-friends-say-hi"
                onPress={() => {
                  track('friends_say_hi', { where: path ?? '' });
                  clearJustFriends();
                  router.push({ pathname: '/dm/[id]', params: { id: p.id, name: p.displayName } } as never);
                }}>
        <CtaFill />
        <Text style={[styles.acceptText, { color: colors.onCtaFill }]} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('friends.sayHi')}</Text>
      </Tappable>
      <Tappable onPress={() => { clearJustFriends(); }} hitSlop={10} accessibilityRole="button" accessibilityLabel={t('close', { ns: 'common' })}>
        <Ionicons name="close" size={18} color={colors.bg} />
      </Tappable>
    </Animated.View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  flex:        { flex: 1 },
  place:       { flexDirection: 'row', alignItems: 'center', gap: Space.xs, minWidth: 0 },
  placeText:   { ...Type.caption, color: c.muted, flexShrink: 1 },
  reqRow:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingVertical: Space.sm, minHeight: 60 },
  divider:     { borderTopWidth: 1, borderTopColor: c.line },
  reqBody:     { flex: 1, minWidth: 0, gap: 2 },
  name:        { ...Type.label, fontSize: 15, color: c.text },
  accept:      { flexDirection: 'row', alignItems: 'center', gap: 4, height: 38, paddingHorizontal: Space.md, borderRadius: 999, overflow: 'visible' },
  acceptText:  { ...Type.caption, fontWeight: '800' },
  decline:     { width: 38, height: 38, borderRadius: 19, borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2, alignItems: 'center', justifyContent: 'center' },
  card:        { borderWidth: 2, borderRadius: Radius.card, backgroundColor: c.bg2, paddingHorizontal: Space.md, paddingTop: Space.md, paddingBottom: Space.xs },
  cardHead:    { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingBottom: Space.sm },
  cardTitle:   { ...Type.label, fontSize: 15, color: c.text, flexShrink: 1 },
  count:       { minWidth: 22, height: 22, paddingHorizontal: 6, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  countText:   { fontSize: 12, lineHeight: 15, fontWeight: '800' },
  link:        { ...Type.caption, fontWeight: '800', color: c.primaryText },
  more:        { paddingVertical: Space.md, alignItems: 'center' },
  friendsRow:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 52, paddingHorizontal: Space.md, borderRadius: Radius.card,
                 borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2 },
  faces:       { flexDirection: 'row' },
  face:        { borderWidth: 2, borderRadius: 15 },
  friendsText: { ...Type.label, fontSize: 15, color: c.text, flex: 1 },
  friendsN:    { color: c.muted, fontWeight: '600' },
  banner:      { position: 'absolute', left: Gutter, right: Gutter, flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 56,
                 paddingLeft: Space.sm, paddingRight: Space.md, paddingVertical: Space.sm, borderRadius: Radius.card, backgroundColor: c.text,
                 shadowColor: c.shadow, shadowOpacity: 0.18, shadowRadius: 22, shadowOffset: { width: 0, height: 10 }, elevation: 8 },
  bannerText:  { ...Type.caption, fontWeight: '800', color: c.bg, flex: 1 },
  sayHi:       { height: 36, paddingHorizontal: Space.md, borderRadius: 999, alignItems: 'center', justifyContent: 'center' },
});
