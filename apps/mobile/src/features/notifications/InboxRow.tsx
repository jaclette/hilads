import { memo, useRef } from 'react';
import { Pressable, Text, View, StyleSheet } from 'react-native';
import ReanimatedSwipeable, { type SwipeableMethods } from 'react-native-gesture-handler/ReanimatedSwipeable';
import { Image } from 'expo-image';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import * as Haptics from 'expo-haptics';
import { Space, FontSizes, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, BrandMark } from '@/ui';
import { tint } from '@/ui/joy';
import { thumbUrl } from '@/lib/imageThumb';
import type { InboxItem } from '@/api/notifications';
import { relativeTime } from './NotifRow';
import { rowText } from './inboxText';
import { CATEGORY_ICON, categoryColor } from './categories';
import { WaveButton } from '@/features/members/WaveButton';
import { acceptRequest, declineRequest, useFriends } from '@/features/friends/store';
import { AcceptButton } from '@/features/friends/FriendsUI';

type IconName = React.ComponentProps<typeof Ionicons>['name'];
/** Game rows get a drawn icon instead of an avatar (critique fix 3, 2026-12-03: icons, not emoji). */
export const GAME_ICON: Record<string, IconName> = { daily_result: 'trophy-outline', daily_local_pass: 'ticket-outline', daily_rank: 'podium-outline',
  daily_twist_completed: 'repeat-outline', daily_twist_picked: 'repeat-outline', daily_season_result: 'flag-outline', daily_season_ending: 'hourglass-outline',
  daily_perfect_week: 'flame-outline', daily_friend_joined: 'people-outline', daily_friend_signed_up: 'person-add-outline', daily_crew_bonus: 'gift-outline',
  // Finish your passport (ProfileNudge, 2026-12-19).
  profile_incomplete: 'person-circle-outline',
  // Confirm your email (EmailNudge, 2026-12-20): opens the Trip tab.
  email_unconfirmed: 'mail-outline' };

/**
 * One inbox item (V6): avatar (stacked when several people) with the
 * category's icon on its corner, the sentence with bold names, a quote for
 * comments, the time, and the photo on the right. Unread: the shared peach
 * ground and a peach dot (one look for every category). Swipe right: read / unread; swipe left: delete.
 */
export const InboxRow = memo(function InboxRow({ item, onPress, onToggleRead, onDelete, onGone }: {
  item: InboxItem;
  onPress: (item: InboxItem) => void;
  onToggleRead: (item: InboxItem) => void;
  onDelete: (item: InboxItem) => void;
  /** The row leaves for good, no undo (a friend request declined right in it). */
  onGone?: (item: InboxItem) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme } = useTheme();
  const { t } = useTranslation('notifications');
  const ref = useRef<SwipeableMethods>(null);
  const text = rowText(item, t);
  const cat = categoryColor(item.category, theme === 'dark');
  const unread = !item.read;
  const icon = GAME_ICON[item.type];
  // A Hilads notification (an announcement) or one without a person: the Hilads logo (as on the web), not a "✨" letter avatar.
  const system = !icon && (item.category === 'hilads' || !item.actors[0]?.name);
  const thumb = item.object?.kind === 'photo' ? item.object.thumbUrl : null;

  return (
    <ReanimatedSwipeable
      ref={ref}
      friction={1.6}
      leftThreshold={70}
      rightThreshold={70}
      overshootLeft={false}
      overshootRight={false}
      // An opaque ground under the row: an unread row's tint is translucent, and the swipe
      // actions lie right behind it (SDK 58's swipeable keeps them laid out: they showed through).
      childrenContainerStyle={{ backgroundColor: colors.bg }}
      renderLeftActions={() => (
        <View style={[styles.action, styles.actionLeft, { backgroundColor: colors.primary }]}>
          <Ionicons name={unread ? 'mail-open-outline' : 'mail-unread-outline'} size={20} color={colors.white} />
          <Text style={styles.actionText}>{unread ? t('inbox.read') : t('inbox.unread')}</Text>
        </View>
      )}
      renderRightActions={() => (
        <View style={[styles.action, styles.actionRight, { backgroundColor: colors.red }]}>
          <Ionicons name="trash-outline" size={20} color={colors.white} />
          <Text style={styles.actionText}>{t('inbox.delete')}</Text>
        </View>
      )}
      onSwipeableOpen={dir => {
        Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
        if (String(dir) === 'right') onToggleRead(item);   // swiped right: the left action (read / unread)
        else onDelete(item);
        ref.current?.close();
      }}
    >
      <Pressable onPress={() => onPress(item)} style={[styles.row, unread && styles.rowUnread]}
                 accessibilityRole="button" testID="inbox-row"
                 accessibilityLabel={[text.parts.map(p => p.text).join(''), text.quote, relativeTime(item.created_at)].filter(Boolean).join('. ')}>
        <View style={styles.lead}>
          {icon ? (
            <View style={[styles.gameIcon, { backgroundColor: tint(cat.fill, 0.22) }]}><Ionicons name={icon} size={24} color={cat.text} /></View>
          ) : system ? (
            <View style={styles.logo}><BrandMark size="md" /></View>
          ) : item.actors.length > 1 ? (
            <View style={styles.stack}>
              <View style={[styles.stackBack, { borderColor: colors.bg }]}><Avatar uri={item.actors[1].photoUrl} name={item.actors[1].name} size={32} /></View>
              <View style={[styles.stackFront, { borderColor: colors.bg }]}><Avatar uri={item.actors[0].photoUrl} name={item.actors[0].name} size={32} /></View>
            </View>
          ) : (
            <Avatar uri={item.actors[0]?.photoUrl ?? null} name={item.actors[0].name} size={46} />
          )}
          {!icon && !system && (
            <View style={[styles.catBadge, { backgroundColor: cat.fill, borderColor: colors.bg }]}>
              <Ionicons name={CATEGORY_ICON[item.category]} size={12} color={cat.onFill} />
            </View>
          )}
        </View>
        <View style={styles.body}>
          <Text style={styles.sentence} numberOfLines={3}>
            {text.parts.map((p, i) => <Text key={i} style={p.bold ? styles.bold : undefined}>{p.text}</Text>)}
          </Text>
          {!!text.quote && <Text style={styles.quote} numberOfLines={2}>“{text.quote}”</Text>}
          <Text style={[styles.time, unread && styles.timeUnread]}>{relativeTime(item.created_at)}</Text>
        </View>
        {thumb ? <Image source={{ uri: thumbUrl(thumb) ?? thumb }} style={styles.thumb} contentFit="cover" cachePolicy="memory-disk" /> : null}
        {/* Wave 👋: "Wave back" right in the row (a wave back: the suggestion to chat). */}
        {(item.type === 'wave' || item.type === 'wave_back' || item.type === 'welcome') && item.actors[0]?.id ? (
          <WaveButton user={{ id: item.actors[0].id, displayName: item.actors[0].name }} initial={item.type === 'wave_back' ? 'mutual' : 'received'} source="notification" />
        ) : null}
        {/* "X wants to be friends": Accept and decline right in the row, then "You're friends" (2026-12-23). */}
        {item.type === 'friend_request_received' ? <FriendRowAction item={item} onGone={onGone} /> : null}
        {unread && <View style={styles.dot} />}
      </Pressable>
    </ReanimatedSwipeable>
  );
});

