import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, ScrollView, StyleSheet, Text, View, type ViewInstance } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Image } from 'expo-image';
import { Ionicons } from '@expo/vector-icons';
import { captureRef } from 'react-native-view-shot';
import { Radius, Space, Spacing, type ThemeColors } from '@/constants';
import { Avatar, BrandMark, Button, CityFlag, CoverScrim, ScreenHeader, Tappable } from '@/ui';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { useDailyToday } from '@/hooks/useDaily';
import { mediumUrl, thumbUrl } from '@/lib/imageThumb';
import { shortCityName } from '@/i18n/cityName';
import { track } from '@/services/analytics';
import { proofUrl } from '@/features/share/content';
import { shareTo } from '@/features/share/targets';
import type { FriendToday, FriendsTodayProof } from '@/api/friendsToday';
import { refreshFriendsToday, useFriendsToday } from '@/features/friends/today';
import { Flame } from '@/features/friends/TodayFriends';
import { NudgeButton } from '@/features/friends/NudgeButton';

/**
 * A friend's photo of the day (2026-12-23, docs/mockups/friends-today.html #2). Once I posted: the two photos
 * side by side, "N days together with [name]", Say hi, Share (only when their photo is public), and "Also today"
 * (my other friends: see both, or Nudge). Before I post: "Post yours to see theirs" (the server never sends their
 * photo before).
 */
export default function FriendTodayScreen() {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('misc');
  const router = useRouter();
  const { id, source } = useLocalSearchParams<{ id: string; source?: string }>();
  const { account, city } = useApp();
  const { data, failed } = useFriendsToday(!!account);
  const daily = useDailyToday(city?.channelId);
  useEffect(() => { refreshFriendsToday(); }, [id]);
  const friend = data?.friends.find(f => f.user.id === id) ?? null;
  const opened = useRef(false);
  useEffect(() => {
    if (opened.current || !friend || !data?.me.posted) return;
    opened.current = true;
    track('friends_side_by_side_opened', { streak: friend.streak, source: source ?? 'bar' });
  }, [friend, data?.me.posted, source]);

  const challenge = daily.data?.challenge;
  const label = challenge ? (challenge.headline ?? challenge.text) : '';
  return (
    <SafeAreaView style={styles.container} edges={['top']}>
      <ScreenHeader title={friend?.user.displayName ?? t('friendsToday.title')} testID="friend-today-screen" />
      {!data && !failed ? (
        <View style={styles.center}><ActivityIndicator /></View>
      ) : !friend ? (
        <View style={styles.center}><Text style={styles.muted}>{t('friendsToday.gone')}</Text></View>
      ) : (
        <ScrollView contentContainerStyle={styles.content}>
          {data!.me.posted && friend.proof && data!.me.proof
            ? <SideBySide friend={friend} mine={data!.me.proof} label={label} />
            : <PostToSee friend={friend} label={label} onPost={() => router.push('/daily/proof' as never)} />}
          <AlsoToday except={friend.user.id} />
        </ScrollView>
      )}
    </SafeAreaView>
  );
}

