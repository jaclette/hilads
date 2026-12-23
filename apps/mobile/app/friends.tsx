import { useEffect, useState } from 'react';
import { ActivityIndicator, FlatList, RefreshControl, Text, View, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Space, Gutter, Radius, Type, FontSizes, type ThemeColors } from '@/constants';
import { Avatar, Button, EmptyState, RowGroup, ScreenHeader, SectionTitle, Segmented, Tappable } from '@/ui';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { fetchUserVibes, type UserVibe } from '@/api/users';
import { thumbUrl } from '@/lib/imageThumb';
import { track } from '@/services/analytics';
import type { Friend, FriendReq } from '@/api/friendRequests';
import { cancelRequest, pendingCount, refreshFriends, useFriends } from '@/features/friends/store';
import { agoText, openProfile, PlaceLine, RequestRow } from '@/features/friends/FriendsUI';

type Tab = 'friends' | 'requests' | 'sent';
const isTab = (v: unknown): v is Tab => v === 'friends' || v === 'requests' || v === 'sent';

/**
 * Friends (2026-12-23, docs/mockups/friend-requests.html panel 3): one screen behind Hi › People, Notifications and the
 * Passport. Friends (flag, city, last activity, Message; a row opens the profile; the vibes received below),
 * Requests (Accept / decline) and Sent (Cancel request), all from the shared friends store.
 * ?tab=friends|requests|sent&from=hi|notifications|passport. /friend-requests opens it on Requests.
 */