/** A friend request's row: Accept + decline while it's pending, "You're friends" once accepted, nothing otherwise. */
function FriendRowAction({ item, onGone }: { item: InboxItem; onGone?: (item: InboxItem) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const tm = useTranslation('misc').t;
  const friends = useFriends();
  const requestId = typeof item.data?.requestId === 'string' ? item.data.requestId : null;
  const actorId = item.actors[0]?.id ?? null;
  if (!friends.loaded) return null;
  const pending = requestId ? friends.incoming.find(r => r.id === requestId) : null;
  if (pending) {
    return (
      <View style={styles.friendActions}>
        <AcceptButton onPress={() => acceptRequest(pending.id, 'notification_row')} />
        <Pressable style={styles.friendDecline} hitSlop={6} accessibilityRole="button" accessibilityLabel={tm('friendReq.decline')} testID="inbox-friend-decline"
                   onPress={() => declineRequest(pending.id, 'notification_row').then(ok => { if (ok) onGone?.(item); })}>
          <Ionicons name="close" size={18} color={colors.muted} />
        </Pressable>
      </View>
    );
  }
  if (actorId && friends.friends.some(f => f.id === actorId)) {
    return (
      <View style={styles.friendsNow} testID="inbox-friends-now">
        <Ionicons name="checkmark" size={14} color={colors.primaryOnTint} />
        <Text style={styles.friendsNowText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{tm('friends.youreFriends')}</Text>
      </View>
    );
  }
  return null;
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  friendActions:  { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  friendDecline:  { width: 38, height: 38, borderRadius: 19, borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2, alignItems: 'center', justifyContent: 'center' },
  friendsNow:     { flexDirection: 'row', alignItems: 'center', gap: 4, height: 32, paddingHorizontal: Space.md, borderRadius: 16, backgroundColor: c.primaryTint },
  friendsNowText: { fontSize: FontSizes.xs, fontWeight: '800', color: c.primaryOnTint },
  row:        { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingVertical: Space.md, paddingLeft: Space.lg, paddingRight: Space.xl, backgroundColor: c.bg },
  // Unread: one look for every category, the shared peach (critique fix 2, 2026-12-03); the category stays in the corner icon.
  rowUnread:  { backgroundColor: c.primaryTint },
  timeUnread: { color: c.text },
  lead:       { width: 46, height: 46 },
  stack:      { width: 46, height: 46 },
  stackBack:  { position: 'absolute', top: 0, right: 0, borderRadius: 18, borderWidth: 2 },
  stackFront: { position: 'absolute', bottom: 0, left: 0, borderRadius: 18, borderWidth: 2 },
  logo:       { width: 46, height: 46, alignItems: 'center', justifyContent: 'center' },
  gameIcon:   { width: 46, height: 46, borderRadius: 23, alignItems: 'center', justifyContent: 'center' },
  catBadge:   { position: 'absolute', right: -4, bottom: -4, width: 22, height: 22, borderRadius: 11, borderWidth: 2,
                alignItems: 'center', justifyContent: 'center' },
  body:       { flex: 1, gap: Space.xxs },
  sentence:   { fontSize: FontSizes.body, lineHeight: 20, color: c.text },
  bold:       { fontWeight: '800' },
  quote:      { fontSize: FontSizes.sm, lineHeight: 19, color: c.muted },
  time:       { fontSize: FontSizes.xs, lineHeight: 16, fontWeight: '700', color: c.muted, marginTop: Space.xxs },
  thumb:      { width: 48, height: 48, borderRadius: 10, backgroundColor: c.bg3 },
  dot:        { position: 'absolute', right: 8, top: '50%', width: 8, height: 8, borderRadius: 4, backgroundColor: c.primary },
  action:     { width: 96, alignItems: 'center', justifyContent: 'center', gap: Space.xs },
  actionLeft: { borderTopRightRadius: Radius.card, borderBottomRightRadius: Radius.card },
  actionRight: { borderTopLeftRadius: Radius.card, borderBottomLeftRadius: Radius.card },
  actionText: { fontSize: FontSizes.xs, fontWeight: '800', color: c.white },
});