function SideBySide({ friend, mine, label }: { friend: FriendToday; mine: FriendsTodayProof; label: string }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('misc');
  const router = useRouter();
  const card = useRef<ViewInstance>(null);
  const [busy, setBusy] = useState(false);
  const theirs = friend.proof!;
  const share = async () => {
    if (busy) return;
    setBusy(true);
    track('friends_share_tapped', { streak: friend.streak });
    try {
      const file = card.current ? await captureRef(card.current, { format: 'jpg', quality: 0.92, result: 'tmpfile' }).catch(() => null) : null;
      await shareTo('share_sheet', { file, url: proofUrl(mine.id), text: t('friendsToday.shareLine', { count: friend.streak, name: friend.user.displayName }) });
    } finally {
      setBusy(false);
    }
  };
  return (
    <View style={styles.card} testID="side-by-side">
      {/* The captured card: the challenge, the title, both photos with flag, city and name, the flame, the Hilads mark. */}
      <View ref={card} collapsable={false} style={styles.capture}>
        {!!label && <Text style={styles.kicker} numberOfLines={2}>{label.toUpperCase()}</Text>}
        <Text style={styles.together} accessibilityRole="header">{t('friendsToday.together', { count: friend.streak, name: friend.user.displayName })}</Text>
        <View style={styles.pair}>
          <Half proof={mine} who={t('friendsToday.you')} side="left" />
          <Half proof={theirs} who={friend.user.displayName} side="right" />
          <View style={styles.medal} accessible accessibilityLabel={t('friendsToday.streak', { count: friend.streak })}>
            <Ionicons name="flame" size={20} color={styles.medalFlame.color} />
            <Text style={styles.medalN}>{friend.streak}</Text>
          </View>
        </View>
        <View style={styles.mark}><BrandMark size="sm" /><Text style={styles.markText}>hilads.live</Text></View>
      </View>
      <View style={styles.actions}>
        <Button variant="secondary" icon="chatbubble-outline" label={t('friends.sayHi')} style={styles.action} testID="side-by-side-say-hi"
                onPress={() => router.push({ pathname: '/dm/[id]', params: { id: friend.user.id, name: friend.user.displayName } } as never)} />
        {friend.shareable && (
          <Button icon="share-social-outline" label={t('friendsToday.share')} style={styles.action} loading={busy} onPress={share} testID="side-by-side-share" />
        )}
      </View>
    </View>
  );
}

function Half({ proof, who, side }: { proof: FriendsTodayProof; who: string; side: 'left' | 'right' }) {
  const styles = useThemedStyles(makeStyles);
  const uri = mediumUrl(proof.photoUrl) ?? proof.photoUrl ?? undefined;
  return (
    <View style={[styles.half, side === 'left' ? styles.halfLeft : styles.halfRight]}>
      {uri && <Image source={{ uri }} style={StyleSheet.absoluteFill} contentFit="cover" cachePolicy="memory-disk" />}
      <View style={styles.halfText}>
        <CoverScrim />
        <View style={styles.halfCity}>
          <CityFlag country={proof.country} size={14} />
          <Text style={styles.halfCityText} numberOfLines={1}>{proof.cityName ? shortCityName(proof.cityName) : ''}</Text>
        </View>
        <Text style={styles.halfWho} numberOfLines={1}>{who}</Text>
      </View>
    </View>
  );
}