export default function FriendsScreen({ initialTab }: { initialTab?: Tab } = {}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('misc');
  const tMe = useTranslation('me').t;
  const router = useRouter();
  const { account } = useApp();
  const params = useLocalSearchParams<{ tab?: string; from?: string }>();
  const s = useFriends();
  const [tab, setTabRaw] = useState<Tab>(() => (isTab(params.tab) ? params.tab : initialTab ?? (pendingCount(s) > 0 ? 'requests' : 'friends')));
  const [refreshing, setRefreshing] = useState(false);
  const [vibes, setVibes] = useState<{ items: UserVibe[]; score: number | null; count: number } | null>(null);

  useEffect(() => {
    if (!account) { router.replace('/auth-gate?reason=view_profile&returnTo=%2Ffriends' as never); return; }
    refreshFriends();
    track('friends_list_opened', { tab, from: params.from ?? (initialTab ? 'push' : 'other') });
    fetchUserVibes(account.id).then(d => setVibes({ items: d.vibes ?? [], score: d.score, count: d.count ?? 0 })).catch(() => setVibes({ items: [], score: null, count: 0 }));
  }, [account]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (isTab(params.tab)) setTabRaw(params.tab); }, [params.tab]);
  const setTab = (k: Tab) => { setTabRaw(k); track('friends_list_opened', { tab: k, from: 'tabs' }); };

  const onRefresh = async () => { setRefreshing(true); await refreshFriends(); setRefreshing(false); };

  const friendRow = ({ item: f, index }: { item: Friend; index: number }) => (
    <Tappable style={[styles.row, index > 0 && styles.divider]} onPress={() => openProfile(router, f)} accessibilityRole="button"
              accessibilityLabel={f.displayName} testID="friend-row">
      <Avatar uri={f.photo ? thumbUrl(f.photo) : null} name={f.displayName} size={44} fallback="color" />
      <View style={styles.body}>
        <Text style={styles.name} numberOfLines={1}>{f.displayName}</Text>
        <PlaceLine person={f} after={f.lastActiveAt ? t('friends.active', { when: agoText(f.lastActiveAt) }) : undefined} />
      </View>
      <Tappable style={styles.message} accessibilityRole="button" testID="friend-message"
                onPress={() => router.push({ pathname: '/dm/[id]', params: { id: f.id, name: f.displayName } } as never)}>
        <Text style={styles.messageText} numberOfLines={1} maxFontSizeMultiplier={1.3}>{t('wave.message', { ns: 'members' })}</Text>
      </Tappable>
    </Tappable>
  );
  const sentRow = ({ item: r, index }: { item: FriendReq; index: number }) => (
    <Tappable style={[styles.row, index > 0 && styles.divider]} onPress={() => openProfile(router, r.user)} accessibilityRole="button"
              accessibilityLabel={r.user.displayName} testID="sent-row">
      <Avatar uri={r.user.photo ? thumbUrl(r.user.photo) : null} name={r.user.displayName} size={44} fallback="color" />
      <View style={styles.body}>
        <Text style={styles.name} numberOfLines={1}>{r.user.displayName}</Text>
        <PlaceLine person={r.user} after={agoText(r.createdAt)} />
      </View>
      <Button variant="secondary" size="sm" label={t('friends.cancelRequest')} onPress={() => cancelRequest(r.id, 'friends_screen')} testID="sent-cancel" />
    </Tappable>
  );

  const vibesFooter = (
    <View style={styles.vibes}>
      <SectionTitle title={tMe('vibesReceived')} />
      <RowGroup>
        {vibes === null ? <ActivityIndicator color={colors.primary} style={styles.pad} /> : (
          <>
            {vibes.count > 0 && (
              <View style={styles.score}>
                <Text style={styles.stars}>{'★'.repeat(Math.round(vibes.score ?? 0))}<Text style={styles.starsOff}>{'★'.repeat(5 - Math.round(vibes.score ?? 0))}</Text></Text>
                <Text style={styles.scoreText}>{tMe('vibeScore', { score: vibes.score?.toFixed(1) })} · {tMe('vibeBasis', { count: vibes.count })}</Text>
              </View>
            )}
            {vibes.items.length === 0 ? <EmptyState body={`${tMe('noVibes')}\n${tMe('noVibesSub')}`} />
              : vibes.items.map((v, i) => (
                <View key={v.id} style={[styles.vibeRow, (i > 0 || vibes.count > 0) && styles.divider]}>
                  <Avatar uri={v.authorPhoto ? thumbUrl(v.authorPhoto) : null} name={v.authorName} size={36} fallback="color" />
                  <View style={styles.body}>
                    <Text style={styles.name} numberOfLines={1}>{v.authorName} <Text style={styles.vibeStars}>{'★'.repeat(v.rating)}</Text></Text>
                    {!!v.message && <Text style={styles.vibeMsg}>{v.message}</Text>}
                  </View>
                </View>
              ))}
          </>
        )}
      </RowGroup>
    </View>
  );

  const loading = !s.loaded;
  const refresh = <RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={colors.primary} colors={[colors.primary]} />;
  const empty = (icon: 'people-outline' | 'person-add-outline' | 'paper-plane-outline', title: string, body: string) =>
    loading ? <ActivityIndicator color={colors.primary} style={styles.pad} /> : <View style={styles.empty}><EmptyState icon={icon} title={title} body={body} /></View>;

  return (
    <SafeAreaView style={styles.container} edges={['top']}>
      <ScreenHeader title={tMe('tabFriends')} testID="friends-screen" />
      <View style={styles.tabs}>
        <Segmented
          options={[
            { key: 'friends' as const, label: s.loaded ? `${t('friends.tabFriends')} · ${s.friends.length}` : t('friends.tabFriends') },
            { key: 'requests' as const, label: t('friends.tabRequests'), badge: pendingCount(s) },
            { key: 'sent' as const, label: s.outgoing.length ? `${t('friends.tabSent')} · ${s.outgoing.length}` : t('friends.tabSent') },
          ]}
          value={tab}
          onChange={setTab} />
      </View>
      {tab === 'friends' ? (
        <FlatList data={s.friends} keyExtractor={f => f.id} renderItem={friendRow} refreshControl={refresh}
                  contentContainerStyle={styles.list} ListFooterComponent={vibesFooter}
                  ListEmptyComponent={empty('people-outline', tMe('myFriends'), tMe('noFriends'))} />
      ) : tab === 'requests' ? (
        <FlatList data={s.incoming} keyExtractor={r => r.id} refreshControl={refresh} contentContainerStyle={styles.list}
                  renderItem={({ item, index }) => <RequestRow req={item} where="friends_screen" divider={index > 0} />}
                  ListEmptyComponent={empty('person-add-outline', t('friendReq.emptyIncomingTitle'), t('friendReq.emptyIncomingSub'))} />
      ) : (
        <FlatList data={s.outgoing} keyExtractor={r => r.id} renderItem={sentRow} refreshControl={refresh} contentContainerStyle={styles.list}
                  ListEmptyComponent={empty('paper-plane-outline', t('friendReq.emptySentTitle'), t('friendReq.emptySentSub'))} />
      )}
    </SafeAreaView>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container:   { flex: 1, backgroundColor: c.bg },
  tabs:        { paddingHorizontal: Gutter, paddingTop: Space.xs, paddingBottom: Space.sm },
  list:        { paddingHorizontal: Gutter, paddingBottom: Space.xxl, flexGrow: 1 },
  row:         { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 64, paddingVertical: Space.sm },
  divider:     { borderTopWidth: 1, borderTopColor: c.line },
  body:        { flex: 1, minWidth: 0, gap: 2 },
  name:        { ...Type.label, fontSize: 15, color: c.text },
  message:     { minHeight: 36, paddingHorizontal: Space.md, borderRadius: Radius.control, alignItems: 'center', justifyContent: 'center', backgroundColor: c.primaryTint },
  messageText: { ...Type.caption, fontWeight: '800', color: c.primaryOnTint },
  empty:       { flex: 1, justifyContent: 'center', paddingVertical: Space.xxl },
  pad:         { paddingVertical: Space.xl },
  vibes:       { marginTop: Space.xl, gap: Space.sm },
  vibeRow:     { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 56, paddingHorizontal: Space.lg, paddingVertical: Space.sm },
  score:       { alignItems: 'center', gap: Space.xs, padding: Space.lg },
  stars:       { fontSize: FontSizes.xl, color: c.gold },
  starsOff:    { color: c.line },
  scoreText:   { fontSize: FontSizes.xs, color: c.muted },
  vibeStars:   { fontSize: FontSizes.xs, color: c.gold },
  vibeMsg:     { fontSize: FontSizes.sm, color: c.text },
});
