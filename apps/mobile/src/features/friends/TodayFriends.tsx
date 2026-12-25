import { useEffect, useRef } from 'react';
import { ScrollView, StyleSheet, Text, View } from 'react-native';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Radius, Space, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, Tappable } from '@/ui';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';
import { thumbUrl } from '@/lib/imageThumb';
import { track } from '@/services/analytics';
import type { FriendToday, Suggestion } from '@/api/friendsToday';
import { addSuggestion, useFriendsToday, useSuggestionSent } from './today';
import { requestStoreReview } from '@/features/review/review';

/**
 * Friends today (2026-12-23, docs/mockups/friends-today.html), under Today's header: "Your friends today",
 * my bubble ("Your turn", then my photo), each friend's (posted first, then the longest streak), and
 * "N streaks are waiting for you". No friend yet: "Add a friend to start a streak" and three suggestions.
 * Hidden for a guest and when the server doesn't answer (older backend).
 */
let streakAsked: string | null = null;

export function TodayFriends({ signedIn }: { signedIn: boolean }) {
  const { data } = useFriendsToday(signedIn);
  const shown = useRef<string | null>(null);
  useEffect(() => {
    if (!data || shown.current === data.date) return;
    shown.current = data.date;
    track('friends_bar_shown', { friends: data.friends.length, posted: data.posted });
  }, [data]);
  // A 3-day streak with a friend reached today (both posted): the store's review window may follow, two seconds after
  // the bar shows it (there is no streak celebration of ours to wait for). Once per day (features/review, 2026-12-24).
  useEffect(() => {
    if (!data?.me.posted || streakAsked === data.date) return;
    if (!data.friends.some(f => f.posted && f.streak === 3)) return;
    streakAsked = data.date;
    const id = setTimeout(() => void requestStoreReview('friend_streak'), 2000);
    return () => clearTimeout(id);
  }, [data]);
  if (!signedIn || !data) return null;
  if (data.friends.length === 0) return data.suggestions.length ? <NoFriendCard suggestions={data.suggestions} where="today" /> : null;
  return <FriendsBar />;
}

function FriendsBar() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('misc');
  const router = useRouter();
  const { data } = useFriendsToday(true);
  if (!data) return null;
  const me = data.me;
  const myThumb = me.proof ? thumbUrl(me.proof.thumbUrl ?? me.proof.photoUrl) : null;
  const tap = (f: FriendToday) => {
    track('friends_bubble_tapped', { friend_posted: f.posted, me_posted: me.posted, streak: f.streak });
    if (f.posted) router.push({ pathname: '/friend-today/[id]', params: { id: f.user.id, source: 'bar' } } as never);
    else router.push({ pathname: '/user/[id]', params: { id: f.user.id, source: 'friends_today' } } as never);
  };
  return (
    <View testID="friends-today">
      <View style={styles.head}>
        <Text style={styles.title} accessibilityRole="header">{t('friendsToday.title')}</Text>
        <Text style={styles.count}>{t('friendsToday.postedOf', { n: data.posted, total: data.friends.length })}</Text>
      </View>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.row}>
        <Tappable style={styles.bubble} accessibilityRole="button" testID="friends-today-me"
                  accessibilityLabel={me.posted ? t('friendsToday.youPosted') : t('friendsToday.yourTurn')}
                  onPress={() => router.push((me.posted ? '/daily/today?source=friends_bar' : '/daily/proof') as never)}>
          <View style={[styles.ring, { borderColor: colors.ctaTop }]}>
            {myThumb
              ? <Avatar uri={myThumb} name="me" size={50} />
              : <View style={styles.camera}><Ionicons name="camera-outline" size={22} color={colors.primaryOnTint} /></View>}
            {me.posted && <Check />}
          </View>
          <Text style={[styles.name, styles.turn]} numberOfLines={1}>{me.posted ? t('friendsToday.you') : t('friendsToday.yourTurn')}</Text>
          <Text style={styles.sub}> </Text>
        </Tappable>
        {data.friends.map(f => (
          <Tappable key={f.user.id} style={styles.bubble} accessibilityRole="button" testID={`friends-today-${f.user.id}`}
                    accessibilityLabel={[f.user.displayName, f.posted ? t('friendsToday.a11yPosted') : t('friendsToday.a11yNotYet'),
                      f.isNew ? t('friendsToday.new') : f.streak > 0 ? t('friendsToday.streak', { count: f.streak }) : null].filter(Boolean).join(', ')}
                    onPress={() => tap(f)}>
            <View style={[styles.ring, f.posted ? { borderColor: colors.ctaTop } : styles.ringOpen]}>
              <Avatar uri={f.user.photo ? thumbUrl(f.user.photo) : null} name={f.user.displayName} size={50} />
              {f.posted && <Check />}
            </View>
            <Text style={styles.name} numberOfLines={1}>{f.user.displayName}</Text>
            {/* "new" for a new friendship, the flame only for a streak running (never a flame and 0, owner 2026-12-25). */}
            {f.isNew
              ? <Text style={styles.sub}>{t('friendsToday.new')}</Text>
              : f.streak > 0 ? <Flame n={f.streak} /> : <Text style={styles.sub}> </Text>}
          </Tappable>
        ))}
      </ScrollView>
      {data.waiting > 0 && (
        <View style={styles.waiting}>
          <Text style={styles.waitingText}>
            <Text style={styles.waitingBold}>{t('friendsToday.waiting', { count: data.waiting })}</Text> {t('friendsToday.waitingKeep')}
          </Text>
        </View>
      )}
    </View>
  );
}

