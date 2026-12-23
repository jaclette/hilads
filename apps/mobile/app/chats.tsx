import { useCallback, useEffect, useState } from 'react';
import { RefreshControl, ScrollView, Text, TextInput, View, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useFocusEffect, useLocalSearchParams, useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Gutter, Space, Radius, Type, Border, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { EmptyState, IconButton, ScreenHeader, Segmented, Tappable, Button, SpeechBubble, BubbleText, HelloLine, HereNow } from '@/ui';
import { type HiNearbyPlan } from '@/api/hi';
import { loadHub, useKeptHub } from '@/features/hi/hubStore';
import { toggleEventParticipation } from '@/api/events';
import { shortCityName } from '@/i18n/cityName';
import { track } from '@/services/analytics';
import { MembersView } from '@/features/members/MembersView';
import { HiChats } from '@/features/hi/HiChats';
import { HiSearch } from '@/features/hi/HiSearch';
import { newcomersOf, refreshHi, useHiCounts } from '@/features/hi/counts';
import { lastHiView, rememberHiView, type HiView } from '@/features/hi/session';
import { pendingCount, useFriends } from '@/features/friends/store';
import { FriendRequestsCard, FriendsRow } from '@/features/friends/FriendsUI';

/**
 * Hi (docs/mockups/hilads_hi_hub_mockup.html): one place for conversations and people, opened by the
 * header icon on every tab. Back, the title, compose (→ People to pick someone), one search bar, and
 * Chats | People. The view is remembered for the session; it opens on Chats whenever something is
 * unread. ?view=people&scope=city|world opens People (a chat header's members line).
 */
export default function HiScreen() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const tm = useTranslation('members').t;
  const router = useRouter();
  const { account, identity, city } = useApp();
  const counts = useHiCounts();
  const friendsState = useFriends();
  const params = useLocalSearchParams<{ view?: string; scope?: string }>();

  const [view, setViewRaw] = useState<HiView>(() =>
    params.view === 'people' ? 'people' : params.view === 'chats' || counts.count > 0 || counts.dot || newcomersOf(counts) > 0 ? 'chats' : lastHiView());
  const setView = useCallback((v: HiView) => { setViewRaw(v); rememberHiView(v); track('hi_view', { view: v }); }, []);
  const [peopleScope, setPeopleScope] = useState<'city' | 'world'>(params.scope === 'world' || !city ? 'world' : 'city');
  useEffect(() => { if (params.view === 'people') { setViewRaw('people'); if (params.scope === 'world' || params.scope === 'city') setPeopleScope(params.scope); } }, [params.view, params.scope]);

  const [query, setQuery] = useState('');
  // Search opens from the header's icon (2026-12-01): the field and its results take the place of Chats | People.
  const [searching, setSearching] = useState(false);
  const openSearch = () => { setSearching(true); track('hi_search_opened'); };
  const closeSearch = () => { setQuery(''); setSearching(false); };
  const [failed, setFailed] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const guestId = account ? null : identity?.guestId ?? null;
  // The last loaded hub at once (kept, or prefetched by Today), refreshed in the background (2026-12-21).
  const who = { owner: account?.id ?? `guest:${identity?.guestId ?? ''}`, guestId, cityId: city?.channelId ?? null };
  const hub = useKeptHub(who);

  const load = useCallback(() => {
    setFailed(false);
    return loadHub(who).then(() => {}).catch(() => setFailed(true));
  }, [who.owner, guestId, city?.channelId]); // eslint-disable-line react-hooks/exhaustive-deps
  // Fresh every time Hi shows (back from a chat: its unread is gone).
  useFocusEffect(useCallback(() => { load(); refreshHi(); }, [load]));
  useEffect(() => { track('hi_opened', { view, unread: counts.count, dot: counts.dot, newcomers: newcomersOf(counts), member: !!account }); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const onRefresh = async () => { setRefreshing(true); await Promise.all([load(), refreshHi()]); setRefreshing(false); };

  const signUp = (reason: 'send_dm' | 'join_plan' | 'wave') => {
    track('hi_signup_card', { reason });
    router.push(`/auth-gate?reason=${reason}&returnTo=${encodeURIComponent('/chats')}` as never);
  };
  const joinPlan = (p: HiNearbyPlan) => {
    if (!identity?.guestId) return;
    if (!account) { signUp('join_plan'); return; }   // joining a plan needs an account
    track('plan_join', { source: 'hi_nearby' });
    toggleEventParticipation(p.channelId, identity.guestId, account?.display_name ?? identity.nickname)
      .then(() => router.push({ pathname: '/event/[id]', params: { id: p.channelId } } as never))
      .catch(() => {});
  };

  const cityName = shortCityName(city?.name ?? '');
  const people = hub?.people;
  const scopeSwitch = city ? (
    <View style={styles.scope}>
      <Segmented
        options={[
          { key: 'city' as const, label: people?.cityMembers != null ? `${cityName} · ${people.cityMembers}` : cityName, flag: city.country ?? null },
          { key: 'world' as const, label: people ? `${t('scope.world')} · ${people.worldMembers}` : t('scope.world'), icon: 'globe-outline' as const },
        ]}
        value={peopleScope}
        onChange={k => { setPeopleScope(k); track('hi_people_scope', { scope: k }); }} />
    </View>
  ) : null;

  return (
    <SafeAreaView style={styles.container} edges={['top']}>
      {/* The title is a speech bubble "Hi!" with the players' hellos, and "N here now" from 5 people (owner, 2026-12-21). */}
      <ScreenHeader title={t('hi.title')} testID="hi-screen"
                    titleArt={<SpeechBubble tone="city" size="lg"><BubbleText size="lg">Hi!</BubbleText></SpeechBubble>}
                    beside={
                      <View>
                        <HelloLine size="sm" />
                        {(people?.here ?? 0) >= 5 && <HereNow label={t('hi.here', { ns: 'chat', count: people!.here })} />}
                      </View>
                    }
                    right={!searching ? (
                      <IconButton icon="search-outline" label={t('hiHub.search')} onPress={openSearch} testID="hi-search-open" />
                    ) : undefined} />
      <View style={styles.top}>
        {/* A guest talks in the public chats with their guest name: say so. */}
        {!account && !!identity?.nickname && (
          <Text style={styles.guest} accessibilityRole="text">{t('hiHub.guestLine', { name: identity.nickname })}</Text>
        )}
        {searching && (
          <View style={styles.searchRow}>
            <View style={styles.search}>
              <Ionicons name="search-outline" size={18} color={colors.muted} />
              <TextInput value={query} onChangeText={setQuery} placeholder={t('hiHub.search')} placeholderTextColor={colors.muted}
                         style={styles.searchInput} autoCorrect={false} autoCapitalize="none" returnKeyType="search" autoFocus
                         accessibilityLabel={t('hiHub.search')} testID="hi-search" />
              {!!query && (
                <Tappable onPress={() => setQuery('')} hitSlop={10} accessibilityRole="button" accessibilityLabel={tm('clearSearch')}>
                  <Ionicons name="close-circle" size={18} color={colors.muted} />
                </Tappable>
              )}
            </View>
            <Tappable onPress={closeSearch} style={styles.cancel} accessibilityRole="button" accessibilityLabel={t('cancel')} testID="hi-search-cancel">
              <Text style={styles.cancelText} maxFontSizeMultiplier={1.3}>{t('cancel')}</Text>
            </Tappable>
          </View>
        )}
        {!searching && (
          <Segmented
            options={[
              { key: 'chats' as const, label: t('hiHub.chats'), badge: counts.count },
              { key: 'people' as const, label: t('hiHub.peopleTab'), badge: account ? pendingCount(friendsState) : 0 },
            ]}
            value={view}
            onChange={setView} />
        )}
      </View>

      {searching ? (
        <HiSearch query={query} hub={hub} onPick={setQuery} />
      ) : view === 'people' ? (
        <MembersView key={peopleScope} world={peopleScope === 'world'} cityId={peopleScope === 'world' ? null : String(city?.channelId ?? '')}
                     cityName={cityName} country={city?.country ?? null} query="" top={(
                       <>
                         {/* Friends (2026-12-23): the requests card while one is pending, then "Your friends · N". */}
                         {account && (
                           <View style={styles.friends}>
                             <FriendRequestsCard where="hi" />
                             <FriendsRow where="hi" />
                           </View>
                         )}
                         {scopeSwitch}
                       </>
                     )} />
      ) : (
        <ScrollView contentContainerStyle={styles.list}
                    refreshControl={<RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={colors.primary} />}>
          {hub ? (
            <HiChats hub={hub} onPeople={() => setView('people')} onPeopleWorld={() => { setPeopleScope('world'); setView('people'); }}
                     onSeeNewcomers={scope => { router.setParams({ filter: 'new' } as never); setPeopleScope(scope === 'city' && city ? 'city' : 'world'); setView('people'); }} onJoinPlan={joinPlan} onNeedAccount={signUp}
                     guestGate={account ? undefined : (
                       <View style={styles.gate}>
                         <Text style={styles.gateTitle}>{t('hiHub.guestDmTitle')}</Text>
                         <Text style={styles.gateBody}>{t('hiHub.guestDmBody')}</Text>
                         <Button label={t('hiHub.createAccount')} onPress={() => signUp('send_dm')} testID="hi-signup" maxFontSizeMultiplier={1.3} />
                       </View>
                     )} />
          ) : failed ? (
            <EmptyState icon="cloud-offline-outline" title={tm('errorTitle')} body={tm('errorBody')}
                        action={<Button variant="secondary" label={tm('retry')} onPress={load} />} />
          ) : (
            // First open with nothing kept: the screen's shape (the question card, then chat rows).
            <View style={styles.skeletons} accessibilityLabel={t('loading')} testID="hi-skeleton">
              <View style={styles.skelCard}>
                <View style={[styles.skelLine, { width: '40%' }]} />
                <View style={[styles.skelLine, styles.skelBig, { width: '85%' }]} />
                <View style={[styles.skelLine, { width: '60%' }]} />
              </View>
              {[0, 1, 2, 3, 4].map(i => (
                <View key={i} style={styles.skelRow}>
                  <View style={styles.skelAvatar} />
                  <View style={styles.skelText}>
                    <View style={[styles.skelLine, { width: i % 2 ? '45%' : '55%' }]} />
                    <View style={[styles.skelLine, { width: i % 2 ? '75%' : '65%' }]} />
                  </View>
                </View>
              ))}
            </View>
          )}
        </ScrollView>
      )}
    </SafeAreaView>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container:   { flex: 1, backgroundColor: c.bg },
  top:         { paddingHorizontal: Gutter, gap: Space.sm, paddingBottom: Space.sm },
  searchRow:   { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  cancel:      { minHeight: 44, justifyContent: 'center', paddingHorizontal: Space.xs },
  cancelText:  { ...Type.body, fontWeight: '700', color: c.primaryText },
  search:      { flex: 1, flexDirection: 'row', alignItems: 'center', gap: Space.sm, height: 44, paddingHorizontal: Space.md,
                 borderRadius: Radius.control, borderWidth: Border, borderColor: c.line, backgroundColor: c.bg2 },
  searchInput: { flex: 1, ...Type.body, color: c.text, paddingVertical: 0 },
  scope:       { marginTop: Space.sm },
  friends:     { gap: Space.sm, marginTop: Space.sm },
  guest:       { ...Type.caption, fontWeight: '700', color: c.primaryOnTint, backgroundColor: c.primaryTint, borderRadius: Radius.control,
                 paddingHorizontal: Space.md, paddingVertical: Space.sm, overflow: 'hidden' },
  gate:        { padding: Space.md, gap: Space.sm, borderRadius: Radius.card, backgroundColor: c.bg2 },
  gateTitle:   { ...Type.label, fontSize: 16, color: c.text },
  gateBody:    { ...Type.body, color: c.muted },
  list:        { paddingHorizontal: Gutter, paddingBottom: Space.xxl },
  skeletons:   { gap: Space.sm, marginTop: Space.md },
  skelCard:    { gap: Space.sm, padding: Space.md, borderRadius: Radius.card, backgroundColor: c.bg2, borderWidth: Border, borderColor: c.line },
  skelRow:     { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingVertical: Space.sm },
  skelAvatar:  { width: 48, height: 48, borderRadius: 24, backgroundColor: c.bg3 },
  skelText:    { flex: 1, gap: Space.sm },
  skelLine:    { height: 12, borderRadius: 6, backgroundColor: c.bg3 },
  skelBig:     { height: 18 },
});