function PostToSee({ friend, label, onPost }: { friend: FriendToday; label: string; onPost: () => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('misc');
  return (
    <View style={styles.card} testID="post-to-see">
      {!!label && <Text style={styles.kicker} numberOfLines={2}>{label.toUpperCase()}</Text>}
      <Text style={styles.together} accessibilityRole="header">{t('friendsToday.postToSee')}</Text>
      <View style={[styles.pair, styles.locked]}>
        <Avatar uri={friend.user.photo ? thumbUrl(friend.user.photo) : null} name={friend.user.displayName} size={72} />
        <Ionicons name="lock-closed" size={22} color={colors.primaryOnTint} />
        <Text style={styles.lockedText}>{t('friendsToday.postToSeeBody', { name: friend.user.displayName })}</Text>
      </View>
      {!friend.isNew && friend.streak > 0 && (
        <Text style={styles.atStake}>{t('friendsToday.atStake', { count: friend.streak })}</Text>
      )}
      <Button icon="camera-outline" label={t('friendsToday.postMine')} onPress={onPost} testID="post-to-see-post" />
    </View>
  );
}

/** My other friends today: posted ("see both") or not yet (days at stake, Nudge). */
function AlsoToday({ except }: { except: string }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('misc');
  const router = useRouter();
  const { data } = useFriendsToday(true);
  const others = (data?.friends ?? []).filter(f => f.user.id !== except);
  if (!others.length) return null;
  return (
    <View style={styles.also}>
      <Text style={styles.alsoTitle}>{t('friendsToday.alsoToday')}</Text>
      {others.map(f => (
        <Tappable key={f.user.id} style={styles.alsoRow} accessibilityRole="button"
                  onPress={() => f.posted
                    ? router.replace({ pathname: '/friend-today/[id]', params: { id: f.user.id, source: 'also_today' } } as never)
                    : router.push({ pathname: '/user/[id]', params: { id: f.user.id, source: 'friends_today' } } as never)}>
          <Avatar uri={f.user.photo ? thumbUrl(f.user.photo) : null} name={f.user.displayName} size={34} />
          <Text style={styles.alsoText} numberOfLines={2}>
            <Text style={styles.alsoName}>{f.user.displayName}</Text>{'  '}
            <Text style={styles.muted}>
              {f.posted
                ? (data?.me.posted ? t('friendsToday.postedSeeBoth') : t('friendsToday.postedShort'))
                : f.streak > 0 ? t('friendsToday.notYetAtStake', { count: f.streak }) : t('friendsToday.notYet')}
            </Text>
          </Text>
          {f.posted ? (!f.isNew && f.streak > 0 && <Flame n={f.streak} />) : <NudgeButton friend={f} where="also_today" />}
        </Tappable>
      ))}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container: { flex: 1, backgroundColor: c.bg },
  center:    { flex: 1, alignItems: 'center', justifyContent: 'center', padding: Spacing.lg },
  content:   { paddingHorizontal: Spacing.md, paddingBottom: Spacing.xl, gap: Space.md },
  muted:     { color: c.muted },
  card:      { borderWidth: 2, borderColor: c.ctaTop, borderRadius: 24, backgroundColor: c.elevated, padding: 14, gap: 12 },
  capture:   { backgroundColor: c.elevated },
  kicker:    { fontSize: 11, fontWeight: '800', letterSpacing: 1.2, color: c.primaryText },
  together:  { fontSize: 21, lineHeight: 26, fontWeight: '800', color: c.text, marginTop: 4, marginBottom: 12 },
  pair:      { flexDirection: 'row', gap: 3, height: 230 },
  half:      { flex: 1, overflow: 'hidden', backgroundColor: c.line },
  halfLeft:  { borderTopLeftRadius: 20, borderBottomLeftRadius: 20 },
  halfRight: { borderTopRightRadius: 20, borderBottomRightRadius: 20 },
  halfText:  { position: 'absolute', left: 0, right: 0, bottom: 0, padding: 10 },
  halfCity:  { flexDirection: 'row', alignItems: 'center', gap: 5 },
  halfCityText: { fontSize: 13, fontWeight: '800', color: c.white, flexShrink: 1 },
  halfWho:   { fontSize: 12, color: c.white },
  medal:     { position: 'absolute', left: '50%', top: '50%', width: 58, height: 58, marginLeft: -29, marginTop: -29, borderRadius: 29,
               backgroundColor: c.elevated, borderWidth: 4, borderColor: c.bg, alignItems: 'center', justifyContent: 'center' },
  medalFlame:{ color: c.ctaTop },
  medalN:    { fontSize: 15, fontWeight: '800', color: c.text, lineHeight: 17 },
  mark:      { flexDirection: 'row', alignItems: 'center', gap: 6, marginTop: 10 },
  markText:  { fontSize: 12, fontWeight: '700', color: c.muted },
  actions:   { flexDirection: 'row', gap: Space.sm },
  action:    { flex: 1 },
  locked:    { borderRadius: 20, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center', flexDirection: 'column', gap: 8, padding: 16 },
  lockedText:{ fontSize: 14, lineHeight: 19, color: c.primaryOnTint, textAlign: 'center' },
  atStake:   { fontSize: 14, fontWeight: '700', color: c.primaryText },
  also:      { borderWidth: 1.5, borderColor: c.line, borderRadius: 20, backgroundColor: c.elevated, paddingHorizontal: 14, paddingTop: 10, paddingBottom: 4 },
  alsoTitle: { fontSize: 13, fontWeight: '800', color: c.muted, paddingBottom: 6 },
  alsoRow:   { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 9, borderTopWidth: 1, borderTopColor: c.line, minHeight: 52 },
  alsoText:  { flex: 1, fontSize: 14 },
  alsoName:  { fontWeight: '800', color: c.text },
});