export function Flame({ n, size = 15 }: { n: number; size?: number }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  return (
    <View style={styles.flame}>
      <Ionicons name="flame" size={size} color={colors.ctaTop} />
      <Text style={styles.flameN}>{n}</Text>
    </View>
  );
}

function Check() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  return <View style={styles.check}><Ionicons name="checkmark" size={11} color={colors.white} /></View>;
}

/** "Add a friend to start a streak" with up to three suggestions ("Add" reads "Sent" after). Also the friends ranking's empty state. */
export function NoFriendCard({ suggestions, where, title, body }: { suggestions: Suggestion[]; where: string; title?: string; body?: string }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('misc');
  const router = useRouter();
  const sent = useSuggestionSent();
  return (
    <View style={styles.invite} testID="friends-suggestions">
      <Text style={styles.inviteTitle}>{title ?? t('friendsToday.noFriendTitle')}</Text>
      <Text style={styles.inviteBody}>{body ?? t('friendsToday.noFriendBody')}</Text>
      <View style={styles.suggestions}>
        {suggestions.slice(0, 3).map(s => {
          const done = !!sent[s.user.id];
          return (
            <View key={s.user.id} style={styles.suggestion}>
              <Tappable onPress={() => router.push({ pathname: '/user/[id]', params: { id: s.user.id, source: 'friends_suggestion' } } as never)}
                        accessibilityRole="button" accessibilityLabel={s.user.displayName} style={styles.suggestionWho}>
                <Avatar uri={s.user.photo ? thumbUrl(s.user.photo) : null} name={s.user.displayName} size={44} />
                <Text style={styles.suggestionName} numberOfLines={1}>{s.user.displayName}</Text>
                <Text style={styles.suggestionWhy} numberOfLines={2}>{t(`friendsToday.reason.${s.reason}`)}</Text>
              </Tappable>
              <Tappable style={[styles.add, done ? styles.addDone : ctaSurface(colors)]} disabled={done}
                        accessibilityRole="button" accessibilityState={{ disabled: done }}
                        testID={`suggestion-add-${s.user.id}`} onPress={() => addSuggestion(s.user.id, where, s.reason)}>
                {!done && <CtaFill />}
                <Text style={[styles.addText, { color: done ? colors.primaryOnTint : colors.onCtaFill }]} numberOfLines={1} maxFontSizeMultiplier={1.3}>
                  {done ? t('friendsToday.sent') : t('friendsToday.add')}
                </Text>
              </Tappable>
            </View>
          );
        })}
      </View>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  head:     { flexDirection: 'row', alignItems: 'baseline', justifyContent: 'space-between', marginBottom: Space.sm },
  title:    { fontSize: 16, fontWeight: '800', color: c.text },
  count:    { fontSize: 13, fontWeight: '700', color: c.muted },
  row:      { gap: 6, paddingRight: Space.sm },
  bubble:   { width: 66, alignItems: 'center', gap: 3 },
  ring:     { borderWidth: 3, borderRadius: 999, padding: 2 },
  ringOpen: { borderColor: c.line, borderStyle: 'dashed' },
  camera:   { width: 50, height: 50, borderRadius: 25, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  check:    { position: 'absolute', right: -2, bottom: -2, width: 18, height: 18, borderRadius: 9, backgroundColor: c.green,
              borderWidth: 2, borderColor: c.bg, alignItems: 'center', justifyContent: 'center' },
  name:     { fontSize: 12, fontWeight: '700', color: c.text, maxWidth: 66 },
  turn:     { fontWeight: '800', color: c.primaryText },
  sub:      { fontSize: 11, color: c.muted, minHeight: 16 },
  flame:    { flexDirection: 'row', alignItems: 'center', gap: 1, minHeight: 16 },
  flameN:   { fontSize: 13, fontWeight: '800', color: c.primaryText },
  waiting:  { marginTop: Space.md, borderRadius: 14, backgroundColor: c.primaryTint, paddingVertical: 10, paddingHorizontal: 12 },
  waitingText: { fontSize: 14, lineHeight: 19, color: c.primaryOnTint },
  waitingBold: { fontWeight: '800' },
  invite:   { borderRadius: 22, backgroundColor: c.primaryTint, borderWidth: 1.5, borderColor: c.line, padding: 14 },
  inviteTitle: { fontSize: 16, fontWeight: '800', color: c.primaryOnTint },
  inviteBody:  { fontSize: 13, lineHeight: 18, color: c.muted, marginTop: 3, marginBottom: 12 },
  suggestions: { flexDirection: 'row', gap: Space.sm },
  suggestion:  { flex: 1, minWidth: 0, borderRadius: 16, borderWidth: 1.5, borderColor: c.line, backgroundColor: c.elevated,
                 paddingVertical: 10, paddingHorizontal: 8, alignItems: 'center', gap: 6 },
  suggestionWho:  { alignItems: 'center', gap: 4, alignSelf: 'stretch' },
  suggestionName: { fontSize: 13, fontWeight: '800', color: c.text, maxWidth: '100%' },
  suggestionWhy:  { fontSize: 11, lineHeight: 14, color: c.muted, textAlign: 'center', minHeight: 28 },
  add:      { minHeight: 32, borderRadius: Radius.control, paddingHorizontal: 14, alignItems: 'center', justifyContent: 'center', overflow: 'hidden' },
  addDone:  { backgroundColor: c.primaryTint },
  addText:  { fontSize: 13, fontWeight: '800' },
});
