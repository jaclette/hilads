import { useEffect, useState } from 'react';
import { ScrollView, Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Gutter, Space, Radius, Type, IconSize, Elevation, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useScope } from '@/context/ScopeContext';
import { Avatar, CityFlag, EmptyState, Tappable } from '@/ui';
import { fetchMembers, type Member } from '@/api/members';
import { MemberRow } from '@/features/members/MemberRow';
import { shortCityName } from '@/i18n/cityName';
import { track } from '@/services/analytics';
import type { HiHub } from '@/api/hi';
import { recentHiSearches, rememberHiSearch } from './session';

const norm = (s: string) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

/**
 * Hi's one search: people (handle, name, city: the members search, worldwide) and my conversations
 * (channels, plans, private chats: the names and titles I already have), grouped by type.
 */
export function HiSearch({ query, hub, onPick }: { query: string; hub: HiHub | null; onPick: (q: string) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const router = useRouter();
  const { setScope } = useScope();
  const [people, setPeople] = useState<Member[] | null>(null);
  const q = query.trim();

  useEffect(() => {
    if (!q) return;
    let gone = false;
    const id = setTimeout(() => {
      fetchMembers({ scope: 'world' }, { q }).then(r => { if (!gone) setPeople(r.members.slice(0, 20)); }).catch(() => { if (!gone) setPeople([]); });
      track('hi_search', { length: q.length });
      rememberHiSearch(q);
    }, 250);
    return () => { gone = true; clearTimeout(id); };
  }, [q]);

  const n = norm(q);
  const channels = (hub?.channels ?? []).filter(c => norm(c.kind === 'world' ? t('scope.world') : c.name ?? '').includes(n));
  const plans = (hub?.plans ?? []).filter(p => norm(p.title).includes(n));
  const dms = (hub?.dms ?? []).filter(d => norm(d.name).includes(n));
  const convs = channels.length + plans.length + dms.length;
  // One result per person (fix 7): someone I already talk to shows under Conversations only.
  const dmIds = new Set(dms.map(d => d.userId));
  const others = (people ?? []).filter(m => !dmIds.has(m.id));

  // Nothing typed yet (fix 7): my recent searches and the people here now, never a blank screen.
  if (!q) {
    const recent = recentHiSearches();
    const here = hub?.people.suggest ?? [];
    return (
      <ScrollView contentContainerStyle={styles.list} keyboardShouldPersistTaps="handled" keyboardDismissMode="on-drag" testID="hi-search-start">
        {recent.length > 0 && (
          <>
            <Text style={styles.section} accessibilityRole="header">{t('hiHub.recent')}</Text>
            <View style={styles.card}>
              {recent.map(r => (
                <Tappable key={r} style={styles.row} onPress={() => { track('hi_search_recent'); onPick(r); }} accessibilityRole="button" accessibilityLabel={r}>
                  <Ionicons name="time-outline" size={IconSize.md} color={colors.muted} />
                  <Text style={styles.title} numberOfLines={1}>{r}</Text>
                </Tappable>
              ))}
            </View>
          </>
        )}
        {here.length > 0 && (
          <>
            <Text style={styles.section} accessibilityRole="header">{t('hereNow', { ns: 'members' })}</Text>
            <View style={styles.people}>
              {here.map(m => (
                <MemberRow key={m.id} member={m} source="here_now"
                           onPress={u => router.push({ pathname: '/user/[id]', params: { id: u.id, name: u.displayName } } as never)} />
              ))}
            </View>
          </>
        )}
      </ScrollView>
    );
  }

  return (
    <ScrollView contentContainerStyle={styles.list} keyboardShouldPersistTaps="handled" keyboardDismissMode="on-drag">
      {convs > 0 && (
        <>
          <Text style={styles.section} accessibilityRole="header">{t('hiHub.conversations')}</Text>
          <View style={styles.card}>
            {channels.map(c => (
              <Tappable key={c.id} style={styles.row} onPress={() => { setScope(c.kind); router.push({ pathname: '/channel', params: { scope: c.kind } } as never); }} accessibilityRole="button">
                {c.kind === 'world' ? <Ionicons name="globe-outline" size={IconSize.md} color={colors.text} /> : <CityFlag country={c.country} size={18} />}
                <Text style={styles.title}>{c.kind === 'world' ? t('scope.world') : shortCityName(c.name ?? '')}</Text>
              </Tappable>
            ))}
            {plans.map(p => (
              <Tappable key={p.channelId} style={styles.row} onPress={() => router.push({ pathname: '/event/[id]', params: { id: p.channelId } } as never)} accessibilityRole="button">
                <Ionicons name="calendar-outline" size={IconSize.md} color={colors.text} />
                <Text style={styles.title} numberOfLines={1}>{p.title}</Text>
              </Tappable>
            ))}
            {dms.map(d => (
              <Tappable key={d.conversationId} style={styles.row} onPress={() => router.push({ pathname: '/dm/[id]', params: { id: d.userId, name: d.name } } as never)} accessibilityRole="button">
                <Avatar uri={d.photoUrl} name={d.name} size={28} />
                <Text style={styles.title} numberOfLines={1}>{d.name}</Text>
              </Tappable>
            ))}
          </View>
        </>
      )}
      {/* The only people found are already in Conversations: no People section (not "Nobody matches"). */}
      {!(people !== null && people.length > 0 && others.length === 0) && <Text style={styles.section} accessibilityRole="header">{t('hiHub.peopleTab')}</Text>}
      {people !== null && people.length > 0 && others.length === 0 ? null : people === null ? (
        <View style={styles.skeleton} accessibilityLabel={t('loading')} />
      ) : others.length > 0 ? (
        <View style={styles.people}>
          {others.map(m => (
            <MemberRow key={m.id} member={m} world source="members"
                       onPress={u => { track('profile_from_people', { source: 'hi_search' }); router.push({ pathname: '/user/[id]', params: { id: u.id, name: u.displayName } } as never); }} />
          ))}
        </View>
      ) : convs === 0 ? (
        <EmptyState icon="search-outline" body={t('hiHub.noResults', { q })} />
      ) : (
        <Text style={styles.muted}>{t('hiHub.noPeople')}</Text>
      )}
    </ScrollView>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  list:     { paddingHorizontal: Gutter, paddingBottom: Space.xxl, gap: Space.sm },
  section:  { ...Type.label, color: c.muted, marginTop: Space.md },
  card:     { borderRadius: Radius.card, backgroundColor: c.bg2, ...Elevation(c, 'rest'), overflow: 'hidden' },
  row:      { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 52, paddingHorizontal: Space.md },
  title:    { ...Type.label, fontSize: 15, color: c.text, flex: 1 },
  people:   { gap: Space.sm },
  skeleton: { height: 64, borderRadius: Radius.card, backgroundColor: c.bg3 },
  muted:    { ...Type.caption, color: c.muted },
});
